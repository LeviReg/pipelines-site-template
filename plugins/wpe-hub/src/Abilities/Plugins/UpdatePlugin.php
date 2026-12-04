<?php
/**
 * Update-plugin ability.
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
 * Class UpdatePlugin
 */
class UpdatePlugin extends AbstractAbility {

	/**
	 * Ability category this ability registers under.
	 *
	 * @var string
	 */
	const CATEGORY = 'site-administration';

	/**
	 * Capability required to update a plugin. Distinct from activate_plugins,
	 * and mapped to `do_not_allow` by WordPress when file modifications are off.
	 *
	 * @var string
	 */
	const CAP_UPDATE = 'update_plugins';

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
	 * Register the update ability.
	 *
	 * @since 0.6.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'update-plugin',
			array(
				'label'               => __( 'Update plugin', 'power' ),
				'description'         => __( 'Update one installed plugin to its latest available version on this live WordPress site, replacing the plugin\'s files on disk. There is no undo — WordPress keeps no copy of the previous version — so treat this as irreversible. When no update is available nothing is changed and the status is "already_up_to_date". The plugin stays in its current active or network-active state while files are replaced. Identify the plugin by the plugin_file from list-plugins, by its directory slug, or by its display name. Requires the update_plugins capability, which WordPress withholds when the site disallows file modifications (DISALLOW_FILE_MODS) or when WordPress cannot write plugin files directly (FTP/SSH filesystem) — in that case the host or site owner has to apply the update instead.', 'power' ),
				'category'            => self::CATEGORY,
				'input_schema'        => PluginLocator::identifier_schema(
					__( 'The plugin to update: its plugin_file from list-plugins (e.g. "akismet/akismet.php"), its directory slug (e.g. "akismet"), or its display name (e.g. "Akismet Anti-spam"). Required.', 'power' )
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'          => array( 'type' => 'boolean' ),
						'status'           => array( 'type' => 'string' ),
						'plugin_file'      => array( 'type' => 'string' ),
						'name'             => array( 'type' => 'string' ),
						'previous_version' => array( 'type' => 'string' ),
						'version'          => array( 'type' => 'string' ),
						'changed'          => array( 'type' => 'boolean' ),
						'active'           => array( 'type' => 'boolean' ),
						'reactivated'      => array( 'type' => 'boolean' ),
						'warnings'         => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'details'          => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'message'          => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'update_plugin' ),
				'permission_callback' => static function () {
					return current_user_can( self::CAP_UPDATE );
				},
				// Destructive: the upgrade overwrites the installed files and
				// WordPress cannot roll them back, so the in-chat approval prompt
				// must always fire (see requiresConfirmation() in
				// src-app/abilities.js).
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

	/**
	 * Update one installed plugin to its latest available version.
	 *
	 * @since 0.6.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array<string, mixed>|\WP_Error Update outcome, or WP_Error on failure.
	 */
	public function update_plugin( $input ) {
		$locator   = new PluginLocator();
		$installed = new InstalledPlugins();

		$file = $locator->locate( $input );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		// Belt and braces: the permission callback already fails closed on a
		// DISALLOW_FILE_MODS site, because WordPress maps update_plugins to
		// do_not_allow there. A filter can grant the capability while file
		// modifications stay off, so re-check before touching the filesystem and
		// name the real reason rather than failing halfway through an upgrade.
		if ( ! $installed->updates_allowed() ) {
			return new \WP_Error(
				'plugin_updates_disallowed',
				sprintf(
					/* translators: %s: plugin name */
					__( 'This site does not allow plugin files to be changed (DISALLOW_FILE_MODS), so %s cannot be updated from WordPress. Ask the host or site owner to apply the update.', 'power' ),
					$installed->name( $file )
				),
				array( 'plugin_file' => $file )
			);
		}

		return ( new PluginUpdater() )->update( $file );
	}
}
