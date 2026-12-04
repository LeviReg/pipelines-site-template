<?php
/**
 * Assigns branding color roles via LLM from CSS-extracted candidates.
 *
 * Receives the candidate list from HomepageCssExtractor and asks the AI
 * gateway to build a coherent palette anchored in the site's observed colors.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class AppearanceLlmDeriver
 *
 * All methods are static; this class is never instantiated.
 */
class AppearanceLlmDeriver {

	/**
	 * Branding color role keys the LLM must assign.
	 *
	 * @var string[]
	 */
	const COLOR_ROLES = array(
		'background',
		'secondary_background',
		'primary_text',
		'secondary_text',
		'accent',
		'icons',
	);

	/**
	 * Assigns branding color roles from the extracted candidates via LLM.
	 *
	 * The model prefers observed colors but may generate additional six-digit
	 * hex values when the candidates cannot fill every role coherently. Returns
	 * WP_Error on gateway failure or a malformed completion response.
	 *
	 * @since 0.9.0
	 * @param array{colors: string[], fonts: string[]} $candidates Extracted candidates.
	 * @param GatewayCompletionClient                  $client     Gateway completion client.
	 * @return array<string, string>|WP_Error Sanitized branding map or WP_Error.
	 */
	public static function derive( array $candidates, GatewayCompletionClient $client ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$colors = $candidates['colors'];
		$fonts  = $candidates['fonts'];

		if ( empty( $colors ) ) {
			return new WP_Error(
				'no_visual_data_found',
				__( 'No visual data could be extracted from this site. Add a site title, use a block theme with a colour palette, or ensure the homepage is publicly accessible.', 'wpe-ai-chatbot' ),
				array( 'status' => 422 )
			);
		}

		$body = $client->complete( self::build_payload( $colors, $fonts ) );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return self::parse_and_validate( $body, $fonts );
	}

	/**
	 * Builds the chat completions request payload.
	 *
	 * @param string[] $colors Candidate hex colors.
	 * @param string[] $fonts  Candidate font families.
	 * @return array<string, mixed>
	 */
	private static function build_payload( array $colors, array $fonts ): array {
		return array(
			'model'           => SettingsSuggest::SUGGESTION_MODEL,
			'messages'        => array(
				array(
					'role'    => 'user',
					'content' => self::build_prompt( $colors, $fonts ),
				),
			),
			'response_format' => array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => 'chatbot_appearance_suggestion',
					'strict' => true,
					'schema' => self::build_schema( $fonts ),
				),
			),
		);
	}

	/**
	 * Builds the JSON schema for generated colors and observed fonts.
	 *
	 * @param string[] $fonts  Candidate font families.
	 * @return array<string, mixed>
	 */
	private static function build_schema( array $fonts ): array {
		$color_property = array(
			'type' => 'string',
		);

		$properties = array();
		foreach ( self::COLOR_ROLES as $role ) {
			$properties[ $role ] = $color_property;
		}

		$font_enum                 = array_values( array_unique( array_merge( array( '' ), $fonts ) ) );
		$properties['font_family'] = array(
			'type' => 'string',
			'enum' => $font_enum,
		);

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array_merge( self::COLOR_ROLES, array( 'font_family' ) ),
			'properties'           => $properties,
		);
	}

	/**
	 * Builds the user prompt instructing the LLM to assign color roles.
	 *
	 * @param string[] $colors Candidate hex colors.
	 * @param string[] $fonts  Candidate font families.
	 * @return string
	 */
	private static function build_prompt( array $colors, array $fonts ): string {
		$color_list = implode( ', ', $colors );
		$font_list  = ! empty( $fonts ) ? implode( ', ', $fonts ) : 'none';

		return sprintf(
			/* translators: 1: comma-separated hex colors, 2: comma-separated font names */
			__(
				"You are creating a chatbot widget color scheme anchored in colors observed on a website.\n\nObserved colors: %1\$s\nObserved fonts: %2\$s\n\nPrefer the observed colors when they fit each role. You may create additional colors when needed for a coherent, accessible palette. Return every color as a six-digit hex value. For font_family, use one of the observed fonts or leave it empty if none suit the role.",
				'wpe-ai-chatbot'
			),
			$color_list,
			$font_list
		);
	}

	/**
	 * Parses the completion body and validates returned colors and font family.
	 *
	 * Returns WP_Error with code malformed_suggestion_response when the body
	 * cannot be parsed or a returned color is not a six-digit hex value.
	 * A font_family not in the observed list is silently cleared rather than
	 * rejected, since a hallucinated font is less harmful than a broken palette.
	 *
	 * @param array<string, mixed> $body   Decoded gateway response body.
	 * @param string[]             $fonts  Observed font families.
	 * @return array<string, string>|WP_Error
	 */
	private static function parse_and_validate( array $body, array $fonts ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$content = $body['choices'][0]['message']['content'] ?? null;

		if ( ! is_string( $content ) ) {
			return self::malformed_error();
		}

		$decoded = json_decode( $content, true );

		if ( ! is_array( $decoded ) ) {
			return self::malformed_error();
		}

		$branding    = array();
		$allowed_hex = '/^#[0-9a-fA-F]{6}$/';

		foreach ( self::COLOR_ROLES as $role ) {
			$value = $decoded[ $role ] ?? null;

			if ( ! is_string( $value ) || ! preg_match( $allowed_hex, $value ) ) {
				return self::malformed_error();
			}

			$branding[ $role ] = FieldSanitizer::sanitize_hex_color( $value );
		}

		$raw_font = isset( $decoded['font_family'] ) && is_string( $decoded['font_family'] )
			? $decoded['font_family']
			: '';

		// Clear the font if it does not match any observed candidate — the
		// model is constrained to pick from the list; a mismatch is a hallucination.
		// An empty candidate list also clears: there is nothing valid to pick.
		if ( '' !== $raw_font ) {
			$font_lower_set = array_flip( array_map( 'strtolower', $fonts ) );
			if ( ! isset( $font_lower_set[ strtolower( $raw_font ) ] ) ) {
				$raw_font = '';
			}
		}

		$branding['font_family'] = FieldSanitizer::sanitize_font_family( $raw_font );

		return $branding;
	}

	/**
	 * Returns the standard malformed-response WP_Error.
	 *
	 * @return WP_Error
	 */
	private static function malformed_error(): WP_Error {
		return new WP_Error(
			'malformed_suggestion_response',
			__( 'The AI gateway returned an unexpected appearance suggestion.', 'wpe-ai-chatbot' ),
			array( 'status' => 502 )
		);
	}
}
