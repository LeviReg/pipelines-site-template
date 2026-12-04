<?php
/**
 * Per-user session ownership.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves who owns a Coworker session. Every session belongs to one
 * WordPress user, and only that user can see or use it.
 *
 * Every WordPress user gets a random, opaque owner id stored as a per-site user
 * option. It is stamped as the gateway session `owner_id` and used as the
 * browser token's user, so the gateway's own ownership check on the events API
 * matches. A random id (rather than the raw WP user id or the site-HMAC derived
 * id) keeps the WP user id off the gateway and survives the site's HMAC secret
 * being re-provisioned, which would otherwise orphan every owned session since
 * the gateway never lets `owner_id` change.
 *
 * The id carries a `wp:` prefix ({@see self::OWNER_PREFIX}) so a session can be
 * told apart as WordPress-owned from the gateway side. Other identity sources
 * get their own prefix — `wpe:<account_id>` for a WP Engine account once users
 * can sign in to WordPress with SSO.
 *
 * @since 0.17.0
 */
final class SessionAccess {

	/**
	 * User option (per-site user meta) holding the user's opaque owner id.
	 *
	 * @since 0.17.0
	 *
	 * @var string
	 */
	const OWNER_OPTION = 'wpe_coworker_owner_id';

	/**
	 * Prefix marking an owner id as a WordPress user's.
	 *
	 * @since 0.17.0
	 *
	 * @var string
	 */
	const OWNER_PREFIX = 'wp:';

	/**
	 * The opaque owner id for a user, created on first use.
	 *
	 * @since 0.17.0
	 *
	 * The first use writes the id only if none is stored yet, then returns
	 * whatever is stored rather than the id it generated. `add_user_meta()`'s
	 * unique flag is a read followed by an insert, so two first requests
	 * racing (the app's parallel REST calls) can each insert a row; but the
	 * meta cache loads rows in `umeta_id` order and returns the first, so both
	 * read back the earliest row and agree on one id. The later row is an
	 * unused duplicate that uninstall removes with the rest. A write that
	 * failed hands out nothing instead of an id that was never kept: a session
	 * stamped with an unkept id would be invisible to its own creator.
	 *
	 * @param int $user_id WordPress user id.
	 *
	 * @return string Empty for a logged-out (0) user, or when no id could be
	 *                stored.
	 */
	public static function owner_id( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}

		$owner_id = get_user_option( self::OWNER_OPTION, $user_id );
		if ( is_string( $owner_id ) && '' !== $owner_id ) {
			return $owner_id;
		}

		global $wpdb;
		// The per-site key update_user_option() would use, written only if
		// absent.
		add_user_meta(
			$user_id,
			$wpdb->get_blog_prefix() . self::OWNER_OPTION,
			self::OWNER_PREFIX . wp_generate_uuid4(),
			true
		);
		// This request's meta cache may predate another request's write.
		wp_cache_delete( $user_id, 'user_meta' );

		$owner_id = get_user_option( self::OWNER_OPTION, $user_id );

		return is_string( $owner_id ) ? $owner_id : '';
	}

	/**
	 * The current user's opaque owner id.
	 *
	 * @since 0.17.0
	 *
	 * @return string Empty when no user is logged in.
	 */
	public static function current_owner_id(): string {
		return self::owner_id( get_current_user_id() );
	}
}
