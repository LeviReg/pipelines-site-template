<?php
/**
 * Response projection for Power post-type create and update abilities.
 *
 * A REST POST or PATCH answers with the whole post in `edit` context: content, title
 * and excerpt each in raw and rendered form, every meta and ACF value, and
 * whatever fields other plugins register. Handing that back for every write
 * meant a categories-only change on a long post returned ~74k characters, and
 * a bulk edit across a few dozen posts filled the agent's context until its
 * turns timed out. This class keeps a short summary of the saved post plus the
 * fields the caller sent, as WordPress stored them.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class WriteResultProjection
 *
 * @since 0.22.0
 */
class WriteResultProjection {

	/**
	 * Fields always returned, whatever the caller changed.
	 *
	 * Enough to confirm which post was saved, its resulting status and where
	 * it lives, without any of its body.
	 *
	 * @since 0.22.0
	 *
	 * @var string[]
	 */
	const SUMMARY_FIELDS = array( 'id', 'type', 'status', 'slug', 'link', 'modified' );

	/**
	 * Text fields returned as their stored source only.
	 *
	 * The rendered form is display output the caller cannot write back, so
	 * only `raw` is kept.
	 *
	 * @since 0.22.0
	 *
	 * @var string[]
	 */
	const RAW_TEXT_FIELDS = array( 'title', 'excerpt' );

	/**
	 * Field maps returned only for the keys the caller sent.
	 *
	 * @since 0.22.0
	 *
	 * @var string[]
	 */
	const KEYED_FIELDS = array( 'meta', 'acf' );

	/**
	 * The post body field, never echoed back when it was saved as sent.
	 *
	 * @since 0.22.0
	 */
	const CONTENT_FIELD = 'content';

	/**
	 * The result contract shared by create and update ability descriptions.
	 *
	 * @since 0.22.0
	 *
	 * @param string $id_slug Ability-name slug for the post type.
	 * @return string Translated sentence naming the short summary and the get ability.
	 */
	public static function summary_description( string $id_slug ): string {
		return sprintf(
			/* translators: %s: ability-name slug for the post type */
			__( 'Returns a short summary, not the full record: id, type, status, slug, link and modified, plus each field you sent as WordPress stored it. title and excerpt come back as their raw source; meta and acf only for the keys you sent. content is not echoed back: content.matches_input is true when the stored body equals what you sent, and content.raw is included only when WordPress changed it on save. Use get-%s to read the full record.', 'power' ),
			$id_slug
		);
	}

	/**
	 * Shape a decoded REST write response for return to the model.
	 *
	 * The record is untyped decoded REST data: a post endpoint answers with an
	 * array, but a third-party rest_post_dispatch filter may return anything,
	 * and that is passed through untouched.
	 *
	 * @since 0.22.0
	 *
	 * @param mixed                $record Decoded response from the REST POST or PATCH.
	 * @param array<string, mixed> $input  The ability input that was sent.
	 * @return mixed The projected record, or $record unchanged when it is not a post record.
	 */
	public function shape( $record, array $input ) {
		if ( ! is_array( $record ) ) {
			return $record;
		}

		$shaped = array();

		foreach ( self::SUMMARY_FIELDS as $field ) {
			if ( array_key_exists( $field, $record ) ) {
				$shaped[ $field ] = $record[ $field ];
			}
		}

		foreach ( $input as $field => $sent ) {
			$field = (string) $field;
			if ( array_key_exists( $field, $shaped ) || ! array_key_exists( $field, $record ) ) {
				continue;
			}

			$shaped[ $field ] = $this->stored_value( $field, $record[ $field ], $sent );
		}

		return $shaped;
	}

	/**
	 * The stored value of one field the caller sent, trimmed to what that
	 * write needs to confirm.
	 *
	 * @param string $field  Field name.
	 * @param mixed  $stored Value from the REST response.
	 * @param mixed  $sent   Value from the ability input.
	 * @return mixed
	 */
	private function stored_value( string $field, $stored, $sent ) {
		if ( self::CONTENT_FIELD === $field ) {
			return $this->content_summary( $stored, $sent );
		}

		if ( in_array( $field, self::RAW_TEXT_FIELDS, true ) ) {
			return $this->raw_text( $stored );
		}

		if ( in_array( $field, self::KEYED_FIELDS, true ) && is_array( $stored ) && is_array( $sent ) ) {
			return array_intersect_key( $stored, $sent );
		}

		return $stored;
	}

	/**
	 * Whether the body was stored as sent, with the stored source only when
	 * it was not.
	 *
	 * WordPress can change a body on save (kses for a user without
	 * unfiltered_html, or a content_save_pre filter). The caller already holds
	 * what it sent, so the body is returned only in that case, so the change
	 * is visible.
	 *
	 * @param mixed $stored Response `content` value.
	 * @param mixed $sent   Ability input `content` value.
	 * @return array{matches_input: bool, raw?: string}
	 */
	private function content_summary( $stored, $sent ): array {
		$raw = is_array( $stored ) ? ( $stored['raw'] ?? null ) : null;
		if ( ! is_string( $raw ) ) {
			return array( 'matches_input' => false );
		}

		if ( is_array( $sent ) ) {
			$sent = $sent['raw'] ?? null;
		}

		if ( $raw === $sent ) {
			return array( 'matches_input' => true );
		}

		return array(
			'matches_input' => false,
			'raw'           => $raw,
		);
	}

	/**
	 * The stored source of a raw/rendered text field.
	 *
	 * @param mixed $stored Response value: an array with `raw` and `rendered`, or a plain value.
	 * @return mixed The `raw` string when present, else `rendered`, else the value unchanged.
	 */
	private function raw_text( $stored ) {
		if ( ! is_array( $stored ) ) {
			return $stored;
		}

		if ( array_key_exists( 'raw', $stored ) ) {
			return $stored['raw'];
		}

		return $stored['rendered'] ?? $stored;
	}
}
