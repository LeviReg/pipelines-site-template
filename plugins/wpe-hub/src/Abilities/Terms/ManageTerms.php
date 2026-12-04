<?php
/**
 * Term creation ability.
 *
 * One gated write ability that creates terms in REST-visible taxonomies. Collapsed into a
 * single `manage-terms` tool with a required `action` enum, per the
 * read/manage convention in docs/abilities.md. The enum holds only `create`
 * for now.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Terms;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;

defined( 'ABSPATH' ) || exit;

/**
 * Class ManageTerms
 */
class ManageTerms extends AbstractAbility {

	/**
	 * Ability category this ability registers under.
	 *
	 * @var string
	 */
	const CATEGORY = 'wordpress-content';

	/**
	 * Fully-qualified id of the term ability.
	 *
	 * @var string
	 */
	const ABILITY_MANAGE = 'wp-engine-ai/manage-terms';

	/**
	 * Most terms one call may create.
	 *
	 * @var int
	 */
	const MAX_TERMS = Taxonomies::MAX_TERMS;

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
	 * Register the term creation ability.
	 *
	 * @since 0.20.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'manage-terms',
			array(
				'label'               => __( 'Manage terms', 'power' ),
				'description'         => sprintf(
					/* translators: %d: maximum number of terms per call */
					__( 'Create terms in any content taxonomy this site exposes in the REST API. action must be "create". taxonomy is the taxonomy slug: "category" for a category, "post_tag" for a tag, or another REST-visible content slug. nav_menu and wp_pattern_category are not accepted. terms is one term or a list of up to %d, and each item is the REST create body: name (required), slug, description, parent (hierarchical taxonomies only; omit it for a top-level term), and meta when this taxonomy exposes registered term meta. Do not send acf: this ability does not save ACF field values, and a term that includes them is refused with nothing saved. A term whose name already exists is reported unchanged with that term id. Read the returned name: it is the stored name, and a different capitalisation such as Residential may come back as residential. A slug that already belongs to a different name fails and includes that term id; do not assign it. Each term succeeds or fails independently — read changed_count, unchanged_count, failed_count and the per-term results. Pass the returned ids on create and update under that taxonomy\'s REST field (categories, tags, or the taxonomy rest_base). Creating a term in a hierarchical taxonomy requires edit_terms (manage_categories for categories). Creating a term in a flat taxonomy requires assign_terms (edit_posts for tags). WordPress checks that capability again on dispatch.', 'power' ),
					self::MAX_TERMS
				),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'action', 'taxonomy', 'terms' ),
					'properties' => array(
						'action'   => array(
							'type'        => 'string',
							'enum'        => array( 'create' ),
							'description' => __( 'What to do with every term in terms. Only "create" is supported. Required.', 'power' ),
						),
						'taxonomy' => Taxonomies::input_property(
							__( 'The taxonomy slug to create the term in. Any content taxonomy exposed in the REST API, including "category" and "post_tag". Menus and pattern categories are not accepted. Required.', 'power' )
						),
						'terms'    => array(
							'type'        => array( 'array', 'object' ),
							'description' => sprintf(
								/* translators: %d: maximum number of terms per call */
								__( 'Terms to create. One REST create body, or a list of up to %d. Each body needs name. slug, description, and parent (hierarchical taxonomies only) are optional and are forwarded to the REST endpoint. Duplicates are not removed: a name that already exists comes back unchanged with its id. Required.', 'power' ),
								self::MAX_TERMS
							),
							'items'       => $this->term_item_schema(),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'action'          => array( 'type' => 'string' ),
						'taxonomy'        => array( 'type' => 'string' ),
						'requested_count' => array( 'type' => 'integer' ),
						'changed_count'   => array( 'type' => 'integer' ),
						'unchanged_count' => array( 'type' => 'integer' ),
						'failed_count'    => array( 'type' => 'integer' ),
						'results'         => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'message'         => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'manage_terms' ),
				'permission_callback' => array( $this, 'can_manage_terms' ),
				// Not readonly and not idempotent, so the in-chat approval prompt
				// fires (see requiresConfirmation() in src-app/abilities.js).
				// Creating a term is not destructive.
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
	 * Whether the current user may run manage-terms for this input.
	 *
	 * @since 0.20.0
	 *
	 * @param mixed $input Ability input, when the Abilities API supplies it.
	 * @return bool
	 */
	public function can_manage_terms( $input = null ): bool {
		return ( new TermWriter() )->can_create( $input );
	}

	/**
	 * Create every named term.
	 *
	 * @since 0.20.0
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function manage_terms( $input ) {
		return ( new TermWriter() )->create_terms( $input );
	}

	/**
	 * JSON Schema for one REST term create body.
	 *
	 * @return array<string, mixed>
	 */
	private function term_item_schema(): array {
		$properties = array(
			'name'        => array(
				'type'        => 'string',
				'description' => __( 'Term name. Required. This is the label visitors see.', 'power' ),
			),
			'slug'        => array(
				'type'        => 'string',
				'description' => __( 'URL slug. Omit to let WordPress generate it from the name.', 'power' ),
			),
			'description' => array(
				'type'        => 'string',
				'description' => __( 'Term description. Optional.', 'power' ),
			),
			'parent'      => array(
				'type'        => 'integer',
				'description' => __( 'Parent term ID for a hierarchical taxonomy (such as categories). Omit it for a top-level term. 0 is treated as omitted, because WordPress rejects a parent of 0. Ignored for flat taxonomies (such as tags).', 'power' ),
			),
		);

		$meta = Taxonomies::meta_property();
		if ( null !== $meta ) {
			$properties['meta'] = $meta;
		}

		return array(
			'type'       => 'object',
			'required'   => array( 'name' ),
			'properties' => $properties,
		);
	}
}
