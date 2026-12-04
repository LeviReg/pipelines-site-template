<?php
/**
 * WordPress site metadata collection for WPE Auth Core.
 *
 * @package WPE\AI\Auth
 */

declare( strict_types = 1 );

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the site metadata sent during registration and heartbeats.
 *
 * @since 1.8.0
 */
class SiteInfo {

	/**
	 * WP Engine plugin slugs: `power`, `power-*` or `wpe-*`, the same rule as
	 * the gateway's isWPEPluginSlug.
	 */
	private const WPE_PLUGIN_SLUG_PATTERN = '/^(power$|power-|wpe-)/D';

	/**
	 * Collect current WordPress environment information.
	 *
	 * @since 1.8.0
	 *
	 * @return array<string, mixed> Site environment data.
	 */
	public static function collect(): array {
		global $wpdb;

		$active_plugins = get_option( 'active_plugins', array() );
		if ( ! is_array( $active_plugins ) ) {
			$active_plugins = array();
		}

		$info = array(
			'site_name'           => get_bloginfo( 'name' ),
			'php_version'         => phpversion(),
			'wp_version'          => get_bloginfo( 'version' ),
			'ssl_valid'           => is_ssl(),
			'is_multisite'        => is_multisite(),
			'active_theme'        => get_template(),
			'active_plugin_count' => count( $active_plugins ),
			'active_plugins'      => array_values( array_map( 'strval', $active_plugins ) ),
			'locale'              => get_locale(),
			'server_software'     => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'db_version'          => $wpdb->db_version(),
			'memory_limit'        => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
			'wp_debug'            => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'timezone'            => wp_timezone_string(),
		);

		// Sent even when empty: empty means none active, a missing key keeps the gateway's stored map.
		$info['wpe_plugins'] = self::wpe_plugins( $active_plugins );

		return $info;
	}

	/**
	 * Versions of active WP Engine plugins, network-activated ones included.
	 *
	 * Only a plugin's main file counts, `slug/slug.php` or a single-file
	 * `slug.php`, and the slug must match WPE_PLUGIN_SLUG_PATTERN. Missing files
	 * and plugins with no version header are skipped. The gateway applies its
	 * own count and length limits.
	 *
	 * @param array<int|string, mixed> $active_plugins The site's active_plugins option.
	 * @return array<string, string> Version keyed by slug.
	 */
	private static function wpe_plugins( array $active_plugins ): array {
		if ( is_multisite() ) {
			$active_plugins = array_merge( $active_plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$versions = array();
		foreach ( $active_plugins as $basename ) {
			$basename = (string) $basename;
			$slug     = basename( $basename, '.php' );
			if ( ! in_array( $basename, array( $slug . '.php', $slug . '/' . $slug . '.php' ), true ) || ! preg_match( self::WPE_PLUGIN_SLUG_PATTERN, $slug ) ) {
				continue;
			}
			$file = WP_PLUGIN_DIR . '/' . $basename;
			// A stale entry whose file is gone would make get_file_data() warn.
			if ( ! is_file( $file ) ) {
				continue;
			}
			$version = get_file_data( $file, array( 'Version' => 'Version' ), 'plugin' )['Version'];
			if ( '' !== $version ) {
				$versions[ $slug ] = $version;
			}
		}

		return $versions;
	}
}
