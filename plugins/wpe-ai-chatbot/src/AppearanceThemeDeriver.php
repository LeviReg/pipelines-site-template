<?php
/**
 * Derives chatbot branding from the active block theme's global settings/styles.
 *
 * Reads declared design tokens from wp_get_global_settings() and
 * wp_get_global_styles() only — no network calls or model invocation. Scoped
 * to FSE/block themes with theme.json; classic themes fall back to homepage
 * CSS extraction.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class AppearanceThemeDeriver
 *
 * All methods are static; this class is never instantiated.
 */
class AppearanceThemeDeriver {

	/**
	 * Weight used to tint the background toward the text colour when the theme
	 * declares no secondary background.
	 *
	 * Mixing toward the text colour rather than a fixed black or white keeps
	 * the result correct in both directions: it darkens a light theme and
	 * lightens a dark one, because the text colour always contrasts the page.
	 *
	 * @var float
	 */
	private const SECONDARY_BG_MIX = 0.08;

	/**
	 * Weight used to fade the text colour toward the background when the theme
	 * declares no secondary text colour. Leaves the result clearly legible
	 * while visibly quieter than primary text.
	 *
	 * @var float
	 */
	private const SECONDARY_TEXT_MIX = 0.35;

	/**
	 * Derives branding colors and font from the active block theme.
	 *
	 * Returns null when the theme has no usable palette so the caller can fall
	 * back to homepage CSS extraction without emitting an error.
	 *
	 * @since 0.7.0
	 * @return array<string, string>|null Branding map or null when no palette.
	 */
	public static function derive(): ?array {
		$settings = wp_get_global_settings();
		$styles   = wp_get_global_styles();

		$palette = self::build_palette_map( $settings );

		if ( empty( $palette ) ) {
			return null;
		}

		$background  = self::resolve( self::style_color( $styles['color']['background'] ?? null ), $palette );
		$text        = self::resolve( self::style_color( $styles['color']['text'] ?? null ), $palette );
		$accent      = self::resolve_accent( $styles, $palette );
		$font_family = self::extract_font_family( $settings );

		// Both anchors are required for a complete result. Homepage CSS
		// extraction can fill the missing role when either one is unresolved.
		if ( '' === $background || '' === $text ) {
			return null;
		}

		// Most themes style only the page background and text, leaving the
		// secondary roles unset. Deriving them from the two colours we do have
		// beats returning '' and filling only part of the form.
		$secondary_bg = self::resolve_secondary_bg( $styles, $palette );
		if ( '' === $secondary_bg ) {
			$secondary_bg = self::mix( $background, $text, self::SECONDARY_BG_MIX );
		}

		$secondary_text = self::resolve_secondary_text( $styles, $palette );
		if ( '' === $secondary_text ) {
			$secondary_text = self::mix( $text, $background, self::SECONDARY_TEXT_MIX );
		}

		return array(
			'background'           => $background,
			'secondary_background' => $secondary_bg,
			'primary_text'         => $text,
			'secondary_text'       => $secondary_text,
			'accent'               => $accent,
			'icons'                => $text,
			'font_family'          => $font_family,
		);
	}

	/**
	 * Builds a slug-to-hex lookup map from the theme palette.
	 *
	 * @param array<string, mixed> $settings wp_get_global_settings() result.
	 * @return array<string, string> slug => lowercase hex.
	 */
	private static function build_palette_map( array $settings ): array {
		$entries = $settings['color']['palette']['theme'] ?? array();

		if ( ! is_array( $entries ) ) {
			return array();
		}

		$map = array();
		foreach ( $entries as $entry ) {
			if ( ! isset( $entry['slug'], $entry['color'] ) ||
				! is_string( $entry['slug'] ) || ! is_string( $entry['color'] ) ) {
				continue;
			}

			$hex = self::normalize_hex( $entry['color'] );
			if ( '' === $hex ) {
				continue;
			}

			$map[ $entry['slug'] ] = $hex;
		}

		return $map;
	}

