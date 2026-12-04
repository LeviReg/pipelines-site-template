<?php
/**
 * Audits ability runs made by signed-in WordPress users.
 *
 * Gateway-signed runs are audited by GatewayVerifier. A run made by a user who
 * is signed in to WordPress (cookie and REST nonce, or an application
 * password) goes straight to core's abilities run route and is otherwise
 * never recorded. The Coworker plugin runs abilities this way, in the browser,
 * through the WordPress Abilities API, and marks its runs with a nonce the
 * server issues only on pages that load the Coworker bridge, for that user's
 * session.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Records one audit row per signed-in run of `/wp-abilities/v1/abilities/{name}/run`.
 *
 * @since 1.12.0
 */
class CookieAbilityAudit {

	/**
	 * Request header the Coworker plugin's abilities bridge sets on its runs.
	 *
	 * Its value is a nonce for COWORKER_NONCE_ACTION, not a client name.
	 *
	 * @var string
	 */
	const CLIENT_HEADER = 'x_wpe_ability_client';

	/**
	 * Nonce action the Coworker plugin issues the header value under.
	 *
	 * Must match WPE\AI\Coworker\Assets::ABILITY_CLIENT_NONCE_ACTION in
	 * wordpress/plugins/coworker/src/Assets.php, which creates the nonce on the
	 * pages that load its abilities bridge. Coworker does not depend on this
	 * library, so the string is mirrored there.
	 *
	 * @since 1.12.0
	 *
	 * @var string
	 */
	const COWORKER_NONCE_ACTION = 'wpe_ability_client_coworker';

	/**
	 * Client slug for a run carrying a valid Coworker nonce.
	 *
	 * Unlike the gateway's signed `client` claim, this is bound to a nonce the
	 * server issues only on pages that load the Coworker bridge, for that
	 * user's session. It only labels the row: the WordPress user is always the
	 * signed-in user. It is not proof the run came from Coworker: any script
	 * on the page can read the nonce, and the bridge tags every run made while
	 * one of its own is in flight.
	 *
	 * @var string
	 */
	const CLIENT_COWORKER = 'coworker_wp';

	/**
	 * Client slug for any other signed-in run.
	 *
	 * @var string
	 */
	const CLIENT_WORDPRESS = 'wordpress';

	/**
	 * Core's error code for a run of an ability that is not registered.
	 *
	 * @var string
	 */
	const NOT_FOUND_REASON = 'rest_ability_not_found';

	/**
	 * Run route, matched against the dispatched REST route.
	 *
	 * Case-insensitive like core's own route matching, which dispatches
	 * `/abilities/{name}/RUN` to the run handler without rewriting the route.
	 *
	 * @var string
	 */
	const RUN_ROUTE_PATTERN = '#^/wp-abilities/v1/abilities/(?P<name>[A-Za-z0-9\-\/]+?)/run$#i';

	/**
	 * Gateway verifier, asked whether it already audited this request.
	 *
	 * @var GatewayVerifier
	 */
	private $gateway_verifier;

	/**
	 * Constructor.
	 *
	 * @param GatewayVerifier $gateway_verifier Gateway verifier.
	 */
	public function __construct( GatewayVerifier $gateway_verifier ) {
		$this->gateway_verifier = $gateway_verifier;
	}

	/**
	 * Register the REST hook.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_filter( 'rest_request_after_callbacks', array( $this, 'record' ), 10, 3 );
	}

	/**
	 * Audit a finished signed-in ability run, then return the response unchanged.
	 *
	 * `rest_request_after_callbacks` runs for every dispatched request,
	 * including ones rejected by the permission or argument checks, so both
	 * outcomes are recorded. Requests that are not ability runs, that the
	 * gateway verifier already audited, or that have no signed-in user are
	 * left alone. A run of an ability that does not exist is not recorded
	 * either: it ran nothing, and any signed-in user could otherwise write
	 * rows for made-up names. Failure rows are not rate limited.
	 *
	 * @param WP_REST_Response|WP_Error|mixed $response Response or error.
	 * @param mixed                           ...$args  The matched handler (unused), then the request.
	 *
	 * @return WP_REST_Response|WP_Error|mixed The unchanged $response.
	 */
	public function record( $response, ...$args ) {
		$request = $args[1] ?? null;
		if ( ! $request instanceof WP_REST_Request ) {
			return $response;
		}

		$ability_name = self::run_ability_name( $request->get_route() );
		if ( null === $ability_name || $this->gateway_verifier->handled_request() ) {
			return $response;
		}

		$wp_user_id = get_current_user_id();
		if ( $wp_user_id <= 0 ) {
			return $response;
		}

		$reason = self::failure_reason( $response );
		if ( self::NOT_FOUND_REASON === $reason ) {
			return $response;
		}

		$context = array(
			'success'      => '' === $reason,
			'route_type'   => RestRouteMatcher::TYPE_RUN,
			'ability_name' => $ability_name,
			'wp_user_id'   => $wp_user_id,
			'reason'       => $reason,
			'time'         => time(),
			'client'       => self::client( $request ),
		);

		/** This filter is documented in src/GatewayVerifier.php */
		if ( '' === $reason && apply_filters( 'wpe_auth_audit_capture_request', false ) ) {
			$context['request'] = RequestSnapshot::capture( $request->get_body() );
		}

		/** This action is documented in src/GatewayVerifier.php */
		do_action( 'wpe_auth_gateway_ability_used', $context );

		return $response;
	}

	/**
	 * Ability name from a run route, or null for any other route.
	 *
	 * @param string $route Dispatched REST route.
	 *
	 * @return string|null
	 */
	private static function run_ability_name( string $route ): ?string {
		if ( 1 !== preg_match( self::RUN_ROUTE_PATTERN, $route, $matches ) ) {
			return null;
		}

		return $matches['name'];
	}

	/**
	 * The failure code, or '' when the run succeeded.
	 *
	 * @param mixed $response Response or error.
	 *
	 * @return string
	 */
	private static function failure_reason( $response ): string {
		if ( $response instanceof WP_Error ) {
			$code = $response->get_error_code();

			return '' === (string) $code ? 'error' : (string) $code;
		}

		if ( $response instanceof WP_REST_Response && $response->get_status() >= 400 ) {
			return 'http_' . $response->get_status();
		}

		return '';
	}

	/**
	 * Client slug for the run.
	 *
	 * `coworker_wp` only when the header holds a nonce that verifies for
	 * COWORKER_NONCE_ACTION and the signed-in user's session; a missing,
	 * stale, forged or literal value is a plain `wordpress` run.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return string
	 */
	private static function client( WP_REST_Request $request ): string {
		$nonce = $request->get_header( self::CLIENT_HEADER );
		if ( ! is_string( $nonce ) || '' === trim( $nonce ) ) {
			return self::CLIENT_WORDPRESS;
		}

		return false !== wp_verify_nonce( trim( $nonce ), self::COWORKER_NONCE_ACTION )
			? self::CLIENT_COWORKER
			: self::CLIENT_WORDPRESS;
	}
}
