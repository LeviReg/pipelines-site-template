<?php
/**
 * Resolve editable REST-visible fields on an individual post.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Field exposure is resolved afresh for every post and every page.
 *
 * @since 0.21.0
 */
final class ContentSearchFields {
	/**
	 * Find registered metadata that is writable through REST.
	 *
	 * @since 0.21.0
	 *
	 * @param int    $post_id Post ID.
	 * @param string $type Post type.
	 * @return array<string, array<string, mixed>> Backing meta key => REST definition.
	 */
	public function meta( int $post_id, string $type ): array {
		if ( ! post_type_supports( $type, 'custom-fields' ) || ! function_exists( 'get_registered_meta_keys' ) ) {
			return array();
		}
		$registered = array_merge(
			get_registered_meta_keys( 'post', '' ),
			get_registered_meta_keys( 'post', $type )
		);
		$visible    = array();
		foreach ( $registered as $key => $definition ) {
			$field = $this->visible_meta( $post_id, $key, $definition );
			if ( null !== $field ) {
				$visible[ $key ] = $field;
			}
		}
		return $visible;
	}

	/**
	 * Apply REST visibility, schema and per-key edit permission.
	 *
	 * @param int                  $post_id Post ID.
	 * @param string               $key Backing key.
	 * @param array<string, mixed> $definition Registered meta definition.
	 * @return array<string, mixed>|null Writable REST definition.
	 */
	private function visible_meta( int $post_id, string $key, array $definition ): ?array {
		$rest = $definition['show_in_rest'] ?? false;
		if ( ! $rest || ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
			return null;
		}
		$schema = is_array( $rest ) ? ( $rest['schema'] ?? array() ) : array();
		$schema = is_array( $schema ) ? $schema : array();
		if ( ! $this->editable( $schema ) || ! $this->editable( $definition['schema'] ?? array() ) ) {
			return null;
		}
		$name = is_array( $rest ) ? ( $rest['name'] ?? $key ) : $key;
		if ( ! is_string( $name ) || '' === $name ) {
			return null;
		}
		$schema += is_array( $definition['schema'] ?? null ) ? $definition['schema'] : $definition;
		$schema += array( 'type' => 'string' );
		return array(
			'name'   => $name,
			'schema' => rest_default_additional_properties_to_false( $schema ),
		);
	}

