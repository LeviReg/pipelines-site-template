<?php
/**
 * Credential-independent anonymous headless session controller.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPE\AI\Agents\SessionManager;
use WpeAuthCore;

defined( 'ABSPATH' ) || exit;

/**
 * Isolated opt-in endpoints; no nonce, CORS or authentication-bypass hooks.
 *
 * @since 0.19.0
 */
final class HeadlessSession {

	/**
	 * Public REST namespace.
	 *
	 * @since 0.19.0
	 * @var string
	 */
	public const REST_NAMESPACE = 'wpe-ai-chatbot-headless/v1';

	/**
	 * Shared session transport.
	 *
	 * @var SessionManager
	 */
	private SessionManager $sessions;

	/**
	 * Shared mint guard and token transport.
	 *
	 * @var SessionMinter
	 */
	private SessionMinter $minter;

	/**
	 * Shared ownership verifier.
	 *
	 * @var SessionOwnership
	 */
	private SessionOwnership $ownership;

	/**
	 * Initialize shared session helpers.
	 *
	 * @since 0.19.0
	 * @param SessionManager|null $sessions Optional shared transport.
	 */
	public function __construct( ?SessionManager $sessions = null ) {
		$this->sessions  = $sessions ?? \WPE\AI\Agents\Plugin::instance()->sessions();
		$this->minter    = new SessionMinter( $this->sessions );
		$this->ownership = new SessionOwnership( $this->sessions );
	}

