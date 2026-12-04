<?php
/**
 * Enable filters for ability groups.
 *
 * Older groups use `power_abilities_{group}_enabled`, groups added in
 * 0.20.0–0.21.0 `wpe_ai_abilities_{group}_enabled`, and new groups
 * `wpe/ai/power/abilities/{group}_enabled`; docs/hooks.md lists them all.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class Enable
 */
final class Enable {

	/**
	 * WordPress version at which core ships core/get-user-info.
	 *
	 * @var string
	 */
	const CURRENT_USER_CORE_VERSION = '7.1-beta1';

	/**
	 * Whether post CRUD abilities should register.
	 *
	 * Defaults to true on every WordPress version. WordPress 7.2 adds only the
	 * read-only `core/content-query` and no post write abilities, so these stay
	 * on until core registers abilities that create and update posts. Switching
	 * on that registration instead of always defaulting on is BEES-1519.
	 *
	 * @since 0.17.0
	 * @since 0.25.0 Defaults to true on WordPress 7.2 and later.
	 *
	 * @return bool
	 */
	public static function posts(): bool {
		return (bool) apply_filters( 'power_abilities_posts_enabled', true );
	}

	/**
	 * Whether the At a Glance snapshot should register.
	 *
	 * @since 0.17.0
	 *
	 * @return bool
	 */
	public static function counts(): bool {
		return (bool) apply_filters( 'power_abilities_counts_enabled', true );
	}

	/**
	 * Whether comment listing and moderation should register.
	 *
	 * @since 0.17.0
	 *
	 * @return bool
	 */
	public static function comments(): bool {
		return (bool) apply_filters( 'power_abilities_comments_enabled', true );
	}

	/**
	 * Whether category and tag term abilities should register.
	 *
	 * Uses `wpe_ai_abilities_terms_enabled` rather than the older
	 * `power_abilities_*` names still used by the other groups.
	 *
	 * @since 0.20.0
	 *
	 * @return bool
	 */
	public static function terms(): bool {
		return (bool) apply_filters( 'wpe_ai_abilities_terms_enabled', true );
	}

	/**
	 * Whether exhaustive literal content search should register.
	 *
	 * Stays on after WordPress ships native post CRUD. Search is not a
	 * replacement for those abilities. Uses `wpe_ai_abilities_content_search_enabled`,
	 * the same naming as other abilities added after the `power_abilities_*` filters.
	 *
	 * @since 0.21.0
	 *
	 * @return bool
	 */
	public static function content_search(): bool {
		return (bool) apply_filters( 'wpe_ai_abilities_content_search_enabled', true );
	}

	/**
	 * Whether the batch post write should register.
	 *
	 * Stays on after WordPress ships native post CRUD. One approval covers
	 * many ids, which the per-type update abilities do not.
	 *
	 * @since 0.21.0
	 *
	 * @return bool
	 */
	public static function manage_posts(): bool {
		return (bool) apply_filters( 'wpe_ai_abilities_manage_posts_enabled', true );
	}

	/**
	 * Whether bulk literal content replacement should register.
	 *
	 * @since 0.21.0
	 *
	 * @return bool
	 */
	public static function replace_content(): bool {
		return (bool) apply_filters( 'wpe_ai_abilities_replace_content_enabled', true );
	}

	/**
	 * Whether Openverse image search should register.
	 *
	 * @since 0.17.0
	 *
	 * @return bool
	 */
	public static function openverse(): bool {
		return (bool) apply_filters( 'power_abilities_openverse_enabled', true );
	}

	/**
	 * Whether media-library search and image upload should register.
	 *
	 * Uses `wpe_ai_abilities_media_enabled`, the same naming as other abilities
	 * added after the `power_abilities_*` filters.
	 *
	 * @since 0.21.0
	 *
	 * @return bool
	 */
	public static function media(): bool {
		return (bool) apply_filters( 'wpe_ai_abilities_media_enabled', true );
	}

	/**
	 * Whether plugin inventory and lifecycle abilities should register.
	 *
	 * @since 0.17.0
	 *
	 * @return bool
	 */
	public static function plugins(): bool {
		return (bool) apply_filters( 'power_abilities_plugins_enabled', true );
	}

	/**
	 * Whether Site Health status should register.
	 *
	 * @since 0.17.0
	 *
	 * @return bool
	 */
	public static function site_health(): bool {
		return (bool) apply_filters( 'power_abilities_site_health_enabled', true );
	}

	/**
	 * Whether get-current-user should register.
	 *
	 * Defaults to true only below WordPress 7.1-beta1.
	 *
	 * @since 0.17.0
	 *
	 * @return bool
	 */
	public static function current_user(): bool {
		return (bool) apply_filters(
			'power_abilities_current_user_enabled',
			version_compare( get_bloginfo( 'version' ), self::CURRENT_USER_CORE_VERSION, '<' )
		);
	}

	/**
	 * Whether the site settings read and write abilities should register.
	 *
	 * @since 0.26.0
	 *
	 * @return bool
	 */
	public static function site_settings(): bool {
		/**
		 * Filters whether the site settings abilities register.
		 *
		 * Returning false removes both get-site-settings and update-site-settings.
		 * Returning true cannot bring back get-site-settings where core's
		 * core/settings-get is registered.
		 *
		 * @since 0.26.0
		 *
		 * @param bool $enabled Whether the site settings abilities register.
		 */
		return (bool) apply_filters( 'wpe/ai/power/abilities/site_settings_enabled', true );
	}
}
