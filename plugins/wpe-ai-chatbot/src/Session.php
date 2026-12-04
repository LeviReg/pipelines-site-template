<?php
/**
 * Session auth transport controller for WPE AI Chatbot.
 *
 * Registers this plugin's session REST routes, plus
 * the one admin-ajax recovery action documented on handle_recover_nonces()
 * below. Settings registers its own /settings route independently,
 * the same way Admin registers its own admin-ajax
 * notice-dismissal action — each class owns the routes/hooks for its own
 * concern.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Class Session
 *
 * Registers the plugin's session REST routes and its
 * session-recovery admin-ajax action.
 */
class Session {

	/**
	 * REST API namespace for all plugin endpoints.
	 *
	 * @var string
	 */
	const REST_NAMESPACE = \WPE_AI_CHATBOT_REST_NAMESPACE;

	/**
	 * Session start route (POST): creates a gateway session and mints the first
	 * browser access token. The only chat call that stays server-side.
	 *
	 * @var string
	 */
	const ROUTE_SESSION_START = '/session/start';

	/**
	 * Session token refresh route (POST): re-mints a browser access token for the
	 * visitor's existing session without creating a new one.
	 *
	 * @var string
	 */
	const ROUTE_SESSION_TOKEN = '/session/token';

	/**
	 * WordPress nonce action for session minting.
	 *
	 * @var string
	 */
	const NONCE_ACTION = 'wpe_ai_chatbot_session';

	/**
	 * Request header carrying the WordPress nonce for session minting.
	 *
	 * @var string
	 */
	const NONCE_HEADER = 'X-WPE-AI-Chatbot-Nonce';

	/**
	 * Transient key prefix for per-visitor session mint rate limiting.
	 *
	 * @var string
	 */
	const TRANSIENT_MINT_RATE_PREFIX = 'wpe_ai_chatbot_mint_rl_';

	/**
	 * Rate-limit window for session mint requests, in seconds.
	 *
	 * @var int
	 */
	const MINT_RATE_LIMIT_WINDOW_SECONDS = 60;

	/**
	 * Maximum session mint requests per visitor within the rate-limit window.
	 * Bounds session creation and token refresh; per-message limits are enforced
	 * gateway-side via the token's max_requests_per_minute.
	 *
	 * @var int
	 */
	const MINT_RATE_LIMIT_MAX = 10;

	/**
	 * AJAX action for minting fresh WP nonces during the recovery flow.
	 *
	 * @var string
	 */
	const AJAX_ACTION_RECOVER = 'wpe_ai_chatbot_recover';

	/**
	 * Transient key prefix for per-visitor nonce-recover rate limiting.
	 *
	 * @var string
	 */
	const TRANSIENT_RECOVER_RATE_PREFIX = 'wpe_ai_chatbot_recover_rl_';

	/**
	 * Rate-limit window for nonce-recover requests, in seconds.
	 *
	 * @var int
	 */
	const RECOVER_RATE_LIMIT_WINDOW_SECONDS = 60;

	/**
	 * Maximum nonce-recover requests per visitor within the rate-limit window.
	 *
	 * @var int
	 */
	const RECOVER_RATE_LIMIT_MAX = 10;

	/**
	 * App identifier stamped into each session's `metadata.created_by` via the
	 * shared library, so chatbot sessions are distinguishable from other apps'
	 * sessions and support filtering/deletion by `created_by` at the
	 * library/gateway level. No caller in this plugin uses that filter yet.
	 *
	 * @var string
	 */
	const CREATED_BY = 'wpe-ai-chatbot';

	/**
	 * Session metadata key recording the opaque per-visitor id that created the
	 * session (the same derived id the browser token is minted with).
	 *
	 * The authoritative copy is the session's own `owner_id`, which the
	 * gateway enforces on /v1/sessions/{id}/events for browser tokens — so
	 * cross-visitor isolation no longer rests on the agent match alone. This
	 * metadata copy keeps the creator filterable alongside `created_by`.
	 *
	 * @var string
	 */
	const SESSION_METADATA_USER_KEY = 'wpe_created_by';

	/**
	 * Maximum accepted length for a session id offered for resume.
	 *
	 * Matches the gateway's `sessions.id` column width: nothing longer can name
	 * a real session, and rejecting early keeps an oversized body out of a
	 * lookup that holds a PHP worker for the gateway session timeout.
	 *
	 * @var int
	 */
	const MAX_SESSION_ID_LENGTH = 64;

