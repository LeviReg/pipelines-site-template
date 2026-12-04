<?php
/**
 * REST-visible taxonomies the term abilities may touch.
 *
 * Matches `WP_REST_Terms_Controller::check_is_taxonomy_allowed()`: a taxonomy
 * is allowed when `show_in_rest` is set. The collection route matches
 * `rest_get_route_for_taxonomy_items()`: `rest_namespace` plus `rest_base`,
 * falling back to `wp/v2` and the taxonomy name.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Terms;

defined( 'ABSPATH' ) || exit;

/**
 * Class Taxonomies
 */
final class Taxonomies {

	/**
	 * Most terms one manage-terms call may create.
	 *
	 * Same cap as comment moderation: one approval covers the whole call.
	 *
	 * @var int
	 */
	const MAX_TERMS = 50;

	/**
	 * REST taxonomies that are not terms on a post.
	 *
	 * `nav_menu` is created through the menus controller. `wp_pattern_category`
	 * belongs to patterns, not to posts the agent can write.
	 *
	 * @var string[]
	 */
	const EXCLUDED = array( 'nav_menu', 'wp_pattern_category' );

	/**
	 * Whether this slug is a taxonomy WordPress exposes in the REST API.
	 *
	 * Same gate as `WP_REST_Terms_Controller::check_is_taxonomy_allowed()`.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return bool
	 */
	public static function is_allowed( string $taxonomy ): bool {
		if ( in_array( $taxonomy, self::EXCLUDED, true ) ) {
			return false;
		}

		$object = self::registered( $taxonomy );

		return is_object( $object ) && ! empty( $object->show_in_rest );
	}

	/**
	 * Slugs of taxonomies exposed in the REST API, in registration order.
	 *
	 * @since 0.22.0
	 *
	 * @return string[]
	 */
	public static function slugs(): array {
		if ( ! function_exists( 'get_taxonomies' ) ) {
			return array();
		}

		$names = get_taxonomies( array( 'show_in_rest' => true ), 'names' );
		$slugs = array();
		foreach ( $names as $name ) {
			if ( '' !== $name && ! in_array( $name, self::EXCLUDED, true ) ) {
				$slugs[] = $name;
			}
		}

		return $slugs;
	}

	/**
	 * JSON Schema for the `taxonomy` argument.
	 *
	 * The enum is the REST-visible slugs registered when the ability registers.
	 *
	 * @since 0.22.0
	 *
	 * @param string $description Field description.
	 * @return array<string, mixed>
	 */
	public static function input_property( string $description ): array {
		$property = array(
			'type'        => 'string',
			'description' => $description,
		);
		$slugs    = self::slugs();
		if ( array() !== $slugs ) {
			$property['enum'] = $slugs;
		}

		return $property;
	}

	/**
	 * REST collection path for a REST-visible taxonomy.
	 *
	 * Uses `rest_get_route_for_taxonomy_items()` when WordPress provides it,
	 * so the `rest_route_for_taxonomy_items` filter applies. Otherwise builds
	 * the same path core does: `/{rest_namespace}/{rest_base}`.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return string Empty when the slug is not REST-visible.
	 */
	public static function endpoint( string $taxonomy ): string {
		if ( ! self::is_allowed( $taxonomy ) ) {
			return '';
		}

		if ( function_exists( 'rest_get_route_for_taxonomy_items' ) ) {
			return rest_get_route_for_taxonomy_items( $taxonomy );
		}

		$object = self::object( $taxonomy );
		if ( ! is_object( $object ) ) {
			return '';
		}

		$namespace = ! empty( $object->rest_namespace ) ? (string) $object->rest_namespace : 'wp/v2';
		$base      = ! empty( $object->rest_base ) ? (string) $object->rest_base : (string) $object->name;

		return '/' . $namespace . '/' . $base;
	}

	/**
	 * REST-visible taxonomy slug from raw ability input, or ''.
	 *
	 * @param mixed $raw Raw `taxonomy` value.
	 * @return string
	 */
	public static function normalize( $raw ): string {
		$taxonomy = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';

		return self::is_allowed( $taxonomy ) ? $taxonomy : '';
	}

