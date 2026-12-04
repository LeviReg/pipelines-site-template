<?php
/**
 * Normalizes comment IDs supplied to the moderation ability.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Comments;

defined( 'ABSPATH' ) || exit;

/**
 * Class CommentIds
 */
class CommentIds {

	/**
	 * Most comments one `manage-comments` call may act on.
	 *
	 * Bulk moderation is a single approval prompt covering every id in the call,
	 * so the cap is what a user can reasonably review in one prompt — and it
	 * bounds the REST dispatches a single tool call can make.
	 *
	 * @var int
	 */
	const MAX_IDS = 50;

	/**
	 * Positive comment IDs from ability input, ignoring unusable values.
	 *
	 * Used by the permission callback, which must not fail the way execute does
	 * when ids are missing — a probe with no arguments is a no, not an error.
	 *
	 * @param mixed $input Raw ability input.
	 * @return int[]
	 */
	public function from_input( $input ): array {
		$input = is_array( $input ) ? $input : (array) $input;

		return $this->collect( $input['ids'] ?? null );
	}

	/**
	 * Normalize the requested comment IDs.
	 *
	 * Accepts a bare id as well as a list: a model that has one comment in hand
	 * routinely sends `ids: 42`, and rejecting that teaches it nothing useful.
	 *
	 * @param mixed $raw Raw `ids` input.
	 * @return int[]|\WP_Error De-duplicated positive IDs, or WP_Error.
	 */
	public function normalize( $raw ) {
		$ids = $this->collect( $raw );

		if ( array() === $ids ) {
			return $this->required_error();
		}

		if ( count( $ids ) > self::MAX_IDS ) {
			return new \WP_Error(
				'comment_ids_too_many',
				sprintf(
					/* translators: 1: number of comment ids supplied, 2: maximum number of comment ids per call */
					__( '%1$d comments were named but at most %2$d can be moderated in one call. Split them across several calls.', 'power' ),
					count( $ids ),
					self::MAX_IDS
				),
				array(
					'ids_supplied' => count( $ids ),
					'max_ids'      => self::MAX_IDS,
				)
			);
		}

		return $ids;
	}

	/**
	 * Positive, de-duplicated comment IDs from a raw ids value.
	 *
	 * @param mixed $raw Bare id or list.
	 * @return int[]
	 */
	public function collect( $raw ): array {
		if ( is_int( $raw ) || is_string( $raw ) ) {
			$raw = array( $raw );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$ids = array();
		foreach ( $raw as $value ) {
			if ( ! is_numeric( $value ) ) {
				continue;
			}

			$id = (int) $value;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * The missing-ids error, written so the model can recover from it.
	 *
	 * @return \WP_Error
	 */
	private function required_error(): \WP_Error {
		return new \WP_Error(
			'comment_ids_required',
			__( 'No comments were named. Pass ids as a list of comment IDs, for example [12, 34]. Use list-comments to find them.', 'power' ),
			array( 'max_ids' => self::MAX_IDS )
		);
	}
}
