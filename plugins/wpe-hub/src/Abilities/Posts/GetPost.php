<?php
/**
 * Get abilities for REST-enabled WordPress post types.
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
 * Class GetPost
 */
class GetPost extends AbstractAbility {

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
	 * Register get-{type} for every qualifying post type.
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

			$this->register_get_ability( $id_slug, $label, $endpoint, $cap );
		}
	}

	/**
	 * Register the single-item GET ability.
	 *
	 * @param string    $id_slug  The slugified ability-name segment for the post type.
	 * @param string    $label    The singular label.
	 * @param string    $endpoint The REST endpoint path.
	 * @param \stdClass $cap      The post type capability object.
	 * @return void
	 */
	private function register_get_ability( string $id_slug, string $label, string $endpoint, \stdClass $cap ): void {
		$this->register_power_ability(
			'get-' . $id_slug,
			array(
				'label'               => sprintf(
					/* translators: %s: singular post type label */
					__( 'Get %s', 'power' ),
					$label
				),
				'description'         => sprintf(
					/* translators: 1: singular post type label, 2: update-ability slug for this post type */
					__( 'Retrieve a single %1$s by its numeric ID, returning its full record from the WordPress REST API, or only the fields named in _fields. Use the list ability first if you do not already know the ID. The full record repeats the body as raw and rendered and carries fields other plugins add, so when you read many items, name only what you need in _fields, e.g. "id,content.raw" to edit the body. When you can edit the item, content, title and excerpt each carry raw (the stored source, exactly as saved) alongside rendered (the display HTML). content.raw carries <!-- wp:… --> block delimiters only when the item was saved as blocks; content.block_version 0 means the saved body has no block markup (classic HTML). The absence of delimiters alone is not evidence that this read or a save removed them. To change the body, edit content.raw and pass the result as content to update-%2$s. Never send content.rendered back: it is display output, and saving it replaces the block layout with plain HTML.', 'power' ),
					$label,
					$id_slug
				),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id'      => array(
							'type'        => 'integer',
							'description' => __( 'The post ID to retrieve.', 'power' ),
						),
						'_fields' => array(
							'type'        => 'string',
							'description' => __( 'Comma-separated list of fields to return, e.g. "id,content.raw" or "id,title,meta". A dot selects part of a field: content.raw returns content with only raw. Default: the full record. content.raw, title.raw and excerpt.raw are returned only when you can edit the item.', 'power' ),
						),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => function ( $input ) use ( $endpoint ) {
					$input = (array) $input;
					$id    = isset( $input['id'] ) ? (int) $input['id'] : 0;

					$input['context'] = $this->item_read_context( $id );

					$record = $this->execute_rest_request( 'GET', $endpoint, $input, $id );
					if ( ! isset( $input['_fields'] ) || ! is_array( $record ) ) {
						return $record;
					}

					return $this->project_fields( $record, (string) $input['_fields'] );
				},
				'permission_callback' => static function () use ( $cap ) {
					return current_user_can( $cap->read );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * The REST context a single-item read should run under.
	 *
	 * The read and write abilities must return the same content representation:
	 * update answers in `edit` context (content.raw, the stored block source),
	 * so get must too, or the only thing an agent can read is the rendered HTML
	 * it must never write back. `edit` is requested exactly when core's own
	 * permission check for that context would allow it
	 * (WP_REST_Posts_Controller::check_update_permission), so the request never
	 * fails with rest_forbidden_context; a caller who cannot edit keeps `view`.
	 *
	 * @param int $id The post ID being read.
	 * @return string Either `edit` or `view`.
	 */
	private function item_read_context( int $id ): string {
		return current_user_can( 'edit_post', $id ) ? 'edit' : 'view';
	}

	/**
	 * Cut a record down to the requested `_fields`, as a REST HTTP response is.
	 *
	 * The posts controller honours `_fields` only for the fields it builds; keys a
	 * plugin adds in a `rest_prepare_{$post_type}` filter survive it. Core trims
	 * those in rest_filter_response_fields() on `rest_post_dispatch`, which
	 * serve_request() applies and rest_do_request() does not.
	 *
	 * @param array  $record The record the REST endpoint returned.
	 * @param string $fields The caller's comma-separated `_fields`.
	 * @return array
	 */
	private function project_fields( array $record, string $fields ): array {
		$request = new \WP_REST_Request( 'GET' );
		$request->set_param( '_fields', $fields );

		return (array) rest_filter_response_fields( new \WP_REST_Response( $record ), rest_get_server(), $request )->get_data();
	}
}
