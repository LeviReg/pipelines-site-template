<?php
/**
 * Plugin inventory ability.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Plugins;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;

defined( 'ABSPATH' ) || exit;

/**
 * Class ListPlugins
 */
class ListPlugins extends AbstractAbility {

	/**
	 * Ability category this ability registers under.
	 *
	 * @var string
	 */
	const CATEGORY = 'site-administration';

	/**
	 * Capability required to read the inventory. This is what wp-admin's
	 * Plugins screen itself requires.
	 *
	 * @var string
	 */
	const CAP_ACTIVATE = 'activate_plugins';

	/**
	 * {@inheritDoc}
	 */
	public function is_enabled(): bool {
		return Enable::plugins();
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
	 * Register the read-only inventory ability.
	 *
	 * @since 0.6.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'list-plugins',
			array(
				'label'               => __( 'List plugins', 'power' ),
				'description'         => __( 'List every plugin installed on this WordPress site — active and inactive — with its version and update status. Takes no arguments and is never paginated, so the returned counts (total_count, active_count, inactive_count, updates_available_count) are the complete, exact figures and can be quoted directly. Each entry carries the plugin_file identifier (e.g. "akismet/akismet.php") that the activate and update abilities expect. update_status is one of "update-available", "up-to-date" or "unknown"; "unknown" means WordPress has not yet checked that plugin for updates (see update_check), not that it is current. Update data is read from the same cached WordPress update information the Plugins screen in wp-admin shows, so the two agree. updates_allowed reports whether this site permits plugin files to be changed at all.', 'power' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
					// No-argument ability: it is readonly/idempotent, so the
					// Abilities API runs it over GET with no `input` query param,
					// which arrives as null. Without a default, core validates null
					// against `type: object` and fails ("input is not of type
					// object"). This default makes normalize_input() coerce a
					// null/absent input to an empty object before validation.
					'default'              => (object) array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'total_count'                 => array( 'type' => 'integer' ),
						'active_count'                => array( 'type' => 'integer' ),
						'inactive_count'              => array( 'type' => 'integer' ),
						'updates_available_count'     => array( 'type' => 'integer' ),
						'unknown_update_status_count' => array( 'type' => 'integer' ),
						'updates_allowed'             => array( 'type' => 'boolean' ),
						'update_check'                => array( 'type' => 'object' ),
						'plugins'                     => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'message'                     => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'list_plugins' ),
				'permission_callback' => static function () {
					return current_user_can( self::CAP_ACTIVATE );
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
	 * Build the complete plugin inventory.
	 *
	 * @since 0.6.0
	 *
	 * @return array<string, mixed> Inventory payload.
	 */
	public function list_plugins(): array {
		return ( new PluginInventory() )->payload();
	}
}