	/**
	 * Accepted shape for a session id offered for resume: gateway ids are a
	 * short prefix plus base62.
	 *
	 * @var string
	 */
	const SESSION_ID_PATTERN = '/^[A-Za-z0-9_-]+$/';

	/**
	 * User meta indicating that a logged-in user minted a browser session.
	 *
	 * @var string
	 */
	const USER_META_BROWSER_SESSION = '_wpe_ai_chatbot_browser_session';

	/**
	 * Shared gateway session client used for all /v1/sessions transport.
	 *
	 * @var \WPE\AI\Agents\SessionManager
	 */
	private \WPE\AI\Agents\SessionManager $sessions;

	/**
	 * Session token minter (minting, allowed-origins, mint rate limiting, and
	 * mint-context resolution).
	 *
	 * @var SessionMinter
	 */
	private SessionMinter $minter;

	/**
	 * Session resume ownership verification.
	 *
	 * @var SessionOwnership
	 */
	private SessionOwnership $ownership;

	/**
	 * Session identity recovery (admin-ajax nonce minting).
	 *
	 * @var SessionRecovery
	 */
	private SessionRecovery $recovery;

	/**
	 * Constructor. Registers WordPress REST API and admin-ajax hooks.
	 *
	 * @since 0.1.0
	 * @param \WPE\AI\Agents\SessionManager|null $sessions Gateway session client. Defaults to the shared library instance.
	 */
	public function __construct( ?\WPE\AI\Agents\SessionManager $sessions = null ) {
		$this->sessions  = $sessions ?? \WPE\AI\Agents\Plugin::instance()->sessions();
		$this->minter    = new SessionMinter( $this->sessions );
		$this->ownership = new SessionOwnership( $this->sessions );
		$this->recovery  = new SessionRecovery();
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'wp_logout', array( $this, 'revoke_user_browser_sessions' ), 10, 1 );
	}

	/**
	 * Best-effort revocation of the logging-out user's browser credentials.
	 *
	 * @since 0.2.0
	 * @param int $user_id WordPress user ID supplied by the wp_logout action.
	 * @return void
	 */
	public function revoke_user_browser_sessions( int $user_id ): void {
		if ( ! get_user_meta( $user_id, self::USER_META_BROWSER_SESSION, true ) ) {
			return;
		}

		delete_user_meta( $user_id, self::USER_META_BROWSER_SESSION );

		// Uses VisitorIdentity's namespaced derivation, not WpeAuthCore::derive_user_id()
		// directly, so this matches the prefixed id browser sessions were minted
		// under (VisitorIdentity::derive_id_for) — otherwise revocation would look
		// up the wrong, unprefixed id and silently revoke nothing.
		$user = VisitorIdentity::derive_logged_in_id( $user_id );
		if ( is_wp_error( $user ) ) {
			GatewayFailure::log_gateway_failure( 'session_logout_revoke', 0, $user->get_error_code() );
			return;
		}

		$result = $this->sessions->revoke_browser_sessions_by_user( $user );
		if ( is_wp_error( $result ) ) {
			GatewayFailure::log_gateway_failure(
				'session_logout_revoke',
				GatewayFailure::gateway_error_status( $result ),
				GatewayFailure::gateway_error_detail( $result )
			);
		}
	}

	/**
	 * Registers the plugin's REST API routes.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE_SESSION_START,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_session_start' ),
				'permission_callback' => array( $this, 'permission_session_nonce_only' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE_SESSION_TOKEN,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_session_token' ),
				'permission_callback' => array( $this, 'permission_session_nonce_only' ),
			)
		);
	}

	/**
	 * Verifies the session nonce only (for /session/start).
	 *
	 * @since 0.1.0
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function permission_session_nonce_only( WP_REST_Request $request ) {
		return $this->verify_nonce( $request );
	}

	/**
	 * Verifies the chatbot session nonce header.
	 *
	 * @since 0.1.0
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	private function verify_nonce( WP_REST_Request $request ) {
		$nonce = $request->get_header( self::NONCE_HEADER );

		if ( ! is_string( $nonce ) || '' === $nonce ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Invalid session request.', 'wpe-ai-chatbot' ),
				array( 'status' => 403 )
			);
		}

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Invalid session request.', 'wpe-ai-chatbot' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * POST /session/start — creates a gateway session and mints the first browser
	 * access token. This is the only chat call that stays server-side; the browser
	 * then talks to the gateway's events endpoints directly with the token.
	 *
	 * @since 0.1.0
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_session_start( WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Inputs are derived server-side. NOSONAR S1172
		$ctx = $this->minter->prepare_mint();
		if ( is_wp_error( $ctx ) || $ctx instanceof WP_REST_Response ) {
			return $ctx;
		}

		$session = $this->sessions->create(
			array(
				'agent'    => $ctx['agent_id'],
				'owner_id' => $ctx['user'],
				'metadata' => array(
					self::SESSION_METADATA_USER_KEY => $ctx['user'],
				),
			),
			self::CREATED_BY
		);
		if ( is_wp_error( $session ) ) {
			$status = GatewayFailure::gateway_error_status( $session );
			$detail = GatewayFailure::gateway_error_detail( $session );

			// The agents library ships in the Power hub, and an older hub predates
			// admission_refusal(); there the mint fails as it did before.
			$refusal = method_exists( \WPE\AI\Agents\GatewayError::class, 'admission_refusal' )
				? \WPE\AI\Agents\GatewayError::admission_refusal( $session )
				: null;
			if ( null !== $refusal ) {
				return $refusal;
			}

			GatewayFailure::log_gateway_failure( 'session_start', $status, '' !== $detail ? $detail : $session->get_error_message() );

			return new WP_Error(
				'session_start_failed',
				__( 'Could not start a chat session.', 'wpe-ai-chatbot' ),
				0 === $status
					? array( 'status' => 502 )
					: array(
						'status'          => 502,
						'upstream_status' => $status,
						'detail'          => $detail,
					)
			);
		}

		$session_id = isset( $session['id'] ) && is_string( $session['id'] ) ? $session['id'] : '';
		if ( '' === $session_id ) {
			GatewayFailure::log_gateway_failure( 'session_start', 200, 'missing session id in response' );

			return new WP_Error(
				'session_start_failed',
				__( 'Could not start a chat session.', 'wpe-ai-chatbot' ),
				array( 'status' => 502 )
			);
		}

		$token = $this->minter->mint_session_token( $ctx );
		if ( is_wp_error( $token ) ) {
			$cleanup = $this->sessions->delete( $session_id );
			if ( is_wp_error( $cleanup ) ) {
				GatewayFailure::log_gateway_failure( 'session_cleanup', GatewayFailure::gateway_error_status( $cleanup ), 'session_cleanup_failed' );
			}
			return $token;
		}

		return new WP_REST_Response(
			array_merge(
				array(
					'session_id'  => $session_id,
					'identity_id' => $ctx['user'],
				),
				$token
			),
			200
		);
	}

	/**
	 * POST /session/token — re-mints a browser access token for the visitor's
	 * existing session, so long conversations survive the token's short TTL
	 * without a new session (or PHP in the chat hot path).
	 *
	 * When the request body carries a `session_id` (a reload resuming a
	 * previously-persisted session), the session is fetched and its `agent.id`
	 * and `owner_id` are verified against this request's own derived
	 * context before a token is minted. Any mismatch — not found, wrong agent,
	 * wrong visitor — returns the same 404 `session_not_found`, so the response
	 * can't be used to distinguish "no such session" from "not yours". A gateway
	 * failure is deliberately *not* folded into that: it returns
	 * `session_resume_unavailable` so the browser retries instead of discarding
	 * a session that still exists.
	 *
	 * @since 0.1.0
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_session_token( WP_REST_Request $request ) {
		$ctx = $this->minter->prepare_mint();
		if ( is_wp_error( $ctx ) || $ctx instanceof WP_REST_Response ) {
			return $ctx;
		}

		$requested_session_id = $this->ownership->sanitize_requested_session_id( $request );
		if ( is_wp_error( $requested_session_id ) ) {
			return $requested_session_id;
		}

		$session_id = '';
		if ( '' !== $requested_session_id ) {
			$owned = $this->ownership->verify_session_ownership( $requested_session_id, $ctx );
			if ( is_wp_error( $owned ) ) {
				return $owned;
			}
			$session_id = $requested_session_id;
		}

		$token = $this->minter->mint_session_token( $ctx );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$token['identity_id'] = $ctx['user'];
		if ( '' !== $session_id ) {
			$token['session_id'] = $session_id;
		}

		return new WP_REST_Response( $token, 200 );
	}

	/**
	 * AJAX handler: mints fresh WP REST and chatbot session nonces for recovery.
	 *
	 * Delegates to SessionRecovery, which self-registers the admin-ajax hooks;
	 * this thin wrapper only exists so `AJAX_ACTION_RECOVER`'s registered
	 * callback stays a public method on this class's own established API.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function handle_recover_nonces(): void {
		$this->recovery->handle_recover_nonces();
	}
}
