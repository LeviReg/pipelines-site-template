<?php
/**
 * Create/update input schemas for Power post-type write abilities.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class WriteSchema
 */
final class WriteSchema {

	/**
	 * Shared input schema for create and update operations.
	 *
	 * Every public post type gets the fields its REST endpoint accepts, including
	 * taxonomies, meta, and fields other plugins register. A type with no REST
	 * controller gets the six core fields.
	 *
	 * @since 0.17.0
	 *
	 * @param \WP_Post_Type $post_type Post type object.
	 * @param string        $action    Either `create` or `update`.
	 * @return array JSON Schema object for write operations.
	 */
	public static function for_type( \WP_Post_Type $post_type, string $action ): array {
		return ( new PostWriteSchemaBuilder() )->build( $post_type, $action );
	}
}
