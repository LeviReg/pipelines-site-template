<?php
/**
 * The site's `wpe_auth_registered` flag and client ID, read and written past a stale object cache.
 *
 * @package WPE\AI\Auth
 */

declare( strict_types = 1 );

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the `wpe_auth_registered` flag and the client ID stored beside it.
 *
 * With a persistent object cache, get_option() can report an option as missing
 * although its row exists. WordPress keeps the names of missing options in one
 * shared `notoptions` cache entry that requests read, change and write back
 * without a lock, so a request that overlaps a connect can put a name back
 * after registration created the row. The site then reads as disconnected
 * until the cache is flushed (BEES-1484).
 *
 * Disconnect used to delete both options, and a site that never connected
 * has neither row, so both names can sit in `notoptions` and either or both
 * can end up hidden. Two states trigger a repair: exactly one of the options
 * reads as set, which can't happen because they are written together, and
 * both reading as missing rather than empty. Disconnect keeps both rows,
 * empty, and the repair creates a missing flag row, so a disconnected site
 * does no extra work after its first check.
 *
 * This is its own class rather than methods on Core so Token and Heartbeat can
 * call it without a version guard: on a plugin's activation request an older
 * Core can own the namespace, but a class that copy lacks still loads from
 * this one, like Token and Heartbeat themselves.
 *
 * @since 1.14.0
 */
class RegisteredFlag {

	/**
	 * Option holding the flag.
	 */
	const OPTION = 'wpe_auth_registered';

	/**
	 * Option holding the site's OAuth client ID, written together with the flag.
	 */
	const CLIENT_ID_OPTION = 'wpe_auth_client_id';

	/**
	 * Whether this request already tried to repair the cache.
	 *
	 * @var bool
	 */
	private static $recovery_attempted = false;

	/**
	 * Whether the flag is set.
	 *
	 * @since 1.14.0
	 *
	 * @return bool True when the site is registered.
	 */
	public static function is_set(): bool {
		self::check_rows();

		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * Whether the flag is set and a client ID is stored.
	 *
	 * @since 1.14.0
	 *
	 * @return bool True when the site is connected.
	 */
	public static function is_connected(): bool {
		self::check_rows();

		return (bool) get_option( self::OPTION, false )
			&& '' !== (string) get_option( self::CLIENT_ID_OPTION, '' );
	}

	/**
	 * Store the disconnected state: the flag as false and an empty client ID.
	 *
	 * Both rows are kept rather than deleted, so neither name lands in
	 * `notoptions`.
	 *
	 * @since 1.14.0
	 *
	 * @return void
	 */
	public static function store_unset(): void {
		self::store( self::OPTION, false );
		self::store( self::CLIENT_ID_OPTION, '' );
	}

	/**
	 * Store an empty value, creating the row when missing.
	 *
	 * Calling update_option() with an empty value is a no-op whenever the option
	 * already reads as empty, so it would leave a missing row missing and a row
	 * that a stale `notoptions` entry hides still set. add_option() skips its
	 * existence check for a name listed in `notoptions`, so it creates the
	 * missing row or overwrites the hidden one; a visible row falls through to
	 * update_option().
	 *
	 * @param string       $option Option name.
	 * @param string|false $value  Empty value to store.
	 * @return void
	 */
	private static function store( string $option, $value ): void {
		if ( ! add_option( $option, $value, '', false ) ) {
			update_option( $option, $value, false );
		}
	}

	/**
	 * Repair the cache when the flag and client ID can't both be right.
	 *
	 * Runs when exactly one of them reads as set, or when both read as missing
	 * (get_option() returns its default for a missing or hidden row, and the
	 * stored value, '' or false, for a kept one). It reads `notoptions` from
	 * the persistent cache, drops both names and writes it back, then reads
	 * both again. Writing it back even when it no longer lists either name
	 * replaces this request's copy, which may still list one and would
	 * otherwise hide it here and be written back later. If both rows really
	 * are missing, it creates the flag row empty, so later checks find it and
	 * do no extra work.
	 *
	 * @return void
	 */
	private static function check_rows(): void {
		$flag      = get_option( self::OPTION, null );
		$client_id = get_option( self::CLIENT_ID_OPTION, null );

		$registered    = (bool) $flag;
		$has_client_id = '' !== (string) $client_id;
		$both_missing  = null === $flag && null === $client_id;

		if ( ! $both_missing && $registered === $has_client_id ) {
			return;
		}

		// Once per request: when a row really is missing, every later call
		// would repeat the cache round trip and the database reads.
		if ( self::$recovery_attempted ) {
			return;
		}
		self::$recovery_attempted = true;

		$notoptions = wp_cache_get( 'notoptions', 'options', true );
		$notoptions = is_array( $notoptions ) ? $notoptions : array();

		unset( $notoptions[ self::OPTION ], $notoptions[ self::CLIENT_ID_OPTION ] );
		wp_cache_set( 'notoptions', $notoptions, 'options' );

		if ( $both_missing
			&& null === get_option( self::OPTION, null )
			&& null === get_option( self::CLIENT_ID_OPTION, null ) ) {
			self::create_missing_flag_row();
		}
	}

	/**
	 * Create the flag row, empty, without overwriting a concurrent connect.
	 *
	 * Only the flag row is created here, and never the client ID: the flag
	 * reading as stored-empty instead of missing is enough for later checks to
	 * skip the repair. The re-read above put the name back in `notoptions`,
	 * and add_option() skips its existence check for a listed name and writes
	 * with ON DUPLICATE KEY UPDATE, which would overwrite a flag a connect
	 * wrote since. Dropping the name first makes add_option() check the
	 * database and leave an existing row alone.
	 *
	 * @return void
	 */
	private static function create_missing_flag_row(): void {
		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && isset( $notoptions[ self::OPTION ] ) ) {
			unset( $notoptions[ self::OPTION ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}

		add_option( self::OPTION, false, '', false );
	}
}