	/**
	 * Find exposed ACF fields applicable to the actual post.
	 *
	 * @since 0.21.0
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, array<int, array{path: string, layouts: array<string, string>, schema: array}>> Physical keys and allowed layouts.
	 */
	public function acf( int $post_id ): array {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ||
			! function_exists( 'acf_get_setting' ) || ! function_exists( 'acf_get_field_type' ) ||
			! acf_get_setting( 'rest_api_enabled' ) ) {
			return array();
		}
		$groups = acf_get_field_groups( array( 'post_id' => $post_id ) );
		$paths  = array();
		foreach ( $groups as $group ) {
			if ( empty( $group['show_in_rest'] ) ) {
				continue;
			}
			foreach ( $this->acf_rest_fields( $group, $post_id ) as $field ) {
				$this->acf_field_paths( $field, '', '/acf', $paths, array() );
			}
		}
		return $paths;
	}

	/**
	 * Apply ACF's contextual REST selection before resolving backing values.
	 *
	 * @param array $group Applicable field group.
	 * @param int   $post_id Actual post ID.
	 * @return array Effective read-visible fields.
	 */
	private function acf_rest_fields( array $group, int $post_id ): array {
		$fields = acf_get_fields( (string) ( $group['key'] ?? '' ) );
		if ( ! is_array( $fields ) ) {
			return array();
		}
		$fields = array_filter( $fields, array( $this, 'acf_editable' ) );
		return (array) apply_filters(
			'acf/rest/get_fields',
			$fields,
			array(
				'type'     => 'post',
				'sub_type' => get_post_type( $post_id ),
				'id'       => $post_id,
			),
			'GET'
		);
	}

	/**
	 * Resolve the physical key for a nested ACF field without exposing
	 * bookkeeping keys or field names as text matches.
	 *
	 * @param mixed                                                                                         $field ACF definition.
	 * @param string                                                                                        $prefix Physical meta prefix.
	 * @param string                                                                                        $path Logical JSON pointer prefix.
	 * @param array<string, array<int, array{path: string, layouts: array<string, string>, schema: array}>> $paths Physical patterns.
	 * @param array<string, string>                                                                         $layouts Required physical layout keys and values.
	 * @return void
	 */
	private function acf_field_paths( $field, string $prefix, string $path, array &$paths, array $layouts ): void {
		if ( ! is_array( $field ) || empty( $field['name'] ) || ! $this->acf_editable( $field ) ) {
			return;
		}
		$name  = (string) $field['name'];
		$key   = $prefix . $name;
		$path .= '/' . self::escape( $name );
		$type  = (string) ( $field['type'] ?? 'text' );
		if ( in_array( $type, array( 'group', 'repeater', 'flexible_content' ), true ) ) {
			if ( 'flexible_content' === $type ) {
				$this->acf_layout_paths( $field, $key, $path, $paths, $layouts );
				return;
			}
			foreach ( $field['sub_fields'] ?? array() as $child ) {
				$child_prefix = 'group' === $type ? $key . '_' : $key . '_*_';
				$child_path   = 'group' === $type ? $path : $path . '/*';
				$this->acf_field_paths( $child, $child_prefix, $child_path, $paths, $layouts );
			}
			return;
		}
		$paths[ $key ][] = array(
			'path'    => $path,
			'layouts' => $layouts,
			'schema'  => function_exists( 'acf_get_field_rest_schema' ) ? acf_get_field_rest_schema( $field ) : array( 'type' => 'string' ),
		);
	}

	/**
	 * Map only the currently selected layout's physical subfields.
	 *
	 * @param array                                                                                         $field Flexible-content definition.
	 * @param string                                                                                        $key Physical prefix.
	 * @param string                                                                                        $path REST path.
	 * @param array<string, array<int, array{path: string, layouts: array<string, string>, schema: array}>> $paths Physical patterns.
	 * @param array<string, string>                                                                         $layouts Required layout names.
	 * @return void
	 */
	private function acf_layout_paths( array $field, string $key, string $path, array &$paths, array $layouts ): void {
		foreach ( $field['layouts'] ?? array() as $layout ) {
			if ( empty( $layout['name'] ) ) {
				continue;
			}
			$required                              = $layouts;
			$required[ $key . '_*_acf_fc_layout' ] = (string) $layout['name'];
			foreach ( $layout['sub_fields'] ?? array() as $child ) {
				$this->acf_field_paths( $child, $key . '_*_', $path . '/*', $paths, $required );
			}
		}
	}

	/**
	 * Resolve a stored ACF key to its logical record path.
	 *
	 * @since 0.21.0
	 *
	 * @param string                                                                                        $key Backing key.
	 * @param array<string, array<int, array{path: string, layouts: array<string, string>, schema: array}>> $paths ACF patterns.
	 * @param int                                                                                           $post_id Post ID.
	 * @param ContentSearchQuery                                                                            $query Database reader.
	 * @return array{path: string, schema: array}|null|\WP_Error Logical pointer and schema, if eligible.
	 */
	public function acf_path( string $key, array $paths, int $post_id, ContentSearchQuery $query ) {
		foreach ( $paths as $pattern => $definitions ) {
			$regex = '/^' . str_replace( '\*', '(\d+)', preg_quote( $pattern, '/' ) ) . '$/D';
			if ( 1 !== preg_match( $regex, $key, $matches ) ) {
				continue;
			}
			$indices = array_slice( $matches, 1 );
			foreach ( $definitions as $definition ) {
				$eligible = $this->layout_matches( $definition['layouts'], $indices, $post_id, $query );
				if ( is_wp_error( $eligible ) ) {
					return $eligible;
				}
				if ( $eligible ) {
					return array(
						'path'   => $this->fill_indices( $definition['path'], $indices ),
						'schema' => $definition['schema'],
					);
				}
			}
		}
		return null;
	}

	/**
	 * Enforce the actual layout for each nested flexible-content row.
	 *
	 * @param array<string, string> $layouts Required layout keys and names.
	 * @param string[]              $indices Captured row indices.
	 * @param int                   $post_id Post ID.
	 * @param ContentSearchQuery    $query Database reader.
	 * @return bool|\WP_Error Whether every layout matches.
	 */
	private function layout_matches( array $layouts, array $indices, int $post_id, ContentSearchQuery $query ) {
		foreach ( $layouts as $pattern => $expected ) {
			$actual = $query->acf_layout( $post_id, $this->fill_indices( $pattern, $indices ) );
			if ( is_wp_error( $actual ) ) {
				return $actual;
			}
			if ( $expected !== $actual ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Substitute captured row indices into a physical key or pointer.
	 *
	 * @param string   $pattern Key or pointer with numeric wildcards.
	 * @param string[] $indices Captured indices.
	 * @return string Actual key or pointer.
	 */
	private function fill_indices( string $pattern, array $indices ): string {
		foreach ( $indices as $index ) {
			$position = strpos( $pattern, '*' );
			if ( false === $position ) {
				break;
			}
			$pattern = substr_replace( $pattern, $index, $position, 1 );
		}
		return $pattern;
	}

	/**
	 * Check a field's own REST exposure and edit schema.
	 *
	 * @param array<string, mixed> $field Field definition.
	 * @return bool Writable REST field.
	 */
	private function acf_editable( array $field ): bool {
		if ( isset( $field['show_in_rest'] ) && false === $field['show_in_rest'] ) {
			return false;
		}
		$type = acf_get_field_type( (string) ( $field['type'] ?? 'text' ) );
		if ( ! is_object( $type ) || empty( $type->show_in_rest ) ) {
			return false;
		}
		if ( function_exists( 'acf_get_field_rest_schema' ) ) {
			$schema = acf_get_field_rest_schema( $field );
			if ( ! $this->editable( $schema ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Check edit context and readonly flags.
	 *
	 * @since 0.21.0
	 *
	 * @param mixed $schema REST schema.
	 * @return bool Whether a value can be read and edited.
	 */
	public function editable( $schema ): bool {
		if ( ! is_array( $schema ) ) {
			return true;
		}
		if ( ! empty( $schema['readonly'] ) || ! empty( $schema['readOnly'] ) ) {
			return false;
		}
		return ! isset( $schema['context'] ) || in_array( 'edit', (array) $schema['context'], true );
	}

	/**
	 * Honor nullable REST string schemas without treating numeric fields as text.
	 *
	 * @since 0.21.0
	 *
	 * @param array $schema REST schema.
	 * @return bool Whether the logical leaf may be a string.
	 */
	public function string_leaf( array $schema ): bool {
		$type = $schema['type'] ?? 'string';
		return 'string' === $type || ( is_array( $type ) && in_array( 'string', $type, true ) );
	}

	/**
	 * Escape a JSON Pointer segment.
	 *
	 * @since 0.21.0
	 *
	 * @param string $part JSON pointer segment.
	 * @return string Escaped segment.
	 */
	public static function escape( string $part ): string {
		return str_replace( array( '~', '/' ), array( '~0', '~1' ), $part );
	}
}
