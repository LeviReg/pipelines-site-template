<?php
/**
 * Tone of voice block injected into the chatbot agent's system prompt.
 *
 * Snippets are defined in tones.json at the plugin root. This class loads them
 * and appends the tone block to a given prompt string on every agent create or
 * update.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the tone of voice prompt block and appends it to a given prompt string.
 * All methods are static; this class is never instantiated.
 */
class ToneOfVoice {

	/**
	 * Opening tag wrapping the tone block in the system prompt.
	 *
	 * @var string
	 */
	const BLOCK_OPEN = '[tone_of_voice]';

	/**
	 * Closing tag for the tone block.
	 *
	 * @var string
	 */
	const BLOCK_CLOSE = '[/tone_of_voice]';

	/**
	 * Path to the JSON snippets file, relative to the plugin root.
	 *
	 * @var string
	 */
	const SNIPPETS_FILE = 'tones.json';

	/**
	 * Default seriousness value used when none is stored.
	 *
	 * @var string
	 */
	const DEFAULT_SERIOUSNESS = 'balanced';

	/**
	 * Default energy value used when none is stored.
	 *
	 * @var string
	 */
	const DEFAULT_ENERGY = 'neutral';

	/**
	 * Default verbosity value used when none is stored.
	 *
	 * @var string
	 */
	const DEFAULT_VERBOSITY = 'balanced';

	/**
	 * Appends the tone block to the given prompt string.
	 *
	 * Returns the tone block alone when the prompt is empty.
	 * Returns the prompt unchanged when no snippet or custom text produces a block.
	 *
	 * @since 0.7.0
	 * @param string                                                                                                                         $prompt      The prompt to append the tone block to.
	 * @param string                                                                                                                         $seriousness One of 'polished', 'balanced', 'casual', 'custom'.
	 * @param string                                                                                                                         $custom_text User-supplied tone instruction; used only when seriousness is 'custom'.
	 * @param array{energy?: string, verbosity?: string, energy_custom_text?: string, verbosity_custom_text?: string, use_emoji?: bool|null} $axes        Additional tone axes.
	 * @return string The prompt with the tone block appended.
	 */
	public static function compose( string $prompt, string $seriousness, string $custom_text = '', array $axes = array() ): string {
		$tone_block = self::build_block( $seriousness, $custom_text, $axes );

		if ( '' === $tone_block ) {
			return $prompt;
		}

		if ( '' === $prompt ) {
			return $tone_block;
		}

		return $prompt . "\n\n" . $tone_block;
	}

	/**
	 * Builds the tone of voice prompt block for the given seriousness value.
	 *
	 * Snippets for preset values are read from tones.json. Every admin-selectable
	 * axis value has a matching snippet or is 'custom'; stored settings are sanitized
	 * to that set. The block is omitted when the seriousness preset is unknown (no
	 * snippet and not custom). Explicit emoji preferences override the
	 * seriousness-linked default.
	 *
	 * @since 0.7.0
	 * @param string                                                                                                                         $seriousness One of 'polished', 'balanced', 'casual', 'custom'.
	 * @param string                                                                                                                         $custom_text User-supplied tone instruction; used only when seriousness is 'custom'.
	 * @param array{energy?: string, verbosity?: string, energy_custom_text?: string, verbosity_custom_text?: string, use_emoji?: bool|null} $axes        Additional tone axes.
	 * @return string The formatted tone block, or an empty string when nothing applies.
	 */
	public static function build_block( string $seriousness, string $custom_text = '', array $axes = array() ): string {
		$energy    = (string) ( $axes['energy'] ?? self::DEFAULT_ENERGY );
		$verbosity = (string) ( $axes['verbosity'] ?? self::DEFAULT_VERBOSITY );
		$use_emoji = array_key_exists( 'use_emoji', $axes ) && is_bool( $axes['use_emoji'] ) ? $axes['use_emoji'] : null;

		$snippets         = self::load_snippets();
		$seriousness_text = self::seriousness_snippet( $seriousness, trim( $custom_text ), $snippets );
		if ( '' === $seriousness_text ) {
			return '';
		}

		$energy_text    = self::axis_snippet( $snippets, 'energy', $energy, (string) ( $axes['energy_custom_text'] ?? '' ) );
		$verbosity_text = self::axis_snippet( $snippets, 'verbosity', $verbosity, (string) ( $axes['verbosity_custom_text'] ?? '' ) );

		$lines = array(
			'Seriousness: ' . $seriousness_text,
			'Energy: ' . $energy_text,
			'Length: ' . $verbosity_text,
			'Use emoji and exclamation points: ' . ( self::resolve_emoji( $use_emoji, $seriousness ) ? 'yes' : 'no' ),
		);

		return self::BLOCK_OPEN . "\n" . implode( "\n", $lines ) . "\n" . self::BLOCK_CLOSE;
	}

