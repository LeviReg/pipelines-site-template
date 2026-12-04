<?php
/**
 * PIS-backed one-click install/activate for power.
 *
 * @package PowerBase
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

/**
 * Class Power_Base_Installer
 */
class Power_Base_Installer {

	/**
	 * AJAX action for installing power from PIS.
	 *
	 * @var string
	 */
	const INSTALL_ACTION = 'power_base_install_hub';

	/**
	 * AJAX action for activating power after install.
	 *
	 * @var string
	 */
	const ACTIVATE_ACTION = 'power_base_activate_hub';

	/**
	 * AJAX action for overwriting an installed hub with the latest PIS package.
	 *
	 * @var string
	 */
	const UPDATE_ACTION = 'power_base_update_hub';

	/**
	 * PIS base URL for plugin metadata.
	 *
	 * @var string
	 */
	const PIS_BASE_URL = 'https://wp-product-info.wpesvc.net/v1/plugins/';

	/**
	 * Plugin slugs this installer is permitted to install from PIS.
	 *
	 * PIS install/activate keys off deployed plugin slugs. Most extensions still
	 * use legacy `wpe-*` distribution slugs; newer ones (e.g. power-coworker,
	 * power-labs) ship under `power-*` directly. The final `<brand>-*` rename for
	 * the remaining legacy slugs happens later via the shelved bridges.
	 *
	 * @var string[]
	 */
	const ALLOWED_SLUGS = array(
		'wpe-hub',
		'wpe-ai-connector',
		'wpe-ai-chatbot',
		'power-labs',
		// Post-rename deploy slugs used by shelved bootstrap bridges.
		'power',
		'power-connector',
		'power-coworker',
		'power-chatbot',
	);

	/**
	 * Register AJAX handlers.
	 *
	 * @return void
	 */
	public static function init_hooks(): void {
		add_action( 'wp_ajax_' . self::INSTALL_ACTION, array( self::class, 'handle_install' ) );
		add_action( 'wp_ajax_' . self::ACTIVATE_ACTION, array( self::class, 'handle_activate' ) );
		add_action( 'wp_ajax_' . self::UPDATE_ACTION, array( self::class, 'handle_update' ) );
	}

	/**
	 * Install power from PIS.
	 *
	 * @return void
	 */
	public static function handle_install(): void {
		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to install plugins.', 'power-base' ) ), 403 );
		}

		check_ajax_referer( self::INSTALL_ACTION );

		if ( Power_Base::is_hub_active() ) {
			wp_send_json_success( array( 'activated' => true ) );
		}

		$package = self::hub_package_url();
		if ( is_wp_error( $package ) ) {
			wp_send_json_error( array( 'message' => $package->get_error_message() ), 500 );
		}

