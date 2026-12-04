<?php
/**
 * Resolves an observed appearance palette for a requested color mode.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class AppearancePaletteResolver
 *
 * Reuses observed palettes when they match the requested mode and asks the
 * gateway for a synthetic counterpart otherwise.
 */
class AppearancePaletteResolver {

	/**
	 * Supported target color modes.
	 *
	 * @var string[]
	 */
	const COLOR_MODES = array( 'light', 'dark' );

	/**
	 * Relative luminance above which an unpaired background is treated as light.
	 *
	 * This is the black/white contrast crossover, not an arbitrary midpoint.
	 *
	 * @var float
	 */
	const LIGHT_BACKGROUND_THRESHOLD = 0.179;

	/**
	 * WCAG non-text minimum between the launcher (accent) and the host page.
	 *
	 * @var float
	 */
	const HOST_LAUNCHER_CONTRAST = 3.0;

	/**
	 * Number of mix steps tried when nudging a generated accent toward black or white.
	 *
	 * Each step moves a channel by at most one unit, so every representable
	 * shade is tried; coarser steps can jump over a narrow valid window.
	 *
	 * @var int
	 */
	const ACCENT_NUDGE_STEPS = 255;

	/**
	 * Number of mix steps tried when pushing chat surfaces toward black or white.
	 *
	 * Coarse is safe: moving surfaces further only widens the accent window,
	 * and the last step reaches the extreme.
	 *
	 * @var int
	 */
	const SURFACE_NUDGE_STEPS = 20;

	/**
	 * Resolves a palette for the requested mode.
	 *
	 * @since 0.9.0
	 * @param array<string, string>        $palette     Observed, role-assigned palette.
	 * @param string                       $target_mode Requested light or dark mode.
	 * @param GatewayCompletionClient|null $client      Gateway client, or null when unavailable.
	 * @return array{branding: array<string, string>, generated: bool}|WP_Error
	 */
	public static function resolve( array $palette, string $target_mode, ?GatewayCompletionClient $client ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		if ( ! in_array( $target_mode, self::COLOR_MODES, true ) ) {
			return self::malformed_error();
		}

		$palette     = self::normalize_palette( $palette );
		$source_mode = self::classify( $palette );
		if ( is_wp_error( $source_mode ) ) {
			return $source_mode;
		}

		if ( $source_mode === $target_mode && self::passes_contrast( $palette ) ) {
			return array(
				'branding'  => $palette,
				'generated' => false,
			);
		}

		if ( null === $client ) {
			return new WP_Error(
				'gateway_error',
				__( 'The AI gateway is not configured.', 'wpe-ai-chatbot' ),
				array( 'status' => 502 )
			);
		}

		$generated = self::generate_variant( $palette, $target_mode, $client );
		if ( is_wp_error( $generated ) ) {
			return $generated;
		}

		return array(
			'branding'  => $generated,
			'generated' => true,
		);
	}

	/**
	 * Classifies a palette from its background and primary text luminance.
	 *
	 * @param array<string, string> $palette Palette to classify.
	 * @return string|WP_Error Light/dark mode or validation error.
	 */
	private static function classify( array $palette ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$background = self::normalize_hex( $palette['background'] ?? '' );
		$text       = self::normalize_hex( $palette['primary_text'] ?? '' );

		if ( null === $background ) {
			return self::malformed_error();
		}

		$background_luminance = AppearanceColorContrast::luminance( $background );
		if ( null === $background_luminance ) {
			return self::malformed_error();
		}
		if ( null === $text ) {
			return $background_luminance > self::LIGHT_BACKGROUND_THRESHOLD ? 'light' : 'dark';
		}

		$text_luminance = AppearanceColorContrast::luminance( $text );
		if ( null === $text_luminance ) {
			return self::malformed_error();
		}
		if ( $background_luminance === $text_luminance ) {
			return $background_luminance > self::LIGHT_BACKGROUND_THRESHOLD ? 'light' : 'dark';
		}

		return $background_luminance > $text_luminance ? 'light' : 'dark';
	}

