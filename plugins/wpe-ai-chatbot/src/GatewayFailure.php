<?php
/**
 * Gateway failure helpers for WPE AI Chatbot session transport.
 *
 * Stateless helpers for reading error details from SessionManager WP_Error
 * values and logging gateway proxy failures without exposing sensitive data.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class GatewayFailure
 *
 * Reads upstream status/detail from SessionManager errors and logs failures.
 * All methods are static; this class is never instantiated.
 */
class GatewayFailure {

	/**
	 * Client-safe credit-exhausted copy: the AI gateway's message (credits
	 * middleware) plus where to buy credits. The gateway also sends the User
	 * Portal link as portal_url, which the chatbot does not show yet, so the
	 * copy names the Portal instead.
	 *
	 * @var string
	 */
	const MSG_INSUFFICIENT_CREDITS = 'Account credit balance exhausted. Buy more credits in the User Portal.';

	/**
	 * Client-safe billing-not-provisioned copy from the AI gateway (credits middleware).
	 *
	 * @var string
	 */
	const MSG_BILLING_ACCOUNT_PENDING = "AI billing isn't set up for this account yet. The account owner can set it up in the User Portal.";

	/**
	 * Localized REST message when the gateway 402 body carries no envelope message.
	 *
	 * English source must stay aligned with MSG_INSUFFICIENT_CREDITS.
	 *
	 * @return string
	 */
	public static function insufficient_credits_rest_message(): string {
		// phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Same English source as MSG_INSUFFICIENT_CREDITS.
		return __(
			'Account credit balance exhausted. Buy more credits in the User Portal.',
			'wpe-ai-chatbot'
		);
	}

	/**
	 * Localized REST message for billing_account_pending.
	 *
	 * @since 0.16.0
	 * @return string
	 */
	public static function billing_account_pending_rest_message(): string {
		// phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Same English source as MSG_BILLING_ACCOUNT_PENDING.
		return __(
			"AI billing isn't set up for this account yet. The account owner can set it up in the User Portal.",
			'wpe-ai-chatbot'
		);
	}

	/**
	 * Reads the upstream HTTP status carried by a SessionManager WP_Error.
	 *
	 * @since 0.1.0
	 * @param WP_Error $error Error returned by the shared session client.
	 * @return int Upstream status, or 0 for transport/encode errors that carry none.
	 */
	public static function gateway_error_status( WP_Error $error ): int {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * Reads the safe gateway error detail carried by a SessionManager WP_Error.
	 *
	 * The shared client extracts the gateway error envelope's message into the
	 * error data as `detail` (never the raw body, per PHP-38).
	 *
	 * @since 0.1.0
	 * @param WP_Error $error Error returned by the shared session client.
	 * @return string Gateway error detail, or empty string when none was captured.
	 */
	public static function gateway_error_detail( WP_Error $error ): string {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data['detail'] ) && is_string( $data['detail'] ) ? $data['detail'] : '';
	}

