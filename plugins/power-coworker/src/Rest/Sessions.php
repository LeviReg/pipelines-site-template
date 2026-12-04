<?php
/**
 * Session + event proxy routes.
 *
 * Thin WordPress glue over the shared agents library's {@see SessionManager}:
 * route registration, capability/nonce, and the WP-specific derivation of the
 * mint user id + request origin. All gateway transport lives in the library, so
 * sessions stay isolated to this WordPress site via the site service token. The
 * browser drives the conversation loop against these routes; client tool results
 * are posted back as `user.tool_result` events.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Rest;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPE\AI\Agents\GatewayError;
use WPE\AI\Agents\Plugin as AgentsLib;
use WPE\AI\Coworker\AdminPage;
use WPE\AI\Coworker\SessionAccess;

/**
 * REST controller exposing the gateway sessions API to the admin app.
 *
 * @since 0.1.0
 */
class Sessions extends Controller {

	/**
	 * Per-minute request cap requested for this plugin's browser session tokens.
	 * The app polls the events API about once a second while awaiting a reply
	 * (see agentLoop POLL_INTERVAL_MS ≈ 60 req/min), so we request headroom above
	 * the library's conservative default. The gateway clamps to its own ceiling.
	 *
	 * @var int
	 */
	const BROWSER_TOKEN_RPM = 90;

	/**
	 * Largest session-list page the gateway serves.
	 *
	 * @since 0.17.0
	 *
	 * @var int
	 */
	const MAX_LIST_LIMIT = 100;

	/**
	 * Fields forwarded to the gateway on session create.
	 *
	 * @var string[]
	 */
	const ALLOWED_CREATE_FIELDS = array(
		'agent',
		'agent_id',
		'title',
		'metadata',
		'reasoning_effort',
		'model',
		'knowledge_bases',
	);

	/**
	 * Fields forwarded to the gateway on session update.
	 *
	 * @var string[]
	 */
	const ALLOWED_UPDATE_FIELDS = array(
		'title',
		'metadata',
		'reasoning_effort',
		'model',
		'knowledge_bases',
	);

