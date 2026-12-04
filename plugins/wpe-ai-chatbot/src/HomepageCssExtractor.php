<?php
/**
 * Extracts candidate colors and fonts from the site's public homepage and CSS.
 *
 * Used when the active theme has no usable theme.json palette. Fetches the
 * homepage HTML and up to 3 same-origin stylesheets, extracts literal hex/rgb
 * colors and font-family values, and returns the most frequent candidates for
 * downstream appearance role assignment.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class HomepageCssExtractor
 *
 * All methods are static; this class is never instantiated.
 */
class HomepageCssExtractor {

	/**
	 * Maximum number of same-origin stylesheets to fetch.
	 *
	 * @var int
	 */
	const MAX_STYLESHEETS = 3;

	/**
	 * HTTP redirect hops allowed per request.
	 *
	 * @var int
	 */
	const MAX_REDIRECT_HOPS = 3;

	/**
	 * Per-request timeout in seconds.
	 *
	 * Four requests (1 homepage + 3 CSS) × 5 s ≈ 20 s aggregate.
	 *
	 * @var int
	 */
	const PER_REQUEST_TIMEOUT = 5;

	/**
	 * Maximum response body size in bytes per request.
	 *
	 * @var int
	 */
	const MAX_RESPONSE_SIZE = 524288; // 512 KiB

	/**
	 * Maximum distinct candidate colors returned.
	 *
	 * @var int
	 */
	const MAX_COLORS = 20;

	/**
	 * Maximum distinct candidate font families returned.
	 *
	 * @var int
	 */
	const MAX_FONTS = 5;

	/**
	 * Extracts candidate colors and fonts from the homepage and its CSS.
	 *
	 * Returns null when the fetch fails, times out, or yields zero candidates —
	 * callers treat null as the signal that no visual data could be extracted.
	 *
	 * @since 0.7.0
	 * @return array{colors: string[], fonts: string[]}|null Candidate lists or null on failure.
	 */
	public static function extract(): ?array {
		$home_url = home_url( '/' );
		$html     = self::fetch_body( $home_url );

		if ( is_wp_error( $html ) ) {
			return null;
		}

		$color_freq = array();
		$font_freq  = array();

		self::scan_css( self::inline_styles_from_html( $html ), $color_freq, $font_freq );

		$stylesheet_urls = self::stylesheet_urls_from_html( $html, $home_url );

		foreach ( array_slice( $stylesheet_urls, 0, self::MAX_STYLESHEETS ) as $css_url ) {
			$css = self::fetch_body( $css_url );
			if ( ! is_wp_error( $css ) ) {
				self::scan_css( $css, $color_freq, $font_freq );
			}
		}

		if ( empty( $color_freq ) && empty( $font_freq ) ) {
			return null;
		}

		arsort( $color_freq );
		arsort( $font_freq );

		return array(
			'colors' => array_slice( array_keys( $color_freq ), 0, self::MAX_COLORS ),
			'fonts'  => array_slice( array_keys( $font_freq ), 0, self::MAX_FONTS ),
		);
	}

	/**
	 * Fetches a URL and returns its body as a string.
	 *
	 * Redirects are followed manually so every target can be checked against
	 * the original origin before WordPress sends the next request.
	 *
	 * Returns WP_Error when the request fails, returns a non-2xx status, or the
	 * body is empty. Callers decide whether the failed source is required.
	 *
	 * @param string $url Absolute URL to fetch.
	 * @return string|WP_Error Response body or contextual error.
	 */
	private static function fetch_body( string $url ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$origin = wp_parse_url( $url );
		if ( ! is_array( $origin ) || empty( $origin['host'] ) ) {
			return new WP_Error(
				'homepage_css_invalid_url',
				__( 'The CSS source URL is invalid.', 'wpe-ai-chatbot' ),
				array( 'url' => $url )
			);
		}

		$result = self::fetch_same_origin_response( $url, $origin );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$response    = $result['response'];
		$current_url = $result['url'];
		$status      = (int) wp_remote_retrieve_response_code( $response );

		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error(
				'homepage_css_http_status',
				__( 'The CSS source returned an unsuccessful HTTP status.', 'wpe-ai-chatbot' ),
				array(
					'status_code' => $status,
					'url'         => $current_url,
				)
			);
		}

