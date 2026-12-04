<?php
/**
 * Normalizes the list of REST term bodies supplied to manage-terms.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Terms;

defined( 'ABSPATH' ) || exit;

/**
 * Class TermBatch
 */
class TermBatch {

	/**
	 * Term bodies from ability input, in the order they were given.
	 *
	 * Accepts one REST create body as well as a list. A model that has a single
	 * tag in hand routinely sends the object itself.
	 *
	 * @since 0.20.0
	 *
	 * @param mixed $raw Raw `terms` input.
	 * @return array<int, mixed>|\WP_Error
	 */
	public function normalize( $raw ) {
		if ( is_object( $raw ) ) {
			$raw = (array) $raw;
		}

		if ( ! is_array( $raw ) ) {
			return $this->required_error();
		}

		if ( ! $this->is_list( $raw ) ) {
			$raw = array( $raw );
		}

		if ( array() === $raw ) {
			return $this->required_error();
		}

		if ( count( $raw ) > Taxonomies::MAX_TERMS ) {
			return new \WP_Error(
				'term_items_too_many',
				sprintf(
					/* translators: 1: number of terms supplied, 2: maximum number of terms per call */
					__( '%1$d terms were named but at most %2$d can be created in one call. Split them across several calls.', 'power' ),
					count( $raw ),
					Taxonomies::MAX_TERMS
				),
				array(
					'terms_supplied' => count( $raw ),
					'max_terms'      => Taxonomies::MAX_TERMS,
				)
			);
		}

		return array_values( $raw );
	}

	/**
	 * Whether this array is a JSON list rather than one term body.
	 *
	 * @param array<mixed> $raw Raw terms value.
	 * @return bool
	 */
	private function is_list( array $raw ): bool {
		if ( array() === $raw ) {
			return true;
		}

		return array_keys( $raw ) === range( 0, count( $raw ) - 1 );
	}

	/**
	 * The missing-terms error, written so the model can recover from it.
	 *
	 * @return \WP_Error
	 */
	private function required_error(): \WP_Error {
		return new \WP_Error(
			'term_items_required',
			__( 'No terms were named. Pass terms as one object or a list, for example [{"name":"residential"}]. name is required; slug, description, and parent (categories only) match the REST create body.', 'power' ),
			array( 'max_terms' => Taxonomies::MAX_TERMS )
		);
	}
}
