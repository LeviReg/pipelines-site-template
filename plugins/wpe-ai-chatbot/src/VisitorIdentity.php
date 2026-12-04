<?php
/**
 * Visitor identity helpers for WPE AI Chatbot session transport.
 *
 * Derives opaque visitor identifiers and resolves the session audience
 * (logged-in vs. anonymous) for the current request.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;
use WpeAuthCore;

defined( 'ABSPATH' ) || exit;

/**
 * Class VisitorIdentity
 *
 * Stateless helpers for visitor identification and audience resolution.
 * All methods are static; this class is never instantiated.
 */
class VisitorIdentity {

	/**
	 * Prefix for a logged-in visitor's derived identity, so it can never collide
	 * with an anonymous identity even though both are otherwise the same
	 * 32-hex-char shape.
	 *
	 * @var string
	 */
	const USER_ID_PREFIX = 'usr:';

	/**
	 * Prefix for an anonymous visitor's derived identity. The anonymous cookie
	 * backing this id is unsigned (validated only by format, not authenticity)
	 * — this prefix only closes the namespace-collision gap, not that one.
	 *
	 * @var string
	 */
	const ANON_ID_PREFIX = 'anon:';

	/**
	 * Prefix for a headless visitor's derived identity.
	 *
	 * @since 0.19.0
	 * @var string
	 */
	const HEADLESS_ID_PREFIX = 'headless:';

	/**
	 * Derives the opaque gateway/identity id for a logged-in or anonymous visitor.
	 *
	 * @since 0.2.0
	 * @param bool $logged_in Whether to derive the logged-in (vs. anonymous) id.
	 * @return string|WP_Error
	 */
	public static function derive_id_for( bool $logged_in ) {
		if ( $logged_in ) {
			return self::derive_logged_in_id( get_current_user_id() );
		}

		if ( ! function_exists( 'wpe_auth_get_anonymous_user_id' ) ) {
			return new WP_Error(
				'auth_unavailable',
				__( 'Anonymous identity is unavailable: auth library not loaded.', 'wpe-ai-chatbot' ),
				array( 'status' => 503 )
			);
		}

		$raw = wpe_auth_get_anonymous_user_id();
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}

		return self::ANON_ID_PREFIX . $raw;
	}

	/**
	 * Derives the namespaced logged-in identity for an arbitrary WordPress user id.
	 *
	 * Exposed separately from derive_id_for() because logout revocation
	 * (Session::revoke_user_browser_sessions) must derive for the user_id the
	 * wp_logout action supplies, not get_current_user_id() — which may already
	 * differ by the time that hook runs.
	 *
	 * @since 0.4.0
	 * @param int $user_id WordPress user ID.
	 * @return string|WP_Error
	 */
	public static function derive_logged_in_id( int $user_id ) {
		if ( ! class_exists( 'WpeAuthCore' ) ) {
			return new WP_Error(
				'auth_unavailable',
				__( 'User identity is unavailable: auth library not loaded.', 'wpe-ai-chatbot' ),
				array( 'status' => 503 )
			);
		}

		$raw = WpeAuthCore::derive_user_id( (string) $user_id );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}

		return self::USER_ID_PREFIX . $raw;
	}

	/**
	 * Derives the opaque gateway user identifier for the audience.
	 *
	 * @since 0.1.0
	 * @param string $audience Audience key.
	 * @return string|WP_Error
	 */
	public static function derive_user( string $audience ) {
		return self::derive_id_for( SessionAllowance::AUDIENCE_LOGGED_IN === $audience );
	}
}
