<?php
/**
 * Helpers for interpreting typed gateway errors.
 *
 * @package WPE\AI\Agents
 */

declare( strict_types = 1 );

namespace WPE\AI\Agents;

use WP_Error;

/**
 * Shared gateway error predicates.
 */
final class GatewayError {

	/**
	 * Gateway error types that refuse AI for the whole account rather than
	 * one request: maintenance, a billing account that is still being
	 * created, and an account without AI access. Clients show a full-page
	 * state for each, so a wrapper must keep the type.
	 *
	 * @since 0.5.0
	 */
	public const ADMISSION_REFUSAL_TYPES = array( 'maintenance', 'billing_account_pending', 'entitlement_required' );

	/**
	 * Determine whether a gateway error means the site is not registered.
	 *
	 * @param WP_Error $error Gateway error.
	 * @return bool
	 */
	public static function is_site_not_registered( WP_Error $error ): bool {
		$error_data = $error->get_error_data();

		return is_array( $error_data ) && 'site_not_registered' === ( $error_data['error_type'] ?? '' );
	}

	/**
	 * Re-express an account-level admission refusal for a REST client.
	 *
	 * The WP_Error code is the gateway's error type, so browser code can match
	 * it the same way it matches a direct gateway error. The data keeps the
	 * gateway status and, for an access refusal, why and where to fix it; an
	 * access refusal's message is access_denied_message() for its cause.
	 *
	 * @since 0.5.0
	 *
	 * @param WP_Error $error Gateway error from the agents transport.
	 * @return WP_Error|null The refusal, or null when the error is anything else.
	 */
	public static function admission_refusal( WP_Error $error ): ?WP_Error {
		$error_data = $error->get_error_data();
		if ( ! is_array( $error_data ) ) {
			return null;
		}

		$type = isset( $error_data['error_type'] ) && is_string( $error_data['error_type'] ) ? $error_data['error_type'] : '';
		if ( ! in_array( $type, self::ADMISSION_REFUSAL_TYPES, true ) ) {
			return null;
		}

		$data = array( 'status' => isset( $error_data['status'] ) ? (int) $error_data['status'] : 403 );
		foreach ( array( 'error_code', 'portal_url' ) as $key ) {
			if ( isset( $error_data[ $key ] ) && is_string( $error_data[ $key ] ) && '' !== $error_data[ $key ] ) {
				$data[ $key ] = $error_data[ $key ];
			}
		}

		if ( 'entitlement_required' === $type ) {
			return new WP_Error( $type, self::access_denied_message( $data['error_code'] ?? '' ), $data );
		}

		$detail  = isset( $error_data['detail'] ) && is_string( $error_data['detail'] ) ? $error_data['detail'] : '';
		$message = '' !== $detail ? $detail : __( 'WP Engine AI is not available for this account right now.', 'wpe-agents' );

		return new WP_Error( $type, $message, $data );
	}

	/**
	 * What to tell a wp-admin user when the account has no AI access.
	 *
	 * Since sites can connect without opting in to AI, this refusal is often
	 * the first sign that AI is off, so the copy says who fixes it and where.
	 * Matches Coworker's access-denied screen. An unknown cause gets the
	 * neutral line, so a cause added in ai-api never claims AI is off.
	 *
	 * @since 0.6.0
	 *
	 * @param string $cause The refusal's error_code (not_enabled, terms_required, ...).
	 * @return string
	 */
	public static function access_denied_message( string $cause ): string {
		switch ( $cause ) {
			case 'not_enabled':
				return __( 'AI is turned off for this account. An account owner can turn it on in the User Portal.', 'wpe-agents' );
			case 'terms_required':
				return __( 'An account owner needs to accept the WP Engine AI terms in the User Portal before this account can use AI.', 'wpe-agents' );
			case 'suspended':
				return __( 'AI is suspended for this account.', 'wpe-agents' );
			default:
				return __( 'WP Engine AI isn’t available for this account yet.', 'wpe-agents' );
		}
	}
}
