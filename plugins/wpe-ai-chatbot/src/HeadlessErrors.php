<?php
/**
 * Visitor-safe headless session errors.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps actionable error codes without forwarding upstream diagnostics.
 *
 * @since 0.19.0
 */
final class HeadlessErrors {

	/**
	 * Log and translate an upstream failure at an operation boundary.
	 *
	 * @since 0.19.0
	 * @param WP_Error $error    Untrusted upstream error.
	 * @param string   $fallback Operation-specific fallback code.
	 * @param string   $operation Fixed diagnostic label for the failing operation.
	 * @return WP_Error
	 */
	public static function from_upstream( WP_Error $error, string $fallback, string $operation ): WP_Error {
		$safe = self::map_upstream( $error, $fallback );
		GatewayFailure::log_gateway_failure( $operation, GatewayFailure::gateway_error_status( $error ), (string) $safe->get_error_code() );
		return $safe;
	}

	/**
	 * Map untrusted diagnostics to plugin-owned error codes and messages.
	 *
	 * @param WP_Error $error    Untrusted upstream error.
	 * @param string   $fallback Operation-specific fallback code.
	 * @return WP_Error
	 */
	private static function map_upstream( WP_Error $error, string $fallback ): WP_Error {
		$data = $error->get_error_data();
		$type = is_array( $data ) && is_string( $data['error_type'] ?? null ) ? $data['error_type'] : '';
		$code = $error->get_error_code();
		$type = '' === $type ? $code : $type;
		if ( in_array( $code, array( 'hmac_secret_missing', 'wpe_auth_not_registered' ), true ) || 'site_not_registered' === $type ) {
			return self::make( 'site_not_connected', 409 );
		}
		$default_statuses = array(
			'maintenance'              => 503,
			'billing_account_pending'  => 403,
			'entitlement_required'     => 403,
			'content_policy_violation' => 403,
		);
		if ( isset( $default_statuses[ $type ] ) ) {
			$status = GatewayFailure::gateway_error_status( $error );
			if ( $status < 400 || $status > 599 ) {
				$status = $default_statuses[ $type ];
			}
			return self::make( $type, $status );
		}
		$status = GatewayFailure::gateway_error_status( $error );
		if ( 402 === $status ) {
			return self::make( 'credit_exhausted', 402 );
		}
		if ( 429 === $status ) {
			return self::make( 'rate_limit_exceeded', 429 );
		}
		if ( 'session_resume_unavailable' === $fallback && in_array( $status, array( 403, 404 ), true ) ) {
			return self::make( 'session_not_found', 404 );
		}
		return self::make( $fallback, 502 );
	}

	/**
	 * Build a bounded error envelope using only plugin-owned messages.
	 *
	 * @since 0.19.0
	 * @param string $code   Public error code.
	 * @param int    $status HTTP status.
	 * @return WP_Error
	 */
	public static function make( string $code, int $status ): WP_Error {
		if ( 'rest_invalid_json' === $code ) {
			$code   = 'invalid_request';
			$status = 400;
		}
		$messages = array(
			'headless_disabled'          => __( 'Headless chat is not enabled.', 'wpe-ai-chatbot' ),
			'origin_not_allowed'         => __( 'This origin is not allowed.', 'wpe-ai-chatbot' ),
			'invalid_request'            => __( 'Invalid session request.', 'wpe-ai-chatbot' ),
			'unsupported_media_type'     => __( 'Use an application/json request body.', 'wpe-ai-chatbot' ),
			'request_too_large'          => __( 'The session request is too large.', 'wpe-ai-chatbot' ),
			'site_not_connected'         => __( 'AI access is unavailable for this site.', 'wpe-ai-chatbot' ),
			'no_agent'                   => __( 'Chat agent is not configured.', 'wpe-ai-chatbot' ),
			'audience_disabled'          => __( 'Session minting is not enabled for this audience.', 'wpe-ai-chatbot' ),
			'rate_limit_exceeded'        => __( 'Too many session requests. Please try again later.', 'wpe-ai-chatbot' ),
			'session_start_failed'       => __( 'Could not start a chat session.', 'wpe-ai-chatbot' ),
			'session_mint_failed'        => __( 'Could not start a chat session.', 'wpe-ai-chatbot' ),
			'session_not_found'          => __( 'Could not resume the chat session.', 'wpe-ai-chatbot' ),
			'session_resume_unavailable' => __( 'Could not reach the chat service. Please try again.', 'wpe-ai-chatbot' ),
			'session_request_failed'     => __( 'Could not process the session request.', 'wpe-ai-chatbot' ),
			'maintenance'                => __( 'WP Engine AI is undergoing maintenance.', 'wpe-ai-chatbot' ),
			'billing_account_pending'    => __( 'AI billing is not set up for this account.', 'wpe-ai-chatbot' ),
			'entitlement_required'       => __( 'This account does not have access to WP Engine AI.', 'wpe-ai-chatbot' ),
			'content_policy_violation'   => __( 'This request could not be processed under the content policy.', 'wpe-ai-chatbot' ),
			'credit_exhausted'           => __( 'AI credits are exhausted.', 'wpe-ai-chatbot' ),
			'rest_forbidden'             => __( 'This session request is not allowed.', 'wpe-ai-chatbot' ),
			'rest_not_logged_in'         => __( 'This session request is not allowed.', 'wpe-ai-chatbot' ),
			'rest_cookie_invalid_nonce'  => __( 'This session request is not allowed.', 'wpe-ai-chatbot' ),
			'rest_no_route'              => __( 'This session route is not available.', 'wpe-ai-chatbot' ),
		);
		$data     = array( 'status' => $status );
		if ( 429 === $status ) {
			$data['retry_after'] = Session::MINT_RATE_LIMIT_WINDOW_SECONDS;
		}
		$code = isset( $messages[ $code ] ) ? $code : 'session_request_failed';
		return new WP_Error( $code, $messages[ $code ], $data );
	}
}