	/**
	 * Generates and validates the opposite-mode palette.
	 *
	 * @param array<string, string>   $palette     Source palette.
	 * @param string                  $target_mode Requested mode.
	 * @param GatewayCompletionClient $client      Gateway completion client.
	 * @return array<string, string>|WP_Error
	 */
	private static function generate_variant( array $palette, string $target_mode, GatewayCompletionClient $client ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$body = $client->complete( self::build_payload( $palette, $target_mode ) );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return self::parse_and_validate( $body, $palette, $target_mode );
	}

	/**
	 * Builds the synthetic palette request.
	 *
	 * @param array<string, string> $palette     Source palette.
	 * @param string                $target_mode Requested mode.
	 * @return array<string, mixed>
	 */
	private static function build_payload( array $palette, string $target_mode ): array {
		$properties = array();
		foreach ( AppearanceLlmDeriver::COLOR_ROLES as $role ) {
			$properties[ $role ] = array( 'type' => 'string' );
		}

		return array(
			'model'           => SettingsSuggest::SUGGESTION_MODEL,
			'messages'        => array(
				array(
					'role'    => 'user',
					'content' => self::build_prompt( $palette, $target_mode ),
				),
			),
			'response_format' => array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => 'chatbot_appearance_palette_variant',
					'strict' => true,
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => AppearanceLlmDeriver::COLOR_ROLES,
						'properties'           => $properties,
					),
				),
			),
		);
	}

	/**
	 * Builds the palette-generation prompt.
	 *
	 * @param array<string, string> $palette     Source palette.
	 * @param string                $target_mode Requested mode.
	 * @return string
	 */
	private static function build_prompt( array $palette, string $target_mode ): string {
		$source = array();
		foreach ( AppearanceLlmDeriver::COLOR_ROLES as $role ) {
			$source[ $role ] = $palette[ $role ] ?? '';
		}

		return sprintf(
			/* translators: 1: target color mode, 2: JSON source palette, 3: source background hex */
			__(
				"Generate a %1\$s-mode variant of this chatbot color palette: %2\$s\n\nReturn every role as a six-digit hex color. Preserve the source brand character and accent hue, but do not return an identical palette. Ensure primary_text contrasts with background at 4.5:1, secondary_text with secondary_background at 4.5:1, accent with both backgrounds at 4.5:1, and icons with both backgrounds at 3:1. The accent also fills the chat launcher on the website page, so it must contrast with the source background %3\$s at 3:1. Do not return fonts or extra fields.",
				'wpe-ai-chatbot'
			),
			$target_mode,
			(string) wp_json_encode( $source ),
			$source['background']
		);
	}

	/**
	 * Parses and validates a generated palette.
	 *
	 * @param array<string, mixed>  $body        Gateway completion body.
	 * @param array<string, string> $source      Source palette.
	 * @param string                $target_mode Requested mode.
	 * @return array<string, string>|WP_Error
	 */
	private static function parse_and_validate( array $body, array $source, string $target_mode ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$content = $body['choices'][0]['message']['content'] ?? null;
		if ( ! is_string( $content ) ) {
			return self::malformed_error();
		}

		$decoded = json_decode( $content, true );
		if ( ! is_array( $decoded ) ) {
			return self::malformed_error();
		}

		$branding = array();
		foreach ( AppearanceLlmDeriver::COLOR_ROLES as $role ) {
			$value = $decoded[ $role ] ?? null;
			if ( ! is_string( $value ) || ! preg_match( '/^#[0-9a-fA-F]{6}$/', $value ) ) {
				return self::malformed_error();
			}
			$branding[ $role ] = strtolower( $value );
		}

		if ( self::same_palette( $branding, $source ) || ! self::passes_contrast( $branding ) ) {
			return self::malformed_error();
		}

		$generated_mode = self::classify( $branding );
		if ( is_wp_error( $generated_mode ) || $generated_mode !== $target_mode ) {
			return self::malformed_error();
		}

		// The observed background is the host page the launcher floats over.
		$branding = self::fit_palette_to_host( $branding, (string) $source['background'], $target_mode );

		$branding['font_family'] = '';
		return $branding;
	}

	/**
	 * Adjusts a generated palette so its accent contrasts the host page.
	 *
	 * When no accent shade fits between the chat surfaces and the host page,
	 * the surfaces move toward the mode's extreme (black for dark, white for
	 * light), which only raises their contrast with text, until one does. Some
	 * mid-tone pages admit no fit at all; those keep the original surfaces and
	 * the accent closest to the host target rather than failing the suggestion.
	 *
	 * @param array<string, string> $branding    Generated palette.
	 * @param string                $host        Host page background.
	 * @param string                $target_mode Requested mode.
	 * @return array<string, string>
	 */
	private static function fit_palette_to_host( array $branding, string $host, string $target_mode ): array {
		$extreme = 'dark' === $target_mode ? '#000000' : '#ffffff';

		for ( $step = 0; $step <= self::SURFACE_NUDGE_STEPS; $step++ ) {
			$weight                            = $step / self::SURFACE_NUDGE_STEPS;
			$candidate                         = $branding;
			$candidate['background']           = self::mix( $branding['background'], $extreme, $weight );
			$candidate['secondary_background'] = self::mix( $branding['secondary_background'], $extreme, $weight );

			$accent = self::fit_accent_to_host( $candidate, $host );
			if ( null === $accent ) {
				continue;
			}
			$candidate['accent'] = $accent;
			if ( self::passes_contrast( $candidate ) ) {
				return $candidate;
			}
		}

		$branding['accent'] = self::closest_accent_to_host( $branding, $host );
		return $branding;
	}

	/**
	 * Returns an accent that contrasts the host page and both chat surfaces.
	 *
	 * Keeps the generated accent when it already fits; otherwise mixes it toward
	 * black or white by the smallest step that satisfies every constraint.
	 *
	 * @param array<string, string> $branding Generated palette.
	 * @param string                $host     Host page background.
	 * @return string|null Accent hex, or null when no shade fits.
	 */
	private static function fit_accent_to_host( array $branding, string $host ): ?string {
		foreach ( self::accent_candidates( $branding['accent'] ) as $candidate ) {
			if ( self::accent_fits( $candidate, $branding, $host, self::HOST_LAUNCHER_CONTRAST ) ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Returns the accent shade with the most host contrast that still keeps
	 * full contrast with both chat surfaces.
	 *
	 * @param array<string, string> $branding Validated palette.
	 * @param string                $host     Host page background.
	 * @return string Accent hex; the generated accent when no shade improves on it.
	 */
	private static function closest_accent_to_host( array $branding, string $host ): string {
		$best       = $branding['accent'];
		$best_ratio = (float) AppearanceColorContrast::ratio( $best, $host );

		foreach ( self::accent_candidates( $best ) as $candidate ) {
			$ratio = (float) AppearanceColorContrast::ratio( $candidate, $host );
			if ( $ratio > $best_ratio && self::accent_fits( $candidate, $branding, $host, 0.0 ) ) {
				$best       = $candidate;
				$best_ratio = $ratio;
			}
		}
		return $best;
	}

	/**
	 * Lists the accent followed by its shades toward black and white, nearest first.
	 *
	 * @param string $accent Generated accent hex.
	 * @return string[]
	 */
	private static function accent_candidates( string $accent ): array {
		$candidates = array( $accent );
		for ( $step = 1; $step <= self::ACCENT_NUDGE_STEPS; $step++ ) {
			$weight       = $step / self::ACCENT_NUDGE_STEPS;
			$candidates[] = self::mix( $accent, '#000000', $weight );
			$candidates[] = self::mix( $accent, '#ffffff', $weight );
		}
		return $candidates;
	}

	/**
	 * Checks an accent against the host page and both chat surfaces.
	 *
	 * @param string                $accent   Candidate accent hex.
	 * @param array<string, string> $branding Generated palette.
	 * @param string                $host     Host page background.
	 * @param float                 $host_min Minimum contrast against the host page.
	 * @return bool
	 */
	private static function accent_fits( string $accent, array $branding, string $host, float $host_min ): bool {
		$checks = array(
			array( $branding['background'], 4.5 ),
			array( $branding['secondary_background'], 4.5 ),
			array( $host, $host_min ),
		);

		foreach ( $checks as $check ) {
			$ratio = AppearanceColorContrast::ratio( $accent, $check[0] );
			if ( null === $ratio || $ratio < $check[1] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Blends two six-digit hex colors, moving $base toward $toward.
	 *
	 * @param string $base   Starting #rrggbb color.
	 * @param string $toward #rrggbb color to move toward.
	 * @param float  $weight Share of the distance to travel, 0..1.
	 * @return string
	 */
	private static function mix( string $base, string $toward, float $weight ): string {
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
	 * Checks whether every generated role matches the source.
	 *
	 * @param array<string, string> $branding Generated palette.
	 * @param array<string, string> $source   Source palette.
	 * @return bool
	 */
	private static function same_palette( array $branding, array $source ): bool {
		foreach ( AppearanceLlmDeriver::COLOR_ROLES as $role ) {
			if ( strtolower( $source[ $role ] ?? '' ) !== $branding[ $role ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validates the contrast relationships used by the chatbot UI.
	 *
	 * @param array<string, string> $palette Generated palette.
	 * @return bool
	 */
	private static function passes_contrast( array $palette ): bool {
		$checks = array(
			array( 'primary_text', 'background', 4.5 ),
			array( 'secondary_text', 'secondary_background', 4.5 ),
			array( 'accent', 'background', 4.5 ),
			array( 'accent', 'secondary_background', 4.5 ),
			array( 'icons', 'background', 3.0 ),
			array( 'icons', 'secondary_background', 3.0 ),
		);

		foreach ( $checks as $check ) {
			$ratio = AppearanceColorContrast::ratio( $palette[ $check[0] ], $palette[ $check[1] ] );
			if ( null === $ratio || $ratio < $check[2] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Expands shorthand hex on color roles before classification and contrast.
	 *
	 * Values that are not 3- or 6-digit hex stay as given, so an incomplete
	 * palette still fails contrast and falls through to generation.
	 *
	 * @param array<string, string> $palette Observed palette.
	 * @return array<string, string>
	 */
	private static function normalize_palette( array $palette ): array {
		foreach ( AppearanceLlmDeriver::COLOR_ROLES as $role ) {
			$value = $palette[ $role ] ?? null;
			if ( ! is_string( $value ) ) {
				continue;
			}
			$normalized = self::normalize_hex( $value );
			if ( null !== $normalized ) {
				$palette[ $role ] = $normalized;
			}
		}
		return $palette;
	}

	/**
	 * Normalizes a three- or six-digit hex value.
	 *
	 * @param string $hex Raw hex color.
	 * @return string|null
	 */
	private static function normalize_hex( string $hex ): ?string {
		if ( preg_match( '/^#([0-9a-fA-F]{6})$/', $hex, $matches ) ) {
			return '#' . strtolower( $matches[1] );
		}
		if ( preg_match( '/^#([0-9a-fA-F]{3})$/', $hex, $matches ) ) {
			$raw = strtolower( $matches[1] );
			return '#' . $raw[0] . $raw[0] . $raw[1] . $raw[1] . $raw[2] . $raw[2];
		}
		return null;
	}

	/**
	 * Returns the standard generated-palette validation error.
	 *
	 * @return WP_Error
	 */
	private static function malformed_error(): WP_Error {
		return new WP_Error(
			'malformed_suggestion_response',
			__( 'The AI gateway returned an invalid appearance palette.', 'wpe-ai-chatbot' ),
			array( 'status' => 502 )
		);
	}
}
