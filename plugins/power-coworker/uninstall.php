<?php
/**
 * Uninstall handler for WP Engine AI Coworker.
 *
 * Removes the options Coworker stores on each site and every user's session
 * owner id. The knowledge-base binding (`wpe_kb_sync_collection`) belongs to
 * the shared knowledge-base library and other plugins read it, so it stays.
 * The Coworker agent and its sessions live on the gateway and are not deleted:
 * with the owner ids gone, a later reinstall gives every user a new id, so the
 * old sessions are no longer listed for anyone.
 *
 * uninstall.php runs without the plugin's autoloader, so the names below are
 * literal copies of the class constants they mirror.
 *
 * @package Power_Coworker
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$power_uninstall_helper = __DIR__ . '/vendor/wpengine/base/includes/power-uninstall-updater.php';
if ( is_readable( $power_uninstall_helper ) ) {
	require_once $power_uninstall_helper;
	power_base_load_updater_for_uninstall( __DIR__ );
}
unset( $power_uninstall_helper );

if ( class_exists( 'WpePluginUpdater' ) ) {
	WpePluginUpdater::clear( 'power-coworker' );
}

if ( ! function_exists( 'power_coworker_uninstall_site' ) ) {
	/**
	 * Removes one site's Coworker data. Safe to call once per site.
	 *
	 * @return void
	 */
	function power_coworker_uninstall_site(): void {
		global $wpdb;

		// KbIndexing::OPTION_GROUNDING_ENABLED.
		delete_option( 'wpe_coworker_kb_grounding_enabled' );

		// PopoutAvailability::AGENT_READY_OPTION, suffixed with a hash of the
		// site's client id. A site that was re-registered can hold one per
		// client id it has had, so match the prefix.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'power_coworker_popout_agent_' ) . '%'
			)
		);

		// SessionAccess::OWNER_OPTION, stored as a per-site user option: the
		// user meta key carries this site's table prefix.
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'wpe_coworker_owner_id', '', true );
	}
}

if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
	// Page through every site in batches, so a network of any size is cleaned
	// without loading every site ID at once.
	$power_coworker_offset = 0;
	do {
		$power_coworker_sites = get_sites(
			array(
				'number'        => 100,
				'offset'        => $power_coworker_offset,
				'fields'        => 'ids',
				'no_found_rows' => true,
			)
		);
		foreach ( $power_coworker_sites as $power_coworker_site_id ) {
			switch_to_blog( (int) $power_coworker_site_id );
			power_coworker_uninstall_site();
			restore_current_blog();
		}
		$power_coworker_batch   = count( $power_coworker_sites );
		$power_coworker_offset += $power_coworker_batch;
	} while ( 100 === $power_coworker_batch );
	unset( $power_coworker_sites, $power_coworker_site_id, $power_coworker_offset, $power_coworker_batch );
} else {
	power_coworker_uninstall_site();
}
