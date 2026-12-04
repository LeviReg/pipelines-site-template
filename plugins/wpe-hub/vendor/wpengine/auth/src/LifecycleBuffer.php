<?php
/**
 * Lifecycle event buffer.
 *
 * Buffers plugin_installed and credentials_reset events in wp_options until
 * the site successfully registers with ai-api; on wpe_auth_after_registration
 * the buffer is flushed via wpe_auth_api_request() and cleared on a 2xx
 * response.
 *
 * @package WPE\AI\Auth
 */

declare( strict_types = 1 );

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Class LifecycleBuffer
 *
 * Per-plugin enqueue with a wp_options dedupe flag; flush on registration.
 */
class LifecycleBuffer {

	const OPTION_BUFFER        = 'wpe_auth_lifecycle_buffer';
	const OPTION_DEDUPE_PREFIX = 'wpe_';
	const OPTION_DEDUPE_SUFFIX = '_install_event_emitted';
	const LIFECYCLE_API_PATH   = '/v1/lifecycle-events';
	const MAX_BUFFER_EVENTS    = 50;

	/**
	 * Source plugin slug for events the auth library sends on its own behalf.
	 *
	 * @since 1.14.0
	 */
	const AUTH_SOURCE_PLUGIN = 'wpe-auth-core';

	/**
	 * Reasons for a credentials_reset event, one per copy-detection check.
	 *
	 * @since 1.14.0
	 */
	const RESET_REASON_FORMAT      = 'format';
	const RESET_REASON_FINGERPRINT = 'fingerprint';
	const RESET_REASON_URL_CHANGED = 'url_changed';

	/**
	 * Enqueue a `plugin_installed` event for the given plugin.
	 *
	 * No-op if the dedupe flag for this (site, plugin) is already set. A plugin
	 * that reported under an earlier name passes those names: when one of
	 * them already has its flag, the install was reported, so the current
	 * name's flag is set and nothing is sent.
	 *
	 * @since 1.14.0 Added $previous_slugs.
	 *
	 * @param string   $plugin_slug    Full slug including the wpe- prefix.
	 * @param string   $plugin_version Plugin semantic version.
	 * @param string[] $previous_slugs Names the plugin reported installs under before.
	 *
	 * @return void
	 */
	public static function enqueue_install( string $plugin_slug, string $plugin_version, array $previous_slugs = array() ): void {
		$dedupe_key = self::dedupe_option_key( $plugin_slug );
		if ( (bool) get_option( $dedupe_key, false ) ) {
			return;
		}

		foreach ( $previous_slugs as $previous_slug ) {
			if ( (bool) get_option( self::dedupe_option_key( (string) $previous_slug ), false ) ) {
				update_option( $dedupe_key, true, false );
				return;
			}
		}

		self::push(
			array(
				'event_type'    => 'plugin_installed',
				'event_time'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'source_plugin' => $plugin_slug,
				'attributes'    => array(
					'plugin_version' => $plugin_version,
					'wp_version'     => (string) get_bloginfo( 'version' ),
					'php_version'    => PHP_VERSION,
					'multisite'      => is_multisite(),
				),
			)
		);
		update_option( $dedupe_key, true, false );

		self::flush();
	}

	/**
	 * Enqueue a `credentials_reset` event for a copy-detection reset.
	 *
	 * Called just before the credentials are wiped, so the event cannot be sent
	 * now: the buffer survives the wipe and the next registration flushes it.
	 * Deliberately does not flush, because a flush mints a token and minting
	 * re-runs the check that is failing. The registration-time flush passes
	 * that check only because promote_pending_to_options() has just stored a
	 * matching URL and fingerprint in the same request; a flush moved ahead of
	 * the promote would reset the new registration too.
	 *
	 * @since 1.14.0
	 *
	 * @param string    $reason                     One of the RESET_REASON_* constants.
	 * @param bool|null $key_changed                Whether AUTH_KEY differs from the registered one; null when unknown.
	 * @param int|null  $seconds_since_registration Age of the registration being reset; null when unknown.
	 *
	 * @return void
	 */
	public static function enqueue_credentials_reset( string $reason, ?bool $key_changed, ?int $seconds_since_registration ): void {
		self::push(
			array(
				'event_type'    => 'credentials_reset',
				'event_time'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'source_plugin' => self::AUTH_SOURCE_PLUGIN,
				'attributes'    => array(
					'reason'                     => $reason,
					'key_changed'                => $key_changed,
					'seconds_since_registration' => $seconds_since_registration,
					'auth_version'               => defined( 'WPE_AUTH_CORE_VERSION' ) ? (string) WPE_AUTH_CORE_VERSION : '',
				),
			)
		);
	}

