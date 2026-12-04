<?php
/**
 * Uninstall handler for WP Engine AI Chatbot.
 *
 * Removes every option, transient, user meta key, and cached font file the
 * plugin creates, and soft-deletes the gateway agent(s) it provisioned so
 * they don't outlive the plugin. Only this site's stored default agent
 * is deleted — sibling sites can share a gateway project, so a
 * created_by-wide delete_all() would remove their agents too.
 *
 * @package WPE_AI_Chatbot
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$power_uninstall_helper = __DIR__ . '/vendor/wpengine/base/includes/power-uninstall-updater.php';
if ( is_readable( $power_uninstall_helper ) ) {
	require_once $power_uninstall_helper;
	power_base_load_updater_for_uninstall( __DIR__ );
}

if ( class_exists( 'WpePluginUpdater' ) ) {
	WpePluginUpdater::clear( 'wpe-ai-chatbot' );
}

$power_chatbot_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $power_chatbot_autoload ) ) {
	require_once $power_chatbot_autoload;
}
unset( $power_chatbot_autoload );

if ( ! function_exists( 'wpe_ai_chatbot_uninstall_site' ) ) {
	/**
	 * Removes per-site plugin data: options, transients, and the cached font
	 * directory. Safe to call once per site.
	 *
	 * @return void
	 */
	function wpe_ai_chatbot_uninstall_site(): void {
		// Soft-delete this site's stored default agent before options are
		// removed so the call still has a resolvable site/project id.
		// Best-effort: AgentManager::delete() returns WP_Error rather than
		// throwing, so a failure here never blocks the rest of local cleanup.
		// Sites that never ran the v2 settings migration still keep the id
		// inside the settings option.
		$power_chatbot_settings = get_option( 'wpe_ai_chatbot_settings', array() );
		$power_chatbot_agent_id = (string) get_option( 'wpe_ai_chatbot_agent_id', '' );
		if ( '' === $power_chatbot_agent_id && is_array( $power_chatbot_settings ) && ! empty( $power_chatbot_settings['default_agent_id'] ) ) {
			$power_chatbot_agent_id = (string) $power_chatbot_settings['default_agent_id'];
		}
		if ( '' !== $power_chatbot_agent_id && class_exists( 'WPE\AI\Agents\Plugin' ) ) {
			\WPE\AI\Agents\Plugin::instance()->agents()->delete( $power_chatbot_agent_id );
		}

		$power_chatbot_options = array(
			'wpe_ai_chatbot_settings',
			'wpe_ai_chatbot_headless_origins',
			'wpe_ai_chatbot_widget_config',
			'wpe_ai_chatbot_allow_anonymous_sessions',
			'wpe_ai_chatbot_session_allowance',
			'wpe_ai_chatbot_audience_migration_version',
			'wpe_ai_chatbot_audience_anonymous_migration_version',
			'wpe_ai_chatbot_tone_backfill_version',
			'wpe_ai_chatbot_agent_sync_pending',
			'wpe_ai_chatbot_enabled_migration_version',
			'wpe_ai_chatbot_kb_grounding_sync_pending',
			'wpe_ai_chatbot_kb_grounding_sync_in_progress',
			'wpe_ai_chatbot_agent_lock',
			'wpe_ai_chatbot_agent_id',
			'wpe_ai_chatbot_enabled_milestones',
			'wpe_ai_chatbot_instructions_configured_milestone',
			'wpe_ai_chatbot_private_milestone',
			'wpe_ai_chatbot_public_milestone',
			'wpe_ai_chatbot_settings_schema_version',
		);
		foreach ( $power_chatbot_options as $power_chatbot_option ) {
			delete_option( $power_chatbot_option );
		}

		if ( class_exists( \WPE\AI\Chatbot\Frontend::class ) ) {
			\WPE\AI\Chatbot\Frontend::reset_cache();
		} else {
			delete_transient( 'wpe_ai_chatbot_widget_cfg' );
			delete_option( 'wpe_ai_chatbot_widget_cfg_locales' );
		}
		delete_transient( 'wpe_ai_chatbot_provision_error' );

		if ( class_exists( \WPE\AI\Chatbot\Fonts::class ) ) {
			\WPE\AI\Chatbot\Fonts::purge_all();
		}
	}
}

// User meta lives in the single network-wide wp_usermeta table, not per-site,
// so this runs once regardless of site count — never inside the per-site loop
// below, which would repeat the same full-table bulk delete on every site.
delete_metadata( 'user', 0, '_wpe_ai_chatbot_browser_session', '', true );
delete_metadata( 'user', 0, 'wpe_ai_chatbot_provision_notice_dismissed', '', true );

// Bound the multisite loop so an unusually large network can't turn uninstall
// into an unbounded operation. function_exists() guards keep this branch
// untaken in the plugin's mocked-WordPress unit test suite, matching the
// existing get_site_option() guard in wpe-ai-chatbot.php.
if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
	$power_chatbot_sites = get_sites(
		array(
			'number' => 10000,
			'fields' => 'ids',
		)
	);
	foreach ( $power_chatbot_sites as $power_chatbot_site_id ) {
		switch_to_blog( (int) $power_chatbot_site_id );
		wpe_ai_chatbot_uninstall_site();
		restore_current_blog();
	}
	delete_site_option( 'wpe_ai_chatbot_network_install_version' );
} else {
	wpe_ai_chatbot_uninstall_site();
}
