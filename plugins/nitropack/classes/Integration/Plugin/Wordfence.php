<?php

namespace NitroPack\Integration\Plugin;
use NitroPack\HttpClient\HttpClient;
class Wordfence {
	const STAGE = "late";
	/** Set (to a timestamp) when NitroPack actually added IPs to the Wordfence allowlist. Drives the admin notice. */
	const UPDATED_OPTION = 'nitropack-wordfence-allowlist-updated';
	const NOTICE_ID = 'wordfence_allowlisted_ips';

	public static function isActive() {
		return defined( 'WORDFENCE_VERSION' ) && class_exists( \wfConfig::class);
	}

	public function init( $stage ) {
		if ( ! self::isActive() || ! get_nitropack()->isConnected() ) {
			return;
		}

		add_action( 'admin_init', [ $this, 'allowlist_firewall_ips' ], 11 );
	}

	/**
	 * Returns the IPs managed by NitroPack in the Wordfence allowlist.
	 * Cache the result for 1 day.
	 * @return array
	 */
	private static function get_allowlisted_ips() {
		$cached = get_transient( 'nitropack-wordfence-ips' );
		if ( is_array( $cached ) && ! empty( $cached ) ) {
			return $cached;
		}

		// A recent failed fetch: don't retry (up to 10s) on every admin request.
		if ( get_transient( 'nitropack-wordfence-ips-failed' ) ) {
			return [];
		}

		try {
			$http = new HttpClient( 'https://nitropack.io/page/ips' );
			$http->timeout = 10;
			$http->fetch();

			if ( $http->getStatusCode() == 200 ) {
				$fetched = preg_split( '/\s+/', trim( (string) $http->getBody(), " \t\n\r\0\x0B" ), -1, PREG_SPLIT_NO_EMPTY );
				$fetched = array_values( array_filter( $fetched, static function ( $ip ) {
					return filter_var( $ip, FILTER_VALIDATE_IP ) !== false;
				} ) );

				if ( ! empty( $fetched ) ) {
					set_transient( 'nitropack-wordfence-ips', $fetched, DAY_IN_SECONDS );
					return $fetched;
				}
			}
		} catch ( \Exception $e ) {
			// Unreachable endpoint: no IPs are added or removed.
		}

		set_transient( 'nitropack-wordfence-ips-failed', 1, 15 * MINUTE_IN_SECONDS );
		return [];
	}

	/**
	 * Removes NitroPack's IPs from the Wordfence firewall allowlist.
	 * Called when NitroPack is deactivated or disconnected.
	 *
	 * @return void
	 */
	public static function remove_allowlisted_ips() {
		if ( ! self::isActive() ) {
			return;
		}

		$ips = self::get_allowlisted_ips();
		if ( empty( $ips ) ) {
			return;
		}

		$current = array_filter( array_map( 'trim', explode( ',', (string) \wfConfig::get( 'whitelisted', '' ) ) ) );
		$remaining = array_diff( $current, $ips );

		if ( count( $remaining ) === count( $current ) ) {
			return;
		}

		\wfConfig::set( 'whitelisted', implode( ',', $remaining ) );
		delete_option( self::UPDATED_OPTION );
	}

	public function allowlist_firewall_ips() {
		$ips = self::get_allowlisted_ips();

		if ( empty( $ips ) ) {
			return;
		}

		$current = array_filter( array_map( 'trim', explode( ',', (string) \wfConfig::get( 'whitelisted', '' ) ) ) );
		$missing = array_diff( $ips, $current );

		if ( empty( $missing ) ) {
			return;
		}

		\wfConfig::set( 'whitelisted', implode( ',', array_merge( $current, $missing ) ) );

		// This is the only moment the firewall really changes: log it once and (re)show the notice.
		update_option( self::UPDATED_OPTION, time(), false );
		$dismissed = get_option( 'nitropack-dismissed-notices' );
		if ( is_array( $dismissed ) && in_array( self::NOTICE_ID, $dismissed, true ) ) {
			update_option( 'nitropack-dismissed-notices', array_values( array_diff( $dismissed, [ self::NOTICE_ID ] ) ) );
		}
		\NitroPack\WordPress\NitroPack::getInstance()->getLogger()->notice( 'Wordfence firewall updated: added ' . count( $missing ) . ' NitroPack IP(s) to the allowlist.' );
	}

}
