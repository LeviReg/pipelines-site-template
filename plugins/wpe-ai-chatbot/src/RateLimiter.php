<?php
/**
 * Per-visitor rate limiter for WPE AI Chatbot session transport.
 *
 * Dispatches to an atomic object-cache counter when a persistent cache is
 * available, or falls back to transients as a best-effort guard. Gateway
 * limits remain the hard backstop in the fallback path.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class RateLimiter
 *
 * Stateless per-visitor rate-limit helpers.
 * All methods are static; this class is never instantiated.
 */
class RateLimiter {

	/**
	 * Dispatches to the atomic or transient rate limiter for the given window.
	 *
	 * @since 0.1.0
	 * @param string $key     Hashed throttle key.
	 * @param int    $max     Maximum requests allowed within the window.
	 * @param int    $window  Window length in seconds.
	 * @param string $message Human-readable message for the 429 error.
	 * @return true|WP_Error
	 */
	public static function enforce_rate_limit( string $key, int $max, int $window, string $message ) {
		return wp_using_ext_object_cache()
			? self::rate_limit_atomic( $key, $max, $window, $message )
			: self::rate_limit_transient( $key, $max, $window, $message );
	}

	/**
	 * Atomic rate check via wp_cache_add and wp_cache_incr.
	 *
	 * @since 0.1.0
	 * @param string $key     Hashed cache key.
	 * @param int    $max     Maximum requests allowed within the window.
	 * @param int    $window  Window length in seconds.
	 * @param string $message Human-readable message for the 429 error.
	 * @return true|WP_Error
	 */
	private static function rate_limit_atomic( string $key, int $max, int $window, string $message ) {
		if ( wp_cache_add( $key, 1, '', $window ) ) {
			return true;
		}

		$count = wp_cache_incr( $key, 1, '' );

		if ( false === $count || 1 === $count ) {
			// Key expired between add and incr; start a new window.
			wp_cache_set( $key, 1, '', $window );
			return true;
		}

		return $count > $max
			? new WP_Error(
				'rate_limit_exceeded',
				$message,
				array( 'status' => 429 )
			)
			: true;
	}

	/**
	 * Non-atomic rate check using WordPress transients.
	 *
	 * @since 0.1.0
	 * @param string $key     Hashed transient key.
	 * @param int    $max     Maximum requests allowed within the window.
	 * @param int    $window  Window length in seconds.
	 * @param string $message Human-readable message for the 429 error.
	 * @return true|WP_Error
	 */
	private static function rate_limit_transient( string $key, int $max, int $window, string $message ) {
		$count = get_transient( $key );

		if ( false !== $count && (int) $count >= $max ) {
			return new WP_Error(
				'rate_limit_exceeded',
				$message,
				array( 'status' => 429 )
			);
		}

		set_transient( $key, false === $count ? 1 : ( (int) $count + 1 ), $window );
		return true;
	}
}
