<?php
/**
 * Plugin Name: WP Engine AI Chatbot
 * Description: Customer-facing AI chat widget backed by the WP Engine AI gateway.
 * Version: 0.19.0
 * Author: WP Engine
 * Author URI: https://wpengine.com
 * Plugin URI: https://wpengine.com
 * Update URI: https://wp-product-info.wpesvc.net/v1/plugins/wpe-ai-chatbot
 * Requires PHP: 7.4
 * Requires at least: 6.5
 * Tested up to: 7.1.4
 * Text Domain: wpe-ai-chatbot
 * Domain Path: /languages
 * License: WP Engine Terms of Service
 * License URI: https://wpengine.com/legal/terms-of-service/
 *
 * @package WPE_AI_Chatbot
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'POWER_PIS_BUILD' ) ) {
	define( 'POWER_PIS_BUILD', true );
}

if ( defined( 'WPE_AI_CHATBOT_VERSION' ) ) {
	return;
}

define( 'WPE_AI_CHATBOT_VERSION', '0.19.0' );
define( 'WPE_AI_CHATBOT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPE_AI_CHATBOT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

define( 'WPE_AI_CHATBOT_REST_NAMESPACE', 'wpe-ai-chatbot/v1' );

$power_chatbot_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $power_chatbot_autoload ) ) {
	require_once $power_chatbot_autoload;
}
unset( $power_chatbot_autoload );

use WPE\AI\Chatbot\Admin;
use WPE\AI\Chatbot\Plugin;
use WPE\AI\Chatbot\Settings;

add_action(
	'plugins_loaded',
	static function () {
		$min_power_version = Plugin::MIN_POWER_VERSION;
		if ( ! Power_Base::is_power_available( $min_power_version ) ) {
			// Power (the hub) is missing, inactive, or older than this Chatbot
			// needs. Register only the gated menu so the base shows install /
			// activate / update, and load no runtime.
			add_action(
				'init',
				static function () use ( $min_power_version ) {
					Power_Base::register_gate_menu(
						array(
							'slug'              => 'chatbot',
							'page_slug'         => 'power-chatbot',
							'page_title'        => __( 'Chatbot', 'wpe-ai-chatbot' ),
							'menu_title'        => __( 'Chatbot', 'wpe-ai-chatbot' ),
							'priority'          => 14,
							'min_power_version' => $min_power_version,
						)
					);
				}
			);
			return;
		}

		\Power_Base::ensure_ai_gateway_url();

		Plugin::instance();
	},
	20
);

if ( ! function_exists( 'wpe_ai_chatbot_activate' ) ) {
	/**
	 * Runs on plugin activation.
	 *
	 * @return void
	 */
	function wpe_ai_chatbot_activate(): void {
		Settings::migrate_chatbot_enabled_default();
		Settings::migrate_audience_anonymous_default();

		if ( function_exists( 'wpe_auth_lifecycle_enqueue_install' ) ) {
			wpe_auth_lifecycle_enqueue_install( 'wpe-ai-chatbot', WPE_AI_CHATBOT_VERSION );
		}
	}
}
register_activation_hook( __FILE__, 'wpe_ai_chatbot_activate' );

if ( ! function_exists( 'wpe_ai_chatbot_plugin_action_links' ) ) {
	/**
	 * Adds a Settings link to the plugin row on the Plugins page.
	 *
	 * @param array<string> $links Existing action links.
	 * @return array<string>
	 */
	function wpe_ai_chatbot_plugin_action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . Admin::MENU_SLUG ) ),
			esc_html__( 'Settings', 'wpe-ai-chatbot' )
		);

		array_unshift( $links, $settings_link );

		return $links;
	}
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'wpe_ai_chatbot_plugin_action_links' );
