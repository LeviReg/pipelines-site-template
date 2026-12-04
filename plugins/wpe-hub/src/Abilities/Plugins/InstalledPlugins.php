<?php
/**
 * Read access to the plugins installed on this WordPress site.
 *
 * `get_plugins()` and its companions live in wp-admin, so every caller has to
 * load that file first and then dig the header it wants out of a nested array.
 * This wraps that once, and is the single place the plugin abilities read the
 * installed set from — the inventory, the identifier lookup, and the upgrader
 * all agree on what is installed and what it is called because they all ask
 * here.
 *
 * Read-only: nothing on this class activates, updates or writes anything.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Plugins;

defined( 'ABSPATH' ) || exit;

/**
 * Class InstalledPlugins
 *
 * Reads the installed plugin set and the site's plugin-file policy.
 */
class InstalledPlugins {

	/**
	 * Every installed plugin, keyed by plugin file.
	 *
	 * @since 0.6.0
	 *
	 * @return array<string, array<string, mixed>> Plugin headers keyed by plugin file.
	 */
	public function all(): array {
		// get_plugins() and the is_plugin_active* helpers live in wp-admin and
		// are absent on front-end and REST requests.
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return \get_plugins();
	}

	/**
	 * The display name of an installed plugin, falling back to its file.
	 *
	 * @since 0.6.0
	 *
	 * @param string $file Plugin file.
	 * @return string
	 */
	public function name( string $file ): string {
		$installed = $this->all();

		return isset( $installed[ $file ]['Name'] ) ? (string) $installed[ $file ]['Name'] : $file;
	}

	/**
	 * The installed version of a plugin, or '' when it cannot be read.
	 *
	 * @since 0.6.0
	 *
	 * @param string $file Plugin file.
	 * @return string
	 */
	public function version( string $file ): string {
		$installed = $this->all();

		return isset( $installed[ $file ]['Version'] ) ? (string) $installed[ $file ]['Version'] : '';
	}

	/**
	 * The directory slug of a plugin file, e.g. `akismet` for
	 * `akismet/akismet.php`. Single-file plugins fall back to the file's own
	 * basename (`hello` for `hello.php`).
	 *
	 * @since 0.6.0
	 *
	 * @param string $file Plugin file.
	 * @return string
	 */
	public function slug( string $file ): string {
		return false !== strpos( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' );
	}

	/**
	 * Whether this site permits plugin files to be changed.
	 *
	 * `capability_update_plugins` is the context WordPress itself passes when
	 * mapping the update_plugins capability, so a site filtering
	 * `file_mod_allowed` sees the same context here as in core.
	 *
	 * @since 0.6.0
	 *
	 * @return bool
	 */
	public function updates_allowed(): bool {
		return (bool) wp_is_file_mod_allowed( 'capability_update_plugins' );
	}

	/**
	 * Plugin files currently active on this site, including network-activated
	 * ones on multisite.
	 *
	 * @since 0.17.0
	 *
	 * @return string[] Plugin file paths.
	 */
	public function active_files(): array {
		$active  = (array) get_option( 'active_plugins', array() );
		$network = is_multisite()
			? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) )
			: array();
		$files   = array();

		foreach ( array_unique( array_merge( $active, $network ) ) as $file ) {
			$files[] = (string) $file;
		}

		return $files;
	}

	/**
	 * Display names of the currently active plugins, including network-activated
	 * ones. Unknown files fall back to the plugin file, matching {@see name()}.
	 *
	 * @since 0.17.0
	 *
	 * @return string[]
	 */
	public function active_names(): array {
		$names = array();
		foreach ( $this->active_files() as $file ) {
			$names[] = $this->name( $file );
		}

		return $names;
	}
}