		self::require_upgrader_files();

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $package );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 500 );
		}

		if ( false === $result ) {
			wp_send_json_error(
				array( 'message' => __( 'WP Engine AI could not be installed. Please try again.', 'power-base' ) ),
				500
			);
		}

		wp_clean_plugins_cache( false );

		$activate = self::activate_hub();
		if ( is_wp_error( $activate ) ) {
			wp_send_json_success(
				array(
					'installed' => true,
					'activated' => false,
					'message'   => $activate->get_error_message(),
				)
			);
		}

		wp_send_json_success(
			array(
				'installed' => true,
				'activated' => true,
			)
		);
	}

	/**
	 * Activate power.
	 *
	 * @return void
	 */
	public static function handle_activate(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to activate plugins.', 'power-base' ) ), 403 );
		}

		check_ajax_referer( self::ACTIVATE_ACTION );

		$result = self::activate_hub();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 500 );
		}

		wp_send_json_success();
	}

	/**
	 * Overwrite an installed hub with the latest PIS package.
	 *
	 * Used when the hub is active but older than an extension's declared
	 * minimum. The splash reloads after success so the new code loads.
	 *
	 * @return void
	 */
	public static function handle_update(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to update plugins.', 'power-base' ) ), 403 );
		}

		check_ajax_referer( self::UPDATE_ACTION );

		if ( ! Power_Base::is_hub_installed() ) {
			wp_send_json_error( array( 'message' => __( 'WP Engine AI is not installed.', 'power-base' ) ), 404 );
		}

		$min = '';
		if ( isset( $_POST['min_power_version'] ) ) {
			$min = Power_Base::sanitize_min_power_version(
				sanitize_text_field( wp_unslash( (string) $_POST['min_power_version'] ) )
			);
		}

		$info = self::remote_plugin_info( Power_Base::HUB_SLUG );
		if ( is_wp_error( $info ) ) {
			wp_send_json_error( array( 'message' => $info->get_error_message() ), 500 );
		}

		if ( ! self::remote_meets_min_version( $info, $min ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'A newer version of WP Engine AI is not available yet. Try again later.', 'power-base' ),
				),
				409
			);
		}

		$result = self::overwrite_hub( $info['package'] );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 500 );
		}

		wp_send_json_success( array( 'updated' => true ) );
	}

	/**
	 * Resolve the PIS package URL for the hub (`power`).
	 *
	 * @return string|\WP_Error
	 */
	public static function hub_package_url() {
		return self::package_url( Power_Base::HUB_SLUG );
	}

	/**
	 * Whether a slug may be installed by this installer.
	 *
	 * @param string $slug Plugin slug.
	 * @return bool
	 */
	public static function is_allowed_slug( string $slug ): bool {
		return in_array( $slug, self::ALLOWED_SLUGS, true );
	}

	/**
	 * Plugin basename (`slug/slug.php`) for an allowlisted slug.
	 *
	 * @param string $slug Plugin slug.
	 * @return string
	 */
	public static function basename_for_slug( string $slug ): string {
		return $slug . '/' . $slug . '.php';
	}

	/**
	 * Resolve the PIS package URL for an allowlisted plugin slug.
	 *
	 * @param string $slug Plugin slug (must be in ALLOWED_SLUGS).
	 * @return string|\WP_Error
	 */
	public static function package_url( string $slug ) {
		$info = self::remote_plugin_info( $slug );
		if ( is_wp_error( $info ) ) {
			return $info;
		}

		return $info['package'];
	}

	/**
	 * PIS metadata (version + trusted package URL) for an allowlisted slug.
	 *
	 * @param string $slug Plugin slug (must be in ALLOWED_SLUGS).
	 * @return array<string, string>|\WP_Error
	 */
	public static function remote_plugin_info( string $slug ) {
		if ( ! self::is_allowed_slug( $slug ) ) {
			return new WP_Error(
				'power_base_pis_invalid_slug',
				__( 'That plugin cannot be installed automatically.', 'power-base' )
			);
		}

		$url = self::pis_base_url() . rawurlencode( $slug );

		/**
		 * Filters the PIS metadata URL used by the power-base installer.
		 *
		 * @param string $url  PIS metadata URL.
		 * @param string $slug Plugin slug being resolved.
		 */
		$url = (string) apply_filters( 'power_base_installer_pis_url', $url, $slug );

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ) );

		if ( 200 !== $status || ! is_object( $body ) ) {
			return new WP_Error(
				'power_base_pis_error',
				__( 'Could not fetch WP Engine AI download information.', 'power-base' )
			);
		}

		if ( ! isset( $body->download_link ) || '' === trim( (string) $body->download_link ) ) {
			return new WP_Error(
				'power_base_pis_missing_package',
				__( 'WP Engine AI download link is unavailable.', 'power-base' )
			);
		}

		// Download through the PIS redirect endpoint rather than the raw
		// download_link. The endpoint lives on the trusted PIS host and 302s to a
		// freshly-signed package URL, so we never allowlist storage hosts or cache
		// a short-lived signed link; WordPress's downloader follows the redirect.
		// The metadata fetch above confirms the plugin exists and is published.
		$package = self::pis_base_url() . rawurlencode( $slug ) . '?download';

		if ( ! self::is_allowed_package_url( $package ) ) {
			return new WP_Error(
				'power_base_pis_invalid_package',
				__( 'WP Engine AI download link is not from a trusted host.', 'power-base' )
			);
		}

		$version = '';
		if ( isset( $body->version ) ) {
			$version = sanitize_text_field( (string) $body->version );
		}

		return array(
			'version' => $version,
			'package' => $package,
		);
	}

	/**
	 * Whether PIS metadata advertises a version that satisfies a minimum.
	 *
	 * An empty minimum always passes. A missing remote version fails closed
	 * when a minimum was declared, so we do not overwrite the hub with an
	 * unknown package.
	 *
	 * @param array<string, string> $info Remote plugin info from remote_plugin_info().
	 * @param string                $min  Minimum version, or empty for none.
	 * @return bool
	 */
	public static function remote_meets_min_version( array $info, string $min ): bool {
		if ( '' === $min ) {
			return true;
		}

		$version = isset( $info['version'] ) ? (string) $info['version'] : '';
		if ( '' === $version ) {
			return false;
		}

		return version_compare( $version, $min, '>=' );
	}

	/**
	 * Install and activate an allowlisted plugin slug from PIS.
	 *
	 * Server-side entry point reused by the legacy `wpe-*` bootstrap bridges to
	 * pull in their `power-*` counterpart. Callers must be capability-checked.
	 *
	 * @param string $slug Plugin slug (must be in ALLOWED_SLUGS).
	 * @return true|\WP_Error
	 */
	public static function install_and_activate( string $slug ) {
		if ( ! self::is_allowed_slug( $slug ) ) {
			return new WP_Error(
				'power_base_pis_invalid_slug',
				__( 'That plugin cannot be installed automatically.', 'power-base' )
			);
		}

		self::require_plugin_api();

		if ( is_plugin_active( self::basename_for_slug( $slug ) ) ) {
			return true;
		}

		$package = self::package_url( $slug );
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		self::require_upgrader_files();

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $package );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( false === $result ) {
			return new WP_Error(
				'power_base_install_failed',
				/* translators: %s: plugin slug. */
				sprintf( __( '%s could not be installed. Please try again.', 'power-base' ), $slug )
			);
		}

		$activate_result = self::activate_slug( $slug );
		if ( is_wp_error( $activate_result ) ) {
			$activate_result->add_data( array( 'stage' => 'activation' ) );
		}

		return $activate_result;
	}

	/**
	 * Activate power when installed.
	 *
	 * @return true|\WP_Error
	 */
	private static function activate_hub() {
		return self::activate_slug( Power_Base::HUB_SLUG );
	}

	/**
	 * Activate an installed, allowlisted plugin slug.
	 *
	 * @param string $slug Plugin slug.
	 * @return true|\WP_Error
	 */
	private static function activate_slug( string $slug ) {
		self::require_plugin_api();
		wp_clean_plugins_cache( false );

		$basename = self::basename_for_slug( $slug );

		if ( ! file_exists( WP_PLUGIN_DIR . '/' . $basename ) ) {
			return new WP_Error(
				'power_base_plugin_missing',
				/* translators: %s: plugin slug. */
				sprintf( __( '%s is not installed.', 'power-base' ), $slug )
			);
		}

		$result = activate_plugin( $basename );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Install a PIS package over the existing hub directory and re-activate.
	 *
	 * @param string $package Trusted PIS package URL.
	 * @return true|\WP_Error
	 */
	private static function overwrite_hub( string $package ) {
		self::require_upgrader_files();

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install(
			$package,
			array(
				'overwrite_package' => true,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( false === $result ) {
			return new WP_Error(
				'power_base_update_failed',
				__( 'WP Engine AI could not be updated. Please try again.', 'power-base' )
			);
		}

		wp_clean_plugins_cache( false );

		return self::activate_hub();
	}

	/**
	 * Validate a package URL host against the allowlist.
	 *
	 * @param string $url Package URL.
	 * @return bool
	 */
	public static function is_allowed_package_url( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}

		return in_array( $host, self::pis_hosts(), true );
	}

	/**
	 * Resolve the active PIS plugins base URL for this install.
	 *
	 * @return string
	 */
	public static function pis_base_url(): string {
		if ( class_exists( 'WpePluginUpdater' ) ) {
			return WpePluginUpdater::pis_base_url();
		}

		if ( defined( 'POWER_UPDATE_SOURCE' ) && '' !== POWER_UPDATE_SOURCE ) {
			return trailingslashit( POWER_UPDATE_SOURCE );
		}

		return self::PIS_BASE_URL;
	}

	/**
	 * PIS hosts this install may use for package downloads.
	 *
	 * @return string[]
	 */
	public static function pis_hosts(): array {
		if ( class_exists( 'WpePluginUpdater' ) ) {
			return WpePluginUpdater::pis_hosts();
		}

		$default_host = wp_parse_url( self::PIS_BASE_URL, PHP_URL_HOST );
		$hosts        = ( is_string( $default_host ) && '' !== $default_host ) ? array( $default_host ) : array();

		if ( defined( 'POWER_UPDATE_SOURCE' ) && '' !== POWER_UPDATE_SOURCE ) {
			$host = wp_parse_url( POWER_UPDATE_SOURCE, PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host && ! in_array( $host, $hosts, true ) ) {
				$hosts[] = $host;
			}
		}

		return $hosts;
	}

	/**
	 * Load WordPress upgrader dependencies.
	 *
	 * `file.php` first: the upgrader calls request_filesystem_credentials() and
	 * WP_Filesystem() from it, but does not load it itself. An admin-ajax
	 * request gets it for free because admin-ajax.php loads
	 * wp-admin/includes/admin.php; a REST request does not load the admin
	 * bootstrap at all, so without this the install fatals on an undefined
	 * request_filesystem_credentials().
	 *
	 * @return void
	 */
	private static function require_upgrader_files(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';
	}

	/**
	 * Load plugin API helpers.
	 *
	 * @return void
	 */
	private static function require_plugin_api(): void {
		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}
}