	/**
	 * Coerces a global-styles color value to a string.
	 *
	 * WordPress may return an array for gradients from wp_get_global_styles();
	 * casting that to string is an Error on PHP 8.
	 *
	 * @param mixed $value Raw style value.
	 * @return string
	 */
	private static function style_color( $value ): string {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Normalises a hex color to lowercase #rrggbb.
	 *
	 * Expands #rgb shorthand. Returns '' for anything that is not a 3- or
	 * 6-digit hex value (including the invalid 4- and 5-digit lengths that
	 * a `{3,6}` quantifier would have accepted).
	 *
	 * @param string $value Raw color string.
	 * @return string Lowercase #rrggbb or ''.
	 */
	private static function normalize_hex( string $value ): string {
		$value = strtolower( trim( $value ) );

		if ( 1 === preg_match( '/^#[0-9a-f]{6}$/', $value ) ) {
			return $value;
		}

		if ( 1 === preg_match( '/^#[0-9a-f]{3}$/', $value ) ) {
			return '#' . $value[1] . $value[1] . $value[2] . $value[2] . $value[3] . $value[3];
		}

		return '';
	}

	/**
	 * Blends two normalised hex colors, moving $base toward $toward.
	 *
	 * Returns '' when either input is missing: with only one known colour
	 * there is nothing to blend against, and a role is better left unfilled
	 * than filled with a guess.
	 *
	 * @param string $base   Starting #rrggbb colour.
	 * @param string $toward #rrggbb colour to move toward.
	 * @param float  $weight Share of the distance to travel, 0..1.
	 * @return string Blended #rrggbb, or ''.
	 */
	private static function mix( string $base, string $toward, float $weight ): string {
		if ( '' === $base || '' === $toward ) {
			return '';
		}

		$blended = '#';
		for ( $offset = 1; $offset < 7; $offset += 2 ) {
			$from     = (int) hexdec( substr( $base, $offset, 2 ) );
			$to       = (int) hexdec( substr( $toward, $offset, 2 ) );
			$channel  = (int) round( $from + ( $to - $from ) * $weight );
			$blended .= str_pad( dechex( $channel ), 2, '0', STR_PAD_LEFT );
		}

		return $blended;
	}

	/**
	 * Resolves a color value to a lowercase hex string.
	 *
	 * Handles direct hex (#rrggbb / #rgb), CSS-var syntax
	 * (var(--wp--preset--color--{slug})), and WP internal var syntax
	 * (var:preset|color|{slug}). Returns '' when unresolvable.
	 *
	 * @param string                $value   Raw color value from global styles.
	 * @param array<string, string> $palette slug => hex map.
	 * @return string Resolved hex or ''.
	 */
	private static function resolve( string $value, array $palette ): string {
		$value = trim( $value );

		if ( '' === $value || 'inherit' === $value ) {
			return '';
		}

		$hex = self::normalize_hex( $value );
		if ( '' !== $hex ) {
			return $hex;
		}

		if ( preg_match( '/var\(--wp--preset--color--([a-z0-9_-]+)\)/i', $value, $matches ) ) {
			return $palette[ $matches[1] ] ?? '';
		}

		if ( preg_match( '/^var:preset\|color\|([a-z0-9_-]+)$/i', $value, $matches ) ) {
			return $palette[ $matches[1] ] ?? '';
		}

		return '';
	}

	/**
	 * Resolves the accent color from link or button element styles.
	 *
	 * @param array<string, mixed>  $styles  wp_get_global_styles() result.
	 * @param array<string, string> $palette slug => hex map.
	 * @return string Resolved hex or ''.
	 */
	private static function resolve_accent( array $styles, array $palette ): string {
		$link = self::resolve(
			self::style_color( $styles['elements']['link']['color']['text'] ?? null ),
			$palette
		);
		if ( '' !== $link ) {
			return $link;
		}

		return self::resolve(
			self::style_color( $styles['elements']['button']['color']['background'] ?? null ),
			$palette
		);
	}

	/**
	 * Resolves a secondary background from block-level styles.
	 *
	 * Checks core/group and core/column block backgrounds; returns '' when
	 * neither declares one.
	 *
	 * @param array<string, mixed>  $styles  wp_get_global_styles() result.
	 * @param array<string, string> $palette slug => hex map.
	 * @return string Resolved hex or ''.
	 */
	private static function resolve_secondary_bg( array $styles, array $palette ): string {
		$candidates = array(
			$styles['blocks']['core/group']['color']['background'] ?? '',
			$styles['blocks']['core/column']['color']['background'] ?? '',
			$styles['blocks']['core/columns']['color']['background'] ?? '',
		);

		foreach ( $candidates as $candidate ) {
			$resolved = self::resolve( self::style_color( $candidate ), $palette );
			if ( '' !== $resolved ) {
				return $resolved;
			}
		}

		return '';
	}

	/**
	 * Resolves a secondary text color from caption or heading element styles.
	 *
	 * @param array<string, mixed>  $styles  wp_get_global_styles() result.
	 * @param array<string, string> $palette slug => hex map.
	 * @return string Resolved hex or ''.
	 */
	private static function resolve_secondary_text( array $styles, array $palette ): string {
		$candidates = array(
			$styles['elements']['caption']['color']['text'] ?? '',
			$styles['elements']['h6']['color']['text'] ?? '',
		);

		foreach ( $candidates as $candidate ) {
			$resolved = self::resolve( self::style_color( $candidate ), $palette );
			if ( '' !== $resolved ) {
				return $resolved;
			}
		}

		return '';
	}

	/**
	 * Extracts the first declared theme font-family string.
	 *
	 * @param array<string, mixed> $settings wp_get_global_settings() result.
	 * @return string CSS font-family value or ''.
	 */
	private static function extract_font_family( array $settings ): string {
		$families = $settings['typography']['fontFamilies']['theme'] ?? array();

		if ( ! is_array( $families ) || empty( $families ) ) {
			return '';
		}

		$first = $families[0];

		return ( isset( $first['fontFamily'] ) && is_string( $first['fontFamily'] ) )
			? $first['fontFamily']
			: '';
	}
}
