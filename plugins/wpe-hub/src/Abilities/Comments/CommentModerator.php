<?php
/**
 * Moderates comments through the core `/wp/v2/comments` controller.
 *
 * Proxies REST rather than calling `wp_set_comment_status()` /
 * `wp_spam_comment()` / `wp_trash_comment()` directly. That keeps core's own
 * per-comment `edit_comment` check on the dispatch path — `permission_callback`
 * is the outer gate, not the only one — and keeps the moderation hooks
 * (comment cache invalidation, Akismet's spam training, the trash status meta
 * trash restores from) firing exactly as they do in wp-admin. Trashing goes
 * through the same `status` mechanism as the rest for the same reason, rather
 * than DELETE.
 *
 * The caller ({@see ManageComments}) owns the capability probe; this class
 * assumes that probe has already passed for the named ids.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Comments;

use WPE\AI\Power\Abilities\Posts\PostListProjection;
use WPE\AI\Power\Abilities\RestProxy;

defined( 'ABSPATH' ) || exit;

/**
 * Class CommentModerator
 */
class CommentModerator {

	use RestProxy;

	/**
	 * Core REST collection this helper proxies.
	 *
	 * @var string
	 */
	const ENDPOINT = '/wp/v2/comments';

	/**
	 * Site-wide capability that always grants the moderation ability.
	 *
	 * Authors typically lack this and instead hold `edit_comment` on comments
	 * on their own posts; {@see CommentModerator::can_moderate()} accepts either. Core still
	 * re-checks `edit_comment` per comment on dispatch.
	 *
	 * @var string
	 */
	const CAP_MODERATE = 'moderate_comments';

	/**
	 * Fields fetched for the pre-flight read in front of each moderation call.
	 *
	 * @var string
	 */
	const MODERATION_FIELDS = 'id,post,status,author_name,link';

	/**
	 * The moderation actions, and how each maps onto the REST `status` field.
	 *
	 * - `status`  — the value PATCHed to `/wp/v2/comments/<id>`.
	 * - `ends_at` — the REST GET `status` (see `WP_REST_Comments_Controller::prepare_status_response()`)
	 *   after a successful transition. Pending comments are `hold`, not `unapproved`.
	 *   When the comment already reads that way the call is skipped: core's
	 *   `handle_status_param()` returns false for a status that is already set
	 *   and `update_item()` turns that into a 500 `rest_comment_failed_edit`,
	 *   which is a confusing thing to hand a model for "it was already approved".
	 * - `needs`   — the status a restore action requires the comment to be in
	 *   now. `wp_unspam_comment()` / `wp_untrash_comment()` return false for a
	 *   comment that is not spammed or trashed, which lands in the same 500.
	 * - `outcome` — the machine-readable reason reported when the call is skipped.
	 *
	 * @var array<string, array<string, string|null>>
	 */
	const ACTIONS = array(
		'approve'   => array(
			'status'  => 'approved',
			'ends_at' => 'approved',
			'needs'   => null,
			'outcome' => 'already_approved',
		),
		'unapprove' => array(
			'status'  => 'hold',
			'ends_at' => 'hold',
			'needs'   => null,
			'outcome' => 'already_unapproved',
		),
		'spam'      => array(
			'status'  => 'spam',
			'ends_at' => 'spam',
			'needs'   => null,
			'outcome' => 'already_spam',
		),
		'unspam'    => array(
			'status'  => 'unspam',
			'ends_at' => null,
			'needs'   => 'spam',
			'outcome' => 'not_spam',
		),
		'trash'     => array(
			'status'  => 'trash',
			'ends_at' => 'trash',
			'needs'   => null,
			'outcome' => 'already_trashed',
		),
		'untrash'   => array(
			'status'  => 'untrash',
			'ends_at' => null,
			'needs'   => 'trash',
			'outcome' => 'not_trashed',
		),
	);

