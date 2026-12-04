<?php
/**
 * Activates one installed plugin and describes the outcome.
 *
 * Split out of the plugin ability classes so list/activate/update each own
 * only their own operation. The caller ({@see ActivatePlugin}) owns the
 * capability check; this class assumes `activate_plugins` has already passed.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Plugins;

defined( 'ABSPATH' ) || exit;

/**
 * Class PluginActivator
 */
class PluginActivator {

	/**
	 * Read access to the installed plugin set.
	 *
	 * @var InstalledPlugins
	 */
	private InstalledPlugins $installed;

	/**
	 * Resolves caller-supplied identifiers to plugin files.
	 *
	 * @var PluginLocator
	 */
	private PluginLocator $locator;

	/**
	 * Constructor.
	 *
	 * @since 0.6.0
	 */
	public function __construct() {
		$this->installed = new InstalledPlugins();
		$this->locator   = new PluginLocator();
	}

	/**
	 * Activate one installed plugin.
	 *
	 * @since 0.6.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array<string, mixed>|\WP_Error Activation outcome, or WP_Error on failure.
	 */
	public function activate( $input ) {
		$file = $this->locator->locate( $input );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$name = $this->installed->name( $file );

		if ( \is_plugin_active( $file ) ) {
			return $this->already_active_result( $file, $name );
		}

		$network_wide = $this->should_network_activate( $file );
		if ( is_wp_error( $network_wide ) ) {
			return $network_wide;
		}

		// activate_plugin() loads the plugin in a sandboxed request first and
		// returns a WP_Error (without activating) if doing so would fatal. It
		// can also return unexpected_output after the plugin is already on.
		$activated = \activate_plugin( $file, '', (bool) $network_wide );
		$is_active = $this->plugin_is_active( $file );

		if ( is_wp_error( $activated ) && ! $is_active ) {
			return $this->activation_failed( $file, $name, $activated );
		}

		$warnings = array();
		$message  = sprintf(
			/* translators: %s: plugin name */
			__( '%s is now active on this site.', 'power' ),
			$name
		);

		if ( is_wp_error( $activated ) ) {
			$warnings[] = sprintf(
				/* translators: 1: plugin name, 2: reason reported by WordPress */
				__( '%1$s is active, but WordPress reported: %2$s', 'power' ),
				$name,
				$activated->get_error_message()
			);
			$message = $warnings[0];
		}

		return array(
			'success'     => true,
			'status'      => 'activated',
			'plugin_file' => $file,
			'name'        => $name,
			'active'      => $is_active,
			'changed'     => true,
			'warnings'    => $warnings,
			'message'     => $message,
		);
	}

	/**
	 * Outcome for a plugin that was already active, which is left untouched.
	 *
	 * @param string $file Plugin file.
	 * @param string $name Plugin display name.
	 * @return array<string, mixed>
	 */
	private function already_active_result( string $file, string $name ): array {
		return array(
			'success'     => true,
			'status'      => 'already_active',
			'plugin_file' => $file,
			'name'        => $name,
			'active'      => true,
			'changed'     => false,
			'warnings'    => array(),
			'message'     => sprintf(
				/* translators: %s: plugin name */
				__( '%s is already active. Nothing was changed.', 'power' ),
				$name
			),
		);
	}

	/**
	 * Error for an activation WordPress refused, leaving the plugin inactive.
	 *
	 * @param string    $file      Plugin file.
	 * @param string    $name      Plugin display name.
	 * @param \WP_Error $activated Error reported by activate_plugin().
	 * @return \WP_Error
	 */
	private function activation_failed( string $file, string $name, \WP_Error $activated ): \WP_Error {
		return new \WP_Error(
			'plugin_activation_failed',
			sprintf(
				/* translators: 1: plugin name, 2: reason reported by WordPress */
				__( '%1$s could not be activated and is still inactive: %2$s', 'power' ),
				$name,
				$activated->get_error_message()
			),
			array(
				'plugin_file' => $file,
				'reason'      => $activated->get_error_code(),
				'active'      => false,
			)
		);
	}

	/**
	 * Whether a plugin must be network-activated, or a WP_Error if the caller
	 * is not allowed to do that.
	 *
	 * `is_network_only_plugin()` only reads the Network header. Core forces
	 * network-wide activation — and wp-admin refuses a site administrator —
	 * only when `is_multisite()` is also true. On a single-site install the
	 * header is ignored and the plugin activates like any other.
	 *
	 * @param string $file Plugin file.
	 * @return bool|\WP_Error True to activate network-wide, false for this site, or WP_Error when refused.
	 */
	private function should_network_activate( string $file ) {
		if ( ! \is_multisite() || ! function_exists( 'is_network_only_plugin' ) || ! \is_network_only_plugin( $file ) ) {
			return false;
		}

		if ( ! current_user_can( 'manage_network_plugins' ) ) {
			return new \WP_Error(
				'plugin_network_only',
				sprintf(
					/* translators: %s: plugin name */
					__( '%s can only be activated from Network Admin. It is a network-only plugin.', 'power' ),
					$this->installed->name( $file )
				),
				array( 'plugin_file' => $file )
			);
		}

		return true;
	}

	/**
	 * Whether a plugin is currently active (site or network).
	 *
	 * @phpstan-impure Re-reads live state, which activate_plugin() mutates.
	 *
	 * @param string $file Plugin file.
	 * @return bool
	 */
	private function plugin_is_active( string $file ): bool {
		return \is_plugin_active( $file );
	}
}
