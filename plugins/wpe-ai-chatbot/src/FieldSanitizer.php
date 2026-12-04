<?php
/**
 * Primitive field sanitizers for WPE AI Chatbot settings.
 *
 * Pure stateless functions for sanitizing individual scalar values. Used by
 * both the write path (SettingsSanitizer via handle_save) and the
 * read path (WidgetConfig when projecting stored settings into the
 * widget config sent to the browser). Keeping these separate avoids a
 * dependency from the read path onto the full write-path sanitizer.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class FieldSanitizer
 *
 * Stateless helpers for sanitizing individual setting values.
 * All methods are static; this class is never instantiated.
 */
class FieldSanitizer {

	/**
	 * Sanitizes a plain-text string and clamps it to a maximum character length.
	 *
	 * @since 0.1.0
	 * @param mixed $value      Raw value.
	 * @param int   $max_length Maximum character length (mb_strlen).
	 * @return string
	 */
	public static function sanitize_text_bounded( $value, int $max_length ): string {
		$text = sanitize_text_field( wp_unslash( (string) $value ) );
		if ( mb_strlen( $text ) > $max_length ) {
			$text = mb_substr( $text, 0, $max_length );
		}
		return $text;
	}

	/**
	 * Sanitizes a CSS hex color (#rrggbb or #rgb).
	 *
	 * Returns an empty string when the value is not a valid hex color.
	 *
	 * @since 0.1.0
	 * @param string $value Raw color value.
	 * @return string Valid lowercase hex color or empty string.
	 */
	public static function sanitize_hex_color( string $value ): string {
		$value = trim( sanitize_text_field( wp_unslash( $value ) ) );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value ) ) {
			return strtolower( $value );
		}
		return '';
	}

	/**
	 * Sanitizes a custom CSS string for injection into the widget shadow DOM.
	 *
	 * Strips all HTML tags to prevent </style> escapes and script injection,
	 * then truncates to MAX_CUSTOM_CSS_LENGTH characters.
	 *
	 * Contrast constraint: custom CSS can override colour tokens. It is the
	 * deployer's responsibility to ensure colour overrides meet WCAG AA
	 * (4.5 : 1 for body text; 3 : 1 for UI components and large text).
	 *
	 * @since 0.1.0
	 * @param string $value Raw CSS input.
	 * @return string Sanitized CSS string.
	 */
	public static function sanitize_custom_css( string $value ): string {
		$css = wp_strip_all_tags( wp_unslash( $value ) );

		// Strip @import directives to prevent external resource loading.
		$css = (string) preg_replace( '/@import\b[^;]*;?/i', '', $css );

		// Neutralise url() containing data: or javascript: schemes.
		$css = (string) preg_replace( '/url\s*\(\s*["\']?\s*(?:data|javascript):/i', 'url(invalid:', $css );

		if ( mb_strlen( $css ) > Settings::MAX_CUSTOM_CSS_LENGTH ) {
			$css = mb_substr( $css, 0, Settings::MAX_CUSTOM_CSS_LENGTH );
		}
		return $css;
	}

	/**
	 * Sanitizes a font-family CSS value.
	 *
	 * Allows alphanumeric characters, spaces, commas, hyphens, underscores,
	 * periods, and quotes. All other characters are stripped.
	 *
	 * @since 0.1.0
	 * @param string $value Raw font-family value.
	 * @return string Sanitized font-family or empty string.
	 */
	public static function sanitize_font_family( string $value ): string {
		$value = trim( (string) preg_replace( '/[^a-zA-Z0-9 ,\-_.\'"]+/', '', wp_unslash( $value ) ) );
		if ( mb_strlen( $value ) > Settings::MAX_FONT_FAMILY_LENGTH ) {
			$value = mb_substr( $value, 0, Settings::MAX_FONT_FAMILY_LENGTH );
		}
		return $value;
	}

	/**
	 * Extracts the primary family name from a stored font-family value.
	 *
	 * Takes the first comma-separated token and strips surrounding quotes and
	 * whitespace so that a fallback stack like "Roboto, sans-serif" or a
	 * quoted name like "'Noto Sans'" is reduced to the bare family name
	 * ("Roboto" or "Noto Sans") expected by the Google Fonts map.
	 *
	 * @since 0.3.0
	 * @param string $family Raw or sanitized font-family value.
	 * @return string Primary family name, or empty string.
	 */
	public static function normalize_font_family_name( string $family ): string {
		$primary = explode( ',', $family )[0];
		return trim( str_replace( array( '"', "'" ), '', $primary ) );
	}

	/**
	 * Sanitizes a privacy policy URL value.
	 *
	 * Accepts http and https URLs only. Returns empty string for invalid or
	 * oversized input.
	 *
	 * @since 0.1.0
	 * @param string $value Raw URL value.
	 * @return string Sanitized URL or empty string.
	 */
	public static function sanitize_privacy_url( string $value ): string {
		$value = trim( wp_unslash( $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( mb_strlen( $value ) > Settings::MAX_PRIVACY_URL_LENGTH ) {
			return '';
		}
		return esc_url_raw( $value, array( 'http', 'https' ) );
	}

	/**
	 * Sanitizes a bare CSS px value (number + "px" unit), with optional bounds.
	 *
	 * Accepts px values only (e.g. "14px", "1.5px"). Returns an empty string
	 * when the format or unit is invalid. When bounds are given, a well-formed
	 * value outside them is clamped to the nearest bound rather than rejected.
	 *
	 * @since 0.9.0
	 * @param string     $value Raw px value.
	 * @param float|null $min   Minimum accepted value, or null for no floor.
	 * @param float|null $max   Maximum accepted value, or null for no ceiling.
	 * @return string Valid CSS px string or empty string.
	 */
	public static function sanitize_px_value( string $value, ?float $min = null, ?float $max = null ): string {
		$value = trim( sanitize_text_field( wp_unslash( $value ) ) );

		if ( ! preg_match( '/^(\d+(?:\.\d+)?)px$/', $value, $matches ) ) {
			return '';
		}

		$number = (float) $matches[1];
		if ( null !== $min && $number < $min ) {
			return $min . 'px';
		}
		if ( null !== $max && $number > $max ) {
			return $max . 'px';
		}

		return $value;
	}

	/**
	 * Sanitizes a CSS font-size value, clamped to the admin-configurable range.
	 *
	 * The admin's onSubmit validator already blocks out-of-range values before
	 * this ever runs — the clamp here is defense-in-depth for direct API
	 * callers, not the primary check.
	 *
	 * @since 0.1.0
	 * @param string $value Raw font-size value.
	 * @return string Valid CSS font-size string or empty string.
	 */
	public static function sanitize_font_size( string $value ): string {
		return self::sanitize_px_value( $value, Settings::MIN_FONT_SIZE_PX, Settings::MAX_FONT_SIZE_PX );
	}

	/**
	 * Clamps a value to an integer within [min, max], falling back to a default
	 * when the input is not numeric.
	 *
	 * @since 0.5.0
	 * @param mixed $value    Raw value.
	 * @param int   $min      Minimum accepted value.
	 * @param int   $max      Maximum accepted value.
	 * @param int   $fallback Fallback used when $value is not numeric.
	 * @return int
	 */
	public static function clamp_int( $value, int $min, int $max, int $fallback ): int {
		$int = is_numeric( $value ) ? (int) $value : $fallback;
		if ( $int < $min ) {
			return $min;
		}
		if ( $int > $max ) {
			return $max;
		}
		return $int;
	}
}
