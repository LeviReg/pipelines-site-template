<?php
/**
 * Session token minter for WPE AI Chatbot.
 *
 * Encapsulates gateway browser-token minting, allowed-origins resolution,
 * per-visitor mint rate limiting, and resolving the shared mint context
 * (eligibility, derived user id, allowance, default agent). Injected into
 * Session via constructor so this concern is independently testable.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;
use WP_REST_Response;
use WpeAuthCore;
use WPE\AI\Agents\GatewayError;

defined( 'ABSPATH' ) || exit;

/**
 * Class SessionMinter
 *
 * Mints gateway browser session tokens and enforces per-visitor mint rate limits.
 */
class SessionMinter {

	/**
	 * Shared gateway session client used for all /v1/sessions transport.
	 *
	 * @var \WPE\AI\Agents\SessionManager
	 */
	private \WPE\AI\Agents\SessionManager $sessions;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param \WPE\AI\Agents\SessionManager $sessions Gateway session client.
	 */
	public function __construct( \WPE\AI\Agents\SessionManager $sessions ) {
		$this->sessions = $sessions;
	}

	/**
	 * Mints a browser session token from a resolved mint context.
	 *
	 * @since 0.1.0
	 * @param array{user:string,audience:string,agent_id:string,origins:string[],permissions:array<string,string>,max_rpm:int,ttl_seconds:int,is_anonymous:bool} $ctx Resolved mint context.
	 * @return array{token:string,expires_at:int,max_requests_per_minute:int}|WP_Error
	 */
	public function mint_session_token( array $ctx ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$result = $this->request_token( $ctx );
		if ( is_wp_error( $result ) ) {
			return $this->handle_mint_error( $result );
		}

		if ( is_user_logged_in() ) {
			update_user_meta( get_current_user_id(), Session::USER_META_BROWSER_SESSION, true );
		}

		// Fires after a successful gateway browser-token mint (initial mint or refresh).
		do_action( 'wpe_ai_chatbot_session_minted', $ctx['user'], $ctx['audience'] );

		return $result;
	}