	/**
	 * Logs a gateway proxy failure for diagnosis without exposing sensitive data.
	 *
	 * @since 0.1.0
	 * @param string $context Short label for the failing operation.
	 * @param int    $status  Upstream HTTP status (0 for transport errors).
	 * @param string $detail  Safe, human-readable failure detail.
	 * @return void
	 */
	public static function log_gateway_failure( string $context, int $status, string $detail ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic logging for gateway proxy failures; no sensitive data included.
			error_log( sprintf( 'wpe-ai-chatbot %s failed: upstream_status=%d detail=%s', $context, $status, $detail ) );
		}
	}

	/**
	 * Maps a non-2xx chat/completions gateway body to a WP_Error for suggest flows.
	 *
	 * HTTP 402 with insufficient_credits becomes REST insufficient_credits; other
	 * failures use gateway_error with the upstream HTTP status in error data.
	 *
	 * @since 0.11.1
	 * @param int   $status HTTP status from wpe_auth_api_request().
	 * @param mixed $body   Decoded gateway response body.
	 * @return WP_Error
	 */
	public static function completion_response_error( int $status, $body ): WP_Error {
		if ( 402 === $status ) {
			$type = self::gateway_envelope_type( $body );
			if ( '' === $type || 'insufficient_credits' === $type ) {
				$message = self::gateway_envelope_message( $body );
				if ( '' === $message ) {
					$message = self::insufficient_credits_rest_message();
				}

				return new WP_Error(
					'insufficient_credits',
					$message,
					array( 'status' => 402 )
				);
			}
		}

		if ( 403 === $status ) {
			$refusal = self::admission_refusal_error( $body );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}

		return new WP_Error(
			'gateway_error',
			sprintf(
				/* translators: %d: HTTP status code */
				__( 'Gateway returned HTTP %d.', 'wpe-ai-chatbot' ),
				$status
			),
			array( 'status' => $status > 0 ? $status : 502 )
		);
	}

	/**
	 * Maps a 403 admission-refusal body to a typed WP_Error.
	 *
	 * @since 0.16.0
	 * @param mixed $body Decoded gateway response body.
	 * @return WP_Error|null Typed error, or null when the type is not an admission refusal.
	 */
	private static function admission_refusal_error( $body ): ?WP_Error {
		$type = self::gateway_envelope_type( $body );

		if ( 'billing_account_pending' === $type ) {
			$message = self::gateway_envelope_message( $body );
			if ( '' === $message ) {
				$message = self::billing_account_pending_rest_message();
			}

			return new WP_Error( 'billing_account_pending', $message, array( 'status' => 403 ) );
		}

		if ( 'entitlement_required' === $type ) {
			return self::access_refusal_error( $body );
		}

		if ( 'maintenance' === $type ) {
			$message = self::gateway_envelope_message( $body );
			if ( '' === $message ) {
				$message = sprintf(
					/* translators: %s: error type */
					__( 'AI service unavailable (%s).', 'wpe-ai-chatbot' ),
					$type
				);
			}

			return new WP_Error( $type, $message, array( 'status' => 403 ) );
		}

		return null;
	}

	/**
	 * Maps an entitlement_required body to a WP_Error that says why AI is off
	 * and who fixes it in the User Portal, keeping the cause and Portal link.
	 *
	 * The copy comes from the agents library in the Power hub. An older hub
	 * predates access_denied_message(), so the gateway's own message is used.
	 *
	 * @param mixed $body Decoded gateway response body.
	 * @return WP_Error
	 */
	private static function access_refusal_error( $body ): WP_Error {
		$cause = self::gateway_envelope_field( $body, 'error_code' );
		$data  = array( 'status' => 403 );

		foreach ( array( 'error_code', 'portal_url' ) as $key ) {
			$value = self::gateway_envelope_field( $body, $key );
			if ( '' !== $value ) {
				$data[ $key ] = $value;
			}
		}

		if ( method_exists( \WPE\AI\Agents\GatewayError::class, 'access_denied_message' ) ) {
			$message = \WPE\AI\Agents\GatewayError::access_denied_message( $cause );
		} else {
			$message = self::gateway_envelope_message( $body );
		}

		if ( '' === $message ) {
			$message = __( 'WP Engine AI is not available for this account right now.', 'wpe-ai-chatbot' );
		}

		return new WP_Error( 'entitlement_required', $message, $data );
	}

	/**
	 * Reads a short machine-readable string from a gateway error envelope.
	 *
	 * A value over the length limit is dropped rather than cut: a cut URL or
	 * code is not valid.
	 *
	 * @param mixed  $body Decoded gateway response body.
	 * @param string $key  Field inside the `error` object.
	 * @return string Field value, or empty when absent or too long.
	 */
	private static function gateway_envelope_field( $body, string $key ): string {
		if ( ! is_array( $body ) || ! isset( $body['error'] ) || ! is_array( $body['error'] ) ) {
			return '';
		}

		$value = $body['error'][ $key ] ?? '';

		return is_string( $value ) && strlen( $value ) <= 2048 ? $value : '';
	}

	/**
	 * Reads the human-readable message from a gateway error envelope.
	 *
	 * @param mixed $body Decoded gateway response body.
	 * @return string Envelope message, or empty when absent.
	 */
	private static function gateway_envelope_message( $body ): string {
		if ( ! is_array( $body ) || ! isset( $body['error'] ) || ! is_array( $body['error'] ) ) {
			return '';
		}

		$message = $body['error']['message'] ?? '';

		return is_string( $message ) ? trim( $message ) : '';
	}

	/**
	 * Reads the machine-readable type from a gateway error envelope.
	 *
	 * @param mixed $body Decoded gateway response body.
	 * @return string Envelope type, or empty when absent.
	 */
	private static function gateway_envelope_type( $body ): string {
		if ( ! is_array( $body ) || ! isset( $body['error'] ) || ! is_array( $body['error'] ) ) {
			return '';
		}

		$error = $body['error'];

		if ( isset( $error['type'] ) && is_string( $error['type'] ) && '' !== $error['type'] ) {
			return $error['type'];
		}

		return '';
	}
}