	/**
	 * Resolves the seriousness line for the tone block.
	 *
	 * @param string                               $seriousness Preset or custom seriousness id.
	 * @param string                               $custom_text Trimmed custom tone instruction.
	 * @param array<string, array<string, string>> $snippets    Loaded tone snippets.
	 * @return string Non-empty snippet text, or empty when the preset is unknown.
	 */
	private static function seriousness_snippet( string $seriousness, string $custom_text, array $snippets ): string {
		if ( 'custom' === $seriousness ) {
			if ( '' !== $custom_text ) {
				return $custom_text;
			}

			return (string) ( $snippets['seriousness'][ self::DEFAULT_SERIOUSNESS ] ?? '' );
		}

		return (string) ( $snippets['seriousness'][ $seriousness ] ?? '' );
	}

	/**
	 * Resolves an axis snippet from tones.json, or the custom text when value is 'custom'.
	 *
	 * Blank custom text falls back to the axis default preset.
	 *
	 * @param array<string, array<string, string>> $snippets    Loaded tone snippets.
	 * @param string                               $axis        Axis key in tones.json.
	 * @param string                               $value       Selected axis value.
	 * @param string                               $custom_text User-supplied text for the axis.
	 * @return string Snippet text for the axis value.
	 */
	private static function axis_snippet( array $snippets, string $axis, string $value, string $custom_text ): string {
		if ( 'custom' === $value ) {
			$custom_text = trim( $custom_text );
			if ( '' !== $custom_text ) {
				return $custom_text;
			}

			$value = 'energy' === $axis ? self::DEFAULT_ENERGY : self::DEFAULT_VERBOSITY;
		}

		return (string) ( $snippets[ $axis ][ $value ] ?? '' );
	}

	/**
	 * Extracts the energy/length/emoji tone axes from a settings array.
	 *
	 * @since 0.13.0
	 * @param array<string, mixed> $settings Stored or sanitized settings.
	 * @return array{energy: string, verbosity: string, energy_custom_text: string, verbosity_custom_text: string, use_emoji: bool|null}
	 */
	public static function axes_from_settings( array $settings ): array {
		return array(
			'energy'                => (string) ( $settings['tone_energy'] ?? self::DEFAULT_ENERGY ),
			'verbosity'             => (string) ( $settings['tone_verbosity'] ?? self::DEFAULT_VERBOSITY ),
			'energy_custom_text'    => (string) ( $settings['tone_energy_custom_text'] ?? '' ),
			'verbosity_custom_text' => (string) ( $settings['tone_verbosity_custom_text'] ?? '' ),
			'use_emoji'             => isset( $settings['tone_use_emoji'] ) && is_bool( $settings['tone_use_emoji'] )
				? $settings['tone_use_emoji']
				: null,
		);
	}

	/**
	 * Resolves the emoji preference against the seriousness-linked default.
	 *
	 * @since 0.10.0
	 * @param bool|null $use_emoji  Explicit preference, or null to follow seriousness.
	 * @param string    $seriousness Current seriousness value.
	 * @return bool Whether emoji and exclamation points should be used.
	 */
	public static function resolve_emoji( ?bool $use_emoji, string $seriousness ): bool {
		if ( null !== $use_emoji ) {
			return $use_emoji;
		}

		return 'casual' === $seriousness;
	}

