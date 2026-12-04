<?php
/**
 * Force the WordPress ability catalog to synchronize with WP Engine.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Power;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;

/**
 * Class SyncAbilities
 */
class SyncAbilities extends AbstractAbility {

	/**
	 * Ability category slug.
	 *
	 * @var string
	 */
	const CATEGORY = 'power';

	/**
	 * {@inheritDoc}
	 */
	public function is_enabled(): bool {
		return true;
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
		return Audience::mcp_public();
	}

	/**
	 * Register wp-engine-ai/sync-abilities.
	 *
	 * @since 0.17.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'sync-abilities',
			array(
				'label'               => __( 'Sync abilities', 'power' ),
				'description'         => __( 'Force the current WordPress ability catalog to synchronize with WP Engine. Use after changing plugins, themes, WordPress core, or permalink settings when an immediate catalog refresh is required.', 'power' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
					'default'              => (object) array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'count'     => array( 'type' => 'integer' ),
						'synced_at' => array( 'type' => 'string' ),
					),
					'required'   => array( 'count', 'synced_at' ),
				),
				'execute_callback'    => array( $this, 'sync_abilities' ),
				'permission_callback' => array( $this, 'can_sync' ),
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Check whether the current user may force a catalog synchronization.
	 *
	 * @since 0.17.0
	 *
	 * @return bool True for administrators.
	 */
	public function can_sync(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Force an ability catalog push.
	 *
	 * @since 0.17.0
	 *
	 * @return array{count: int, synced_at: string}|\WP_Error Sync result, or WP_Error.
	 */
	public function sync_abilities() {
		$result = wpe_auth_force_ability_sync();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'count'     => (int) $result['abilities_count'],
			'synced_at' => (string) $result['abilities_synced_at'],
		);
	}
}
