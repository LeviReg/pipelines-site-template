<?php
/**
 * Authorized incremental tag updates without replacing unrelated relationships.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

use WPE\AI\Power\Abilities\RestProxy;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostTagDelta
 *
 * @since 0.21.0
 */
final class PostTagDelta {

	use RestProxy;

	/**
	 * Validated batch patch.
	 *
	 * @var array<string, mixed>
	 */
	private array $patch;

	/**
	 * Resolved REST-visible tag taxonomy.
	 *
	 * @var string
	 */
	private string $taxonomy = '';

	/**
	 * Missing requested additions.
	 *
	 * @var int[]
	 */
	private array $add = array();

	/**
	 * Present requested removals.
	 *
	 * @var int[]
	 */
	private array $remove = array();

	/**
	 * Whether a native mutation was attempted, possibly partially.
	 *
	 * @var bool
	 */
	private bool $attempted = false;

	/**
	 * Capture only validated input; permission and state checks follow.
	 *
	 * @since 0.21.0
	 *
	 * @param array<string, mixed> $patch Validated patch.
	 */
	public function __construct( array $patch ) {
		$this->patch = $patch;
	}

	/**
	 * Match core taxonomy and REST controller authorization before mutations.
	 *
	 * @since 0.21.0
	 *
	 * @param \WP_Post_Type $type Supported post type.
	 * @param int           $id Post ID.
	 * @return \WP_Error|null
	 */
	public function check( \WP_Post_Type $type, int $id ): ?\WP_Error {
		$this->taxonomy = $this->find_tags_taxonomy( $type );
		if ( '' === $this->taxonomy ) {
			return new \WP_Error( 'post_tags_unsupported', __( 'This post type does not expose writable tags.', 'power' ) );
		}
		$controller = $type->get_rest_controller();
		if ( ! $controller instanceof \WP_REST_Controller ) {
			return new \WP_Error( 'post_tags_unsupported', __( 'This post type does not support authorized tag updates.', 'power' ) );
		}
		$schema = $controller->get_item_schema()['properties']['tags'] ?? null;
		if ( ! is_array( $schema ) || ! empty( $schema['readonly'] ) ||
			( isset( $schema['context'] ) && ! in_array( 'edit', $schema['context'], true ) ) ) {
			return new \WP_Error( 'post_tags_unsupported', __( 'This post type does not expose writable tags.', 'power' ) );
		}
		$ids   = array_values( array_unique( array_merge( $this->patch['tags_add'] ?? array(), $this->patch['tags_remove'] ?? array() ) ) );
		$guard = ( new TermIdGuard() )->check( array( 'tags' => $ids ), $type->name, $id );
		if ( null !== $guard ) {
			return $guard;
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'cannot_edit', __( 'You cannot edit that post.', 'power' ) );
		}
		foreach ( $ids as $term_id ) {
			if ( ! current_user_can( 'assign_term', $term_id ) ) {
				return new \WP_Error( 'cannot_assign_tags', __( 'You cannot assign or remove one of the requested tags.', 'power' ) );
			}
		}
		return $this->rest_permission( $type, $id, $ids );
	}

	/**
	 * Resolve the last REST-visible tags taxonomy, matching core's mapping.
	 *
	 * @param \WP_Post_Type $type Supported type.
	 * @return string
	 */
	private function find_tags_taxonomy( \WP_Post_Type $type ): string {
		$name = '';
		foreach ( get_object_taxonomies( $type->name, 'objects' ) as $taxonomy ) {
			$field = ! empty( $taxonomy->rest_base ) ? $taxonomy->rest_base : $taxonomy->name;
			if ( ! empty( $taxonomy->show_in_rest ) && 'tags' === $field ) {
				$name = $taxonomy->name;
			}
		}
		return $name;
	}

	/**
	 * Run route permissions and REST policies without saving a replacement set.
	 *
	 * @param \WP_Post_Type $type Supported type.
	 * @param int           $id Post ID.
	 * @param int[]         $ids Requested term IDs.
	 * @return \WP_Error|null
	 */
	private function rest_permission( \WP_Post_Type $type, int $id, array $ids ): ?\WP_Error {
		$request = new \WP_REST_Request( 'PATCH', PostTypes::endpoint( $type ) . '/' . $id );
		foreach ( array( 'status', 'categories' ) as $field ) {
			if ( isset( $this->patch[ $field ] ) ) {
				$request->set_param( $field, $this->patch[ $field ] );
			}
		}
		$request->set_param( 'id', $id );
		$request->set_param( 'tags', $ids );
		$authorized = false;
		$probe      = static function ( $result, $dispatched, $route, $handler ) use ( $request, &$authorized ) {
			unset( $route );
			if ( null !== $result || $dispatched !== $request ) {
				return $result;
			}
			unset( $handler );
			$authorized = true;
			return new \WP_REST_Response( null, 204 );
		};
		// Run after write-denial filters, then prevent the controller's full-set save.
		add_filter( 'rest_dispatch_request', $probe, PHP_INT_MAX, 4 );
		try {
			$response = $this->dispatch_write( $request );
		} finally {
			remove_filter( 'rest_dispatch_request', $probe, PHP_INT_MAX );
		}
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		return $authorized ? null : new \WP_Error( 'cannot_assign_tags', __( 'The REST write policy did not authorize this tag update.', 'power' ) );
	}

	/**
	 * Plan only relationships that actually need a change.
	 *
	 * @since 0.21.0
	 *
	 * @param array<string, mixed> $current Fresh edit-context REST values.
	 * @return \WP_Error|null
	 */
	public function plan( array $current ): ?\WP_Error {
		$ids = $this->tag_ids( $current );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$this->add    = array_values( array_unique( array_diff( $this->patch['tags_add'] ?? array(), $ids ) ) );
		$this->remove = array_values( array_unique( array_intersect( $this->patch['tags_remove'] ?? array(), $ids ) ) );
		return null;
	}

	/**
	 * Whether the planned delta changes any relationships.
	 *
	 * @since 0.21.0
	 *
	 * @return bool
	 */
	public function needs_write(): bool {
		return array() !== $this->add || array() !== $this->remove;
	}

	/**
	 * Apply native incremental operations, reauthorizing before each mutation.
	 *
	 * @since 0.21.0
	 *
	 * @param \WP_Post_Type $type Supported type.
	 * @param int           $id Post ID.
	 * @return \WP_Error|null
	 */
	public function apply( \WP_Post_Type $type, int $id ): ?\WP_Error {
		foreach ( array(
			'add'    => $this->add,
			'remove' => $this->remove,
		) as $operation => $ids ) {
			if ( array() === $ids ) {
				continue;
			}
			$permission = $this->check( $type, $id );
			if ( null !== $permission ) {
				return $permission;
			}
			$this->attempted = true;
			$result          = 'add' === $operation ?
				wp_set_object_terms( $id, $ids, $this->taxonomy, true ) :
				wp_remove_object_terms( $id, $ids, $this->taxonomy );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( ( 'add' === $operation && ! is_array( $result ) ) || ( 'remove' === $operation && true !== $result ) ) {
				return new \WP_Error( 'tag_delta_write_failed', __( 'The tag operation failed. Some changes may already have been applied; inspect the result before retrying.', 'power' ) );
			}
		}
		return null;
	}

	/**
	 * Whether failure may have followed a partial native mutation.
	 *
	 * @since 0.21.0
	 *
	 * @return bool
	 */
	public function was_attempted(): bool {
		return $this->attempted;
	}

	/**
	 * Verify requested deltas only; unrelated retained tags are not failures.
	 *
	 * @since 0.21.0
	 *
	 * @param array<string, mixed> $stored Fresh final REST state.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function differences( array $stored ) {
		$ids = $this->tag_ids( $stored );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$entries = array();
		foreach ( array(
			'tags_add'    => true,
			'tags_remove' => false,
		) as $field => $expected ) {
			foreach ( array_unique( $this->patch[ $field ] ?? array() ) as $id ) {
				$present = in_array( $id, $ids, true );
				if ( $present !== $expected ) {
					$entries[] = array(
						'field'     => $field,
						'reason'    => 'not_stored',
						'requested' => $id,
						'stored'    => $present,
					);
				}
			}
		}
		return $entries;
	}

	/**
	 * Refuse missing or malformed state rather than guessing a complete set.
	 *
	 * @param array<string, mixed> $values Edit-context REST values.
	 * @return int[]|\WP_Error
	 */
	private function tag_ids( array $values ) {
		if ( isset( $values['tags'] ) && is_array( $values['tags'] ) ) {
			foreach ( $values['tags'] as $id ) {
				if ( ! is_int( $id ) || $id < 1 ) {
					return new \WP_Error( 'post_tag_state_unavailable', __( 'The endpoint returned invalid tag IDs; tag state cannot be verified.', 'power' ) );
				}
			}
			return array_values( $values['tags'] );
		}
		return new \WP_Error( 'post_tag_state_unavailable', __( 'The endpoint did not expose tag IDs; tag state cannot be verified.', 'power' ) );
	}
}
