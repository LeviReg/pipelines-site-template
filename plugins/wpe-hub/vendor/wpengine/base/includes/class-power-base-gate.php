<?php
/**
 * Full-screen gate splash for a missing, inactive, outdated, or disconnected hub.
 *
 * @package PowerBase
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

/**
 * Class Power_Base_Gate
 */
class Power_Base_Gate {

	/**
	 * Script handle for the gate React bundle.
	 *
	 * @var string
	 */
	const SCRIPT_HANDLE = 'base-gate';

	/**
	 * Render the gate mount point and enqueue assets.
	 *
	 * @param array<string, mixed> $extension Extension registration args.
	 * @return void
	 */
	public static function render( array $extension ): void {
		$slug  = (string) ( $extension['slug'] ?? '' );
		$min   = isset( $extension['min_power_version'] ) ? (string) $extension['min_power_version'] : '';
		$state = Power_Base::gate_state( $slug, $min );
		if ( Power_Base::GATE_OK === $state ) {
			return;
		}

		self::enqueue_assets( $state, $extension );

		echo '<div class="wrap"><div id="base-gate-root"></div></div>';
	}

	/**
	 * Render a full-screen "coming soon" splash for placeholder extensions.
	 *
	 * @param array<string, mixed> $extension Extension registration args.
	 * @return void
	 */
	public static function render_coming_soon( array $extension ): void {
		self::enqueue_assets( 'coming_soon', $extension );

		echo '<div class="wrap"><div id="base-gate-root"></div></div>';
	}

	/**
	 * Enqueue the compiled gate bundle when blocking an extension page.
	 *
	 * @param string               $state     Gate state slug.
	 * @param array<string, mixed> $extension Extension registration args.
	 * @return void
	 */
	public static function enqueue_assets( string $state, array $extension ): void {
		$asset_file = POWER_BASE_DIR . 'build/index.asset.php';
		$script_url = POWER_BASE_URL . 'build/index.js';
		$style_url  = POWER_BASE_URL . 'build/index.css';

		if ( ! is_readable( $asset_file ) ) {
			self::render_fallback_notice( $state );
			return;
		}

		$asset = include $asset_file; // NOSONAR -- include's return value (the wp-scripts manifest) is required.
		if ( ! is_array( $asset ) ) {
			self::render_fallback_notice( $state );
			return;
		}

		wp_enqueue_style(
			self::SCRIPT_HANDLE,
			$style_url,
			array(),
			(string) ( $asset['version'] ?? POWER_BASE_VERSION )
		);

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			$script_url,
			(array) ( $asset['dependencies'] ?? array( 'wp-element' ) ),
			(string) ( $asset['version'] ?? POWER_BASE_VERSION ),
			true
		);

		wp_localize_script(
			self::SCRIPT_HANDLE,
			'powerBaseGate',
			self::localized_config( $state, $extension )
		);
	}

	/**
	 * Build config passed to the gate React app.
	 *
	 * @param string               $state     Gate state slug.
	 * @param array<string, mixed> $extension Extension registration args.
	 * @return array<string, mixed>
	 */
	public static function localized_config( string $state, array $extension ): array {
		$can_install  = current_user_can( 'install_plugins' );
		$can_activate = current_user_can( 'activate_plugins' );
		$can_update   = current_user_can( 'update_plugins' );
		$min_version  = isset( $extension['min_power_version'] ) ? (string) $extension['min_power_version'] : '';

		return array(
			'state'           => $state,
			'extensionTitle'  => (string) ( $extension['menu_title'] ?? '' ),
			'minPowerVersion' => $min_version,
			'overviewUrl'     => Power_Base::overview_url(),
			'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
			'installAction'   => Power_Base_Installer::INSTALL_ACTION,
			'installNonce'    => wp_create_nonce( Power_Base_Installer::INSTALL_ACTION ),
			'activateAction'  => Power_Base_Installer::ACTIVATE_ACTION,
			'activateNonce'   => wp_create_nonce( Power_Base_Installer::ACTIVATE_ACTION ),
			'updateAction'    => Power_Base_Installer::UPDATE_ACTION,
			'updateNonce'     => wp_create_nonce( Power_Base_Installer::UPDATE_ACTION ),
			'canInstall'      => $can_install,
			'canActivate'     => $can_activate,
			'canUpdate'       => $can_update,
			'i18n'            => array(
				'brand'             => Power_Base::brand_name(),
				'hubMissingTitle'   => __( 'WP Engine AI is required', 'power-base' ),
				'hubMissingBody'    => __( 'Install WP Engine AI to use this extension.', 'power-base' ),
				'hubInactiveTitle'  => __( 'Activate WP Engine AI', 'power-base' ),
				'hubInactiveBody'   => __( 'WP Engine AI is installed but not active. Activate it to use this extension.', 'power-base' ),
				'hubOutdatedTitle'  => __( 'Update WP Engine AI', 'power-base' ),
				'hubOutdatedBody'   => __( 'A newer version of WP Engine AI is required to use this extension.', 'power-base' ),
				'notConnectedTitle' => __( 'Connect your site', 'power-base' ),
				'notConnectedBody'  => __( 'Open Overview to connect before using this extension.', 'power-base' ),
				'comingSoonTitle'   => (string) ( $extension['coming_soon_title'] ?? __( 'Coming soon', 'power-base' ) ),
				'comingSoonBody'    => (string) ( $extension['coming_soon_body'] ?? '' ),
				'installButton'     => __( 'Install WP Engine AI', 'power-base' ),
				'activateButton'    => __( 'Activate WP Engine AI', 'power-base' ),
				'updateButton'      => __( 'Update WP Engine AI', 'power-base' ),
				'connectButton'     => __( 'Open Overview', 'power-base' ),
				'installing'        => __( 'Installing…', 'power-base' ),
				'activating'        => __( 'Activating…', 'power-base' ),
				'updating'          => __( 'Updating…', 'power-base' ),
				'genericError'      => __( 'Something went wrong. Please try again.', 'power-base' ),
				'permissionError'   => __( 'You do not have permission to do this.', 'power-base' ),
			),
		);
	}

	/**
	 * Render a plain notice when the compiled bundle is unavailable.
	 *
	 * @param string $state Gate state slug.
	 * @return void
	 */
	private static function render_fallback_notice( string $state ): void {
		switch ( $state ) {
			case Power_Base::GATE_HUB_MISSING:
				$message = __( 'WP Engine AI must be installed before this extension can be used.', 'power-base' );
				break;
			case Power_Base::GATE_HUB_INACTIVE:
				$message = __( 'WP Engine AI must be activated before this extension can be used.', 'power-base' );
				break;
			case Power_Base::GATE_HUB_OUTDATED:
				$message = __( 'A newer version of WP Engine AI is required before this extension can be used.', 'power-base' );
				break;
			case 'coming_soon':
				$message = __( 'This extension is coming soon.', 'power-base' );
				break;
			default:
				$message = __( 'Connect WP Engine AI in Overview before using this extension.', 'power-base' );
				break;
		}

		echo '<div class="wrap"><div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div></div>';
	}
}
