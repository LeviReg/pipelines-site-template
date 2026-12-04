<?php
/**
 * Cache purge coordinator for WPE AI Chatbot.
 *
 * Manages full-site cache invalidation when settings or configuration changes.
 * Deduplicates purge requests within a single PHP request and integrates with
 * multiple cache backends (WP Engine Varnish, NitroPack).
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class CachePurge
 *
 * Coordinates cache purge operations across multiple backends and ensures
 * purges only happen once per request when multiple triggers fire.
 */
class CachePurge {

	/**
	 * Whether a purge has been scheduled for this request.
	 *
	 * @var bool
	 */
	private static bool $purge_scheduled = false;

	/**
	 * Whether the shutdown hook has been registered.
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * Schedules a cache purge to run at the end of the request.
	 *
	 * Multiple calls within the same request result in a single purge.
	 * The purge runs on shutdown, after all DB writes have completed.
	 *
	 * @since 0.15.0
	 * @return void
	 */
	public static function schedule(): void {
		if ( self::$purge_scheduled ) {
			return;
		}

		self::$purge_scheduled = true;

		if ( ! self::$shutdown_registered ) {
			add_action( 'shutdown', array( __CLASS__, 'execute' ), 10, 0 );
			self::$shutdown_registered = true;
		}
	}

	/**
	 * Executes the scheduled purge across all active cache backends.
	 *
	 * Runs on shutdown. Failures are logged but never fatal to the request.
	 * Hosts can disable automatic purges via the wpe_ai_chatbot_auto_purge filter.
	 *
	 * @since 0.15.0
	 * @return void
	 */
	public static function execute(): void {
		if ( ! self::$purge_scheduled ) {
			return;
		}

		/**
		 * Filters whether automatic cache purges should run.
		 *
		 * Hosts managing cache invalidation externally can return false to
		 * disable the plugin's automatic purge. Opting out transfers
		 * responsibility for freshness to the host.
		 *
		 * @since 0.15.0
		 * @param bool $enabled Whether automatic purges are enabled.
		 */
		$enabled = apply_filters( 'wpe_ai_chatbot_auto_purge', true );
		if ( ! $enabled ) {
			return;
		}

		self::purge_wpengine_varnish();
		self::purge_nitropack();
	}

	/**
	 * Determines whether settings changes affect rendered output or eligibility.
	 *
	 * Returns true if any field that affects the widget's appearance, behavior,
	 * or page-level visibility has changed between $existing and $effective.
	 * Skips purge when only internal fields (e.g. agent sync state) changed.
	 *
	 * @since 0.15.0
	 * @param array<string,mixed> $effective The persisted settings with defaults.
	 * @param array<string,mixed> $existing  Settings with defaults prior to this save.
	 * @return bool
	 */
	public static function requires_purge( array $effective, array $existing ): bool {
		// Fields that affect rendered HTML, widget appearance, or page-level eligibility.
		$render_affecting_keys = array(
			'chatbot_enabled',
			'audience_logged_in',
			'audience_anonymous',
			'welcome_message_logged_in',
			'welcome_message_anonymous',
			'composer_placeholder',
			'suggested_prompts',
			'suggested_prompts_enabled',
			'custom_css',
			'branding',
			'branding_light',
			'branding_dark',
			'theme',
			'proactive_triggers',
			'default_layout',
			'visibility_mode',
			'visibility_rules',
			'privacy_banner_enabled',
			'privacy_policy_url',
			'privacy_banner_message',
			'privacy_policy_label',
			'fab_label',
			'session_policy',
		);

		foreach ( $render_affecting_keys as $key ) {
			if ( ( $effective[ $key ] ?? null ) !== ( $existing[ $key ] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Purges WP Engine's Varnish full-site cache.
	 *
	 * No-op off WP Engine or when the MU-plugin is missing. Failures are
	 * logged but never fatal.
	 *
	 * @since 0.15.0
	 * @return void
	 */
	private static function purge_wpengine_varnish(): void {
		if ( ! class_exists( 'WpeCommon' ) || ! method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) {
			return;
		}

		try {
			call_user_func( array( 'WpeCommon', 'purge_varnish_cache' ) );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( '[wpe-ai-chatbot] WP Engine Varnish purge failed: %s', $e->getMessage() ) );
		}
	}

	/**
	 * Purges NitroPack's page cache.
	 *
	 * No-op when NitroPack is not active or connected. Uses the plugin-level
	 * nitropack_sdk_purge() helper rather than the SDK instance directly: the
	 * helper also fires NitroPack's hosting-integration hooks, which a direct
	 * $nitro->clearPageCache() call bypasses. PAGECACHE_ONLY keeps the purge
	 * page-cache scoped, so the WP Engine Varnish purge above still carries
	 * full-site invalidation. Failures are logged but never fatal.
	 *
	 * @since 0.15.0
	 * @return void
	 */
	private static function purge_nitropack(): void {
		if ( ! function_exists( 'nitropack_sdk_purge' ) ) {
			return;
		}

		try {
			// PurgeType is absent when only the helper is shimmed; 0x4 is PAGECACHE_ONLY.
			$purge_type = class_exists( '\NitroPack\SDK\PurgeType' )
				? \NitroPack\SDK\PurgeType::PAGECACHE_ONLY
				: 0x4;

			nitropack_sdk_purge( null, null, 'wpe-ai-chatbot settings', $purge_type );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( '[wpe-ai-chatbot] NitroPack purge failed: %s', $e->getMessage() ) );
		}
	}

	/**
	 * Returns whether a purge has been scheduled for this request.
	 *
	 * Used by tests to verify scheduling behavior.
	 *
	 * @since 0.15.0
	 * @return bool
	 */
	public static function is_scheduled(): bool {
		return self::$purge_scheduled;
	}

	/**
	 * Resets the scheduled state.
	 *
	 * Test-only method to reset static state between test cases.
	 *
	 * @since 0.15.0
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$purge_scheduled     = false;
		self::$shutdown_registered = false;
	}
}
