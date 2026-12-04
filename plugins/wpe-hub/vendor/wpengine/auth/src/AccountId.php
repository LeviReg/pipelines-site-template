<?php
/**
 * The site's `wpe_auth_account_id`, read and written past a stale object cache.
 *
 * @package WPE\AI\Auth
 */

declare( strict_types = 1 );

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the WP Engine account ID the site belongs to.
 *
 * With a persistent object cache, a request that read the option before the
 * site connected can write `notoptions` back with the name still listed after
 * the connect stored the row. get_option() then reads it as missing for every
 * later request. Writing the same value again doesn't help: update_option()
 * falls through to add_option(), whose insert changes no row, so core never
 * drops the name. Both methods here drop it themselves.
 *
 * Its own class, like RegisteredFlag, so Consent, GatewayVerifier and Token
 * can call it without a version guard.
 *
 * @since 1.17.0
 */
class AccountId {

	/**
	 * Option holding the account ID.
	 */
	const OPTION = 'wpe_auth_account_id';

	/**
	 * Whether this request already tried to repair the cache.
	 *
	 * @var bool
	 */
	private static $recovery_attempted = false;

	/**
	 * The stored account ID, or '' when the site has none.
	 *
	 * When it reads empty, the name is dropped from `notoptions` once per
	 * request and the option read again.
	 *
	 * @since 1.17.0
	 *
	 * @return string Account ID.
	 */
	public static function get(): string {
		$account_id = (string) get_option( self::OPTION, '' );

		if ( '' !== $account_id || self::$recovery_attempted ) {
			return $account_id;
		}
		self::$recovery_attempted = true;

		self::forget_missing();

		return (string) get_option( self::OPTION, '' );
	}

	/**
	 * Store the account ID so every later read sees it.
	 *
	 * @since 1.17.0
	 *
	 * @param string $account_id Account ID from the site's access token.
	 * @return void
	 */
	public static function store( string $account_id ): void {
		self::forget_missing();
		update_option( self::OPTION, $account_id, false );
	}

	/**
	 * Drop the name from the persistent `notoptions` entry.
	 *
	 * Writes the entry back even when the persistent copy no longer lists the
	 * name, to replace this request's copy, which may still list it.
	 *
	 * @return void
	 */
	private static function forget_missing(): void {
		$notoptions = wp_cache_get( 'notoptions', 'options', true );
		$notoptions = is_array( $notoptions ) ? $notoptions : array();

		unset( $notoptions[ self::OPTION ] );
		wp_cache_set( 'notoptions', $notoptions, 'options' );
	}
}