	/**
	 * Error for a missing or non-REST taxonomy.
	 *
	 * @since 0.22.0
	 *
	 * @return \WP_Error
	 */
	public static function unknown_error(): \WP_Error {
		return new \WP_Error(
			'term_taxonomy_invalid',
			__( 'Unknown taxonomy. Pass a taxonomy slug this site exposes in the REST API, such as "category" or "post_tag".', 'power' ),
			array( 'valid_taxonomies' => self::slugs() )
		);
	}

	/**
	 * Registered taxonomy object, when WordPress has it.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return object|null
	 */
	public static function object( string $taxonomy ) {
		if ( ! self::is_allowed( $taxonomy ) ) {
			return null;
		}

		return self::registered( $taxonomy );
	}

	/**
	 * Whether the current user may read terms in any REST-visible taxonomy.
	 *
	 * A permission probe with no taxonomy uses this. Reading one taxonomy
	 * still requires that taxonomy's `assign_terms` capability.
	 *
	 * @since 0.22.0
	 *
	 * @return bool
	 */
	public static function user_can_read_any(): bool {
		foreach ( self::slugs() as $taxonomy ) {
			$cap = self::assign_cap( $taxonomy );
			if ( '' !== $cap && current_user_can( $cap ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the current user may create terms in any REST-visible taxonomy.
	 *
	 * A permission probe with no taxonomy uses this. The capability matches
	 * `WP_REST_Terms_Controller::create_item_permissions_check()`: hierarchical
	 * taxonomies use `edit_terms`, flat ones use `assign_terms`.
	 *
	 * @since 0.22.0
	 *
	 * @return bool
	 */
	public static function user_can_create_any(): bool {
		foreach ( self::slugs() as $taxonomy ) {
			$cap = self::create_cap( $taxonomy );
			if ( '' !== $cap && current_user_can( $cap ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the taxonomy stores parent terms.
	 *
	 * Categories do. Tags do not, and the tags REST controller rejects `parent`.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return bool
	 */
	public static function is_hierarchical( string $taxonomy ): bool {
		$object = self::object( $taxonomy );

		return is_object( $object ) && ! empty( $object->hierarchical );
	}

	/**
	 * Capability that may read terms in this taxonomy.
	 *
	 * Core categories and tags both use `edit_posts` (`assign_terms`).
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return string Empty when the taxonomy is unknown.
	 */
	public static function assign_cap( string $taxonomy ): string {
		return self::cap( $taxonomy, 'assign_terms' );
	}

	/**
	 * Capability that may edit terms in this taxonomy.
	 *
	 * Core categories and tags both use `manage_categories` (`edit_terms`).
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return string Empty when the taxonomy is unknown.
	 */
	public static function edit_cap( string $taxonomy ): string {
		return self::cap( $taxonomy, 'edit_terms' );
	}

	/**
	 * Capability that may create terms in this taxonomy.
	 *
	 * Matches `WP_REST_Terms_Controller::create_item_permissions_check()`:
	 * hierarchical taxonomies use `edit_terms`, flat ones use `assign_terms`.
	 * For core categories that is `manage_categories`. For core tags it is
	 * `edit_posts`.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return string Empty when the taxonomy is unknown.
	 */
	public static function create_cap( string $taxonomy ): string {
		if ( self::is_hierarchical( $taxonomy ) ) {
			return self::edit_cap( $taxonomy );
		}

		return self::assign_cap( $taxonomy );
	}

	/**
	 * JSON Schema for registered term meta exposed in REST, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function meta_property(): ?array {
		if ( ! function_exists( 'get_registered_meta_keys' ) ) {
			return null;
		}

		$properties = array();
		foreach ( self::slugs() as $taxonomy ) {
			$registered = get_registered_meta_keys( 'term', $taxonomy );
			if ( array() === $registered ) {
				continue;
			}

			foreach ( $registered as $meta_key => $args ) {
				$property = self::meta_field_schema( $args );
				if ( null === $property ) {
					continue;
				}

				$property['description'] = sprintf(
					/* translators: %s: meta key name */
					__( 'Value for the "%s" term meta key.', 'power' ),
					$meta_key
				);
				$properties[ $meta_key ] = isset( $properties[ $meta_key ] )
					? self::combine_meta_schemas( $properties[ $meta_key ], $property )
					: $property;
			}
		}

		if ( array() === $properties ) {
			return null;
		}

		return array(
			'type'        => 'object',
			'description' => __( 'Registered term meta keys exposed in the REST API.', 'power' ),
			'properties'  => $properties,
		);
	}

	/**
	 * Keep every distinct schema for a meta key registered on more than one taxonomy.
	 *
	 * The create ability is shared, so one taxonomy's type must not reject a
	 * value that is valid for another taxonomy's key of the same name.
	 *
	 * @param array<string, mixed> $current  Schema already collected.
	 * @param array<string, mixed> $incoming Schema for the same key on another taxonomy.
	 * @return array<string, mixed>
	 */
	private static function combine_meta_schemas( array $current, array $incoming ): array {
		$options = array();
		foreach ( array( $current, $incoming ) as $schema ) {
			foreach ( self::meta_schema_branches( $schema ) as $branch ) {
				if ( ! in_array( $branch, $options, true ) ) {
					$options[] = $branch;
				}
			}
		}

		if ( 1 === count( $options ) ) {
			$single                = $options[0];
			$single['description'] = (string) ( $current['description'] ?? '' );

			return $single;
		}

		return array(
			'description' => (string) ( $current['description'] ?? '' ),
			'anyOf'       => $options,
		);
	}

	/**
	 * The alternative schemas inside a meta property.
	 *
	 * @param array<string, mixed> $schema Meta property schema.
	 * @return array<int, array<string, mixed>>
	 */
	private static function meta_schema_branches( array $schema ): array {
		if ( isset( $schema['anyOf'] ) && is_array( $schema['anyOf'] ) ) {
			$branches = array();
			foreach ( $schema['anyOf'] as $branch ) {
				if ( is_array( $branch ) ) {
					$branches[] = $branch;
				}
			}

			return $branches;
		}

		unset( $schema['description'] );

		return array( $schema );
	}

	/**
	 * JSON Schema for one registered meta key, matching WP_REST_Meta_Fields.
	 *
	 * Core does not store the REST schema on `$args['schema']`. It builds it
	 * from `type`, `single`, and an optional `show_in_rest['schema']` override.
	 * A multi-value key (`single` false) is an array of that type.
	 *
	 * @param array<string, mixed> $args Registered meta arguments.
	 * @return array<string, mixed>|null Null when the key is not exposed in REST.
	 */
	private static function meta_field_schema( array $args ): ?array {
		if ( empty( $args['show_in_rest'] ) ) {
			return null;
		}

		$rest_args = is_array( $args['show_in_rest'] ) ? $args['show_in_rest'] : array();
		$type      = ! empty( $args['type'] ) ? $args['type'] : null;
		$schema    = array(
			'type'        => $type,
			'description' => empty( $args['description'] ) ? '' : $args['description'],
			'default'     => $args['default'] ?? null,
		);

		if ( isset( $rest_args['schema'] ) && is_array( $rest_args['schema'] ) ) {
			$schema = array_merge( $schema, $rest_args['schema'] );
		}

		if ( ! empty( $schema['type'] ) ) {
			$type = $schema['type'];
		}

		if ( ! is_string( $type ) || ! in_array( $type, array( 'string', 'boolean', 'integer', 'number', 'array', 'object' ), true ) ) {
			return null;
		}

		$schema['type'] = $type;
		$single         = array_key_exists( 'single', $rest_args ) ? $rest_args['single'] : ( $args['single'] ?? false );
		if ( empty( $single ) ) {
			$schema = array(
				'type'  => 'array',
				'items' => $schema,
			);
		}

		return $schema;
	}

	/**
	 * A named capability from the taxonomy object.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @param string $which    Capability field on the taxonomy's cap object.
	 * @return string
	 */
	private static function cap( string $taxonomy, string $which ): string {
		$object = self::object( $taxonomy );
		if ( ! is_object( $object ) || ! isset( $object->cap ) || ! is_object( $object->cap ) ) {
			return '';
		}

		$cap = $object->cap->{$which} ?? '';

		return is_string( $cap ) ? $cap : '';
	}

	/**
	 * Registered taxonomy object, including ones hidden from REST.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return object|null
	 */
	private static function registered( string $taxonomy ) {
		if ( '' === $taxonomy || ! function_exists( 'get_taxonomy' ) ) {
			return null;
		}

		$object = get_taxonomy( $taxonomy );

		return is_object( $object ) ? $object : null;
	}
}