	/**
	 * Register session routes.
	 *
	 * @return void
	 */
	public function register(): void {
		$permission = array( $this, 'check_permission' );

		register_rest_route(
			self::REST_NAMESPACE,
			'/sessions',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_sessions' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_session' ),
					'permission_callback' => $permission,
				),
			)
		);

		// Mint a browser session token so the app can call the events API directly
		// against the gateway. Registered before the {session_id} route so this
		// literal path always wins. `session_events` scope is bound to one agent.
		register_rest_route(
			self::REST_NAMESPACE,
			'/sessions/browser-token',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'mint_browser_token' ),
				'permission_callback' => $permission,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/sessions/(?P<session_id>[A-Za-z0-9_-]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_session' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_session' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_session' ),
					'permission_callback' => $permission,
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/sessions/(?P<session_id>[A-Za-z0-9_-]+)/events',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_events' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'send_events' ),
					'permission_callback' => $permission,
				),
			)
		);
	}

	/**
	 * GET /sessions — list the current user's sessions on this site.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_sessions( WP_REST_Request $request ) {
		$client_scope = $this->client_id_filter();
		if ( is_wp_error( $client_scope ) ) {
			return $client_scope;
		}

		$query  = array();
		$cursor = $request->get_param( 'page' );
		if ( is_string( $cursor ) && '' !== $cursor ) {
			$query['page'] = $cursor;
		}
		$raw_limit = $request->get_param( 'limit' );
		$limit     = is_numeric( $raw_limit ) ? (int) $raw_limit : 0;
		if ( $limit > 0 ) {
			// The gateway rejects a page size above 100 rather than capping it.
			$query['limit'] = min( $limit, self::MAX_LIST_LIMIT );
		}

		// Surface a failed agent lookup as an error, never as an empty list — the
		// browser treats a complete, empty session list as "everything was
		// deleted" and drops the active session plus its cached transcript.
		$site_agent_ids = $this->site_coworker_agent_ids();
		if ( is_wp_error( $site_agent_ids ) ) {
			return $site_agent_ids;
		}

		if ( array() === $site_agent_ids ) {
			return $this->respond( array( 'data' => array() ) );
		}

		if ( 1 === count( $site_agent_ids ) ) {
			$query['agent_id'] = $site_agent_ids[0];
		}

		$owner_id = SessionAccess::current_owner_id();
		if ( '' === $owner_id ) {
			return $this->owner_unavailable();
		}
		$query['owner_id'] = $owner_id;

		$result = AgentsLib::instance()->sessions()->list( $query, $this->created_by_filter() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$listed = $this->filter_site_sessions( $result, $site_agent_ids );

		// The gateway already filters on owner_id. Check each row again, so a
		// gateway regression cannot list another user's sessions here.
		$listed['data'] = array_values( array_filter( $listed['data'], array( $this, 'is_own_session' ) ) );

		return $this->respond( $listed );
	}

	/**
	 * POST /sessions — create a session bound to an agent.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_session( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$body   = is_array( $params ) ? $params : array();

		// is_string, not just isset: the body is unvalidated JSON, and casting an
		// array to string raises a warning and yields the literal 'Array', which
		// then 404s as "Agent not found." instead of the intended 400.
		$agent_id = '';
		if ( isset( $body['agent_id'] ) && is_string( $body['agent_id'] ) ) {
			$agent_id = $body['agent_id'];
		} elseif (
			isset( $body['agent'] )
			&& is_array( $body['agent'] )
			&& isset( $body['agent']['id'] )
			&& is_string( $body['agent']['id'] )
		) {
			$agent_id = $body['agent']['id'];
		}

		if ( '' === $agent_id ) {
			return new WP_Error(
				'power_coworker_missing_agent',
				__( 'An agent_id is required to create a session.', 'power-coworker' ),
				array( 'status' => 400 )
			);
		}

		$agent = $this->guard_site_agent(
			AgentsLib::instance()->agents()->get( $agent_id )
		);
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}

		$body = $this->stamp_client_metadata( $body );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$body = $this->filter_session_fields( $body, self::ALLOWED_CREATE_FIELDS );

		// Stamp the owner server-side, never from the body, so a user cannot
		// create a session attributed to someone else.
		$owner_id = SessionAccess::current_owner_id();
		if ( '' === $owner_id ) {
			return $this->owner_unavailable();
		}
		$body['owner_id'] = $owner_id;

		// Stamp provenance server-side so the session is attributed to this plugin
		// regardless of what the browser sends.
		return $this->respond(
			AgentsLib::instance()->sessions()->create( $body, self::CREATED_BY )
		);
	}

	/**
	 * POST /sessions/browser-token — mint a browser session token bound to an
	 * agent, so the app can call the events API directly against the gateway.
	 *
	 * The token carries only the `session_events` scope (write), scoped to the
	 * given agent's sessions. The site service token used to mint it never leaves
	 * the server. Two precondition failures return actionable errors the user can
	 * fix — a non-HTTPS origin outside local dev (enable SSL) and an unregistered
	 * site (reconnect, with a link) — while any other failure returns a generic
	 * error (the specific cause is logged, see log_mint_failure()).
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function mint_browser_token( WP_REST_Request $request ) {
		$params   = $request->get_json_params();
		$agent_id = $this->agent_id_from_params( $params );
		if ( '' === $agent_id ) {
			return new WP_Error(
				'power_coworker_missing_agent',
				__( 'An agent_id is required to mint a browser session.', 'power-coworker' ),
				array( 'status' => 400 )
			);
		}

		$agent = $this->guard_site_agent(
			AgentsLib::instance()->agents()->get( $agent_id )
		);
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}

		$origin = $this->request_site_origin( $request );
		if ( ! $this->origin_scheme_allowed( $origin ) ) {
			$this->log_mint_failure( 'origin not https: ' . $origin );
			return new WP_Error(
				'power_coworker_insecure_origin',
				__( 'Browser sessions require this site to be served over HTTPS. Enable SSL for this site to use Coworker.', 'power-coworker' ),
				array( 'status' => 400 )
			);
		}

		// A WP_Error here means the site's HMAC secret is missing/malformed — i.e.
		// it is not fully connected to WP Engine AI — so fail with an actionable
		// message + reconnect link rather than minting a token that will not work.
		$identity_error = $this->site_identity_error();
		if ( null !== $identity_error ) {
			$this->log_mint_failure( 'derive_user_id: ' . $identity_error->get_error_code() . ': ' . $identity_error->get_error_message() );
			return new WP_Error(
				'power_coworker_site_not_registered',
				__( 'This site is not fully connected to WP Engine AI. Reconnect the site to use Coworker.', 'power-coworker' ),
				array(
					'status'        => 409,
					'reconnect_url' => $this->reconnect_url(),
				)
			);
		}

		// The token's user is the same opaque owner id stamped on the user's
		// sessions, so the gateway's events-API ownership check matches.
		$user = SessionAccess::current_owner_id();
		if ( '' === $user ) {
			return $this->owner_unavailable();
		}

		// The user id and allowed origin are WP-specific and derived here; the
		// library builds the mint body (scope/ttl/rpm defaults) and calls the gateway.
		$result = AgentsLib::instance()->sessions()->mint_browser_session(
			array(
				'user'                    => $user,
				'agent_id'                => $agent_id,
				'allowed_origins'         => array( $origin ),
				'max_requests_per_minute' => self::BROWSER_TOKEN_RPM,
			),
			function_exists( 'wpe_auth_build_user_agent' )
				? wpe_auth_build_user_agent( 'wpe-ai-coworker', POWER_COWORKER_VERSION )
				: 'wpe-ai-coworker'
		);

		if ( is_wp_error( $result ) || empty( $result['token'] ) ) {
			return $this->browser_token_mint_failure( $result );
		}

		return new WP_REST_Response(
			array(
				'token'      => (string) $result['token'],
				'session_id' => isset( $result['session_id'] ) ? (string) $result['session_id'] : '',
				'expires_at' => isset( $result['expires_at'] ) ? (int) $result['expires_at'] : 0,
				'agent_id'   => isset( $result['agent_id'] ) ? (string) $result['agent_id'] : $agent_id,
			),
			200
		);
	}

	/**
	 * Read a valid agent ID from an untrusted request body.
	 *
	 * @param mixed $params Request parameters.
	 * @return string
	 */
	private function agent_id_from_params( $params ): string {
		if ( ! is_array( $params ) || ! isset( $params['agent_id'] ) || ! is_string( $params['agent_id'] ) ) {
			return '';
		}

		return $params['agent_id'];
	}

	/**
	 * Map a failed browser-token mint to its public REST error.
	 *
	 * @param mixed $result Gateway result.
	 * @return WP_Error
	 */
	private function browser_token_mint_failure( $result ): WP_Error {
		if ( ! is_wp_error( $result ) ) {
			$this->log_mint_failure( 'gateway response missing token' );

			return new WP_Error(
				'power_coworker_mint_failed',
				__( 'Could not mint a browser session token.', 'power-coworker' ),
				array( 'status' => 502 )
			);
		}

		$this->log_mint_failure( $result->get_error_code() . ': ' . $result->get_error_message() );
		// Maintenance and missing AI access cover the whole account, so the
		// chat shows a full-page state for them instead of a failed message.
		// The agents library ships in the Power hub, and an older hub predates
		// admission_refusal(); there the mint fails as it did before.
		$refusal = method_exists( GatewayError::class, 'admission_refusal' )
			? GatewayError::admission_refusal( $result )
			: null;
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( GatewayError::is_site_not_registered( $result ) ) {
			return new WP_Error(
				'power_coworker_site_not_registered',
				__( 'This site is not connected to WP Engine AI. Reconnect the site to use Coworker.', 'power-coworker' ),
				array(
					'status'        => 409,
					'reconnect_url' => $this->reconnect_url(),
				)
			);
		}

		return new WP_Error(
			'power_coworker_mint_failed',
			__( 'Could not mint a browser session token.', 'power-coworker' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Record the real reason a browser token mint failed when WP_DEBUG is on.
	 *
	 * Most failure causes (missing HMAC secret, gateway rejection, etc.) return
	 * a generic error to the browser, so this keeps the specific cause available
	 * for local/support debugging without changing what the browser receives.
	 *
	 * @param string $reason Non-sensitive diagnostic detail.
	 *
	 * @return void
	 */
	private function log_mint_failure( string $reason ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-gated mint diagnostics for local troubleshooting.
		error_log( '[wpe-ai-coworker] browser token mint failed: ' . $reason );
	}

	/**
	 * Admin URL where the user can reconnect this site to WP Engine AI.
	 *
	 * Points at the WP Engine AI settings page when Hub is present (it owns the
	 * site connection), else this plugin's own admin page. Mirrors the resolution
	 * in {@see AdminPage::bootstrap_data()} so the two stay consistent.
	 *
	 * @return string Escaped admin URL.
	 */
	private function reconnect_url(): string {
		$slug = \Power_Base::MENU_SLUG;

		return esc_url_raw( admin_url( 'admin.php?page=' . $slug ) );
	}

	/**
	 * DELETE /sessions/{session_id} — delete a session.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_session( WP_REST_Request $request ) {
		$session_id = (string) $request['session_id'];

		$existing = $this->guard_site_session(
			AgentsLib::instance()->sessions()->get( $session_id )
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		return $this->respond( AgentsLib::instance()->sessions()->delete( $session_id ) );
	}

	/**
	 * GET /sessions/{session_id} — one of the current user's sessions.
	 *
	 * For a session that is open but not in the loaded list (a link from the
	 * command palette, a popout handoff, or one past the pages loaded), so
	 * the app has its own model and grounding rather than the new-chat ones.
	 *
	 * @since 0.17.0
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_session( WP_REST_Request $request ) {
		$session = $this->guard_site_session(
			AgentsLib::instance()->sessions()->get( (string) $request['session_id'] )
		);

		return $this->respond( $session );
	}

	/**
	 * PATCH /sessions/{session_id} — update a session (e.g. rename its title).
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_session( WP_REST_Request $request ) {
		$session_id = (string) $request['session_id'];
		$params     = $request->get_json_params();
		$body       = is_array( $params ) ? $params : array();

		$existing = $this->guard_site_session(
			AgentsLib::instance()->sessions()->get( $session_id )
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		$body = $this->filter_session_fields( $body, self::ALLOWED_UPDATE_FIELDS );

		return $this->respond( AgentsLib::instance()->sessions()->update( $session_id, $body ) );
	}

	/**
	 * GET /sessions/{session_id}/events — poll the event stream.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_events( WP_REST_Request $request ) {
		$session_id = (string) $request['session_id'];

		$existing = $this->guard_site_session(
			AgentsLib::instance()->sessions()->get( $session_id )
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		$query = array();
		foreach ( array( 'page', 'order', 'limit', 'include_thinking' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_string( $value ) && '' !== $value ) {
				$query[ $key ] = $value;
			}
		}

		return $this->respond( AgentsLib::instance()->sessions()->list_events( $session_id, $query ) );
	}

	/**
	 * POST /sessions/{session_id}/events — send user.message / user.tool_result.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_events( WP_REST_Request $request ) {
		$session_id = (string) $request['session_id'];
		$params     = $request->get_json_params();
		$body       = is_array( $params ) ? $params : array();

		$existing = $this->guard_site_session(
			AgentsLib::instance()->sessions()->get( $session_id )
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		return $this->respond( AgentsLib::instance()->sessions()->send_events( $session_id, $body ) );
	}

	/**
	 * Check the site can derive per-user identities with auth-core's HMAC.
	 *
	 * A failure (missing or malformed HMAC secret) means the site is not fully
	 * registered with WP Engine AI, so a minted token would not work. When
	 * auth-core is not loaded there is nothing to check.
	 *
	 * @return WP_Error|null The derivation error, or null when the site is ready.
	 */
	private function site_identity_error(): ?WP_Error {
		if ( ! class_exists( \WPE\AI\Auth\Core::class ) || ! method_exists( \WPE\AI\Auth\Core::class, 'derive_user_id' ) ) {
			return null;
		}

		$derived = \WPE\AI\Auth\Core::derive_user_id( (string) get_current_user_id() );

		return is_wp_error( $derived ) ? $derived : null;
	}

	/**
	 * Determine the origin to allow-list on the minted token: the browser's own
	 * origin when its host matches this site, else the site's canonical origin.
	 *
	 * The browser sends this exact origin on its cross-origin events fetches, so
	 * it must be a member of the token's allowed_origins.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return string Origin as scheme://host[:port].
	 */
	private function request_site_origin( WP_REST_Request $request ): string {
		$site_origin = $this->origin_of( site_url() );

		$header = (string) $request->get_header( 'origin' );
		if ( '' !== $header ) {
			$candidate = $this->origin_of( $header );
			$site_host = wp_parse_url( $site_origin, PHP_URL_HOST );
			$cand_host = wp_parse_url( $candidate, PHP_URL_HOST );
			if ( '' !== $candidate && $cand_host && $cand_host === $site_host ) {
				return $candidate;
			}
		}

		return $site_origin;
	}

	/**
	 * Pick allow-listed keys, preserving explicit nulls so a session PATCH can
	 * clear `reasoning_effort`.
	 *
	 * @param array<string, mixed> $body    Request body.
	 * @param string[]             $allowed Allowed keys.
	 *
	 * @return array<string, mixed>
	 */
	private function filter_session_fields( array $body, array $allowed ): array {
		$out = array();
		foreach ( $allowed as $key ) {
			if ( array_key_exists( $key, $body ) ) {
				$out[ $key ] = $body[ $key ];
			}
		}

		return $out;
	}

	/**
	 * Whether the given origin's scheme is permitted for browser session minting.
	 *
	 * Production requires HTTPS: the minted token authorises cross-origin calls
	 * straight to the gateway, so a plain-http origin would expose that token to
	 * network interception. Plain http is therefore permitted only on local
	 * installs (`wp_get_environment_type() === 'local'`), so contributors can run
	 * the chat against a non-SSL dev site (e.g. http://localhost). This mirrors
	 * the gateway's own BROWSER_TOKEN_ALLOW_HTTP_ORIGINS relaxation, which is
	 * likewise enabled only for local development.
	 *
	 * @param string $origin Origin as scheme://host[:port].
	 *
	 * @return bool True when the scheme is allowed in the current environment.
	 */
	private function origin_scheme_allowed( string $origin ): bool {
		if ( 0 === strpos( $origin, 'https://' ) ) {
			return true;
		}

		return 0 === strpos( $origin, 'http://' ) && 'local' === wp_get_environment_type();
	}

	/**
	 * Reduce a URL to its origin (scheme://host[:port]).
	 *
	 * @param string $url A URL.
	 *
	 * @return string The origin, or '' when the URL has no scheme/host.
	 */
	private function origin_of( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$origin = $parts['scheme'] . '://' . $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . (int) $parts['port'];
		}

		return $origin;
	}
}