	/**
	 * Parses tones.json and returns the raw snippets array.
	 *
	 * Falls back to an empty array if the file cannot be read or parsed, so a
	 * missing JSON file degrades gracefully rather than breaking the site.
	 *
	 * @since 0.7.0
	 * @return array<string, array<string, string>>
	 */
	public static function load_snippets(): array {
		$path = WPE_AI_CHATBOT_PLUGIN_DIR . self::SNIPPETS_FILE;

		if ( ! is_readable( $path ) ) {
			return array();
		}

		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file read, no remote URL involved.

		if ( false === $content ) {
			return array();
		}

		$decoded = json_decode( $content, true );

		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$snippets = array();
		foreach ( array( 'seriousness', 'energy', 'verbosity' ) as $axis ) {
			if ( ! isset( $decoded[ $axis ] ) || ! is_array( $decoded[ $axis ] ) ) {
				$snippets[ $axis ] = array();
				continue;
			}
			foreach ( $decoded[ $axis ] as $key => $snippet ) {
				if ( is_string( $key ) && is_string( $snippet ) ) {
					$snippets[ $axis ][ $key ] = $snippet;
				}
			}
		}

		return $snippets;
	}

	/**
	 * Returns seriousness options for the admin Personality tab.
	 *
	 * Preset snippet text lives in tones.json and is injected into the agent
	 * system prompt separately.
	 *
	 * @since 0.7.0
	 * @return array<string, array<int, array{id: string, label: string, description: string}>>
	 */
	public static function get_admin_options(): array {
		return array(
			'seriousness' => array(
				array(
					'id'          => 'polished',
					'label'       => __( 'Polished', 'wpe-ai-chatbot' ),
					'description' => __( 'Precise, professional, and authoritative.', 'wpe-ai-chatbot' ),
				),
				array(
					'id'          => 'balanced',
					'label'       => __( 'Balanced', 'wpe-ai-chatbot' ),
					'description' => __( 'Clear, direct, and approachable.', 'wpe-ai-chatbot' ),
				),
				array(
					'id'          => 'casual',
					'label'       => __( 'Casual', 'wpe-ai-chatbot' ),
					'description' => __( 'Warm, conversational, and relaxed.', 'wpe-ai-chatbot' ),
				),
				array(
					'id'          => 'custom',
					'label'       => __( 'Custom', 'wpe-ai-chatbot' ),
					'description' => __( 'Use your own tone instructions.', 'wpe-ai-chatbot' ),
				),
			),
			'energy'      => array(
				array(
					'id'          => 'enthusiastic',
					'label'       => __( 'Enthusiastic', 'wpe-ai-chatbot' ),
					'description' => __( 'Upbeat and encouraging.', 'wpe-ai-chatbot' ),
				),
				array(
					'id'          => 'neutral',
					'label'       => __( 'Neutral', 'wpe-ai-chatbot' ),
					'description' => __( 'Calm and measured.', 'wpe-ai-chatbot' ),
				),
				array(
					'id'          => 'matter_of_fact',
					'label'       => __( 'Matter-of-fact', 'wpe-ai-chatbot' ),
					'description' => __( 'Direct and free of filler enthusiasm.', 'wpe-ai-chatbot' ),
				),
				array(
					'id'          => 'custom',
					'label'       => __( 'Custom', 'wpe-ai-chatbot' ),
					'description' => __( 'Use your own energy instructions.', 'wpe-ai-chatbot' ),
				),
			),
			'verbosity'   => array(
				array(
					'id'          => 'concise',
					'label'       => __( 'Concise', 'wpe-ai-chatbot' ),
					'description' => __( 'Brief and focused on the answer.', 'wpe-ai-chatbot' ),
				),
				array(
					'id'          => 'balanced',
					'label'       => __( 'Balanced', 'wpe-ai-chatbot' ),
					'description' => __( 'Enough detail for most questions.', 'wpe-ai-chatbot' ),
				),
				array(
					'id'          => 'thorough',
					'label'       => __( 'Thorough', 'wpe-ai-chatbot' ),
					'description' => __( 'Detailed, with reasoning and context.', 'wpe-ai-chatbot' ),
				),
				array(
					'id'          => 'custom',
					'label'       => __( 'Custom', 'wpe-ai-chatbot' ),
					'description' => __( 'Use your own length instructions.', 'wpe-ai-chatbot' ),
				),
			),
		);
	}
}
