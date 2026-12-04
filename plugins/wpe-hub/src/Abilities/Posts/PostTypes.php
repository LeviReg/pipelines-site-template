<?php
/**
 * Qualifying public REST post types for Power post CRUD abilities.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostTypes
 */
final class PostTypes {

	/**
	 * Memoised {@see rest_public()} result for this request.
	 *
	 * @var \WP_Post_Type[]|null
	 */
	private static $rest_public = null;

	/**
	 * Public REST-enabled post types excluding attachments.
	 *
	 * @since 0.17.0
	 *
	 * @return \WP_Post_Type[]
	 */
	public static function rest_public(): array {
		if ( null !== self::$rest_public ) {
			return self::$rest_public;
		}

		$post_types = \get_post_types(
			array(
				'show_in_rest' => true,
				'public'       => true,
			),
			'objects'
		);

		$qualified = array();
		foreach ( $post_types as $post_type ) {
			if ( 'attachment' === $post_type->name ) {
				continue;
			}
			$qualified[] = $post_type;
		}

		self::$rest_public = $qualified;

		return $qualified;
	}

	/**
	 * Whether the user can edit any supported post type.
	 *
	 * Per-post permissions must still be checked before reading or writing.
	 *
	 * @since 0.21.0
	 *
	 * @return bool
	 */
	public static function can_edit_any(): bool {
		foreach ( self::rest_public() as $type ) {
			if ( current_user_can( $type->cap->edit_posts ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Drop the memoised post-type list.
	 *
	 * Intended for PHPUnit tearDown only.
	 *
	 * @internal
	 * @return void
	 */
	public static function reset(): void {
		self::$rest_public = null;
	}

	/**
	 * Slugify a REST base into the form wp_register_ability() accepts.
	 *
	 * @since 0.17.0
	 *
	 * @param string $rest_base The post type's REST base.
	 * @return string A `[a-z0-9-]` slug, or '' when none can be formed.
	 */
	public static function ability_slug( string $rest_base ): string {
		$slug = (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $rest_base ) );

		return trim( $slug, '-' );
	}

	/**
	 * REST collection path for a post type.
	 *
	 * @since 0.17.0
	 *
	 * @param \WP_Post_Type $post_type Post type object.
	 * @return string
	 */
	public static function endpoint( \WP_Post_Type $post_type ): string {
		$rest_base      = ! empty( $post_type->rest_base ) ? $post_type->rest_base : $post_type->name;
		$rest_namespace = ! empty( $post_type->rest_namespace ) ? $post_type->rest_namespace : 'wp/v2';

		return '/' . $rest_namespace . '/' . $rest_base;
	}

	/**
	 * REST base used to form the ability slug.
	 *
	 * @since 0.17.0
	 *
	 * @param \WP_Post_Type $post_type Post type object.
	 * @return string
	 */
	public static function rest_base( \WP_Post_Type $post_type ): string {
		return ! empty( $post_type->rest_base ) ? (string) $post_type->rest_base : $post_type->name;
	}
}
