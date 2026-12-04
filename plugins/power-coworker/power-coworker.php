<?php
/**
 * Plugin Name: WP Engine AI Coworker
 * Description: Manage AI agents and run them against your site, executing WordPress abilities client-side via the REST API.
 * Version: 0.20.1
 * Author: WP Engine
 * Author URI: https://wpengine.com
 * Plugin URI: https://wpengine.com
 * Update URI: https://wp-product-info.wpesvc.net/v1/plugins/power-coworker
 * Requires PHP: 7.4
 * Requires at least: 7.0
 * Tested up to: 7.1.4
 * Text Domain: power-coworker
 * License: WP Engine Terms of Service
 * License URI: https://wpengine.com/legal/terms-of-service/
 *
 * @package Power_Coworker
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'POWER_PIS_BUILD' ) ) {
	define( 'POWER_PIS_BUILD', true );
}

if ( defined( 'POWER_COWORKER_VERSION' ) ) {
	return;
}

define( 'POWER_COWORKER_VERSION', '0.20.1' );
define( 'POWER_COWORKER_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'POWER_COWORKER_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

$power_coworker_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $power_coworker_autoload ) ) {
	require_once $power_coworker_autoload;
}
unset( $power_coworker_autoload );

add_action(
	'plugins_loaded',
	static function () {
		$min_power_version = \WPE\AI\Coworker\Plugin::MIN_POWER_VERSION;
		if ( ! Power_Base::is_power_available( $min_power_version ) ) {
			// Power is missing, inactive, or older than the hub catalog this
			// Coworker needs. Register only the gated menu so Base can show
			// install / activate / update, and load no runtime.
			add_action(
				'init',
				static function () use ( $min_power_version ) {
					Power_Base::register_gate_menu(
						array(
							'slug'              => 'coworker',
							'page_slug'         => 'power-coworker',
							'page_title'        => __( 'Coworker', 'power-coworker' ),
							'menu_title'        => __( 'Coworker', 'power-coworker' ),
							'priority'          => 13,
							'min_power_version' => $min_power_version,
						)
					);
				}
			);
			return;
		}

		\Power_Base::ensure_ai_gateway_url();

		\WPE\AI\Coworker\Plugin::instance()->boot();
	},
	20
);

if ( ! function_exists( 'power_coworker_activate' ) ) {
	/**
	 * Runs on plugin activation.
	 *
	 * @return void
	 */
	function power_coworker_activate(): void {
		if ( function_exists( 'wpe_auth_lifecycle_enqueue_install' ) ) {
			// Earlier releases reported as power-coworker.
			wpe_auth_lifecycle_enqueue_install( 'wpe-ai-coworker', POWER_COWORKER_VERSION, array( 'power-coworker' ) );
		}
	}
}
register_activation_hook( __FILE__, 'power_coworker_activate' );
