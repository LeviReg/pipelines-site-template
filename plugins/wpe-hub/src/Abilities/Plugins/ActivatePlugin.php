<?php
/**
 * Activate-plugin ability.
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
 * Class ActivatePlugin
 */
class ActivatePlugin extends AbstractAbility {

	/**
	 * Ability category this ability registers under.
	 *
	 * @var string
	 */
	const CATEGORY = 'site-administration';

	/**
	 * Capability required to activate a plugin. This is what wp-admin's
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
	 * Register the activate ability.
	 *
	 * @since 0.6.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'activate-plugin',
			array(
				'label'               => __( 'Activate plugin', 'power' ),
				'description'         => __( 'Activate one already-installed plugin on this live WordPress site. Identify it by the plugin_file from wp-engine-ai/list-plugins (e.g. "akismet/akismet.php"), by its directory slug, or by its display name; an unknown or ambiguous identifier is rejected with the candidates listed rather than guessed at. Activation takes effect immediately for every visitor and runs the plugin\'s activation code, which may create database tables or schedule jobs; WordPress aborts and returns an error if activating the plugin would fatal. A plugin that is already active is left untouched and reported as "already_active". On a multisite network, plugins marked Network: true require the manage_network_plugins capability and are activated network-wide; a site administrator without that capability is refused, matching wp-admin. On a single-site install those plugins activate like any other. This cannot install a plugin that is not present on the site, and it cannot deactivate anything. Requires the activate_plugins capability.', 'power' ),
				'category'            => self::CATEGORY,
				'input_schema'        => PluginLocator::identifier_schema(
					__( 'The plugin to activate: its plugin_file from list-plugins (e.g. "akismet/akismet.php"), its directory slug (e.g. "akismet"), or its display name (e.g. "Akismet Anti-spam"). Required.', 'power' )
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'     => array( 'type' => 'boolean' ),
						'status'      => array( 'type' => 'string' ),
						'plugin_file' => array( 'type' => 'string' ),
						'name'        => array( 'type' => 'string' ),
						'active'      => array( 'type' => 'boolean' ),
						'changed'     => array( 'type' => 'boolean' ),
						'warnings'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'message'     => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'activate_plugin' ),
				'permission_callback' => static function () {
					return current_user_can( self::CAP_ACTIVATE );
				},
				// `idempotent` is deliberately false even though a repeat call is a
				// no-op: the in-chat approval prompt is derived from these
				// annotations (see requiresConfirmation() in src-app/abilities.js),
				// and an idempotent hint would let an agent switch a plugin on
				// across a live site without ever asking the user.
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
	 * Activate one installed plugin.
	 *
	 * @since 0.6.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array<string, mixed>|\WP_Error Activation outcome, or WP_Error on failure.
	 */
	public function activate_plugin( $input ) {
		return ( new PluginActivator() )->activate( $input );
	}
}
