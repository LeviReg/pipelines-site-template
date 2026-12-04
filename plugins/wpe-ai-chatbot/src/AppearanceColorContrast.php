<?php
/**
 * WCAG contrast calculations for appearance colors.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class AppearanceColorContrast
 */
class AppearanceColorContrast {

	/**
	 * Calculates the WCAG contrast ratio between two six-digit hex colors.
	 *
	 * @since 0.9.0
	 * @param string $first  First hex color.
	 * @param string $second Second hex color.
	 * @return float|null Ratio, or null when either color is invalid.
	 */
	public static function ratio( string $first, string $second ): ?float {
		$first_luminance  = self::luminance( $first );
		$second_luminance = self::luminance( $second );
		if ( null === $first_luminance || null === $second_luminance ) {
			return null;
		}

		$high = max( $first_luminance, $second_luminance );
		$low  = min( $first_luminance, $second_luminance );
		return ( $high + 0.05 ) / ( $low + 0.05 );
	}

	/**
	 * Calculates WCAG relative luminance.
	 *
	 * @since 0.9.0
	 * @param string $hex Six-digit hex color.
	 * @return float|null Luminance, or null for an invalid color.
	 */
	public static function luminance( string $hex ): ?float {
		if ( 1 !== preg_match( '/^#[0-9a-fA-F]{6}$/', $hex ) ) {
			return null;
		}

		$raw   = ltrim( $hex, '#' );
		$red   = self::linearize( hexdec( substr( $raw, 0, 2 ) ) );
		$green = self::linearize( hexdec( substr( $raw, 2, 2 ) ) );
		$blue  = self::linearize( hexdec( substr( $raw, 4, 2 ) ) );
		return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
	}

	/**
	 * Converts an sRGB channel to linear light.
	 *
	 * @param int $channel Channel value from 0 to 255.
	 * @return float
	 */
	private static function linearize( int $channel ): float {
		$value = $channel / 255;
		return $value <= 0.03928
			? $value / 12.92
			: ( ( $value + 0.055 ) / 1.055 ) ** 2.4;
	}
}
