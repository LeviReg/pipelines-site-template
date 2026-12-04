<?php
/**
 * List abilities for REST-enabled WordPress post types.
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
 * Class ListPosts
 */
class ListPosts extends AbstractAbility {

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
	 * Register list-{type} for every qualifying post type.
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

			$label = $post_type->labels->name ?? $post_type->name;

			$this->register_list_ability( $id_slug, $label, $post_type );
		}
	}

	/**
	 * Register the list (collection GET) ability.
	 *
	 * @param string        $id_slug   The slugified ability-name segment for the post type.
	 * @param string        $label     The plural label.
	 * @param \WP_Post_Type $post_type The post type.
	 * @return void
	 */
	private function register_list_ability( string $id_slug, string $label, \WP_Post_Type $post_type ): void {
		$endpoint = PostTypes::endpoint( $post_type );
		$cap      = $post_type->cap;

		$this->register_power_ability(
			'list-' . $id_slug,
			array(
				'label'               => sprintf(
					/* translators: %s: plural post type label */
					__( 'List %s', 'power' ),
					$label
				),
				'description'         => sprintf(
					/* translators: 1: plural post type label, 2: comma-separated default field list, 3: maximum response size in bytes, 4: get-ability slug for this post type */
					__( 'List %1$s. total is the exact match count. Filter by publish date with after and before, or by last-modified date with modified_after and modified_before; both bounds are exclusive, so items from 2024 are after 2023-12-31T23:59:59 and before 2025-01-01T00:00:00. Results are paginated (default 10 per page, maximum 100): request successive pages until a page returns fewer items than per_page, unless truncated is true. Each item is trimmed to %2$s by default — the body (content), custom fields (acf) and HAL links (_links) are omitted to keep the response small. Listing is a summary: use get-%4$s for one full record. Name those fields in _fields only when every item on the page needs them. When you can edit the items, content, title and excerpt carry both raw (the stored source, exactly as saved: block markup for items saved as blocks, classic HTML otherwise) and rendered (display HTML), the same shape get-%4$s returns; edit raw, never rendered. A page over %3$d bytes is shortened to what fits and marked truncated, with next_offset to continue; do not treat that short page as the end of the results. A single item over the limit is still refused: fetch that record with get-%4$s, or narrow _fields and retry.', 'power' ),
					$label,
					implode( ', ', PostListProjection::DEFAULT_FIELDS ),
					PostListProjection::MAX_RESPONSE_BYTES,
					$id_slug
				),
				'category'            => $this->category(),
				'input_schema'        => $this->list_input_schema( $id_slug ),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'items'       => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
							'total'       => array( 'type' => 'integer' ),
							'total_pages' => array( 'type' => 'integer' ),
						),
						PostListProjection::truncation_output_properties()
					),
				),
				'execute_callback'    => function ( $input ) use ( $endpoint, $cap, $post_type ) {
					$input       = (array) $input;
					$unsupported = $this->unsupported_date_filters( $input, $post_type );
					if ( null !== $unsupported ) {
						return $unsupported;
					}

					return $this->execute_list_request( $endpoint, $input, (string) $cap->edit_posts );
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
	 * Input schema for a list ability.
	 *
	 * @param string $id_slug The slugified ability-name segment for the post type.
	 * @return array
	 */
	private function list_input_schema( string $id_slug ): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'_fields'  => array(
					'type'        => 'string',
					'description' => sprintf(
						/* translators: 1: comma-separated default field list, 2: get-ability slug for this post type */
						__( 'Comma-separated list of fields to return for each item, e.g. "id,title" or "id,title,content". Default: %1$s. Naming a field here replaces the default entirely, so include everything you want. Fields other plugins add to an item, such as SEO or page-builder data, are returned only when named here; call get-%2$s without _fields to see every field an item has. Prefer get-%2$s for one post body or ACF record; add content, acf, or _links here only when you need them on every item. Asking for content or acf across a large page can exceed the response limit; the page is then trimmed and marked truncated. Use get-%2$s for a single oversized record.', 'power' ),
						implode( ',', PostListProjection::DEFAULT_FIELDS ),
						$id_slug
					),
				),
				'page'     => array(
					'type'        => 'integer',
					'description' => __( 'Which page of results to return (starts at 1). Default 1.', 'power' ),
				),
				'per_page' => array(
					'type'        => 'integer',
					'description' => __( 'Number of results per page. Default 10, minimum 1, maximum 100 (values above 100 are rejected). This endpoint is always paginated; iterate the page parameter to read more.', 'power' ),
				),
				'offset'   => array(
					'type'        => 'integer',
					'description' => __( 'Skip this many matching items before returning a page. Takes precedence over page. Use the next_offset from a truncated response to continue without skipping the omitted items.', 'power' ),
				),
				'search'   => array(
					'type'        => 'string',
					'description' => __( 'Search string to filter results by title or content. Default: no search filter.', 'power' ),
				),
				'status'   => array(
					'type'        => 'string',
					'description' => __( 'Filter by post status (e.g. publish, draft, pending, private, any). Default: publish. Statuses other than publish require the caller to have permission to read them.', 'power' ),
				),
				'author'   => array(
					'type'        => 'integer',
					'description' => __( 'Filter by author user ID. Default: no author filter (all authors).', 'power' ),
				),
				'orderby'  => array(
					'type'        => 'string',
					'description' => __( 'Sort field: date, title, id, modified, relevance. Default: date.', 'power' ),
				),
				'order'    => array(
					'type'        => 'string',
					'description' => __( 'Sort direction: asc or desc. Default: desc.', 'power' ),
				),
			) + $this->date_bound_properties(),
		);
	}

	/**
	 * Publish and modified date bounds for a list ability.
	 *
	 * Names and `format` match the posts collection's query params, so the
	 * Abilities API and the endpoint reject anything but an ISO8601 date-time.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function date_bound_properties(): array {
		return array(
			'after'           => array(
				'type'        => 'string',
				'format'      => 'date-time',
				'description' => __( 'Only items published after this date-time (exclusive). ISO8601, e.g. 2024-01-01T00:00:00; without a UTC offset it is the site\'s local time.', 'power' ),
			),
			'before'          => array(
				'type'        => 'string',
				'format'      => 'date-time',
				'description' => __( 'Only items published before this date-time (exclusive). Same format as after.', 'power' ),
			),
			'modified_after'  => array(
				'type'        => 'string',
				'format'      => 'date-time',
				'description' => __( 'Only items last modified after this date-time (exclusive). Same format as after.', 'power' ),
			),
			'modified_before' => array(
				'type'        => 'string',
				'format'      => 'date-time',
				'description' => __( 'Only items last modified before this date-time (exclusive). Same format as after.', 'power' ),
			),
		);
	}

	/**
	 * Dispatch a list request under the projection rules.
	 *
	 * Resolves the effective `_fields` (the caller's, or the lean default when
	 * they gave none) before dispatch so the endpoint never assembles fields
	 * nobody asked for, then shapes the items on the collection envelope.
	 * An oversized page is trimmed to what fits, with truncation metadata so
	 * the omitted tail is not mistaken for the end of the results.
	 *
	 * @param string               $endpoint The REST endpoint path.
	 * @param array<string, mixed> $input    Raw ability input.
	 * @param string               $edit_cap The post type's edit_posts capability.
	 * @return array{items: array, total: int, total_pages: int, truncated?: bool, requested?: int, returned?: int, next_offset?: int}|\WP_Error
	 */
	private function execute_list_request( string $endpoint, array $input, string $edit_cap ) {
		$projection = new PostListProjection();
		$fields     = $projection->effective_fields( $input );

		$input[ PostListProjection::REQUEST_KEY ] = $fields;
		$input['context']                         = $this->collection_read_context( $edit_cap );

		$resolved_params = array();
		$result          = $this->execute_collection_request( $endpoint, $input, $resolved_params );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $projection->apply_to_collection( $result, $fields, $resolved_params );
	}

	/**
	 * The REST context a collection read should run under.
	 *
	 * Same invariant as GetPost's item read: core gates `edit` on the
	 * collection with the post type's edit_posts capability.
	 *
	 * @param string $edit_cap The post type's edit_posts capability.
	 * @return string Either `edit` or `view`.
	 */
	private function collection_read_context( string $edit_cap ): string {
		return current_user_can( $edit_cap ) ? 'edit' : 'view';
	}

	/**
	 * Refuse a date filter the post type's collection does not declare.
	 *
	 * The posts endpoint applies a date bound only when it is one of the
	 * controller's collection params, and drops it silently otherwise. That
	 * would return an unfiltered page and total, so name the filter instead.
	 *
	 * @param array<string, mixed> $input     Ability input.
	 * @param \WP_Post_Type        $post_type The listed post type.
	 * @return \WP_Error|null The refusal, or null when every requested filter applies.
	 */
	private function unsupported_date_filters( array $input, \WP_Post_Type $post_type ): ?\WP_Error {
		$requested = array_keys( array_intersect_key( $input, $this->date_bound_properties() ) );
		if ( array() === $requested ) {
			return null;
		}

		$controller = $post_type->get_rest_controller();
		if ( ! $controller instanceof \WP_REST_Controller ) {
			return null;
		}

		$unsupported = array_values( array_diff( $requested, array_keys( $controller->get_collection_params() ) ) );
		if ( array() === $unsupported ) {
			return null;
		}

		return new \WP_Error(
			'list_filter_unsupported',
			sprintf(
				/* translators: 1: plural post type label, 2: comma-separated filter names */
				__( 'Nothing was listed: %1$s cannot be filtered by %2$s. Retry without these parameters.', 'power' ),
				$post_type->labels->name ?? $post_type->name,
				implode( ', ', $unsupported )
			),
			array(
				'status' => 400,
				'fields' => $unsupported,
			)
		);
	}
}
