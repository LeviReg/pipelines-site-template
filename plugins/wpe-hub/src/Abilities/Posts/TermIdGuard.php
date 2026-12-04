<?php
/**
 * Refuses post writes naming term IDs the site has no term for.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class TermIdGuard
 *
 * @since 0.21.0
 */
class TermIdGuard {

	/**
	 * Error code returned when an input names a term ID the site does not have.
	 *
	 * @since 0.21.0
	 */
	const ERROR_CODE = 'unknown_term_ids';

	/**
	 * The schema core's posts endpoint gives each taxonomy field.
	 *
	 * @since 0.21.0
	 */
	const TERM_IDS_SCHEMA = array(
		'type'  => 'array',
		'items' => array( 'type' => 'integer' ),
	);

	/**
	 * Check a post write's taxonomy inputs before dispatch.
	 *
	 * @since 0.21.0
	 *
	 * @param array  $input     The write ability's input.
	 * @param string $post_type The post type being written.
	 * @param int    $post_id   The post being updated, or 0 for a create.
	 * @return \WP_Error|null The refusal, or null when every named term exists.
	 */
	public function check( array $input, string $post_type, int $post_id = 0 ): ?\WP_Error {
		$fields   = $this->term_fields( $input, $post_type, $post_id );
		$conflict = $this->overlapping_term_fields( $fields );
		if ( null !== $conflict ) {
			return $conflict;
		}

		$unknown_by_field = array();

		foreach ( $fields as $field => $term_field ) {
			$unknown = $this->unknown_ids( $term_field['value'], $term_field['taxonomy'], $field );
			if ( array() !== $unknown ) {
				$unknown_by_field[ $field ] = $unknown;
			}
		}

		if ( array() === $unknown_by_field ) {
			return null;
		}

		$named = array();
		foreach ( $unknown_by_field as $field => $unknown ) {
			$named[] = sprintf( '%1$s: [%2$s]', $field, implode( ', ', $unknown ) );
		}

		return new \WP_Error(
			self::ERROR_CODE,
			sprintf(
				/* translators: %s: semicolon-separated list of input fields, each followed by its bracketed term IDs */
				__( 'The input names term IDs that do not exist on this site: %s. A term ID belongs to one taxonomy, so an ID from another taxonomy is not valid here. Send each field as term IDs that exist in its taxonomy, or omit it.', 'power' ),
				implode( '; ', $named )
			),
			array(
				'status'      => 400,
				'unknown_ids' => $unknown_by_field,
			)
		);
	}

	/**
	 * The submitted inputs that assign terms, with the taxonomy each assigns from.
	 *
	 * @param array  $input     The write ability's input.
	 * @param string $post_type The post type being written.
	 * @param int    $post_id   The post being updated, or 0 for a create.
	 * @return array<string, array{value: mixed, taxonomy: string}> Keyed by input field name.
	 */
	private function term_fields( array $input, string $post_type, int $post_id ): array {
		$fields = array();

		// Mirrors how the core posts controller picks the taxonomy fields it assigns.
		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy ) {
			if ( empty( $taxonomy->show_in_rest ) ) {
				continue;
			}

			$field = ! empty( $taxonomy->rest_base ) ? $taxonomy->rest_base : $taxonomy->name;
			if ( isset( $input[ $field ] ) ) {
				$fields[ $field ] = array(
					'value'    => $input[ $field ],
					'taxonomy' => $taxonomy->name,
				);
			}
		}

		if ( ! isset( $input['acf'] ) || ! is_array( $input['acf'] ) ) {
			return $fields;
		}

		foreach ( $this->acf_fields( $post_type, $post_id ) as $field ) {
			$name = (string) ( $field['name'] ?? '' );
			// Null is sent on purpose: ACF clears the terms after REST has assigned them.
			if ( 'taxonomy' === ( $field['type'] ?? '' ) && '' !== $name && ! empty( $field['taxonomy'] ) && array_key_exists( $name, $input['acf'] ) ) {
				$fields[ 'acf.' . $name ] = array(
					'value'      => $input['acf'][ $name ],
					'taxonomy'   => (string) $field['taxonomy'],
					'save_terms' => ! empty( $field['save_terms'] ),
				);
			}
		}

		return $fields;
	}

	/**
	 * The top-level ACF fields REST exposes on the post being written.
	 *
	 * @param string $post_type The post type being written.
	 * @param int    $post_id   The post being updated, or 0 for a create.
	 * @return array[] ACF field definitions.
	 */
	private function acf_fields( string $post_type, int $post_id ): array {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return array();
		}

		$fields = array();

		// ACF REST places field groups by post ID; a post not yet created only has its type.
		$location = $post_id > 0 ? array( 'post_id' => $post_id ) : array( 'post_type' => $post_type );

		foreach ( acf_get_field_groups( $location ) as $field_group ) {
			if ( empty( $field_group['show_in_rest'] ) ) {
				continue;
			}

			$group_fields = acf_get_fields( $field_group['key'] ?? '' );
			if ( is_array( $group_fields ) ) {
				$fields = array_merge( $fields, $group_fields );
			}
		}

		return $fields;
	}

	/**
	 * Refuse a write that sets one taxonomy through both REST and ACF.
	 *
	 * An ACF taxonomy field with Save Terms on assigns terms after the REST
	 * field, so the REST ids would be replaced without the caller being told.
	 *
	 * @param array<string, array{value: mixed, taxonomy: string, save_terms?: bool}> $fields Term fields.
	 * @return \WP_Error|null
	 */
	private function overlapping_term_fields( array $fields ): ?\WP_Error {
		$rest = array();
		$acf  = array();
		foreach ( $fields as $field => $term_field ) {
			if ( ! empty( $term_field['save_terms'] ) ) {
				$acf[ $term_field['taxonomy'] ] = $field;
				continue;
			}

			if ( 0 !== strpos( $field, 'acf.' ) ) {
				$rest[ $term_field['taxonomy'] ] = $field;
			}
		}

		$both = array_intersect_key( $rest, $acf );
		if ( array() === $both ) {
			return null;
		}

		$named = array();
		foreach ( $both as $taxonomy => $rest_field ) {
			$named[] = $rest_field . ' and ' . $acf[ $taxonomy ];
		}

		return new \WP_Error(
			'term_fields_overlap',
			sprintf(
				/* translators: %s: semicolon-separated pairs of fields that set the same taxonomy */
				__( 'Send terms for a taxonomy in one place only. These fields would both set the same terms, and the ACF field would replace the others: %s. Nothing was saved.', 'power' ),
				implode( '; ', $named )
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * The IDs in a submitted value that are not terms of a taxonomy.
	 *
	 * @param mixed  $value    The submitted field value.
	 * @param string $taxonomy Taxonomy the IDs must belong to.
	 * @param string $field    Input field name.
	 * @return int[] The unknown IDs, in the order submitted.
	 */
	private function unknown_ids( $value, string $taxonomy, string $field ): array {
		// A value that is not a term ID list is left for REST's own type error.
		if ( is_wp_error( rest_validate_value_from_schema( $value, self::TERM_IDS_SCHEMA, $field ) ) ) {
			return array();
		}

		$unknown = array();

		// REST turns a bare ID or comma list into an array before assigning terms.
		foreach ( (array) rest_sanitize_value_from_schema( $value, self::TERM_IDS_SCHEMA, $field ) as $id ) {
			// term_exists() runs the ID through absint(), so -1 resolves to term 1.
			if ( $id < 1 || ! is_array( term_exists( $id, $taxonomy ) ) ) {
				$unknown[] = $id;
			}
		}

		return $unknown;
	}
}
