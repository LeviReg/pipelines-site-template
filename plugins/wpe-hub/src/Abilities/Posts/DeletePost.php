<?php
/**
 * Delete abilities for REST-enabled WordPress post types.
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
 * Class DeletePost
 */
class DeletePost extends AbstractAbility {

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
	 * Register delete-{type} for every qualifying post type.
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

			$this->register_delete_ability( $id_slug, $label, $endpoint, $cap );
		}
	}

	/**
	 * Register the delete ability.
	 *
	 * @param string    $id_slug  The slugified ability-name segment for the post type.
	 * @param string    $label    The singular label.
	 * @param string    $endpoint The REST endpoint path.
	 * @param \stdClass $cap      The post type capability object.
	 * @return void
	 */
	private function register_delete_ability( string $id_slug, string $label, string $endpoint, \stdClass $cap ): void {
		$this->register_power_ability(
			'delete-' . $id_slug,
			array(
				'label'               => sprintf(
					/* translators: %s: singular post type label */
					__( 'Delete %s', 'power' ),
					$label
				),
				'description'         => sprintf(
					/* translators: %s: singular post type label */
					__( 'Delete a %s by its numeric ID via the WordPress REST API. By default the item is moved to the trash (and can be restored); pass force=true to permanently delete it. Returns the trashed or deleted record.', 'power' ),
					$label
				),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id'    => array(
							'type'        => 'integer',
							'description' => __( 'The ID of the post to delete.', 'power' ),
						),
						'force' => array(
							'type'        => 'boolean',
							'description' => __( 'When true, permanently deletes the post instead of moving it to trash.', 'power' ),
						),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => function ( $input ) use ( $endpoint ) {
					$input = (array) $input;
					$id    = isset( $input['id'] ) ? (int) $input['id'] : 0;
					return $this->execute_rest_request( 'DELETE', $endpoint, $input, $id );
				},
				'permission_callback' => static function () use ( $cap ) {
					return current_user_can( $cap->delete_posts );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}
}