	/**
	 * Flush the buffer to ai-api and clear it on 2xx.
	 *
	 * No-op when the buffer is empty or the site is not yet connected.
	 *
	 * @return void
	 */
	public static function flush(): void {
		$buffer = self::load_buffer();
		if ( empty( $buffer ) ) {
			return;
		}

		if ( ! function_exists( 'wpe_auth_is_connected' ) || ! wpe_auth_is_connected() ) {
			return;
		}

		$url      = rtrim( Core::gateway_url(), '/' ) . self::LIFECYCLE_API_PATH;
		$response = wpe_auth_api_request(
			$url,
			array(
				'method'  => 'POST',
				'timeout' => 10,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'events' => $buffer ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return;
		}

		$status = isset( $response['status'] ) ? (int) $response['status'] : 0;
		if ( $status >= 200 && $status < 300 ) {
			self::drop_sent( count( $buffer ) );
		}
	}

	/**
	 * Remove the events a flush delivered, keeping any pushed while it ran.
	 *
	 * A reset can be buffered by another request during the POST, so the
	 * buffer is re-read rather than deleted outright. The request's own cached
	 * copy is dropped first: without a persistent object cache it would hide
	 * what the other request wrote.
	 *
	 * @param int $sent Number of events at the head of the buffer that were sent.
	 *
	 * @return void
	 */
	private static function drop_sent( int $sent ): void {
		wp_cache_delete( self::OPTION_BUFFER, 'options' );
		$remaining = array_slice( self::load_buffer(), $sent );

		if ( array() === $remaining ) {
			delete_option( self::OPTION_BUFFER );
			return;
		}

		update_option( self::OPTION_BUFFER, $remaining, false );
	}

	/**
	 * Delete all per-plugin dedupe flags written by enqueue_install().
	 *
	 * Called during uninstall so wp_options is left clean.
	 *
	 * @return void
	 */
	public static function clear_install_dedupes(): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( self::OPTION_DEDUPE_PREFIX ) . '%' . $wpdb->esc_like( self::OPTION_DEDUPE_SUFFIX )
			)
		);
	}

	/**
	 * Append an event to the buffer, dropping the oldest when it is full.
	 *
	 * The cap only bounds the option's size when flushes keep failing. Every
	 * registration flushes, and a credentials reset needs a registration
	 * before it can happen again, so resets alone do not fill it.
	 *
	 * @param array<string, mixed> $event Event in the /v1/lifecycle-events wire shape.
	 *
	 * @return void
	 */
	private static function push( array $event ): void {
		$buffer = self::load_buffer();
		if ( count( $buffer ) >= self::MAX_BUFFER_EVENTS ) {
			array_shift( $buffer );
		}

		$buffer[] = $event;

		update_option( self::OPTION_BUFFER, $buffer, false );
	}

	/**
	 * Load the buffer option, coercing missing/non-array values to [].
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function load_buffer(): array {
		$buffer = get_option( self::OPTION_BUFFER, array() );
		return is_array( $buffer ) ? $buffer : array();
	}

	/**
	 * Build the per-plugin dedupe option key from a plugin slug.
	 *
	 * @param string $plugin_slug Plugin slug.
	 *
	 * @return string Dedupe option name.
	 */
	private static function dedupe_option_key( string $plugin_slug ): string {
		$normalized = preg_replace( '/[^a-z0-9]+/', '_', strtolower( $plugin_slug ) );
		return self::OPTION_DEDUPE_PREFIX . $normalized . self::OPTION_DEDUPE_SUFFIX;
	}
}
