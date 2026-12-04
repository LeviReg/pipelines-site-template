<?php
/**
 * Builds create/update input schemas for Power post-type CRUD abilities.
 *
 * Starts from the fields the post type's REST endpoint accepts, with Power's
 * descriptions on top, and adds ACF fields, which ACF only registers in REST
 * once a REST request is dispatched.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostWriteSchemaBuilder
 */
class PostWriteSchemaBuilder {

	/**
	 * JSON Schema keywords kept from a REST endpoint arg.
	 *
	 * @since 0.21.0
	 */
	const SCHEMA_KEYWORDS = array( 'type', 'description', 'format', 'enum', 'items', 'properties' );

	/**
	 * Endpoint fields hidden from the agent.
	 *
	 * @since 0.21.0
	 */
	const HIDDEN_FIELDS = array( 'password', 'date_gmt', 'ping_status' );

	/**
	 * Registered meta keys hidden from the agent.
	 *
	 * @since 0.21.0
	 */
	const HIDDEN_META_KEYS = array( '_acf_changed' );

	/**
	 * Fields of the write schema used when there is no REST endpoint to build from.
	 *
	 * @since 0.21.0
	 */
	const CORE_FIELDS = array( 'title', 'content', 'excerpt', 'status', 'slug', 'date' );

	/**
	 * Build the input schema for a create or update ability.
	 *
	 * @param \WP_Post_Type $post_type Post type object.
	 * @param string        $action    Either `create` or `update`.
	 * @return array JSON Schema object.
	 */
	public function build( \WP_Post_Type $post_type, string $action ): array {
		$controller = $post_type->get_rest_controller();
		$properties = $controller instanceof \WP_REST_Controller
			? $this->endpoint_properties( $controller, $action )
			: $this->core_properties( $action );
		$properties = $this->note_term_replacement( $properties, $post_type, $action );

		// ACF only adds its REST field on wp/v2 routes. Offering it elsewhere makes the write fail.
		if ( $this->exposes_acf( $post_type ) ) {
			$acf = $this->acf_property( $post_type->name, $action );
			if ( null !== $acf ) {
				$properties['acf'] = $acf;
			}
		}

		/**
		 * Filter the write input schema for a Power post-type ability.
		 *
		 * @param array         $schema    JSON Schema object.
		 * @param \WP_Post_Type $post_type Post type object.
		 * @param string        $action    `create` or `update`.
		 */
		return apply_filters( 'power_abilities_post_write_schema', $this->schema( $properties, $action ), $post_type, $action );
	}

	/**
	 * Apply Power's description for a known field without replacing the endpoint type.
	 *
	 * @since 0.22.0
	 *
	 * @param array<string, mixed>      $schema Endpoint schema for the field.
	 * @param array<string, mixed>|null $own    Power's property, or null when it has none.
	 * @return array<string, mixed>
	 */
	private function overlay_own( array $schema, ?array $own ): array {
		if ( null === $own ) {
			return $schema;
		}

		// An own type replaces the endpoint's schema, e.g. a plain string for title.
		return isset( $own['type'] ) ? $own : array_merge( $schema, $own );
	}

