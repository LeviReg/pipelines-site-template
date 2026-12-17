<?php

namespace DeliciousBrains\WPMDB\Data;

use DeliciousBrains\WPMDB\Common\Util\Util;

/**
 * Known firewall and WAF blocks, plus how to recognize and describe them.
 *
 * Constants stand in for a backed enum while the plugin still supports older PHP versions.
 *
 * @phpstan-type FirewallBlockType self::*
 */
class FirewallBlock {
	const WORDFENCE  = 'wordfence';
	const WPE_WAF    = 'wpe_waf';
	const CLOUDFLARE = 'cloudflare';

	/**
	 * First known firewall or WAF block matched by a response body.
	 *
	 * Order matters. WP Engine WAF pages are served by Cloudflare and contain
	 * both signatures, so the WPE check stays ahead of Cloudflare.
	 *
	 * @param mixed $body
	 *
	 * @return FirewallBlockType|null Null when none match.
	 */
	public static function get_type( $body ) {
		$checks = [
			self::WORDFENCE  => [ 'wordfence' ],
			self::WPE_WAF    => [ 'wpewaf.com' ],
			self::CLOUDFLARE => [ 'cloudflare', 'cf-ray' ],
		];

		foreach ( $checks as $type => $needles ) {
			if ( Util::str_contains_one_of( $body, $needles ) ) {
				return $type;
			}
		}

		return null;
	}

	/**
	 * Message for a firewall or WAF block.
	 *
	 * An unrecognized type gets the generic 403 message.
	 *
	 * @param FirewallBlockType|null $type
	 *
	 * @return string
	 */
	public static function get_message( $type = null ) {
		switch ( $type ) {
			case self::WORDFENCE:
				return __(
					'The migration was blocked by the Wordfence plugin, which is active on the remote site. This issue is related to the Wordfence Web Application Firewall (WAF). To resolve it, temporarily disable the firewall by logging in to the destination site and navigating to: <strong>Dashboard</strong> → <strong>Wordfence</strong> → <strong>Firewall</strong> → <strong>All Firewall Options</strong>. Change the <strong>Web Application Firewall Status</strong> to <strong>Disabled</strong>, and press <strong>Save Changes</strong>. Once done, return to this site and restart the migration.',
					'wp-migrate-db'
				);
			case self::WPE_WAF:
				return __(
					'The migration was blocked by the <strong>WP Engine WAF</strong> (Global Edge Security) protecting the remote site. Contact WP Engine Support to have the migration traffic allowed, then restart the migration.',
					'wp-migrate-db'
				);
			case self::CLOUDFLARE:
				return __(
					'The migration was blocked by <strong>Cloudflare</strong>, which is protecting the remote site.',
					'wp-migrate-db'
				);
			default:
				return __(
					'The remote site responded with a 403 error. This typically means that the remote site is protected with a firewall.',
					'wp-migrate-db'
				);
		}
	}
}
