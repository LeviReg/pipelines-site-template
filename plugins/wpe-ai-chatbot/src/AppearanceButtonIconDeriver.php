<?php
/**
 * Derives an accessible button icon color from a suggested palette.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class AppearanceButtonIconDeriver
 */
class AppearanceButtonIconDeriver {

	/**
	 * Minimum WCAG contrast for non-text controls.
	 *
	 * @var float
	 */
	const MIN_CONTRAST = 3.0;

	/**
	 * Existing palette roles eligible for the button icon.
	 *
	 * @var string[]
	 */
	const CANDIDATE_ROLES = array(
		'primary_text',
		'background',
		'secondary_text',
		'secondary_background',
		'icons',
	);

	/**
	 * Selects the palette color with the strongest contrast against accent.
	 *
	 * Returns an empty string when the accent is invalid or no existing color
	 * reaches the non-text contrast threshold.
	 *
	 * @since 0.9.0
	 * @param array<string, string> $palette Suggested branding colors.
	 * @return string Six-digit hex color or empty string.
	 */
	public static function derive( array $palette ): string {
		$accent        = $palette['accent'] ?? '';
		$best          = '';
		$highest_ratio = 0.0;

		foreach ( self::CANDIDATE_ROLES as $role ) {
			$candidate = $palette[ $role ] ?? '';
			$ratio     = AppearanceColorContrast::ratio( $candidate, $accent );
			if ( null !== $ratio && $ratio > $highest_ratio ) {
				$best          = strtolower( $candidate );
				$highest_ratio = $ratio;
			}
		}

		return $highest_ratio >= self::MIN_CONTRAST ? $best : '';
	}
}