		$body = wp_remote_retrieve_body( $response );
		if ( '' === $body ) {
			return new WP_Error(
				'homepage_css_empty_response',
				__( 'The CSS source returned an empty response.', 'wpe-ai-chatbot' ),
				array( 'url' => $current_url )
			);
		}

		return $body;
	}

	/**
	 * Fetches a response while following only same-origin redirects.
	 *
	 * @param string               $url    Initial request URL.
	 * @param array<string, mixed> $origin Parsed initial origin.
	 * @return array{response: array<string, mixed>, url: string}|WP_Error
	 */
	private static function fetch_same_origin_response( string $url, array $origin ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		for ( $redirects = 0; $redirects <= self::MAX_REDIRECT_HOPS; $redirects++ ) {
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => self::PER_REQUEST_TIMEOUT,
					'redirection'         => 0,
					'limit_response_size' => self::MAX_RESPONSE_SIZE,
					'reject_unsafe_urls'  => true,
				)
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( $status < 300 || $status >= 400 ) {
				return array(
					'response' => $response,
					'url'      => $url,
				);
			}

			$url = self::validated_redirect_url( $response, $url, $origin, $redirects );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
		}

		return new WP_Error(
			'homepage_css_too_many_redirects',
			__( 'The CSS source exceeded the redirect limit.', 'wpe-ai-chatbot' ),
			array( 'url' => $url )
		);
	}

	/**
	 * Resolves and validates one redirect target.
	 *
	 * @param array<string, mixed> $response  Redirect response.
	 * @param string               $url       URL that returned the redirect.
	 * @param array<string, mixed> $origin    Parsed initial origin.
	 * @param int                  $redirects Number of redirects already followed.
	 * @return string|WP_Error Validated target URL or contextual error.
	 */
	private static function validated_redirect_url( array $response, string $url, array $origin, int $redirects ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		if ( self::MAX_REDIRECT_HOPS === $redirects ) {
			return new WP_Error(
				'homepage_css_too_many_redirects',
				__( 'The CSS source exceeded the redirect limit.', 'wpe-ai-chatbot' ),
				array( 'url' => $url )
			);
		}

		$location     = wp_remote_retrieve_header( $response, 'location' );
		$redirect_url = is_string( $location ) ? self::resolve_url( trim( $location ), $url ) : null;
		$redirect     = null === $redirect_url ? null : wp_parse_url( $redirect_url );
		if ( ! is_array( $redirect ) || ! self::is_same_origin( $origin, $redirect ) ) {
			return new WP_Error(
				'homepage_css_cross_origin_redirect',
				__( 'The CSS source redirected to a different origin.', 'wpe-ai-chatbot' ),
				array(
					'url'      => $url,
					'location' => $redirect_url,
				)
			);
		}

		return $redirect_url;
	}

	/**
	 * Extracts the raw CSS text from all <style> and style="" attributes in HTML.
	 *
	 * @param string $html Raw HTML.
	 * @return string Combined inline CSS text.
	 */
	private static function inline_styles_from_html( string $html ): string {
		$css = '';

		// <style> blocks.
		if ( preg_match_all( '/<style[^>]*>(.*?)<\/style>/si', $html, $matches ) ) {
			$css .= implode( ' ', $matches[1] );
		}

		// Inline style attributes using either quote style.
		if ( preg_match_all( '/\bstyle\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $html, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$css .= ' ' . ( '' !== $match[1] ? $match[1] : $match[2] );
			}
		}

		return $css;
	}

	/**
	 * Extracts same-origin stylesheet URLs from <link rel="stylesheet"> tags.
	 *
	 * Relative and protocol-relative hrefs are resolved against the base URL.
	 * URLs whose final host differs from the base host are silently skipped.
	 *
	 * @param string $html     Raw HTML of the homepage.
	 * @param string $base_url Homepage URL used to resolve relative hrefs.
	 * @return string[] Absolute, same-origin stylesheet URLs.
	 */
	private static function stylesheet_urls_from_html( string $html, string $base_url ): array {
		if ( ! preg_match_all( '/<link\b[^>]*>/i', $html, $link_tags ) ) {
			return array();
		}

		$parsed_base = wp_parse_url( $base_url );
		if ( ! is_array( $parsed_base ) || empty( $parsed_base['host'] ) ) {
			return array();
		}

		$urls = array();
		foreach ( $link_tags[0] as $tag ) {
			$rel  = self::html_attribute( $tag, 'rel' );
			$href = self::html_attribute( $tag, 'href' );
			if ( null === $rel || null === $href ) {
				continue;
			}

			$rel_tokens = preg_split( '/\s+/', strtolower( trim( $rel ) ) );
			if ( ! is_array( $rel_tokens ) || ! in_array( 'stylesheet', $rel_tokens, true ) ) {
				continue;
			}

			$resolved = self::resolve_url( trim( $href ), $base_url );

			if ( null === $resolved ) {
				continue;
			}

			$parsed_href = wp_parse_url( $resolved );
			if ( ! is_array( $parsed_href ) || ! self::is_same_origin( $parsed_base, $parsed_href ) ) {
				continue;
			}

			$urls[] = $resolved;
		}

		return $urls;
	}

	/**
	 * Reads a quoted or unquoted HTML attribute value.
	 *
	 * @param string $tag  HTML tag text.
	 * @param string $name Attribute name.
	 * @return string|null Attribute value, or null when absent.
	 */
	private static function html_attribute( string $tag, string $name ): ?string {
		$pattern = '/\b' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>]+))/i';
		if ( ! preg_match( $pattern, $tag, $matches ) ) {
			return null;
		}

		foreach ( array_slice( $matches, 1 ) as $value ) {
			if ( '' !== $value ) {
				return html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}

		return '';
	}

	/**
	 * Checks whether two parsed HTTP URLs have the same origin.
	 *
	 * @param array<string, mixed> $base_url Parsed base URL.
	 * @param array<string, mixed> $url      Parsed candidate URL.
	 * @return bool
	 */
	private static function is_same_origin( array $base_url, array $url ): bool {
		$base_scheme = strtolower( (string) ( $base_url['scheme'] ?? '' ) );
		$url_scheme  = strtolower( (string) ( $url['scheme'] ?? '' ) );
		$base_host   = strtolower( (string) ( $base_url['host'] ?? '' ) );
		$url_host    = strtolower( (string) ( $url['host'] ?? '' ) );

		return $base_scheme === $url_scheme
			&& $base_host === $url_host
			&& self::effective_port( $base_url ) === self::effective_port( $url );
	}

	/**
	 * Returns the explicit or scheme-default URL port.
	 *
	 * @param array<string, mixed> $url Parsed URL.
	 * @return int|null
	 */
	private static function effective_port( array $url ): ?int {
		if ( isset( $url['port'] ) ) {
			return (int) $url['port'];
		}

		$scheme = strtolower( (string) ( $url['scheme'] ?? '' ) );
		if ( 'http' === $scheme ) {
			return 80;
		}
		if ( 'https' === $scheme ) {
			return 443;
		}

		return null;
	}

	/**
	 * Resolves a potentially relative href to an absolute URL.
	 *
	 * Returns null for data URIs, javascript: schemes, or malformed inputs.
	 *
	 * @param string $href     The raw href value.
	 * @param string $base_url The page URL to resolve relative paths against.
	 * @return string|null Absolute URL or null if unresolvable.
	 */
	private static function resolve_url( string $href, string $base_url ): ?string {
		if ( '' === $href ) {
			return null;
		}

		if ( preg_match( '/^([a-z][a-z0-9+.-]*):/i', $href, $scheme_match ) ) {
			$scheme = strtolower( $scheme_match[1] );
			return in_array( $scheme, array( 'http', 'https' ), true ) ? $href : null;
		}

		if ( 0 === strpos( $href, '//' ) ) {
			$scheme = wp_parse_url( $base_url, PHP_URL_SCHEME ) ?? 'https';
			return $scheme . ':' . $href;
		}

		$parsed = wp_parse_url( $base_url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return null;
		}

		$base = ( $parsed['scheme'] ?? 'https' ) . '://' . $parsed['host'];
		if ( isset( $parsed['port'] ) ) {
			$base .= ':' . $parsed['port'];
		}

		if ( 0 === strpos( $href, '/' ) ) {
			return $base . $href;
		}

		$path = $parsed['path'] ?? '/';
		$dir  = rtrim( (string) substr( $path, 0, (int) strrpos( $path, '/' ) ), '/' );

		return $base . $dir . '/' . $href;
	}

	/**
	 * Scans CSS text and tallies color and font-family occurrences.
	 *
	 * Skips CSS variable references, `transparent`, `inherit`, and other
	 * non-literal values.
	 *
	 * @param string             $css        CSS text to scan.
	 * @param array<string, int> $color_freq Color frequency table (mutated).
	 * @param array<string, int> $font_freq  Font frequency table (mutated).
	 * @return void
	 */
	private static function scan_css( string $css, array &$color_freq, array &$font_freq ): void {
		$css       = (string) preg_replace( '/\/\*.*?\*\//s', ' ', $css );
		$color_css = self::css_declaration_values( $css );
		$color_css = (string) preg_replace( '/url\(\s*(?:"[^"]*"|\'[^\']*\'|[^)]*)\s*\)/i', ' ', $color_css );
		$color_css = (string) preg_replace( '/"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'/s', ' ', $color_css );

		self::tally_hex_colors( $color_css, $color_freq );
		self::tally_rgb_colors( $color_css, $color_freq );
		self::tally_font_families( $css, $font_freq );
	}

	/**
	 * Returns CSS declaration values without selectors or property names.
	 *
	 * @param string $css CSS text.
	 * @return string Combined declaration values.
	 */
	private static function css_declaration_values( string $css ): string {
		if ( ! preg_match_all( '/(?:^|[;{])\s*(?:--)?[-_a-zA-Z][-_a-zA-Z0-9]*\s*:\s*([^;{}]+)/m', $css, $matches ) ) {
			return '';
		}

		return implode( ' ', $matches[1] );
	}

	/**
	 * Tallies hex color occurrences from CSS text.
	 *
	 * @param string             $css        CSS text.
	 * @param array<string, int> $color_freq Frequency table (mutated).
	 * @return void
	 */
	private static function tally_hex_colors( string $css, array &$color_freq ): void {
		if ( ! preg_match_all( '/#([0-9a-fA-F]{8}|[0-9a-fA-F]{6}|[0-9a-fA-F]{4}|[0-9a-fA-F]{3})(?![0-9a-fA-F])/', $css, $matches ) ) {
			return;
		}

		foreach ( $matches[1] as $raw ) {
			$hex = strtolower( $raw );
			if ( ( 4 === strlen( $hex ) && '0' === $hex[3] )
				|| ( 8 === strlen( $hex ) && '00' === substr( $hex, 6, 2 ) )
			) {
				continue;
			}

			if ( 3 === strlen( $hex ) || 4 === strlen( $hex ) ) {
				$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
			} else {
				$hex = substr( $hex, 0, 6 );
			}

			$hex                = '#' . $hex;
			$color_freq[ $hex ] = ( $color_freq[ $hex ] ?? 0 ) + 1;
		}
	}

	/**
	 * Tallies rgb()/rgba() color occurrences, converting to hex.
	 *
	 * Fully transparent rgba(..., 0) values are skipped so they do not
	 * pollute the candidate list.
	 *
	 * @param string             $css        CSS text.
	 * @param array<string, int> $color_freq Frequency table (mutated).
	 * @return void
	 */
	private static function tally_rgb_colors( string $css, array &$color_freq ): void {
		$legacy_matches = array();
		$modern_matches = array();
		preg_match_all( '/\brgba?\(([^,]+),([^,]+),([^,)]+)(?:,\s*([^)]+))?\)/i', $css, $legacy_matches, PREG_SET_ORDER );
		preg_match_all( '/\brgba?\(\s*([^\s\/]+)\s+([^\s\/]+)\s+([^\s\/\)]+)(?:\s*\/\s*([^)]+))?\s*\)/i', $css, $modern_matches, PREG_SET_ORDER );
		$matches = array_merge( $legacy_matches, $modern_matches );

		if ( empty( $matches ) ) {
			return;
		}

		foreach ( $matches as $m ) {
			if ( isset( $m[4] ) && self::is_fully_transparent_alpha( $m[4] ) ) {
				continue;
			}

			$r = self::normalize_rgb_channel( $m[1] );
			$g = self::normalize_rgb_channel( $m[2] );
			$b = self::normalize_rgb_channel( $m[3] );
			if ( null === $r || null === $g || null === $b ) {
				continue;
			}

			$hex                = sprintf( '#%02x%02x%02x', $r, $g, $b );
			$color_freq[ $hex ] = ( $color_freq[ $hex ] ?? 0 ) + 1;
		}
	}

	/**
	 * Checks whether a CSS alpha token is a numeric zero.
	 *
	 * Dynamic expressions such as var() and calc() are not treated as zero
	 * because their resolved opacity is unknown during static extraction.
	 *
	 * @param string $alpha Raw alpha token.
	 * @return bool
	 */
	private static function is_fully_transparent_alpha( string $alpha ): bool {
		$alpha = trim( $alpha );
		if ( ! preg_match( '/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?%?$/', $alpha ) ) {
			return false;
		}

		return 0.0 === (float) rtrim( $alpha, '%' );
	}

	/**
	 * Normalizes an integer or percentage RGB channel.
	 *
	 * @param string $channel Raw channel value.
	 * @return int|null Channel from 0-255, or null when invalid.
	 */
	private static function normalize_rgb_channel( string $channel ): ?int {
		$channel = trim( $channel );
		if ( ! preg_match( '/^\d+(?:\.\d+)?%?$/', $channel ) ) {
			return null;
		}

		$is_percentage = '%' === substr( $channel, -1 );
		$value         = (float) rtrim( $channel, '%' );
		$maximum       = $is_percentage ? 100.0 : 255.0;
		if ( $value > $maximum ) {
			return null;
		}

		return $is_percentage ? (int) round( $value * 255 / 100 ) : (int) round( $value );
	}

	/**
	 * Tallies font-family values from CSS text.
	 *
	 * Only families the admin font picker can actually offer are collected —
	 * see Fonts::is_allowed_family(). A candidate outside that list is dead
	 * weight: the picker would not match it and the widget could not load it,
	 * so offering it to the LLM only invites an unusable suggestion. This also
	 * drops generic keywords, `var()` references, system-stack tokens such as
	 * `-apple-system`, emoji fallbacks, and WordPress core's
	 * NonBreakingSpaceOverride shim without naming any of them.
	 *
	 * Rejected families are skipped rather than ending the scan, so a stack
	 * that opens with a system token still contributes the real family
	 * behind it.
	 *
	 * @param string             $css       CSS text.
	 * @param array<string, int> $font_freq Frequency table (mutated).
	 * @return void
	 */
	private static function tally_font_families( string $css, array &$font_freq ): void {
		if ( ! preg_match_all( '/font-family\s*:\s*([^;{}]+)/i', $css, $matches ) ) {
			return;
		}

		foreach ( $matches[1] as $declaration ) {
			$families = explode( ',', $declaration );
			foreach ( $families as $family ) {
				$family = trim( trim( $family ), '\'"' );
				$family = preg_replace( '/\s+/', ' ', $family ) ?? $family;
				$family = FieldSanitizer::sanitize_font_family( $family );

				if ( '' === $family || ! Fonts::is_allowed_family( $family ) ) {
					continue;
				}

				$font_freq[ $family ] = ( $font_freq[ $family ] ?? 0 ) + 1;
				break; // Only the first usable family per declaration.
			}
		}
	}
}
