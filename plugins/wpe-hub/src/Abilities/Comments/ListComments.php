<?php
/**
 * Comment listing ability.
 *
 * A read-only listing of the site's comments — the moderation queue included —
 * so a conversation can answer "do I have spam waiting?" without exceeding
 * what the signed-in WordPress user could already see on the Comments screen.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Comments;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;
use WPE\AI\Power\Abilities\Posts\PostListProjection;

defined( 'ABSPATH' ) || exit;

/**
 * Class ListComments
 */
class ListComments extends AbstractAbility {

	/**
	 * Ability category this ability registers under.
	 *
	 * @var string
	 */
	const CATEGORY = 'wordpress-content';

	/**
	 * Fully-qualified id of the listing ability.
	 *
	 * @var string
	 */
	const ABILITY_LIST = 'wp-engine-ai/list-comments';

	/**
	 * Capability required to list comments.
	 *
	 * Matches core: `WP_REST_Comments_Controller::get_items_permissions_check()`
	 * refuses the `status`, `type`, `author` and `context` parameters to a
	 * caller without `edit_posts`, so a caller who lacks it could only ever see
	 * already-approved comments — not the moderation queue this ability exists
	 * to surface.
	 *
	 * @var string
	 */
	const CAP_LIST = 'edit_posts';

	/**
	 * Fields returned per comment when the caller passes no `_fields`.
	 *
	 * @var string[]
	 */
	const DEFAULT_FIELDS = CommentLister::DEFAULT_FIELDS;

	/**
	 * {@inheritDoc}
	 */
	public function is_enabled(): bool {
		return Enable::comments();
	}

	/**
	 * {@inheritDoc}
	 */
	public function category(): string {
		return self::CATEGORY;
	}

	/**
	 * {@inheritDoc}
	 */
	public function audience(): Audience {
		return Audience::site();
	}

	/**
	 * Register the read-only listing ability.
	 *
	 * @since 0.9.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'list-comments',
			array(
				'label'               => __( 'List comments', 'power' ),
				'description'         => sprintf(
					/* translators: 1: comma-separated default field list, 2: maximum response size in bytes */
					__( 'List comments on this WordPress site, including the moderation queue. total is the exact match count. Results are paginated (default 10 per page, maximum 100): request successive pages until a page returns fewer items than per_page, unless truncated is true. Use status to choose which queue to read — "hold" for comments awaiting moderation, "spam" for the spam queue, "trash" for trashed comments, "approve" (the default) for published ones, or "all" for every queue at once. Each item is trimmed to %1$s by default; name other fields in _fields when you need them. A page over %2$d bytes is shortened to what fits and marked truncated, with next_offset to continue; do not treat that short page as the end of the results. A single item over the limit is still refused: lower per_page or narrow _fields and retry. Pass the returned ids to manage-comments to approve, spam or trash them. Requires the edit_posts capability.', 'power' ),
					implode( ', ', self::DEFAULT_FIELDS ),
					PostListProjection::MAX_RESPONSE_BYTES
				),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'_fields'  => array(
							'type'        => 'string',
							'description' => sprintf(
								/* translators: %s: comma-separated default field list */
								__( 'Comma-separated list of fields to return for each comment, e.g. "id,status,content". Default: %s. Naming a field here replaces the default entirely, so include everything you want. Add author_email or author_ip only when the task genuinely needs them.', 'power' ),
								implode( ',', self::DEFAULT_FIELDS )
							),
						),
						'page'     => array(
							'type'        => 'integer',
							'description' => __( 'Which page of results to return (starts at 1). Default 1.', 'power' ),
						),
						'per_page' => array(
							'type'        => 'integer',
							'description' => __( 'Number of comments per page. Default 10, minimum 1, maximum 100 (values above 100 are rejected). This endpoint is always paginated; iterate the page parameter to read more.', 'power' ),
						),
						'offset'   => array(
							'type'        => 'integer',
							'description' => __( 'Skip this many matching comments before returning a page. A positive offset takes precedence over page; zero uses page-based pagination. Use the next_offset from a truncated response to continue without skipping the omitted items.', 'power' ),
						),
						'status'   => array(
							'type'        => 'string',
							'description' => __( 'Which moderation queue to read: "approve" (published comments, the default), "hold" (awaiting moderation), "spam", "trash", or "all" for every queue. Anything other than "approve" requires the edit_posts capability.', 'power' ),
						),
						'post'     => array(
							'type'        => 'integer',
							'description' => __( 'Only return comments on this post ID. Default: no post filter (comments across the whole site).', 'power' ),
						),
						'parent'   => array(
							'type'        => 'integer',
							'description' => __( 'Only return replies to this comment ID. Default: no parent filter.', 'power' ),
						),
						'type'     => array(
							'type'        => 'string',
							'description' => __( 'Comment type: "comment" for reader comments (the default), "pingback", "trackback", or "" for every type. Use the default when triaging reader comments.', 'power' ),
						),
						'search'   => array(
							'type'        => 'string',
							'description' => __( 'Search string to filter comments by their content. Default: no search filter.', 'power' ),
						),
						'orderby'  => array(
							'type'        => 'string',
							'description' => __( 'Sort field: date, date_gmt, id, include, post, parent, type. Default: date_gmt.', 'power' ),
						),
						'order'    => array(
							'type'        => 'string',
							'description' => __( 'Sort direction: asc or desc. Default: desc (newest first).', 'power' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'items'       => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
							'total'       => array( 'type' => 'integer' ),
							'total_pages' => array( 'type' => 'integer' ),
						),
						PostListProjection::truncation_output_properties()
					),
				),
				'execute_callback'    => array( $this, 'list_comments' ),
				'permission_callback' => static function () {
					return current_user_can( self::CAP_LIST );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * List comments under the projection rules.
	 *
	 * @since 0.9.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array{items: array, total: int, total_pages: int, truncated?: bool, requested?: int, returned?: int, next_offset?: int}|\WP_Error
	 */
	public function list_comments( $input ) {
		return ( new CommentLister() )->list_comments( $input );
	}
}
