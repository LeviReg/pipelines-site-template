<?php
/**
 * REST endpoints for the provision error notice: dismiss and retry.
 *
 * Registered on every request (not only is_admin()) so cookie-authenticated
 * DELETE/POST endpoints are available to apiFetch.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Class ProvisionNotice
 *
 * Owns the provision-notice REST routes (dismiss + retry).
 */
class ProvisionNotice {

	const REST_ROUTE       = '/provision-notice';
	const REST_ROUTE_RETRY = '/provision-notice/retry';

	/**
	 * Provision error code for an account AI refusal; the cause follows a dash.
	 *
	 * @since 0.18.0
	 * @var string
	 */
	const ACCESS_DENIED_CODE = 'entitlement_required';

	/**
	 * Constructor. Registers the REST API init hook.
	 *
	 * @since 0.7.0
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the provision-notice REST routes.
	 *
	 * @since 0.7.0
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			Settings::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'handle_dismiss' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		register_rest_route(
			Settings::REST_NAMESPACE,
			self::REST_ROUTE_RETRY,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_retry' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	/**
	 * Permission callback for the provision-notice REST endpoints.
	 *
	 * Returns false for unauthenticated requests (WordPress maps this to 401)
	 * and for authenticated users without the capability (mapped to 403).
	 * Cookie authentication is nonce-verified by the REST API (`wp_rest`).
	 *
	 * @since 0.7.0
	 * @return bool
	 */
	public function check_permission(): bool {
		return current_user_can( Plugin::required_capability() );
	}

	/**
	 * Handle the dismiss REST request for the provision error notice.
	 *
	 * @since 0.7.0
	 * @return WP_REST_Response Success payload.
	 */
	public function handle_dismiss(): WP_REST_Response {
		$error = get_transient( AgentProvisioner::TRANSIENT_PROVISION_ERROR );
		if ( false !== $error ) {
			update_user_meta( get_current_user_id(), Admin::PROVISION_NOTICE_DISMISSED_META, $error );
		}

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * Handle the retry REST request: run agent provisioning via the shared
	 * ProvisionRoutine. The routine's atomic lock prevents concurrent runs.
	 *
	 * @since 0.14.0
	 * @return WP_REST_Response Retry result with success flag and optional error.
	 */
	public function handle_retry(): WP_REST_Response {
		if ( ! ProvisionRoutine::is_site_connected() ) {
			return self::retry_error(
				'not_connected',
				__( 'Site is not connected to WP Engine.', 'wpe-ai-chatbot' )
			);
		}

		$routine = new ProvisionRoutine();
		$result  = $routine->run( true );

		if ( is_wp_error( $result ) ) {
			if ( 'provision_locked' === $result->get_error_code() ) {
				return self::retry_error(
					'provision_locked',
					__( 'Agent setup is already in progress. Please wait and try again.', 'wpe-ai-chatbot' )
				);
			}

			$error_code = get_transient( AgentProvisioner::TRANSIENT_PROVISION_ERROR );

			return self::retry_error(
				false !== $error_code ? (string) $error_code : $result->get_error_code(),
				self::provision_error_message( false !== $error_code ? (string) $error_code : '' )
			);
		}

		delete_transient( AgentProvisioner::TRANSIENT_PROVISION_ERROR );
		delete_user_meta( get_current_user_id(), Admin::PROVISION_NOTICE_DISMISSED_META );

		return new WP_REST_Response(
			array(
				'success'  => true,
				'agent_id' => (string) $result,
			),
			200
		);
	}

	/**
	 * Builds a retry error response.
	 *
	 * @since 0.14.0
	 * @param string $code    Machine-readable error code.
	 * @param string $message Translated user-facing message.
	 * @return WP_REST_Response
	 */
	private static function retry_error( string $code, string $message ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'success' => false,
				'error'   => $message,
				'code'    => $code,
			),
			200
		);
	}

	/**
	 * Maps a provision error code to a translated admin-facing message.
	 *
	 * Used by AdminConfig to render the initial banner message, and by
	 * handle_retry to return a specific error after a failed attempt.
	 *
	 * @since 0.14.0
	 * @param string $code Provision error code from the transient.
	 * @return string
	 */
	public static function provision_error_message( string $code ): string {
		if ( self::ACCESS_DENIED_CODE === $code || 0 === strpos( $code, self::ACCESS_DENIED_CODE . '-' ) ) {
			return self::access_denied_message( (string) substr( $code, strlen( self::ACCESS_DENIED_CODE ) + 1 ) );
		}

		switch ( $code ) {
			case 'missing_client_id':
				return __( 'Site is not connected to WP Engine.', 'wpe-ai-chatbot' );
			case 'http_request_failed':
				return __( 'Could not connect to the AI service. Please try again later.', 'wpe-ai-chatbot' );
			case 'agent_scan_incomplete':
				return __( 'Agent setup is still in progress. Please try again shortly.', 'wpe-ai-chatbot' );
			case 'prompt_too_long':
				return __( 'The system prompt is too long. Try shortening your site prompt or custom tone text.', 'wpe-ai-chatbot' );
			default:
				return __( 'Agent setup failed. Please try again later.', 'wpe-ai-chatbot' );
		}
	}

	/**
	 * Why the account has no AI access and who fixes it, from the agents
	 * library in the Power hub. An older hub predates access_denied_message().
	 *
	 * @param string $cause Refusal cause, or empty.
	 * @return string
	 */
	private static function access_denied_message( string $cause ): string {
		if ( method_exists( \WPE\AI\Agents\GatewayError::class, 'access_denied_message' ) ) {
			return \WPE\AI\Agents\GatewayError::access_denied_message( $cause );
		}

		return __( 'WP Engine AI is not available for this account right now.', 'wpe-ai-chatbot' );
	}
}
