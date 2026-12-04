<?php
/**
 * Opt-in origin enrollment for anonymous headless sessions.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Validates the whole enrollment before authorizing an exact requesting origin.
 *
 * @since 0.19.0
 */
final class HeadlessOrigins {

	/**
	 * Per-site enrollment option.
	 *
	 * @since 0.19.0
	 * @var string
	 */
	public const OPTION_ORIGINS = 'wpe_ai_chatbot_headless_origins';

	/**
	 * Read and normalize the complete enrollment. Null means invalid configuration.
	 *
	 * @since 0.19.0
	 * @return string[]|null
	 */
	public static function configured(): ?array {
		$declared = get_option( self::OPTION_ORIGINS, array() );
		if ( ! is_array( $declared ) || array_values( $declared ) !== $declared ) {
			return null;
		}

		$origins = array();
		foreach ( $declared as $candidate ) {
			if ( ! is_string( $candidate ) ) {
				return null;
			}
			$origin = self::normalize_enrollment( $candidate );
			if ( null === $origin ) {
				return null;
			}
			$origins[ $origin ] = true;
		}

		return array_keys( $origins );
	}

	/**
	 * Normalize one exact HTTPS origin, with HTTP opt-in for development only.
	 *
	 * @since 0.19.0
	 * @param string $candidate Origin to validate.
	 * @return string|null
	 */
	public static function normalize_origin( string $candidate ): ?string {
		$candidate = trim( $candidate );
		$origin    = BrowserOrigins::normalize( $candidate, '' );
		if ( null === $origin || 0 === wp_parse_url( $candidate, PHP_URL_PORT ) || 1 === preg_match( '#:/?$#', $candidate ) ) {
			return null;
		}
		/**
		 * Allow HTTP headless origins only with a compatible development gateway.
		 *
		 * @since 0.19.0
		 * @param bool $allow_http Whether HTTP origins are allowed. Default false.
		 */
		if ( 'http' === wp_parse_url( $origin, PHP_URL_SCHEME ) && true !== apply_filters( 'wpe/ai/chatbot/headless_allow_http_origins', false ) ) {
			return null;
		}
		$host = (string) wp_parse_url( $origin, PHP_URL_HOST );
		if ( '[' === $host[0] && false === filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return null;
		}
		return $origin;
	}

	/**
	 * Resolve the exact origin to put in the token, never the enrollment pattern.
	 *
	 * @since 0.19.0
	 * @param string   $request_origin Request Origin header.
	 * @param string[] $enrollment     Validated enrollment.
	 * @return string|null
	 */
	public static function authorized_origin( string $request_origin, array $enrollment ): ?string {
		$origin = self::normalize_origin( $request_origin );
		if ( null === $origin ) {
			return null;
		}
		foreach ( $enrollment as $pattern ) {
			if ( '*' === $pattern || $origin === $pattern || self::matches_subdomain( $origin, $pattern ) ) {
				return $origin;
			}
		}
		return null;
	}

	/**
	 * Validate exact, hostname-wildcard, or standalone global enrollment.
	 *
	 * @param string $candidate Administrator-supplied entry.
	 * @return string|null
	 */
	private static function normalize_enrollment( string $candidate ): ?string {
		if ( '*' === $candidate ) {
			return '*';
		}
		if ( 1 !== preg_match( '#^https?://\*\.#i', $candidate ) ) {
			return self::normalize_origin( $candidate );
		}

		$base = self::normalize_origin( implode( '', explode( '*.', $candidate, 2 ) ) );
		if ( null === $base ) {
			return null;
		}
		$host = (string) wp_parse_url( $base, PHP_URL_HOST );
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) || '[' === $host[0] || 1 !== preg_match( '/[a-z_-]/', $host ) || false === strpos( rtrim( $host, '.' ), '.' ) ) {
			return null;
		}
		return str_replace( '://', '://*.', $base );
	}

	/**
	 * Match a DNS-label suffix, scheme and port, excluding the apex.
	 *
	 * @param string $origin  Normalized request origin.
	 * @param string $pattern Normalized enrollment pattern.
	 * @return bool
	 */
	private static function matches_subdomain( string $origin, string $pattern ): bool {
		if ( false === strpos( $pattern, '://*.' ) ) {
			return false;
		}
		$base = str_replace( '*.', '', $pattern );
		$host = (string) wp_parse_url( $origin, PHP_URL_HOST );
		$tail = '.' . wp_parse_url( $base, PHP_URL_HOST );
		return strlen( $host ) > strlen( $tail )
			&& substr( $host, -strlen( $tail ) ) === $tail
			&& wp_parse_url( $origin, PHP_URL_SCHEME ) === wp_parse_url( $base, PHP_URL_SCHEME )
			&& wp_parse_url( $origin, PHP_URL_PORT ) === wp_parse_url( $base, PHP_URL_PORT );
	}
}
