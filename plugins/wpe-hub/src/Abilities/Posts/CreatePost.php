<?php
/**
 * Create abilities for REST-enabled WordPress post types.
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
 * Class CreatePost
 */
class CreatePost extends AbstractAbility {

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
	 * Register create-{type} for every qualifying post type.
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

			$this->register_create_ability( $id_slug, $label, $endpoint, $cap, $post_type );
		}
	}

	/**
	 * Register the create (POST) ability.
	 *
	 * @param string        $id_slug   The slugified ability-name segment for the post type.
	 * @param string        $label     The singular label.
	 * @param string        $endpoint  The REST endpoint path.
	 * @param \stdClass     $cap       The post type capability object.
	 * @param \WP_Post_Type $post_type The post type object.
	 * @return void
	 */
	private function register_create_ability( string $id_slug, string $label, string $endpoint, \stdClass $cap, \WP_Post_Type $post_type ): void {
		$schema = WriteSchema::for_type( $post_type, 'create' );

		$this->register_power_ability(
			'create-' . $id_slug,
			array(
				'label'               => sprintf(
					/* translators: %s: singular post type label */
					__( 'Create %s', 'power' ),
					$label
				),
				'description'         => $this->create_description( $label, $id_slug, $post_type, $schema ),
				'category'            => $this->category(),
				'input_schema'        => $schema,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => function ( $input ) use ( $endpoint, $post_type ) {
					$input = (array) $input;

					$refused = ( new TermIdGuard() )->check( $input, $post_type->name );
					if ( null !== $refused ) {
						return $refused;
					}

					$result = $this->execute_rest_request( 'POST', $endpoint, $input );

					return ( new WriteResultProjection() )->shape( $result, $input );
				},
				'permission_callback' => static function () use ( $cap ) {
					return current_user_can( $cap->create_posts );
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
	 * Ability description for creating one record of this post type.
	 *
	 * The taxonomy sentence is included only when this type's endpoint accepts
	 * taxonomy fields. A type without them must not be told to send term IDs.
	 *
	 * @param string        $label     Singular post type label.
	 * @param string        $id_slug   Ability-name slug for the post type.
	 * @param \WP_Post_Type $post_type Post type object.
	 * @param array         $schema    Create input schema already built for this type.
	 * @return string
	 */
	private function create_description( string $label, string $id_slug, \WP_Post_Type $post_type, array $schema ): string {
		$description = sprintf(
			/* translators: 1: singular post type label, 2: short-summary result description */
			__( 'Create a new %1$s via the WordPress REST API. Only the fields you provide are set; anything omitted uses WordPress defaults. If you do not set status, the item is created as a draft (not published). Supports core fields plus registered meta and ACF values when exposed on this site. %2$s', 'power' ),
			$label,
			WriteResultProjection::summary_description( $id_slug )
		);

		if ( ( new PostWriteSchemaBuilder() )->schema_has_taxonomy_fields( $schema, $post_type ) ) {
			$description .= ' ' . __( 'Send each taxonomy as an array of integer term IDs.', 'power' );
		}

		return $description;
	}
}