	/**
	 * Request and validate a token without audience-specific effects or error mapping.
	 *
	 * Malformed responses carry the upstream status and a plugin-owned detail
	 * for callers to log without retaining the response body.
	 *
	 * @since 0.19.0
	 * @param array{user:string,agent_id:string,origins:string[],permissions:array<string,string>,max_rpm:int,ttl_seconds:int,is_anonymous:bool} $ctx Resolved mint context.
	 * @return array{token:string,expires_at:int,max_requests_per_minute:int}|WP_Error
	 */
	public function request_token( array $ctx ) {
		$result = $this->sessions->mint_browser_session(
			array(
				'user'                    => $ctx['user'],
				'agent_id'                => $ctx['agent_id'],
				'allowed_origins'         => $ctx['origins'],
				'permissions'             => $ctx['permissions'],
				'expires_at'              => time() + $ctx['ttl_seconds'],
				'max_requests_per_minute' => $ctx['max_rpm'],
				'is_anonymous'            => $ctx['is_anonymous'],
			),
			function_exists( 'wpe_auth_build_user_agent' )
				? wpe_auth_build_user_agent( 'wpe-ai-chatbot', WPE_AI_CHATBOT_VERSION )
				: 'wpe-ai-chatbot'
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$validated = $this->validate_mint_response( $result );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		return array(
			'token'                   => $validated['token'],
			'expires_at'              => $validated['expires_at'],
			'max_requests_per_minute' => $ctx['max_rpm'],
		);
	}

	/**
	 * Map a failed gateway mint to the public REST error.
	 *
	 * @param WP_Error $error Gateway error.
	 * @return WP_Error
	 */
	private function handle_mint_error( WP_Error $error ): WP_Error {
		GatewayFailure::log_gateway_failure( 'session_token_mint', GatewayFailure::gateway_error_status( $error ), GatewayFailure::gateway_error_detail( $error ) );
		if ( GatewayError::is_site_not_registered( $error ) ) {
			return $this->site_not_connected_error();
		}

		return $this->mint_failed_error();
	}

	/**
	 * Validate the gateway mint response.
	 *
	 * @param array<string,mixed> $result Gateway response.
	 * @return array{token:string,expires_at:int}|WP_Error
	 */
	private function validate_mint_response( array $result ) {
		$token      = isset( $result['token'] ) && is_string( $result['token'] ) ? $result['token'] : '';
		$expires_at = isset( $result['expires_at'] ) && is_numeric( $result['expires_at'] ) ? (int) $result['expires_at'] : 0;
		if ( '' !== $token && 0 !== $expires_at ) {
			return array(
				'token'      => $token,
				'expires_at' => $expires_at,
			);
		}

		$detail = '' === $token ? 'missing token in mint response' : 'invalid expires_at in mint response';
		return new WP_Error(
			'invalid_mint_response',
			__( 'Could not start a chat session.', 'wpe-ai-chatbot' ),
			array(
				'status' => 200,
				'detail' => $detail,
			)
		);
	}

	/**
	 * Build the generic mint failure.
	 *
	 * @return WP_Error
	 */
	private function mint_failed_error(): WP_Error {
		return new WP_Error(
			'session_mint_failed',
			__( 'Could not start a chat session.', 'wpe-ai-chatbot' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Builds allowed_origins from the canonical site URL, plus any additional
	 * origins the site declares via the `wpe/ai/chatbot/additional_origins` filter.
	 *
	 * The extra origins let one install serve the widget from more than one
	 * hostname — typically a reverse proxy in front of the registered domain,
	 * which WordPress itself never emits URLs for.
	 *
	 * @since 0.1.0
	 * @return string[]|WP_Error
	 */
	public function build_allowed_origins() {
		if ( ! class_exists( 'WpeAuthCore' ) ) {
			return new WP_Error(
				'auth_unavailable',
				__( 'Could not determine the site origin: auth library not loaded.', 'wpe-ai-chatbot' ),
				array( 'status' => 503 )
			);
		}

		$site_url = WpeAuthCore::canonical_site_url();
		$origins  = BrowserOrigins::collect( $site_url );

		if ( array() === $origins ) {
			return new WP_Error(
				'invalid_site_url',
				__( 'Could not determine the site origin.', 'wpe-ai-chatbot' ),
				array( 'status' => 500 )
			);
		}

		return $origins;
	}

	/**
	 * Applies a per-visitor rate limit before calling the gateway.
	 *
	 * Persistent object caches provide atomic counters. Without one, transients
	 * are only a best-effort local guard; gateway limits remain the hard backstop.
	 *
	 * @since 0.1.0
	 * @param string $user Opaque visitor identifier used as the throttle key.
	 * @return true|WP_Error
	 */
	public function enforce_mint_rate_limit( string $user ) {
		$result = RateLimiter::enforce_rate_limit(
			Session::TRANSIENT_MINT_RATE_PREFIX . hash( 'sha256', $user ),
			Session::MINT_RATE_LIMIT_MAX,
			Session::MINT_RATE_LIMIT_WINDOW_SECONDS,
			__( 'Too many session requests. Please try again later.', 'wpe-ai-chatbot' )
		);

		if ( is_wp_error( $result ) ) {
			// Fires when a visitor's mint request is rejected by the per-visitor rate limit.
			do_action( 'wpe_ai_chatbot_rate_limited', $user, 'mint' );
		}

		return $result;
	}

	/**
	 * Resolves the shared prerequisites for minting a browser token: the site-wide
	 * chatbot_enabled toggle, audience eligibility, the opaque user id, the
	 * allowance (permissions/rpm/ttl), the mint rate limit, the default agent id,
	 * and the allowed origins.
	 *
	 * @since 0.1.0
	 * @return array{user:string,audience:string,agent_id:string,origins:string[],permissions:array<string,string>,max_rpm:int,ttl_seconds:int,is_anonymous:bool}|WP_Error|WP_REST_Response
	 *         Resolved context, a WP_Error for eligibility/config failures, or a
	 *         429 WP_REST_Response when the mint rate limit is exceeded.
	 */
	public function prepare_mint() {
		if ( function_exists( 'wpe_auth_is_connected' ) && ! wpe_auth_is_connected() ) {
			return $this->site_not_connected_error();
		}

		$eligibility = ChatEligibility::check_or_error();
		if ( is_wp_error( $eligibility ) ) {
			return $eligibility;
		}

		$audience = $eligibility['audience'];

		$user = VisitorIdentity::derive_user( $audience );
		if ( is_wp_error( $user ) ) {
			if ( in_array( $user->get_error_code(), array( 'hmac_secret_missing', 'wpe_auth_not_registered' ), true ) ) {
				return $this->site_not_connected_error();
			}

			return $user;
		}

		$allowance = SessionAllowance::resolve( $audience );
		if ( is_wp_error( $allowance ) ) {
			return $allowance;
		}

		$rate_limit = $this->enforce_mint_rate_limit( $user );
		if ( is_wp_error( $rate_limit ) ) {
			return $this->rate_limited_response( $rate_limit );
		}

		$origins = $this->build_allowed_origins();
		if ( is_wp_error( $origins ) ) {
			return $origins;
		}

		return array(
			'user'         => $user,
			'audience'     => $audience,
			'agent_id'     => $eligibility['agent_id'],
			'origins'      => $origins,
			'permissions'  => $allowance['permissions'],
			'max_rpm'      => (int) $allowance['max_rpm'],
			'ttl_seconds'  => (int) $allowance['ttl_seconds'],
			'is_anonymous' => SessionAllowance::AUDIENCE_ANONYMOUS === $audience,
		);
	}

	/**
	 * Build the visitor-safe response for a site whose registration is gone.
	 *
	 * @return WP_Error
	 */
	private function site_not_connected_error(): WP_Error {
		return new WP_Error(
			'site_not_connected',
			__( 'AI access is unavailable for this site.', 'wpe-ai-chatbot' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Builds the 429 response for an exceeded mint rate limit.
	 *
	 * @since 0.1.0
	 * @param WP_Error $rate_limit Rate-limit error from enforce_mint_rate_limit().
	 * @return WP_REST_Response
	 */
	private function rate_limited_response( WP_Error $rate_limit ): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'code'    => $rate_limit->get_error_code(),
				'message' => $rate_limit->get_error_message(),
				'data'    => $rate_limit->get_error_data(),
			),
			429
		);
		$response->header( 'Retry-After', (string) Session::MINT_RATE_LIMIT_WINDOW_SECONDS );

		return $response;
	}
}
