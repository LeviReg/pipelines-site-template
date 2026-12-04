<?php
/**
 * Fix links across explicit post IDs without returning post bodies.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;

/**
 * Class PatchLinks
 *
 * @since 0.26.0
 */
class PatchLinks extends AbstractAbility {

	/**
	 * Fully-qualified ability ID.
	 *
	 * @since 0.26.0
	 *
	 * @var string
	 */
	const ABILITY_ID = 'wp-engine-ai/patch-links';

	/**
	 * Maximum characters in a link find or replace URL.
	 *
	 * Lives here, not on PostBatchInput, because the input schema reads it at
	 * registration and a new file must only use members that already shipped.
	 *
	 * @since 0.26.0
	 *
	 * @var int
	 */
	const MAX_URL_LENGTH = 2048;

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.26.0
	 */
	public function is_enabled(): bool {
		// Inline: a new ability file must only use members that already shipped, and OPcache can serve an old Enable.php mid-update.
		/**
		 * Filters whether the patch-links ability registers.
		 *
		 * @since 0.26.0
		 *
		 * @param bool $enabled Whether the ability registers. Default true.
		 */
		return (bool) apply_filters( 'wpe/ai/power/abilities/patch_links_enabled', true );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.26.0
	 */
	public function category(): string {
		return 'wordpress-content';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.26.0
	 */
	public function audience(): Audience {
		return Audience::site();
	}

	/**
	 * Register the destructive bulk link fixing tool.
	 *
	 * @since 0.26.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'patch-links',
			array(
				'label'               => __( 'Bulk fix links in post content', 'power' ),
				'description'         => sprintf(
					/* translators: 1: maximum post IDs per call, 2: batch time budget in seconds */
					__( 'Bulk/batch fix links in the stored content of many posts or pages on this live WordPress site, in one approval. Prefer this tool over repeated get-<type>/update-<type> calls to fix a broken link URL or to make external links open in a new tab. It edits only <a href>, target and rel in stored post content; only the matched links change; the WordPress save filters still run, as for replace-content, so for example kses can strip markup elsewhere in a post when the user lacks unfiltered_html. operation replace_url changes every link whose href exactly equals find (compared after decoding HTML entities and trimming whitespace) to replace. operation open_external_in_new_tab adds target="_blank" and rel noopener to links whose host differs from this site (a www. prefix difference is the same host); it takes no find or replace. Send explicit approved ids, up to %1$d entries per call, any mix of public REST post types. No matching link or links that already have the requested values are unchanged and not written. Links stored in block settings, such as navigation, file or embed URLs, fail with url_in_block_attributes and are not changed. Posts built with Elementor or Beaver Builder fail with built_with_page_builder and are not changed, because the builder renders the live page from its own data; tell the user to edit those links in the page builder. Fresh stored text is read at execution, but there is no snapshot or atomic conflict guard: text may change after search or during execution. Each id is changed, unchanged or failed independently, without rollback. The batch checks a %2$d-second cooperative budget before starting each post. After expiry or a caught unexpected site error, remaining IDs are failed with reason not_attempted; completed outcomes are preserved. Submit only those unattempted IDs in a new approved call, never replay the whole batch. A started post normally finishes its write; a blocking save hook or shorter host/gateway timeout can still prevent a result. A failed result with partial true may already have saved text, including when a PATCH returns an error. Inspect current state before retrying. Inspect all results; diagnostics may be truncated, but all IDs and outcomes remain. Requires an editable supported post type; WordPress re-checks edit_post and REST permissions per post. No post bodies are returned. To find target posts, use search-content for the URL.', 'power' ),
					PostBatchInput::MAX_IDS,
					PostBatch::MAX_RUN_SECONDS
				),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'ids', 'operation' ),
					'additionalProperties' => false,
					'properties'           => array(
						'ids'       => PostBatchInput::ids_schema(),
						'operation' => array(
							'type'        => 'string',
							'enum'        => array( 'replace_url', 'open_external_in_new_tab' ),
							'description' => __( 'replace_url changes links whose href exactly equals find to replace. open_external_in_new_tab adds target="_blank" and rel noopener to links to other hosts.', 'power' ),
						),
						'find'      => array(
							'type'        => 'string',
							'maxLength'   => self::MAX_URL_LENGTH,
							'description' => __( 'replace_url only: the exact current href, absolute or relative, with no spaces. Matched against the decoded href, so write & rather than &amp;.', 'power' ),
						),
						'replace'   => array(
							'type'        => 'string',
							'maxLength'   => self::MAX_URL_LENGTH,
							'description' => __( 'replace_url only: the new href, with no spaces. Must differ from find, and be an absolute http or https URL, or start with / (not //), # or ?.', 'power' ),
						),
					),
				),
				'output_schema'       => PostBatchResult::schema(),
				'execute_callback'    => array( $this, 'patch_links' ),
				'permission_callback' => array( $this, 'can_patch_links' ),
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
	 * @since 0.26.0
	 *
	 * @return bool
	 */
	public function can_patch_links(): bool {
		return PostTypes::can_edit_any();
	}

	/**
	 * Apply an approved link fix to explicit targets.
	 *
	 * @since 0.26.0
	 *
	 * @param mixed $input Untrusted ability input, validated by PostBatchInput.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function patch_links( $input ) {
		return ( new PostBatch() )->apply( $input, 'links' );
	}
}
