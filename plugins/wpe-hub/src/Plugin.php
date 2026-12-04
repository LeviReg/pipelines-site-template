<?php
/**
 * Main plugin class for Power.
 *
 * @package WPE\AI\Power
 */

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Class Plugin
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Admin settings page controller.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Site Health diagnostics controller.
	 *
	 * @var SiteHealth
	 */
	private $site_health;

	/**
	 * Power Abilities API registrations.
	 *
	 * @var Abilities
	 */
	private $abilities;

	/**
	 * Returns the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$core = \WPE\AI\Auth\Core::instance();

		$this->settings    = new Settings( $core->register(), $core->client(), $core->token() );
		$this->site_health = new SiteHealth();
		$this->abilities   = new Abilities();

		// Register the Overview menu on init — translating menu titles earlier
		// (this runs at plugins_loaded) triggers WP 6.7's "textdomain loaded too
		// early" notice.
		add_action( 'init', array( $this, 'register_menu' ) );

		$this->init_hooks();
	}

	/**
	 * Register the Overview page with the shared Power menu. Hooked to `init` so
	 * translation of the menu titles happens after textdomains are ready.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		\Power_Base::boot(
			array(
				'slug'       => \Power_Base::HUB_SLUG,
				'page_slug'  => \Power_Base::MENU_SLUG,
				'page_title' => __( 'Overview', 'power' ),
				'menu_title' => __( 'Overview', 'power' ),
				'callback'   => array( $this->settings, 'render_settings' ),
				'priority'   => 1,
				'capability' => self::required_capability(),
			)
		);
	}

	/**
	 * Capability required to reach the Hub Overview page and its REST routes.
	 *
	 * @since 0.23.0
	 *
	 * @return string WordPress capability.
	 */
	public static function required_capability(): string {
		$default = Settings::REQUIRED_CAPABILITY;

		/**
		 * Filters the capability required to access the Hub Overview page and its REST routes.
		 *
		 * @since 0.23.0
		 *
		 * @param string $capability WordPress capability. Default 'manage_options'.
		 */
		$capability = sanitize_key( apply_filters( 'wpe/ai/hub/capability', $default ) );

		return '' !== $capability ? $capability : $default;
	}

	/**
	 * Register plugin hooks.
	 *
	 * @return void
	 */
	private function init_hooks(): void {
		$this->settings->init_hooks();
		$this->site_health->init_hooks();
		$this->abilities->init_hooks();
		add_action( 'rest_api_init', array( Rest\Routes::class, 'register' ) );
	}

	/**
	 * Activation routine.
	 *
	 * @return void
	 */
	public static function activate(): void {
		if ( ! extension_loaded( 'openssl' ) ) {
			deactivate_plugins( plugin_basename( POWER_HUB_PLUGIN_DIR . 'wpe-hub.php' ) );
			wp_die(
				esc_html__( 'WP Engine AI requires the OpenSSL PHP extension. Please enable it and try again.', 'power' ),
				esc_html__( 'Plugin Activation Error', 'power' ),
				array( 'back_link' => true )
			);
		}

		self::ensure_auth_core_loaded();

		\WPE\AI\Auth\Core::activate();

		if ( function_exists( 'wpe_auth_lifecycle_enqueue_install' ) ) {
			// Earlier releases reported as wpe-hub and power; passing them keeps a
			// site that already reported from being counted again.
			wpe_auth_lifecycle_enqueue_install( 'wpe-ai-hub', POWER_HUB_VERSION, array( 'wpe-hub', 'power' ) );
		}

		self::signal_plugin_status_on_shutdown( 'active' );
		self::mark_abilities_dirty();
	}

	/**
	 * Signal deactivation without deleting shared credentials or connections.
	 *
	 * @since 0.16.2
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		self::ensure_auth_core_loaded();

		self::signal_plugin_status_on_shutdown( 'inactive' );
		self::mark_abilities_dirty();
	}

	/**
	 * Load the highest registered auth library copy if none has loaded yet.
	 *
	 * On the request that activates Hub, plugins_loaded has already fired
	 * without Hub registered, so auth.php (and the wpe_auth_* helpers) may not
	 * be loaded. The check must not autoload: Composer's PSR-4 map resolves
	 * \WPE\AI\Auth\Core on demand, which would skip the loader and leave the
	 * helpers undefined, silently dropping the plugin_installed event.
	 *
	 * @since 0.25.0
	 *
	 * @return void
	 */
	private static function ensure_auth_core_loaded(): void {
		if ( ! class_exists( '\WPE\AI\Auth\Core', false ) && function_exists( 'wpe_auth_core_load_highest' ) ) {
			wpe_auth_core_load_highest();
		}
	}

	/**
	 * Send the lifecycle heartbeat at shutdown. Core fires the activate and
	 * deactivate hooks before it writes active_plugins, so a heartbeat sent
	 * from inside them would report the old plugin list in site_info.
	 *
	 * @param string $status Plugin status.
	 * @return void
	 */
	private static function signal_plugin_status_on_shutdown( string $status ): void {
		add_action(
			'shutdown',
			static function () use ( $status ): void {
				self::signal_plugin_status( $status );
			}
		);
	}

	/**
	 * Send a signed plugin lifecycle heartbeat when the site is connected.
	 *
	 * @param string $status Plugin status.
	 * @return void
	 */
	private static function signal_plugin_status( string $status ): void {
		$is_connected = function_exists( 'wpe_auth_is_connected' )
			? wpe_auth_is_connected()
			: (bool) get_option( 'wpe_auth_registered', false )
				&& '' !== (string) get_option( 'wpe_auth_client_id', '' );
		if ( ! $is_connected ) {
			return;
		}

		if ( function_exists( 'wpe_auth_send_heartbeat' ) ) {
			$result = wpe_auth_send_heartbeat( array( 'plugin_status' => $status ) );
		} else {
			if ( ! self::auth_core_has_heartbeat() ) {
				return;
			}
			$result = \WPE\AI\Auth\Core::instance()->heartbeat()->send( array( 'plugin_status' => $status ) );
		}

		if ( is_wp_error( $result ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Best-effort lifecycle signal diagnostic.
			error_log( '[wpe-ai-hub] lifecycle heartbeat failed: ' . $result->get_error_code() );
		}
	}

	/**
	 * Mark the ability catalog dirty, including during early activation timing.
	 *
	 * @return void
	 */
	private static function mark_abilities_dirty(): void {
		if ( function_exists( 'wpe_auth_mark_abilities_dirty' ) ) {
			wpe_auth_mark_abilities_dirty();
			return;
		}

		if ( self::auth_core_has_heartbeat() ) {
			\WPE\AI\Auth\Core::instance()->heartbeat()->mark_abilities_dirty();
		}
	}

	/**
	 * Whether the loaded auth library provides `Core::heartbeat()` (1.8.0+).
	 *
	 * On the request that activates Hub, `plugins_loaded` has already run
	 * without Hub's bundled auth library registered, so an older copy from
	 * another active plugin (WP Engine AI Toolkit, say) may own
	 * `WPE\AI\Auth\Core`. A loaded class cannot be swapped, so callers skip
	 * the heartbeat work instead of fataling; the next request loads the
	 * highest copy. The winning `auth.php` defines `WPE_AUTH_CORE_VERSION`
	 * alongside the Core it loads.
	 *
	 * @return bool
	 */
	private static function auth_core_has_heartbeat(): bool {
		return defined( 'WPE_AUTH_CORE_VERSION' )
			&& version_compare( (string) constant( 'WPE_AUTH_CORE_VERSION' ), '1.8.0', '>=' );
	}

	/**
	 * Returns the Settings sub-component.
	 *
	 * @return Settings
	 */
	public function settings() {
		return $this->settings;
	}
}