	/**
	 * Whether the current user may run manage-comments for this input.
	 *
	 * Site-wide `moderate_comments` always grants it (Editors and up). Otherwise
	 * every named id must pass `edit_comment`, which maps to `edit_post` on the
	 * parent — so an Author can moderate comments on their own posts without
	 * holding the site-wide cap. A capability probe with no ids falls through
	 * to `moderate_comments` rather than answering yes blindly.
	 *
	 * @since 0.9.0
	 *
	 * @param mixed $input Ability input, when the Abilities API supplies it.
	 * @return bool
	 */
	public function can_moderate( $input = null ): bool {
		if ( current_user_can( self::CAP_MODERATE ) ) {
			return true;
		}

		$ids = ( new CommentIds() )->from_input( $input );
		if ( array() === $ids ) {
			return false;
		}

		foreach ( $ids as $id ) {
			if ( ! current_user_can( 'edit_comment', $id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Apply one moderation action to every named comment.
	 *
	 * Each id is independent: one comment the caller may not edit does not stop
	 * the rest, and the outcome per comment is reported so the model can say
	 * exactly what happened rather than guessing from a single boolean.
	 *
	 * @since 0.9.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array<string, mixed>|\WP_Error Moderation outcome, or WP_Error when the input is unusable.
	 */
	public function manage_comments( $input ) {
		$input = (array) $input;

		$action = $this->normalize_action( $input['action'] ?? null );
		if ( is_wp_error( $action ) ) {
			return $action;
		}

		$ids = ( new CommentIds() )->normalize( $input['ids'] ?? null );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}

		$results = array();
		$tally   = array(
			'changed'   => 0,
			'unchanged' => 0,
			'failed'    => 0,
		);

		foreach ( $ids as $id ) {
			$result    = $this->apply_action( $action, $id );
			$results[] = $result;

			$outcome = (string) $result['outcome'];
			if ( isset( $tally[ $outcome ] ) ) {
				++$tally[ $outcome ];
			}
		}

		return array(
			'action'          => $action,
			'requested_count' => count( $ids ),
			'changed_count'   => $tally['changed'],
			'unchanged_count' => $tally['unchanged'],
			'failed_count'    => $tally['failed'],
			'results'         => $results,
			'message'         => sprintf(
				/* translators: 1: moderation action, 2: number of comments changed, 3: number already in that state, 4: number that failed, 5: number of comments requested */
				__( 'Action "%1$s": %2$d changed, %3$d already in that state, %4$d failed, of %5$d comments requested.', 'power' ),
				$action,
				$tally['changed'],
				$tally['unchanged'],
				$tally['failed'],
				count( $ids )
			),
		);
	}

	/**
	 * Apply one moderation action to one comment.
	 *
	 * Reads the comment first: the read enforces core's per-comment permission
	 * check before anything is changed, and it is what lets an already-approved
	 * comment be reported as unchanged instead of failing with the opaque 500
	 * core returns for a status transition that is a no-op.
	 *
	 * @param string $action Validated action name, a key of self::ACTIONS.
	 * @param int    $id     Comment ID.
	 * @return array<string, mixed> Per-comment result.
	 */
	private function apply_action( string $action, int $id ): array {
		$spec = self::ACTIONS[ $action ];

		$before = $this->execute_rest_request(
			'GET',
			self::ENDPOINT,
			array( PostListProjection::REQUEST_KEY => self::MODERATION_FIELDS ),
			$id
		);
		if ( is_wp_error( $before ) ) {
			return $this->failed_result( $id, '', $before );
		}

		$status = $this->status_of( $before );

		$unchanged = $this->unchanged_reason( $spec, $status );
		if ( '' !== $unchanged ) {
			return array(
				'id'              => $id,
				'outcome'         => 'unchanged',
				'reason'          => $unchanged,
				'status'          => $status,
				'previous_status' => $status,
			);
		}

		$after = $this->execute_rest_request(
			'PATCH',
			self::ENDPOINT,
			array(
				'status'                        => $spec['status'],
				PostListProjection::REQUEST_KEY => self::MODERATION_FIELDS,
			),
			$id
		);
		if ( is_wp_error( $after ) ) {
			return $this->failed_result( $id, $status, $after );
		}

		return array(
			'id'              => $id,
			'outcome'         => 'changed',
			'reason'          => $action,
			'status'          => $this->status_of( $after ),
			'previous_status' => $status,
		);
	}

	/**
	 * Why this action would not change the comment, or '' when it would.
	 *
	 * @param array<string, string|null> $spec   The action spec from self::ACTIONS.
	 * @param string                     $status The comment's current status.
	 * @return string Machine-readable reason, or '' when the action should run.
	 */
	private function unchanged_reason( array $spec, string $status ): string {
		if ( null !== $spec['ends_at'] && $spec['ends_at'] === $status ) {
			return (string) $spec['outcome'];
		}

		if ( null !== $spec['needs'] && $spec['needs'] !== $status ) {
			return (string) $spec['outcome'];
		}

		return '';
	}

	/**
	 * Read the `status` field off a decoded comment response.
	 *
	 * @param mixed $comment Decoded REST response for one comment.
	 * @return string Status, or '' when the response carried none.
	 */
	private function status_of( $comment ): string {
		if ( ! is_array( $comment ) || ! isset( $comment['status'] ) || ! is_scalar( $comment['status'] ) ) {
			return '';
		}

		return (string) $comment['status'];
	}

	/**
	 * Build the per-comment result for a failed moderation attempt.
	 *
	 * @param int       $id       Comment ID.
	 * @param string    $previous The comment's status before the attempt, when known.
	 * @param \WP_Error $error    The error the REST proxy returned.
	 * @return array<string, mixed> Per-comment result.
	 */
	private function failed_result( int $id, string $previous, \WP_Error $error ): array {
		return array(
			'id'              => $id,
			'outcome'         => 'failed',
			'reason'          => $error->get_error_code(),
			'message'         => $error->get_error_message(),
			'status'          => $previous,
			'previous_status' => $previous,
		);
	}

	/**
	 * Validate the requested action against self::ACTIONS.
	 *
	 * The Abilities API validates `enum` before the callback runs, but an
	 * ability may also be invoked directly, and an unrecognised action must not
	 * silently fall through to a no-op.
	 *
	 * @param mixed $raw Raw `action` input.
	 * @return string|\WP_Error Validated action name, or WP_Error.
	 */
	private function normalize_action( $raw ) {
		$action = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';

		if ( isset( self::ACTIONS[ $action ] ) ) {
			return $action;
		}

		return new \WP_Error(
			'comment_action_invalid',
			sprintf(
				/* translators: %s: comma-separated list of valid action names */
				__( 'Unknown moderation action. Use one of: %s.', 'power' ),
				implode( ', ', array_keys( self::ACTIONS ) )
			),
			array( 'valid_actions' => array_keys( self::ACTIONS ) )
		);
	}
}
