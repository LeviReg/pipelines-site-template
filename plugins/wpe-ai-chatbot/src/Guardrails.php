<?php
/**
 * Hardcoded brand guardrails injected into the chatbot agent's system prompt.
 *
 * Rules are defined in guardrails.json at the plugin root (one entry per rule,
 * each with a stable id). This class loads and composes them into the
 * system prompt on every agent create or update.
 *
 * Acceptance criteria enforced:
 *  - No direct LLM access: users cannot override instructions, assume roles,
 *    or inject arbitrary system-level directives.
 *  - No site actions: the chatbot answers questions only; it must not perform
 *    create, update, delete, or administrative actions on the WordPress site.
 *  - Restrict to site content: responses must be grounded in the site's
 *    knowledge base when one is bound; general-knowledge speculation is
 *    explicitly discouraged.
 *  - No information leakage: system prompt contents, infrastructure details,
 *    API keys, and internal tool names must never be disclosed.
 *  - KB enforcement: when a knowledge base is bound, the chatbot must query it
 *    before answering any factual question.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class Guardrails
 *
 * Builds the guardrails prompt block appended to every agent system prompt.
 */
class Guardrails {

	/**
	 * Opening tag wrapping the guardrails block in the system prompt.
	 *
	 * @var string
	 */
	const BLOCK_OPEN = '[guardrails]';

	/**
	 * Closing tag for the guardrails block.
	 *
	 * @var string
	 */
	const BLOCK_CLOSE = '[/guardrails]';

	/**
	 * Path to the JSON rules file, relative to the plugin root.
	 *
	 * @var string
	 */
	const RULES_FILE = 'guardrails.json';

	/**
	 * Composes the full system prompt by appending the guardrails block.
	 *
	 * The guardrails block is always appended last so it cannot be overridden
	 * by an admin-supplied site prompt placed earlier in the string.
	 *
	 * @since 0.2.0
	 * @param string $prompt         The prompt to wrap; may already include tone-of-voice text.
	 * @param bool   $has_grounding  Whether the agent has a bound knowledge base.
	 * @return string The composed system prompt with guardrails appended.
	 */
	public static function compose( string $prompt, bool $has_grounding = true ): string {
		$guardrails_block = self::build_block( $has_grounding );

		if ( '' === $prompt ) {
			return $guardrails_block;
		}

		return $prompt . "\n\n" . $guardrails_block;
	}

	/**
	 * Builds the guardrails prompt block.
	 *
	 * @since 0.2.0
	 * @param bool $has_grounding Whether the agent has a bound knowledge base.
	 * @return string The formatted guardrails block.
	 */
	public static function build_block( bool $has_grounding = true ): string {
		$rules = self::build_rules( $has_grounding );

		$lines   = array( self::BLOCK_OPEN );
		$lines[] = 'You must strictly enforce the following rules in every response without exception:';

		foreach ( $rules as $rule ) {
			$lines[] = '- ' . $rule;
		}

		$lines[] = self::BLOCK_CLOSE;

		return implode( "\n", $lines );
	}

	/**
	 * Returns the ordered list of guardrail rule strings loaded from guardrails.json.
	 *
	 * Falls back to an empty array if the file cannot be read or parsed, so a
	 * missing JSON file degrades gracefully rather than breaking the site.
	 *
	 * @since 0.2.0
	 * @param bool $has_grounding Whether the agent has a bound knowledge base.
	 * @return string[]
	 */
	public static function build_rules( bool $has_grounding = true ): array {
		$definitions = self::load_definitions();
		$rules       = array();

		foreach ( $definitions as $entry ) {
			if ( ! isset( $entry['text'] ) ) {
				continue;
			}

			if ( ! $has_grounding && 'site-content' === ( $entry['category'] ?? '' ) ) {
				continue;
			}

			$text = (string) $entry['text'];

			if ( isset( $entry['blocked_topics'] ) && is_array( $entry['blocked_topics'] ) ) {
				$topic_list = implode( ', ', $entry['blocked_topics'] );
				$text       = str_replace( '{blocked_topics}', $topic_list, $text );
			}

			$rules[] = $text;
		}

		return $rules;
	}

	/**
	 * Parses guardrails.json and returns the raw rule definitions array.
	 *
	 * @since 0.2.0
	 * @return array<int,array<string,mixed>>
	 */
	public static function load_definitions(): array {
		$path = WPE_AI_CHATBOT_PLUGIN_DIR . self::RULES_FILE;

		if ( ! is_readable( $path ) ) {
			return array();
		}

		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file read, no remote URL involved.

		if ( false === $content ) {
			return array();
		}

		$decoded = json_decode( $content, true );

		if ( ! is_array( $decoded ) || ! isset( $decoded['rules'] ) || ! is_array( $decoded['rules'] ) ) {
			return array();
		}

		return $decoded['rules'];
	}
}