	/**
	 * Whether a schema already built for this post type includes a taxonomy field.
	 *
	 * Reads the schema from `build()` so the ability description does not ask
	 * the REST controller for endpoint args a second time.
	 *
	 * @since 0.22.0
	 *
	 * @param array         $schema    JSON Schema object from `build()`.
	 * @param \WP_Post_Type $post_type Post type object.
	 * @return bool
	 */
	public function schema_has_taxonomy_fields( array $schema, \WP_Post_Type $post_type ): bool {
		$properties = $schema['properties'] ?? array();
		if ( ! is_array( $properties ) || ! function_exists( 'get_object_taxonomies' ) ) {
			return false;
		}

		foreach ( get_object_taxonomies( $post_type->name, 'objects' ) as $taxonomy ) {
			if ( empty( $taxonomy->show_in_rest ) ) {
				continue;
			}

			$field = ! empty( $taxonomy->rest_base ) ? $taxonomy->rest_base : $taxonomy->name;
			if ( isset( $properties[ $field ] ) && is_array( $properties[ $field ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Tell an update that a taxonomy list replaces the terms already assigned.
	 *
	 * @param array<string, array> $properties Schema properties keyed by field name.
	 * @param \WP_Post_Type        $post_type  Post type object.
	 * @param string               $action     Either `create` or `update`.
	 * @return array<string, array>
	 */
	private function note_term_replacement( array $properties, \WP_Post_Type $post_type, string $action ): array {
		if ( 'update' !== $action || ! function_exists( 'get_object_taxonomies' ) ) {
			return $properties;
		}

		$sentence = __( 'Sending this list replaces every term currently assigned in this taxonomy. Include the full set.', 'power' );
		foreach ( get_object_taxonomies( $post_type->name, 'objects' ) as $taxonomy ) {
			if ( empty( $taxonomy->show_in_rest ) ) {
				continue;
			}

			$field = ! empty( $taxonomy->rest_base ) ? $taxonomy->rest_base : $taxonomy->name;
			if ( ! isset( $properties[ $field ] ) ) {
				continue;
			}

			$current                             = (string) ( $properties[ $field ]['description'] ?? '' );
			$properties[ $field ]['description'] = '' === $current ? $sentence : $current . ' ' . $sentence;
		}

		return $properties;
	}

	/**
	 * Whether ACF will accept an `acf` object on this post type's REST route.
	 *
	 * ACF's REST layer only serves the `wp/v2` namespace.
	 *
	 * @param \WP_Post_Type $post_type Post type object.
	 * @return bool
	 */
	private function exposes_acf( \WP_Post_Type $post_type ): bool {
		$namespace = $post_type->rest_namespace;

		// False and an empty string are the unset namespace, which core serves as wp/v2.
		return ! is_string( $namespace ) || '' === $namespace || 'wp/v2' === $namespace;
	}

	/**
	 * Wrap properties in an object schema, requiring the post ID on update.
	 *
	 * @param array<string, array> $properties Schema properties keyed by field name.
	 * @param string               $action     Either `create` or `update`.
	 * @return array JSON Schema object.
	 */
	private function schema( array $properties, string $action ): array {
		if ( 'create' === $action ) {
			return array(
				'type'       => 'object',
				'properties' => $properties,
			);
		}

		$properties['id'] = array(
			'type'        => 'integer',
			'description' => __( 'The ID of the post to update.', 'power' ),
		);

		return array(
			'type'       => 'object',
			'properties' => $properties,
			'required'   => array( 'id' ),
		);
	}

	/**
	 * The core fields as plain schemas, with Power's descriptions.
	 *
	 * @param string $action Either `create` or `update`.
	 * @return array<string, array> Schema properties keyed by field name.
	 */
	private function core_properties( string $action ): array {
		$own                   = $this->own_properties( $action );
		$own['date']['format'] = 'date-time';

		return array_map(
			static function ( array $property ): array {
				return $property + array( 'type' => 'string' );
			},
			array_intersect_key( $own, array_flip( self::CORE_FIELDS ) )
		);
	}

	/**
	 * The REST endpoint's args for a create or update.
	 *
	 * @param \WP_REST_Controller $controller The post type's REST controller.
	 * @param string              $action     Either `create` or `update`.
	 * @return array<string, mixed> Endpoint args keyed by field name.
	 */
	private function endpoint_args( \WP_REST_Controller $controller, string $action ): array {
		$method = 'create' === $action ? \WP_REST_Server::CREATABLE : \WP_REST_Server::EDITABLE;

		return $controller->get_endpoint_args_for_item_schema( $method );
	}

	/**
	 * Fields the post type's REST endpoint accepts, described for the agent.
	 *
	 * @param \WP_REST_Controller $controller The post type's REST controller.
	 * @param string              $action     Either `create` or `update`.
	 * @return array<string, array> Schema properties keyed by field name.
	 */
	private function endpoint_properties( \WP_REST_Controller $controller, string $action ): array {
		$properties = array();
		foreach ( $this->endpoint_args( $controller, $action ) as $name => $arg ) {
			if ( is_array( $arg ) ) {
				$properties[ $name ] = $this->schema_keywords( $arg );
			}
		}

		$properties = $this->hide( $properties );

		foreach ( $this->own_properties( $action ) as $name => $property ) {
			if ( isset( $properties[ $name ] ) ) {
				$properties[ $name ] = $this->overlay_own( $properties[ $name ], $property );
			}
		}

		return $properties;
	}

	/**
	 * An endpoint arg reduced to JSON Schema keywords, without read-only nested properties.
	 *
	 * @param array<string, mixed> $arg REST endpoint arg.
	 * @return array<string, mixed>
	 */
	private function schema_keywords( array $arg ): array {
		$schema = array_intersect_key( $arg, array_flip( self::SCHEMA_KEYWORDS ) );

		if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			$schema['items'] = $this->schema_keywords( $schema['items'] );
		}

		if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
			$properties = array();
			foreach ( $schema['properties'] as $name => $property ) {
				if ( is_array( $property ) && empty( $property['readonly'] ) ) {
					$properties[ $name ] = $this->schema_keywords( $property );
				}
			}
			$schema['properties'] = $properties;
		}

		return $schema;
	}

	/**
	 * Remove hidden fields and meta keys, and meta that has no keys left.
	 *
	 * @param array<string, array> $properties Schema properties keyed by field name.
	 * @return array<string, array>
	 */
	private function hide( array $properties ): array {
		// Hiding only steers the agent; the guard still lets these fields through if sent.
		$properties = array_diff_key( $properties, array_flip( self::HIDDEN_FIELDS ) );

		if ( isset( $properties['meta'] ) ) {
			$meta = array_diff_key( (array) ( $properties['meta']['properties'] ?? array() ), array_flip( self::HIDDEN_META_KEYS ) );
			if ( array() === $meta ) {
				unset( $properties['meta'] );
			} else {
				$properties['meta']['properties'] = $this->describe_meta( $meta );
			}
		}

		return $properties;
	}

	/**
	 * Give meta keys registered without a description one naming the key.
	 *
	 * @param array<string, array> $meta Meta key schemas keyed by meta key.
	 * @return array<string, array>
	 */
	private function describe_meta( array $meta ): array {
		foreach ( $meta as $meta_key => $property ) {
			if ( '' === (string) ( $property['description'] ?? '' ) ) {
				$meta[ $meta_key ]['description'] = sprintf(
					/* translators: %s: meta key name */
					__( 'Value for the "%s" meta key.', 'power' ),
					$meta_key
				);
			}
		}

		return $meta;
	}

	/**
	 * Power's descriptions for endpoint fields, and plain string types for the rendered text fields.
	 *
	 * @param string $action Either `create` or `update`.
	 * @return array<string, array> Schema properties keyed by field name.
	 */
	private function own_properties( string $action ): array {
		$create = 'create' === $action;

		return array(
			'title'          => array(
				'type'        => 'string',
				'description' => __( 'The title of the post.', 'power' ),
			),
			'content'        => array(
				'type'        => 'string',
				'description' => __( 'The stored body of the post: Gutenberg block markup (with its <!-- wp:… --> delimiters) or plain HTML. When editing an existing item, start from the content.raw the get ability returned and send the modified source here. Never send content.rendered — it is display output, and saving it replaces the block layout.', 'power' ),
			),
			'excerpt'        => array(
				'type'        => 'string',
				'description' => __( 'A short excerpt or summary.', 'power' ),
			),
			'status'         => array(
				'type'        => 'string',
				'description' => $create
					? __( 'Post status: publish, draft, pending, private, or future (needs a future date). Omit to create a draft. Use publish to make content publicly visible.', 'power' )
					: __( 'Post status: publish, draft, pending, private, or future (needs a future date). Omit to keep the current status. Use publish to make content publicly visible.', 'power' ),
			),
			'slug'           => array(
				'description' => __( 'URL-friendly slug for the post.', 'power' ),
			),
			'template'       => array(
				'description' => $create
					? __( 'The theme template file to display the post with. Omit to use the theme\'s default template.', 'power' )
					: __( 'The theme template file to display the post with. Omit to keep the current template; send an empty string to switch back to the theme\'s default template.', 'power' ),
			),
			'date'           => array(
				'description' => __( 'Only send to schedule the post (a future date) or to backdate it. Omit otherwise.', 'power' ),
			),
			'format'         => array(
				'description' => $create
					? __( 'The post format. Omit for standard.', 'power' )
					: __( 'The post format. Omit to keep the current format.', 'power' ),
			),
			'sticky'         => array(
				'description' => $create
					? __( 'Whether the post is sticky. Omit for a post that is not sticky.', 'power' )
					: __( 'Whether the post is sticky. Omit to keep the current setting.', 'power' ),
			),
			'comment_status' => array(
				'description' => $create
					? __( 'Whether comments are open on the post. Omit to use the site\'s default (closed for pages).', 'power' )
					: __( 'Whether comments are open on the post. Omit to keep the current setting.', 'power' ),
			),
			'featured_media' => array(
				'description' => __( 'Attachment ID for the featured image. Use 0 to remove.', 'power' ),
			),
			'author'         => array(
				'description' => __( 'User ID of the post author.', 'power' ),
			),
			'parent'         => array(
				'description' => __( 'Parent post ID for hierarchical post types.', 'power' ),
			),
			'menu_order'     => array(
				'description' => __( 'Menu order for the post.', 'power' ),
			),
			'meta'           => array(
				'description' => __( 'Registered post meta keys exposed in the REST API.', 'power' ),
			),
			'categories'     => array(
				'description' => __( 'Category term IDs assigned to this post.', 'power' ),
			),
			'tags'           => array(
				'description' => __( 'Tag term IDs assigned to this post.', 'power' ),
			),
		);
	}

	/**
	 * Schema for ACF field values when ACF exposes fields on this post type via REST.
	 *
	 * @param string $post_type Post type key.
	 * @param string $action    Either `create` or `update`.
	 * @return array|null Property schema, or null when ACF is inactive or has no REST fields.
	 */
	private function acf_property( string $post_type, string $action ): ?array {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return null;
		}

		$field_properties = $this->acf_field_properties( $post_type );
		if ( empty( $field_properties ) ) {
			return null;
		}

		// A required sibling would reject a partial update that the REST endpoint accepts.
		if ( 'update' === $action ) {
			foreach ( $field_properties as $name => $property ) {
				$field_properties[ $name ] = $this->relax_partial_acf( $property );
			}
		}

		return array(
			'type'        => 'object',
			'description' => __( 'ACF custom field values for this post type (same shape as the acf object on read).', 'power' ),
			'properties'  => $field_properties,
		);
	}

	/**
	 * Collect per-field ACF REST schemas for a post type.
	 *
	 * @param string $post_type Post type key.
	 * @return array<string, array> Field name => JSON Schema fragment.
	 */
	private function acf_field_properties( string $post_type ): array {
		$properties   = array();
		$field_groups = acf_get_field_groups(
			array(
				'post_type' => $post_type,
			)
		);

		foreach ( $field_groups as $field_group ) {
			if ( empty( $field_group['show_in_rest'] ) ) {
				continue;
			}

			$properties = array_merge( $properties, $this->acf_field_group_properties( $field_group ) );
		}

		return $properties;
	}

	/**
	 * Collect REST schemas for fields in one ACF field group.
	 *
	 * @param array<string, mixed> $field_group ACF field group definition.
	 * @return array<string, array> Field name => JSON Schema fragment.
	 */
	private function acf_field_group_properties( array $field_group ): array {
		$fields = acf_get_fields( $field_group['key'] ?? '' );
		if ( ! is_array( $fields ) ) {
			return array();
		}

		$properties = array();
		foreach ( $fields as $field ) {
			$field_schema = $this->acf_single_field_schema( $field );
			if ( null === $field_schema ) {
				continue;
			}

			$properties[ $field_schema['name'] ] = $field_schema['schema'];
		}

		return $properties;
	}

	/**
	 * Build the REST schema fragment for one ACF field.
	 *
	 * @param mixed $field ACF field definition.
	 * @return array{name: string, schema: array}|null Null when the field has no name.
	 */
	private function acf_single_field_schema( $field ): ?array {
		if ( ! is_array( $field ) ) {
			return null;
		}

		$name = (string) ( $field['name'] ?? '' );
		if ( '' === $name ) {
			return null;
		}

		$field_schema = array(
			'description' => (string) ( $field['label'] ?? $name ),
		);

		if ( function_exists( 'acf_get_field_rest_schema' ) ) {
			$field_schema = array_merge( $field_schema, acf_get_field_rest_schema( $field ) );
		} else {
			$field_schema['type'] = 'string';
		}

		return array(
			'name'   => $name,
			'schema' => $field_schema,
		);
	}

	/**
	 * Drop constraints that block a partial ACF update.
	 *
	 * @param array<string, mixed> $schema Field schema.
	 * @return array<string, mixed>
	 */
	private function relax_partial_acf( array $schema ): array {
		unset( $schema['required'], $schema['minItems'] );

		if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
			foreach ( $schema['properties'] as $name => $property ) {
				if ( is_array( $property ) ) {
					$schema['properties'][ $name ] = $this->relax_partial_acf( $property );
				}
			}
		}

		if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			$schema['items'] = $this->relax_partial_acf( $schema['items'] );
		}

		return $schema;
	}
}
