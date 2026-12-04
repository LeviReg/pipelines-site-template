<?php
/**
 * Compare requested metadata with stored values and project bounded diagnostics.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostWriteDiff
 *
 * @since 0.21.0
 */
final class PostWriteDiff {

	/**
	 * Fields WordPress did not store, capped for the model.
	 *
	 * Content is not compared: content is filtered on save, so a difference
	 * there is not evidence the write was dropped.
	 *
	 * @since 0.21.0
	 *
	 * @param array<string, mixed> $requested Fields sent on the PATCH.
	 * @param array<string, mixed> $stored Decoded REST response.
	 * @return array{0: array<int, array<string, mixed>>, 1: int}
	 */
	public function compare( array $requested, array $stored ): array {
		$entries = array();
		if ( array_key_exists( 'status', $requested ) ) {
			$entries = array_merge( $entries, $this->status_diff( (string) $requested['status'], $stored ) );
		}
		foreach ( array( 'categories', 'tags' ) as $field ) {
			if ( array_key_exists( $field, $requested ) ) {
				$entries = array_merge( $entries, $this->term_diff( $field, $requested[ $field ], $stored ) );
			}
		}
		return array( array_slice( $entries, 0, PostBatch::MAX_NOT_APPLIED ), count( $entries ) );
	}

	/**
	 * A status difference, or none.
	 *
	 * @param string               $requested Status that was sent.
	 * @param array<string, mixed> $stored Decoded REST response.
	 * @return array<int, array<string, mixed>>
	 */
	private function status_diff( string $requested, array $stored ): array {
		if ( ! array_key_exists( 'status', $stored ) || ! is_scalar( $stored['status'] ) ) {
			return array( $this->entry( 'status', 'not_stored', $requested, null ) );
		}
		$have = (string) $stored['status'];
		return $have === $requested ? array() : array( $this->entry( 'status', 'changed_on_save', $requested, $have ) );
	}

	/**
	 * Compare complete term sets, including missing fields and ignored clears.
	 *
	 * @param string               $field categories or tags.
	 * @param mixed                $requested Validated term IDs.
	 * @param array<string, mixed> $stored Decoded REST response.
	 * @return array<int, array<string, mixed>>
	 */
	private function term_diff( string $field, $requested, array $stored ): array {
		$asked   = $this->int_ids( $requested );
		$values  = $this->stored_term_ids( $stored, $field );
		$missing = null === $values;
		$have    = $values ?? array();
		$entries = array();
		foreach ( $asked as $id ) {
			if ( $missing || ! in_array( $id, $have, true ) ) {
				$entries[] = $this->entry( $field, 'not_stored', $id, $missing ? array() : $have );
			}
		}
		if ( array() === $asked && ( $missing || ! $this->is_cleared( $field, $have ) ) ) {
			$entries[] = $this->entry( $field, 'not_stored', array(), $missing ? null : $have );
		}
		return $missing ? $entries : array_merge( $entries, $this->retained_terms( $asked, $have, $field ) );
	}

	/**
	 * Read stored IDs without treating a missing field as a successful clear.
	 *
	 * @param array<string, mixed> $stored Decoded REST response.
	 * @param string               $field Taxonomy field.
	 * @return int[]|null
	 */
	private function stored_term_ids( array $stored, string $field ): ?array {
		if ( ! isset( $stored[ $field ] ) || ! is_array( $stored[ $field ] ) ) {
			return null;
		}
		$ids = array();
		foreach ( $stored[ $field ] as $id ) {
			if ( is_numeric( $id ) ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}

	/**
	 * Report unrequested terms retained by a complete-set write.
	 *
	 * @param int[]  $asked Requested IDs.
	 * @param int[]  $have Stored IDs.
	 * @param string $field Taxonomy field.
	 * @return array<int, array<string, mixed>>
	 */
	private function retained_terms( array $asked, array $have, string $field ): array {
		if ( array() === $asked ) {
			return array();
		}
		$entries = array();
		foreach ( $have as $id ) {
			if ( ! in_array( $id, $asked, true ) ) {
				$entries[] = $this->entry( $field, 'changed_on_save', $asked, $id );
			}
		}
		return $entries;
	}

	/**
	 * An empty category set may leave only WordPress's default category.
	 *
	 * @param string $field categories or tags.
	 * @param int[]  $have Stored IDs.
	 * @return bool
	 */
	private function is_cleared( string $field, array $have ): bool {
		if ( array() === $have ) {
			return true;
		}
		if ( 'categories' !== $field ) {
			return false;
		}
		$default = (int) get_option( 'default_category' );
		return $default > 0 && array( $default ) === array_values( $have );
	}

	/**
	 * One diagnostic, with explicitly shortened value previews.
	 *
	 * @param string $field Input path.
	 * @param string $reason not_stored or changed_on_save.
	 * @param mixed  $requested Requested value.
	 * @param mixed  $stored Stored value.
	 * @return array<string, mixed>
	 */
	private function entry( string $field, string $reason, $requested, $stored ): array {
		$entry = array(
			'field'     => $field,
			'reason'    => $reason,
			'requested' => $this->present( $requested ),
			'stored'    => $this->present( $stored ),
		);
		foreach ( array( $requested, $stored ) as $value ) {
			if ( ( is_string( $value ) && strlen( $value ) > PostBatch::MAX_VALUE_LENGTH ) ||
				( is_array( $value ) && count( $value ) > PostBatch::MAX_VALUE_IDS ) ) {
				$entry['values_truncated'] = true;
			}
		}
		return $entry;
	}

	/**
	 * A value safe to put in the tool result.
	 *
	 * @param mixed $value Requested or stored value.
	 * @return mixed
	 */
	private function present( $value ) {
		if ( is_int( $value ) || is_bool( $value ) || null === $value ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return strlen( $value ) > PostBatch::MAX_VALUE_LENGTH ?
				mb_strcut( $value, 0, PostBatch::MAX_VALUE_LENGTH, 'UTF-8' ) . '…' : $value;
		}
		if ( is_float( $value ) ) {
			return 'number';
		}
		if ( ! is_array( $value ) ) {
			return 'object';
		}
		$ids = array();
		foreach ( $value as $item ) {
			if ( ! is_int( $item ) ) {
				return 'array';
			}
			$ids[] = $item;
		}
		return array_slice( $ids, 0, PostBatch::MAX_VALUE_IDS );
	}

	/**
	 * Integer IDs already validated, or an empty list.
	 *
	 * @param mixed $raw Term IDs.
	 * @return int[]
	 */
	private function int_ids( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$ids = array();
		foreach ( $raw as $value ) {
			if ( is_int( $value ) ) {
				$ids[] = $value;
			}
		}
		return $ids;
	}
}
