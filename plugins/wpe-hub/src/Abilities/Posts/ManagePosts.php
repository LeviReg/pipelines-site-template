<?php
/**
 * One gated write that applies the same change to many posts.
 *
 * Search returns ids. This ability applies the same approved
 * status/category/tag patch to up to 50 ids. The result is a tally.
 * It does not return post bodies.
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
 * Class ManagePosts
 *
 * @since 0.21.0
 */
class ManagePosts extends AbstractAbility {

	/**
	 * Fully-qualified ability id.
	 *
	 * @since 0.21.0
	 *
	 * @var string
	 */
	const ABILITY_ID = 'wp-engine-ai/manage-posts';

	/**
	 * Most posts one call may act on.
	 *
	 * One approval covers every id, so the cap is what a person can review
	 * in that prompt and how many REST writes one tool call may make.
	 *
	 * @since 0.21.0
	 *
	 * @var int
	 */
	const MAX_IDS = PostBatchInput::MAX_IDS;

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.21.0
	 */
	public function is_enabled(): bool {
		return Enable::manage_posts();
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
	 * Register the batch write.
	 *
	 * @since 0.21.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'manage-posts',
			array(
				'label'               => __( 'Bulk update post status, categories and tags', 'power' ),
				'description'         => sprintf(
					/* translators: 1: maximum post IDs per call, 2: maximum term IDs per field, 3: batch time budget in seconds */
					__( 'Bulk/batch update the same status, categories or tags across many posts or pages on this live WordPress site, in one approval. Prefer this tool over repeated get-<type>/update-<type> calls for the same supported change across multiple IDs. Send explicit approved ids, up to %1$d entries per call, any mix of public REST post types. Send at least one of status, categories, tags, tags_add or tags_remove. categories and tags replace complete sets. To add the same tags across posts with different existing tags, use tags_add: existing unrelated tags are preserved, with no need to read and reconstruct each post tag list. tags_remove removes only the specified tags. Both delta fields may be combined, but cannot overlap or be combined with tags. All tag inputs are existing positive integer IDs, from read-terms. Each term list accepts at most %2$d entries before deduplication. Larger tag additions/removals may be split into separate calls, but never split full-set category/tag replacements: each call replaces the complete set. Adding an existing tag, removing an absent tag and already-matching values are unchanged without writes. For literal content or excerpt replacement use replace-content. Each id is changed, unchanged or failed independently, without rollback. The batch checks a %3$d-second cooperative budget before starting each post. After expiry or a caught unexpected site error, remaining IDs are failed with reason not_attempted; completed outcomes are preserved. Submit only those unattempted IDs in a new approved call, never replay the whole batch. A started post normally finishes its mutation and verification; a blocking save hook or shorter host/gateway timeout can still prevent a result. A failed result with partial true may already have applied some changes, including when an ordinary PATCH returns an error; inspect it before retrying. Inspect not_applied_count for requested values that did not land; unrelated retained tags are not failures of a delta. Unavailable verification is explicitly reported with diagnostics_truncated; zero not_applied_count then is not proof that requested values landed. Diagnostics may be truncated, but all IDs and outcomes remain. Requires an editable supported post type; post, matched REST route and term-assignment permissions are rechecked. Native tag changes also honor REST policy filters through non-mutating PATCH probes. No post bodies are returned.', 'power' ),
					self::MAX_IDS,
					PostBatchInput::MAX_TERM_IDS,
					PostBatch::MAX_RUN_SECONDS
				),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'ids' ),
					'additionalProperties' => false,
					'properties'           => array(
						'ids'         => PostBatchInput::ids_schema(),
						'status'      => array(
							'type'        => 'string',
							'description' => __( 'Status to set on every id, for example draft or publish.', 'power' ),
						),
						'categories'  => array(
							'type'        => 'array',
							'maxItems'    => PostBatchInput::MAX_TERM_IDS,
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Category IDs to set on every id. Replaces the complete categories on each post. Look them up with read-terms.', 'power' ),
						),
						'tags'        => array(
							'type'        => 'array',
							'maxItems'    => PostBatchInput::MAX_TERM_IDS,
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Tag IDs to set on every id. Replaces the complete tag set; do not combine with tags_add or tags_remove. Look them up with read-terms.', 'power' ),
						),
						'tags_add'    => array(
							'type'        => 'array',
							'maxItems'    => PostBatchInput::MAX_TERM_IDS,
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Existing tag IDs to add to every id while preserving unrelated tags. Tags already present are unchanged. May combine with tags_remove, but not overlapping IDs or tags. Use read-terms to find IDs.', 'power' ),
						),
						'tags_remove' => array(
							'type'        => 'array',
							'maxItems'    => PostBatchInput::MAX_TERM_IDS,
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Existing tag IDs to remove from every id, leaving all other tags intact. Tags already absent are unchanged. May combine with tags_add, but not overlapping IDs or tags.', 'power' ),
						),
					),
				),
				'output_schema'       => PostBatchResult::schema(),
				'execute_callback'    => array( $this, 'manage_posts' ),
				'permission_callback' => array( $this, 'can_manage_posts' ),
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
	 * Whether the current user may run the batch write.
	 *
	 * The per-id edit_post check runs inside the write.
	 * Search results are not authorization to write.
	 *
	 * @since 0.21.0
	 *
	 * @return bool
	 */
	public function can_manage_posts(): bool {
		return PostTypes::can_edit_any();
	}

	/**
	 * Apply the same status or term patch to every named post.
	 *
	 * @since 0.21.0
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function manage_posts( $input ) {
		return ( new PostBatch() )->apply( $input );
	}
}
