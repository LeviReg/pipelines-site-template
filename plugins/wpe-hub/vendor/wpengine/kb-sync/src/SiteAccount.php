<?php
/**
 * The WP Engine account the site belongs to.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the account ID the auth library stores.
 *
 * @since 0.7.0
 */
class SiteAccount {

	/**
	 * The account ID, or '' when the site has none.
	 *
	 * Goes through the auth library when it provides AccountId, which recovers
	 * an ID that a stale object cache hides; older copies have only the option.
	 *
	 * @since 0.7.0
	 *
	 * @return string Account ID.
	 */
	public static function id(): string {
		if ( class_exists( '\WPE\AI\Auth\AccountId' ) ) {
			return \WPE\AI\Auth\AccountId::get();
		}

		return (string) get_option( 'wpe_auth_account_id', '' );
	}
}
