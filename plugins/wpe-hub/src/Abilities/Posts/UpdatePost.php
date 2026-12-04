<?php
/**
 * Update abilities for REST-enabled WordPress post types.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;

/**
 * Class UpdatePost
 */
class UpdatePost extends AbstractAbility {

	/**
	 * {@inheritDoc}
	 */
	public function is_enabled(): bool {
		return Enable::posts();
	}

	/**
	 * {@inheritDoc}
	 */
	public function category(): string {
		return 'wordpress-content';
	}

	/**
	 * {@inheritDoc}
	 */
	public function audience(): Audience {
		return Audience::site();
	}

	/**
	 * Register update-{type} for every qualifying post type.
	 *
	 * @since 0.17.0
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( PostTypes::rest_public() as $post_type ) {
			$id_slug = PostTypes::ability_slug( PostTypes::rest_base( $post_type ) );
			if ( '' === $id_slug ) {
				continue;
			}

			$label    = $post_type->labels->singular_name ?? $post_type->name;
			$endpoint = PostTypes::endpoint( $post_type );
			$cap      = $post_type->cap;

			$this->register_update_ability( $id_slug, $label, $endpoint, $cap, $post_type );
		}
	}

	/**
	 * Register the update (PUT/PATCH) ability.
	 *
	 * @param string        $id_slug   The slugified ability-name segment for the post type.
	 * @param string        $label     The singular label.
	 * @param string        $endpoint  The REST endpoint path.
	 * @param \stdClass     $cap       The post type capability object.
	 * @param \WP_Post_Type $post_type The post type object.
	 * @return void
	 */
	private function register_update_ability( string $id_slug, string $label, string $endpoint, \stdClass $cap, \WP_Post_Type $post_type ): void {
		$schema = WriteSchema::for_type( $post_type, 'update' );

		$this->register_power_ability(
			'update-' . $id_slug,
			array(
				'label'               => sprintf(
					/* translators: %s: singular post type label */
					__( 'Update %s', 'power' ),
					$label
				),
				'description'         => $this->update_description( $label, $id_slug, $post_type, $schema ),
				'category'            => $this->category(),
				'input_schema'        => $schema,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => function ( $input ) use ( $endpoint, $id_slug, $post_type ) {
					$input = (array) $input;
					$id    = isset( $input['id'] ) ? (int) $input['id'] : 0;

					$refused = ( new RenderedContentGuard() )->check( $input['content'] ?? null, $id_slug, $this->stored_body( $id ) );
					if ( null !== $refused ) {
						return $refused;
					}

					$refused = ( new TermIdGuard() )->check( $input, $post_type->name, $id );
					if ( null !== $refused ) {
						return $refused;
					}

					$result = ( new ElementorCache() )->around_update(
						$input,
						$id,
						function () use ( $endpoint, $input, $id ) {
							return $this->execute_rest_request( 'PATCH', $endpoint, $input, $id );
						}
					);
					if ( is_wp_error( $result ) ) {
						return $result;
					}

					return ( new WriteResultProjection() )->shape( $result, $input );
				},
				'permission_callback' => static function () use ( $cap ) {
					return current_user_can( $cap->edit_posts );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Ability description for updating one record of this post type.
	 *
	 * The taxonomy sentences are included only when this type's endpoint accepts
	 * taxonomy fields. An update that sends a taxonomy list replaces that set.
	 *
	 * @param string        $label     Singular post type label.
	 * @param string        $id_slug   Ability-name slug for the post type.
	 * @param \WP_Post_Type $post_type Post type object.
	 * @param array         $schema    Update input schema already built for this type.
	 * @return string
	 */
	private function update_description( string $label, string $id_slug, \WP_Post_Type $post_type, array $schema ): string {
		$description = sprintf(
			/* translators: 1: singular post type label, 2: short-summary result description */
			__( 'Update an existing %1$s (identified by its numeric ID) via the WordPress REST API. This is a partial update: only the fields you provide are changed, and any field you omit is left untouched. Supports core fields plus registered meta and ACF values when exposed on this site. %2$s', 'power' ),
			$label,
			WriteResultProjection::summary_description( $id_slug )
		);

		if ( ( new PostWriteSchemaBuilder() )->schema_has_taxonomy_fields( $schema, $post_type ) ) {
			$description .= ' ' . __( 'Send each taxonomy as an array of integer term IDs. Sending a taxonomy replaces every term currently assigned in it. Include the full set.', 'power' );
		}

		return $description;
	}

	/**
	 * The body a post currently has saved, unfiltered (get_post() reads in
	 * `raw` context).
	 *
	 * RenderedContentGuard needs it to tell a write that would destroy block
	 * structure from one that cannot: only a post already stored as block
	 * source has delimiters to lose.
	 *
	 * Read only for a caller core would let edit this post, so the guard never
	 * answers ahead of the endpoint's own permission error, and never reports
	 * anything about a post the caller may not touch.
	 *
	 * @param int $id The post ID being updated.
	 * @return string The stored body, or an empty string when it is not ours to read.
	 */
	private function stored_body( int $id ): string {
		if ( $id <= 0 || ! current_user_can( 'edit_post', $id ) ) {
			return '';
		}

		$post = get_post( $id );

		return $post instanceof \WP_Post ? $post->post_content : '';
	}
}
