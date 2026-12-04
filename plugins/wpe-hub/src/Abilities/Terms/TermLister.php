<?php
/**
 * Lists terms in REST-visible taxonomies through the core REST controllers.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Terms;

use WPE\AI\Power\Abilities\Posts\PostListProjection;
use WPE\AI\Power\Abilities\RestProxy;

defined( 'ABSPATH' ) || exit;

/**
 * Class TermLister
 */
class TermLister {

	use RestProxy;

	/**
	 * Collection query keys forwarded to the terms endpoint.
	 *
	 * An allow-list rather than a passthrough. `parent` is forwarded only for
	 * hierarchical taxonomies; a flat taxonomy's controller rejects it.
	 *
	 * @var string[]
	 */
	const LIST_QUERY_KEYS = array(
		'page',
		'per_page',
		'offset',
		'search',
		'order',
		'orderby',
		'hide_empty',
		'include',
		'exclude',
		'slug',
		'post',
		'parent',
	);

	/**
	 * Fields returned per term when the caller passes no `_fields`.
	 *
	 * @var string[]
	 */
	const DEFAULT_FIELDS = array( 'id', 'name', 'slug', 'count', 'description', 'parent' );

	/**
	 * List terms for one REST-visible taxonomy.
	 *
	 * @since 0.20.0
	 *
	 * @param mixed $input Ability input.
	 * @return array{items: array, total: int, total_pages: int, truncated?: bool, requested?: int, returned?: int, next_offset?: int}|\WP_Error
	 */
	public function list_terms( $input ) {
		$input    = (array) $input;
		$taxonomy = Taxonomies::normalize( $input['taxonomy'] ?? null );
		if ( '' === $taxonomy ) {
			return $this->taxonomy_error();
		}

		$fields          = $this->effective_fields( $input );
		$resolved_params = array();
		$result          = $this->execute_collection_request(
			Taxonomies::endpoint( $taxonomy ),
			$this->list_params( $input, $fields, Taxonomies::is_hierarchical( $taxonomy ) ),
			$resolved_params
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( empty( $resolved_params['offset'] ) ) {
			unset( $resolved_params['offset'] );
		}

		$projected = ( new PostListProjection() )->apply_to_collection( $result, $fields, $resolved_params );
		if ( is_wp_error( $projected ) || empty( $projected['truncated'] ) || ! Taxonomies::is_hierarchical( $taxonomy ) ) {
			return $projected;
		}

		return new \WP_Error(
			'term_list_too_large',
			__( 'This term page is too large to return. Hierarchical taxonomies cannot be continued with offset. Lower per_page or narrow _fields and retry.', 'power' )
		);
	}

	/**
	 * The `_fields` projection to send for this listing.
	 *
	 * @param array<string, mixed> $input Raw ability input.
	 * @return string
	 */
	private function effective_fields( array $input ): string {
		$requested = $input[ PostListProjection::REQUEST_KEY ] ?? '';
		$requested = is_string( $requested ) ? trim( $requested ) : '';

		return '' === $requested ? implode( ',', self::DEFAULT_FIELDS ) : $requested;
	}

	/**
	 * Collection parameters to send to the terms endpoint.
	 *
	 * @param array<string, mixed> $input         Raw ability input.
	 * @param string               $fields        Resolved `_fields` projection.
	 * @param bool                 $hierarchical  Whether `parent` may be forwarded.
	 * @return array<string, mixed>
	 */
	private function list_params( array $input, string $fields, bool $hierarchical ): array {
		$params = array( PostListProjection::REQUEST_KEY => $fields );

		foreach ( self::LIST_QUERY_KEYS as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			if ( 'parent' === $key && ! $hierarchical ) {
				continue;
			}
			if ( 'offset' === $key && $hierarchical ) {
				continue;
			}
			if ( '' === $input[ $key ] ) {
				continue;
			}
			$params[ $key ] = $input[ $key ];
		}

		if ( ! array_key_exists( 'hide_empty', $params ) ) {
			$params['hide_empty'] = false;
		}

		return $params;
	}

	/**
	 * The missing-or-unknown taxonomy error.
	 *
	 * @return \WP_Error
	 */
	private function taxonomy_error(): \WP_Error {
		return Taxonomies::unknown_error();
	}
}
