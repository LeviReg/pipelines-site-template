<?php
/**
 * Read-only listing of REST-visible taxonomy terms.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Terms;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;
use WPE\AI\Power\Abilities\Posts\PostListProjection;

defined( 'ABSPATH' ) || exit;

/**
 * Class ReadTerms
 */
class ReadTerms extends AbstractAbility {

	/**
	 * Ability category this ability registers under.
	 *
	 * @var string
	 */
	const CATEGORY = 'wordpress-content';

	/**
	 * Fully-qualified id of the listing ability.
	 *
	 * @var string
	 */
	const ABILITY_READ = 'wp-engine-ai/read-terms';

	/**
	 * {@inheritDoc}
	 */
	public function is_enabled(): bool {
		return Enable::terms();
	}

	/**
	 * {@inheritDoc}
	 */
	public function category(): string {
		return self::CATEGORY;
	}

	/**
	 * {@inheritDoc}
	 */
	public function audience(): Audience {
		return Audience::site();
	}

	/**
	 * Register the read-only term listing ability.
	 *
	 * @since 0.20.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'read-terms',
			array(
				'label'               => __( 'Read terms', 'power' ),
				'description'         => sprintf(
					/* translators: 1: comma-separated default field list, 2: maximum response size in bytes */
					__( 'List terms in any content taxonomy this site exposes in the REST API. Pass taxonomy as the taxonomy slug: "category" for categories, "post_tag" for tags, or another REST-visible content slug. nav_menu and wp_pattern_category are not accepted. total is the exact match count. Each term is trimmed to %1$s by default; name other fields in _fields when you need them. A page of a flat taxonomy (such as tags) over %2$d bytes is shortened to what fits and marked truncated, with next_offset to continue. A page of a hierarchical taxonomy (such as categories) that large is refused: hierarchical taxonomies have no offset, so lower per_page or narrow _fields and retry. Do not pass offset for a hierarchical taxonomy. hide_empty defaults to false, so a term that is not assigned yet is still returned. Pass the returned ids on create and update under that taxonomy\'s REST field (categories, tags, or the taxonomy rest_base). When a term name does not exist yet, create it with manage-terms. Requires the taxonomy assign_terms capability (edit_posts for categories and tags).', 'power' ),
					implode( ', ', TermLister::DEFAULT_FIELDS ),
					PostListProjection::MAX_RESPONSE_BYTES
				),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'taxonomy' ),
					'properties' => array(
						'taxonomy'   => Taxonomies::input_property(
							__( 'The taxonomy slug to read. Any content taxonomy exposed in the REST API, including "category" and "post_tag". Menus and pattern categories are not accepted. Required.', 'power' )
						),
						'_fields'    => array(
							'type'        => 'string',
							'description' => sprintf(
								/* translators: %s: comma-separated default field list */
								__( 'Comma-separated list of fields to return for each term, e.g. "id,name". Default: %s. Naming a field here replaces the default entirely.', 'power' ),
								implode( ',', TermLister::DEFAULT_FIELDS )
							),
						),
						'page'       => array(
							'type'        => 'integer',
							'description' => __( 'Which page of results to return (starts at 1). Default 1.', 'power' ),
						),
						'per_page'   => array(
							'type'        => 'integer',
							'description' => __( 'Number of terms per page. Default 10, maximum 100. Values above 100 are rejected by WordPress.', 'power' ),
						),
						'offset'     => array(
							'type'        => 'integer',
							'description' => __( 'Skip this many matching terms before returning a page of a flat taxonomy (such as tags). A positive offset takes precedence over page. Use next_offset from a truncated response to continue. Ignored for hierarchical taxonomies (such as categories): WordPress does not support offset on them.', 'power' ),
						),
						'search'     => array(
							'type'        => 'string',
							'description' => __( 'Limit results to terms whose name matches this string.', 'power' ),
						),
						'orderby'    => array(
							'type'        => 'string',
							'description' => __( 'Sort field: id, include, name, slug, include_slugs, term_group, description, count. Default: name.', 'power' ),
						),
						'order'      => array(
							'type'        => 'string',
							'description' => __( 'Sort direction: asc or desc. Default: asc.', 'power' ),
						),
						'hide_empty' => array(
							'type'        => 'boolean',
							'description' => __( 'Whether to omit terms not assigned to any object. Default false, so a newly created term is still listed.', 'power' ),
						),
						'include'    => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'description' => __( 'Limit results to these term IDs.', 'power' ),
						),
						'exclude'    => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'description' => __( 'Exclude these term IDs.', 'power' ),
						),
						'slug'       => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => __( 'Limit results to terms with these slugs.', 'power' ),
						),
						'post'       => array(
							'type'        => 'integer',
							'description' => __( 'Limit results to terms assigned to this post ID.', 'power' ),
						),
						'parent'     => array(
							'type'        => 'integer',
							'description' => __( 'Limit a hierarchical taxonomy (such as categories) to children of this term ID. Use 0 for top-level terms. Ignored for flat taxonomies (such as tags).', 'power' ),
						),
					),
				),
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
				'execute_callback'    => array( $this, 'read_terms' ),
				'permission_callback' => array( $this, 'can_read_terms' ),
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
	 * Whether the current user may list terms for this input.
	 *
	 * A probe with no taxonomy is allowed when the user can assign terms in any
	 * REST-visible taxonomy. An unknown taxonomy is a no.
	 *
	 * @since 0.20.0
	 *
	 * @param mixed $input Ability input, when the Abilities API supplies it.
	 * @return bool
	 */
	public function can_read_terms( $input = null ): bool {
		$input    = is_array( $input ) ? $input : (array) $input;
		$taxonomy = Taxonomies::normalize( $input['taxonomy'] ?? null );
		if ( '' === $taxonomy ) {
			if ( array_key_exists( 'taxonomy', $input ) ) {
				return false;
			}

			return Taxonomies::user_can_read_any();
		}

		$cap = Taxonomies::assign_cap( $taxonomy );

		return '' !== $cap && current_user_can( $cap );
	}

	/**
	 * List terms for the requested taxonomy.
	 *
	 * @since 0.20.0
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function read_terms( $input ) {
		return ( new TermLister() )->list_terms( $input );
	}
}
