<?php
/**
 * Approved literal replacement across explicit post IDs.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;

/**
 * Class ReplaceContent
 *
 * @since 0.21.0
 */
class ReplaceContent extends AbstractAbility {

	/**
	 * Fully-qualified ability ID.
	 *
	 * @since 0.21.0
	 *
	 * @var string
	 */
	const ABILITY_ID = 'wp-engine-ai/replace-content';

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.21.0
	 */
	public function is_enabled(): bool {
		return Enable::replace_content();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.21.0
	 */
	public function category(): string {
		return 'wordpress-content';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.21.0
	 */
	public function audience(): Audience {
		return Audience::site();
	}

	/**
	 * Register the destructive bulk replacement tool.
	 *
	 * @since 0.21.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'replace-content',
			array(
				'label'               => __( 'Bulk replace text in post content and excerpts', 'power' ),
				'description'         => sprintf(
					/* translators: 1: maximum post IDs per call, 2: batch time budget in seconds */
					__( 'Bulk/batch replace a literal string in the stored content or excerpts of many posts or pages on this live WordPress site, in one approval. Prefer this tool over repeated get-<type>/update-<type> calls for the same text replacement. Send explicit approved ids, up to %1$d entries per call, any mix of public REST post types. fields defaults to ["content"]; explicitly send ["excerpt"] for stored excerpts only or ["content","excerpt"] for both. A changed field the endpoint does not accept fails that post with unknown_fields before any selected field is saved. Core pages expose writable REST excerpts even without editor excerpt support; custom types must expose the selected field through their endpoint. Generated display excerpts are not replacement targets. Meta, custom fields and ACF replacements are not supported. To find targets with search-content, use the same fields and case_sensitive true; collect all pages, deduplicate post_id values, and split approved IDs into batches. Replacement is case-sensitive and non-overlapping: every exact occurrence of find in the selected fields is replaced. find must not be empty; replace may be empty to delete it. Unselected fields, absent matches and identical replacements are unchanged and not written. Fresh stored text is read at execution, but there is no snapshot or atomic conflict guard: text may change after search or during execution. Each id is changed, unchanged or failed independently, without rollback. The batch checks a %2$d-second cooperative budget before starting each post. After expiry or a caught unexpected site error, remaining IDs are failed with reason not_attempted; completed outcomes are preserved. Submit only those unattempted IDs in a new approved call, never replay the whole batch. A started post normally finishes its write; a blocking save hook or shorter host/gateway timeout can still prevent a result. A failed result with partial true may already have saved text, including when a PATCH returns an error. Inspect current state before retrying: content/excerpt differences are not verified because WordPress save filters may alter them. Inspect all results; diagnostics may be truncated, but all IDs and outcomes remain. Do not blindly retry changed or partial IDs: replacement is not necessarily idempotent. Requires an editable supported post type; WordPress re-checks edit_post and REST permissions per post. No post bodies or excerpts are returned. Use manage-posts for status, categories and tags.', 'power' ),
					PostBatchInput::MAX_IDS,
					PostBatch::MAX_RUN_SECONDS
				),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'ids', 'find', 'replace' ),
					'additionalProperties' => false,
					'properties'           => array(
						'ids'     => PostBatchInput::ids_schema(),
						'find'    => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => __( 'Non-empty literal UTF-8 text to find in the selected stored post fields. Exact case and whitespace are preserved; %, _ and backslashes are literal, not wildcards or regex.', 'power' ),
						),
						'replace' => array(
							'type'        => 'string',
							'description' => __( 'Literal UTF-8 replacement text. An empty string deletes find.', 'power' ),
						),
						'fields'  => array(
							'type'        => 'array',
							'default'     => array( 'content' ),
							'minItems'    => 1,
							'maxItems'    => 2,
							'uniqueItems' => true,
							'items'       => array(
								'type' => 'string',
								'enum' => array( 'content', 'excerpt' ),
							),
							'description' => __( 'Stored fields to replace in: content, excerpt, or both. Defaults to content only. Excerpts must be explicitly selected; generated excerpts, meta, custom fields and ACF are never replaced.', 'power' ),
						),
					),
				),
				'output_schema'       => PostBatchResult::schema(),
				'execute_callback'    => array( $this, 'replace_content' ),
				'permission_callback' => array( $this, 'can_replace_content' ),
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Require an editable supported post type; writes recheck each ID.
	 *
	 * @since 0.21.0
	 *
	 * @return bool
	 */
	public function can_replace_content(): bool {
		return PostTypes::can_edit_any();
	}

	/**
	 * Apply approved literal replacement to explicit targets.
	 *
	 * @since 0.21.0
	 *
	 * @param mixed $input Untrusted ability input, validated by PostBatchInput.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function replace_content( $input ) {
		return ( new PostBatch() )->apply( $input, 'replace' );
	}
}
