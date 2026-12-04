<?php
/**
 * Comment moderation ability.
 *
 * One gated write ability that approves, unapproves, spams, unspams, trashes
 * or untrashes named comments. Collapsed into a single `manage-comments` tool
 * with a required `action` enum, per the read/manage convention in
 * docs/abilities.md: six separate write abilities would cost six tool slots
 * against the declaration budget (`SEARCH_THRESHOLD` / `AGENT_MAX_TOOLS` in
 * src-app/abilities.js) and buy nothing, because every one of them is gated
 * behind the same approval prompt anyway.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Comments;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;

defined( 'ABSPATH' ) || exit;

/**
 * Class ManageComments
 */
class ManageComments extends AbstractAbility {

	/**
	 * Ability category this ability registers under.
	 *
	 * @var string
	 */
	const CATEGORY = 'wordpress-content';

	/**
	 * Fully-qualified id of the moderation ability.
	 *
	 * @var string
	 */
	const ABILITY_MANAGE = 'wp-engine-ai/manage-comments';

	/**
	 * Site-wide capability that always grants the moderation ability.
	 *
	 * @var string
	 */
	const CAP_MODERATE = CommentModerator::CAP_MODERATE;

	/**
	 * Most comments one `manage-comments` call may act on.
	 *
	 * @var int
	 */
	const MAX_IDS = CommentIds::MAX_IDS;

	/**
	 * The moderation actions, and how each maps onto the REST `status` field.
	 *
	 * @var array<string, array<string, string|null>>
	 */
	const ACTIONS = CommentModerator::ACTIONS;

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
	 * Register the moderation ability.
	 *
	 * @since 0.9.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'manage-comments',
			array(
				'label'               => __( 'Moderate comments', 'power' ),
				'description'         => sprintf(
					/* translators: 1: comma-separated list of action names, 2: maximum number of comment ids per call */
					__( 'Moderate comments on this live WordPress site: %1$s. Name the comments by id (from list-comments) in ids; up to %2$d per call, all taking the same action. Every change is visible to site visitors immediately. Approving publishes a comment written by someone else — read it first. spam trains the site\'s spam filter on that comment; unspam reverses it. trash is reversible with untrash, except on a site configured with EMPTY_TRASH_DAYS set to 0, where WordPress deletes a trashed comment outright and there is no undo. A comment already in the requested state is reported as unchanged rather than failing, and each id succeeds or fails independently — read changed_count, unchanged_count, failed_count and the per-comment results. Requires moderate_comments, or edit_comment on every named comment (authors can moderate comments on their own posts). WordPress re-checks edit_comment per comment on dispatch.', 'power' ),
					implode( ', ', array_keys( self::ACTIONS ) ),
					self::MAX_IDS
				),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'action', 'ids' ),
					'properties' => array(
						'action' => array(
							'type'        => 'string',
							'enum'        => array_keys( self::ACTIONS ),
							'description' => __( 'What to do with every comment in ids. "approve" publishes it; "unapprove" returns it to the moderation queue; "spam" marks it as spam and trains the spam filter; "unspam" reverses that; "trash" moves it to the trash; "untrash" restores it. Required.', 'power' ),
						),
						'ids'    => array(
							'type'        => array( 'array', 'integer' ),
							'items'       => array( 'type' => 'integer' ),
							'description' => sprintf(
								/* translators: %d: maximum number of comment ids per call */
								__( 'Comment IDs to act on, as returned by list-comments. A single id or a list; at least one, at most %d. Duplicates are ignored. Required.', 'power' ),
								self::MAX_IDS
							),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'action'          => array( 'type' => 'string' ),
						'requested_count' => array( 'type' => 'integer' ),
						'changed_count'   => array( 'type' => 'integer' ),
						'unchanged_count' => array( 'type' => 'integer' ),
						'failed_count'    => array( 'type' => 'integer' ),
						'results'         => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'message'         => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'manage_comments' ),
				'permission_callback' => array( $this, 'can_moderate_comments' ),
				// Destructive and never idempotent, so the in-chat approval prompt
				// always fires (see requiresConfirmation() in src-app/abilities.js).
				// That includes `approve`, which is not destructive in itself but
				// publishes third-party content on a live site — the one moderation
				// decision a user most wants to make themselves.
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Whether the current user may run manage-comments for this input.
	 *
	 * @since 0.9.0
	 *
	 * @param mixed $input Ability input, when the Abilities API supplies it.
	 * @return bool
	 */
	public function can_moderate_comments( $input = null ): bool {
		return ( new CommentModerator() )->can_moderate( $input );
	}

	/**
	 * Apply one moderation action to every named comment.
	 *
	 * @since 0.9.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array<string, mixed>|\WP_Error Moderation outcome, or WP_Error when the input is unusable.
	 */
	public function manage_comments( $input ) {
		return ( new CommentModerator() )->manage_comments( $input );
	}
}