	/**
	 * Register route and dispatch hooks on the REST lifecycle.
	 *
	 * @since 0.19.0
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'response_headers' ), 10, 3 );
		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this, 'configuration_notice' ) );
		}
	}

	/**
	 * Register both POST-only routes.
	 *
	 * @since 0.19.0
	 * @return void
	 */
	public function register_routes(): void {
		foreach ( array( '/session/start', '/session/token' ) as $route ) {
			register_rest_route(
				self::REST_NAMESPACE,
				$route,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'handle_session' ),
					'permission_callback' => array( $this, 'permission' ),
				)
			);
		}
	}

	/**
	 * Check enablement and Origin without consuming throttle storage.
	 *
	 * @since 0.19.0
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function permission( WP_REST_Request $request ) {
		$enrollment = HeadlessOrigins::configured();
		if ( ! Settings::get( 'chatbot_enabled' ) || empty( $enrollment ) ) {
			return HeadlessErrors::make( 'headless_disabled', 403 );
		}
		$origin = HeadlessOrigins::authorized_origin( (string) $request->get_header( 'Origin' ), $enrollment );
		return null === $origin ? HeadlessErrors::make( 'origin_not_allowed', 403 ) : true;
	}

	/**
	 * Create, resume, or refresh under the derived headless owner.
	 *
	 * @since 0.19.0
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_session( WP_REST_Request $request ) {
		$body = HeadlessRequest::body( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		if ( ! class_exists( WpeAuthCore::class ) ) {
			return HeadlessErrors::make( 'site_not_connected', 409 );
		}
		$user = WpeAuthCore::derive_user_id( $body['visitor_id'] );
		if ( is_wp_error( $user ) ) {
			return HeadlessErrors::from_upstream( $user, 'session_mint_failed', 'headless_visitor_identity' );
		}
		$origin = HeadlessOrigins::normalize_origin( (string) $request->get_header( 'Origin' ) );
		if ( null === $origin ) {
			return HeadlessErrors::make( 'origin_not_allowed', 403 );
		}
		$ctx = $this->prepare_headless_mint( VisitorIdentity::HEADLESS_ID_PREFIX . $user, $origin );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}

		$started  = microtime( true );
		$result   = $this->run_session( $request, $body, $ctx, WpeAuthCore::gateway_url() );
		$response = is_wp_error( $result ) ? rest_convert_error_to_response( $result ) : $result;
		$outcome  = is_wp_error( $result ) ? 'error' : 'success';
		$response->header(
			'Server-Timing',
			'chatbot_headless_mint;dur=' . number_format( ( microtime( true ) - $started ) * 1000, 2, '.', '' ) . ';desc="' . $outcome . '"'
		);
		return $response;
	}

	/**
	 * Resolve the anonymous allowance and mint guard with an already derived owner.
	 *
	 * @param string $user   Derived headless owner.
	 * @param string $origin Exact authorized origin.
	 * @return array{user:string,audience:string,agent_id:string,origins:string[],permissions:array<string,string>,max_rpm:int,ttl_seconds:int,is_anonymous:bool}|WP_Error
	 */
	private function prepare_headless_mint( string $user, string $origin ) {
		if ( function_exists( 'wpe_auth_is_connected' ) && ! wpe_auth_is_connected() ) {
			return HeadlessErrors::make( 'site_not_connected', 409 );
		}
		$allowance = SessionAllowance::resolve_headless();
		if ( is_wp_error( $allowance ) ) {
			return $allowance;
		}
		$agent_id = AgentSync::agent_id();
		if ( '' === $agent_id ) {
			return HeadlessErrors::make( 'no_agent', 403 );
		}
		$rate = $this->minter->enforce_mint_rate_limit( $user );
		if ( is_wp_error( $rate ) ) {
			return HeadlessErrors::make( 'rate_limit_exceeded', 429 );
		}
		return array_merge(
			$allowance,
			array(
				'user'         => $user,
				'audience'     => SessionAllowance::AUDIENCE_ANONYMOUS,
				'agent_id'     => $agent_id,
				'origins'      => array( $origin ),
				'is_anonymous' => true,
			)
		);
	}

	/**
	 * Execute the upstream session transition and token mint.
	 *
	 * @param WP_REST_Request      $request Incoming request.
	 * @param array<string,string> $body    Validated body.
	 * @param array<string,mixed>  $ctx     Resolved mint context.
	 * @param string               $ai_api_url AI API URL resolved after checking auth availability.
	 * @return WP_REST_Response|WP_Error
	 */
	private function run_session( WP_REST_Request $request, array $body, array $ctx, string $ai_api_url ) {
		$session_id = $body['session_id'] ?? '';
		if ( 'start' === HeadlessRequest::operation( $request ) ) {
			$session_id = $this->create_session( $ctx );
			if ( is_wp_error( $session_id ) ) {
				return $session_id;
			}
		} elseif ( '' !== $session_id ) {
			$session = $this->sessions->get( $session_id );
			if ( is_wp_error( $session ) ) {
				return HeadlessErrors::from_upstream( $session, 'session_resume_unavailable', 'headless_session_resume' );
			}
			if ( ! $this->ownership->owns_session( $session, $ctx ) ) {
				return HeadlessErrors::make( 'session_not_found', 404 );
			}
		}
		$token = $this->minter->request_token( $ctx );
		if ( is_wp_error( $token ) ) {
			if ( 'start' === HeadlessRequest::operation( $request ) ) {
				$cleanup = $this->sessions->delete( $session_id );
				if ( is_wp_error( $cleanup ) ) {
					GatewayFailure::log_gateway_failure( 'headless_session_cleanup', GatewayFailure::gateway_error_status( $cleanup ), 'session_cleanup_failed' );
				}
			}
			return HeadlessErrors::from_upstream( $token, 'session_mint_failed', 'headless_session_token_mint' );
		}

		/**
		 * Fires after a successful headless browser-token mint.
		 *
		 * @since 0.19.0
		 * @param string $user     Derived headless owner.
		 * @param string $audience Anonymous audience.
		 */
		do_action( 'wpe_ai_chatbot_session_minted', $ctx['user'], $ctx['audience'] );

		$token['ai_api_url'] = $ai_api_url;
		if ( '' !== $session_id ) {
			$token['session_id'] = $session_id;
		}
		return new WP_REST_Response( $token, 200 );
	}

	/**
	 * Create an upstream session and validate its identifier.
	 *
	 * @param array<string,mixed> $ctx Resolved mint context.
	 * @return string|WP_Error
	 */
	private function create_session( array $ctx ) {
		$session = $this->sessions->create(
			array(
				'agent'    => $ctx['agent_id'],
				'owner_id' => $ctx['user'],
			),
			Session::CREATED_BY
		);
		if ( is_wp_error( $session ) ) {
			return HeadlessErrors::from_upstream( $session, 'session_start_failed', 'headless_session_start' );
		}
		$session_id = $session['id'] ?? null;
		if ( ! is_string( $session_id ) || '' === $session_id ) {
			GatewayFailure::log_gateway_failure( 'headless_session_start', 200, 'session_start_failed' );
			return HeadlessErrors::make( 'session_start_failed', 502 );
		}
		return $session_id;
	}

	/**
	 * Apply no-store even to permission, core validation and authentication errors.
	 *
	 * @since 0.19.0
	 * @param mixed           $response Filter value; third-party overrides must pass through unchanged.
	 * @param \WP_REST_Server $server   REST server.
	 * @param WP_REST_Request $request  Incoming request.
	 * @return mixed Original filter value, with headers applied only to REST responses.
	 */
	public function response_headers(
		$response,
		\WP_REST_Server $server, // NOSONAR S1172: WordPress requires this argument before the request.
		WP_REST_Request $request
	) {
		if ( ! $response instanceof WP_REST_Response ) {
			return $response;
		}
		if ( null !== HeadlessRequest::operation( $request ) ) {
			$response->header( 'Cache-Control', 'private, no-store' );
			if ( $response->get_status() >= 400 ) {
				$data = $response->get_data();
				$code = is_array( $data ) && is_string( $data['code'] ?? null ) ? $data['code'] : 'invalid_request';
				$safe = rest_convert_error_to_response( HeadlessErrors::make( $code, $response->get_status() ) );
				$response->set_data( $safe->get_data() );
			}
			if ( 429 === $response->get_status() ) {
				$response->header( 'Retry-After', (string) Session::MINT_RATE_LIMIT_WINDOW_SECONDS );
			}
		}
		return $response;
	}

	/**
	 * Administrator-only diagnostic without configuration values or visitor data.
	 *
	 * @since 0.19.0
	 * @return void
	 */
	public function configuration_notice(): void {
		if ( ! current_user_can( Plugin::required_capability() ) ) {
			return;
		}
		$enrollment = HeadlessOrigins::configured();
		if ( null === $enrollment ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Headless chatbot origin configuration is invalid. Correct wpe_ai_chatbot_headless_origins with WP-CLI; headless session minting is disabled.', 'wpe-ai-chatbot' ) . '</p></div>';
			return;
		}
		if ( array() === $enrollment ) {
			return;
		}
		if ( ! Settings::get( 'chatbot_enabled' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Headless chatbot origins are enrolled, but the chatbot is turned off. Turn on the chatbot to allow headless visitors to mint session tokens.', 'wpe-ai-chatbot' ) . '</p></div>';
		}
		if ( '' === AgentSync::agent_id() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Headless chatbot origins are enrolled, but no chat agent is configured. Complete chatbot setup to allow headless visitors to mint session tokens.', 'wpe-ai-chatbot' ) . '</p></div>';
		}
		if ( is_wp_error( SessionAllowance::resolve_headless() ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Headless chatbot origins are enrolled, but the anonymous session policy does not allow session events. Allow session events in the anonymous session policy to enable headless session minting.', 'wpe-ai-chatbot' ) . '</p></div>';
		}
		$screen = get_current_screen();
		if ( null !== $screen && 'admin_page_' . Admin::SETTINGS_MENU_SLUG === $screen->id && ! Settings::get( 'audience_anonymous' ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Headless chatbot origin enrollment overrides the widget anonymous audience setting. Headless visitors can still mint anonymous session tokens when the chatbot and anonymous session policy allow it, even though anonymous visitors cannot use the widget.', 'wpe-ai-chatbot' ) . '</p></div>';
		}
	}
}
