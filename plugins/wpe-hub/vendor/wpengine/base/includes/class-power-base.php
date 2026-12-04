<?php
/**
 * Power Base public API.
 *
 * @package PowerBase
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

/**
 * Class Power_Base
 */
class Power_Base {

	/**
	 * Gate state: requirements satisfied.
	 *
	 * @var string
	 */
	const GATE_OK = 'ok';

	/**
	 * Gate state: power is not installed.
	 *
	 * @var string
	 */
	const GATE_HUB_MISSING = 'hub_missing';

	/**
	 * Gate state: power is installed but not activated.
	 *
	 * @var string
	 */
	const GATE_HUB_INACTIVE = 'hub_inactive';

	/**
	 * Gate state: power is active but older than the extension requires.
	 *
	 * @var string
	 */
	const GATE_HUB_OUTDATED = 'hub_outdated';

	/**
	 * Gate state: hub is present but the site is not connected.
	 *
	 * @var string
	 */
	const GATE_NOT_CONNECTED = 'not_connected';

	/**
	 * Parent admin menu slug shared by all Power pages.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'power-overview';

	/**
	 * Power plugin directory slug.
	 *
	 * @var string
	 */
	const HUB_SLUG = 'wpe-hub';

	/**
	 * Power hub plugin basename.
	 *
	 * @var string
	 */
	const HUB_BASENAME = 'wpe-hub/wpe-hub.php';

	/**
	 * Admin menu position.
	 *
	 * @var float
	 */
	const MENU_POSITION = 80.742;

	/**
	 * Capability required for Power admin pages.
	 *
	 * @var string
	 */
	const REQUIRED_CAPABILITY = 'manage_options';

	/**
	 * Whether library hooks have been registered.
	 *
	 * @var bool
	 */
	private static $initialized = false;

	/**
	 * Boot an Power extension plugin.
	 *
	 * @param array<string, mixed> $config Extension registration config.
	 * @return void
	 */
	public static function boot( array $config ): void {
		$normalized = self::normalize_extension_config( $config );
		if ( null === $normalized ) {
			return;
		}

		Power_Base_Menu::register( $normalized );
	}

	/**
	 * Register a placeholder "gated" menu entry for an extension whose runtime is
	 * not loaded because Power is not available.
	 *
	 * The real page callback needs the (hub-provided) runtime, so extensions must
	 * not construct it when Power is absent. Instead they call this with just their
	 * menu metadata: the base registers the entry with a no-op callback, and the
	 * gate wrapper renders the "Install WP Engine AI" splash in its place (the no-op is
	 * never invoked while gated).
	 *
	 * @param array<string, mixed> $config Menu metadata (slug, page_slug, page_title, menu_title, priority, min_power_version).
	 * @return void
	 */
	public static function register_gate_menu( array $config ): void {
		$config['callback'] = '__return_null';
		self::boot( $config );
	}

	/**
	 * Initialise shared hooks once.
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}

		self::$initialized = true;

		add_action( 'admin_menu', array( Power_Base_Menu::class, 'register_menus' ), 9 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_admin_menu_styles' ) );
		add_action( 'admin_notices', array( Power_Base_Migrator::class, 'render_notice' ) );
		Power_Base_Installer::init_hooks();
	}

	/**
	 * Enqueue the admin-menu icon states whenever the Power menu is on screen.
	 *
	 * Gated on the menu itself rather than on the hub: an extension installed
	 * without Power still registers the parent menu (behind the install gate), and
	 * its icon needs the same treatment as everyone else's.
	 *
	 * @return void
	 */
	public static function enqueue_admin_menu_styles(): void {
		if ( ! Power_Base_Menu::is_parent_registered() ) {
			return;
		}

		$css_path = POWER_BASE_DIR . 'assets/css/power-admin-menu.css';
		if ( ! is_readable( $css_path ) ) {
			return;
		}

		$css = file_get_contents( $css_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local stylesheet shipped with the library.
		if ( false === $css || '' === $css ) {
			return;
		}

		// Printed inline against core's own admin menu stylesheet rather than
		// served from POWER_BASE_URL. The library is mirrored into each plugin's
		// vendor/ directory, and plugins_url() cannot resolve that path when the
		// plugin is symlinked into wp-content for local development — the request
		// 404s and the rules silently never apply. Attaching to 'admin-menu' also
		// puts these overrides immediately after the core rules they extend.
		wp_add_inline_style( 'admin-menu', $css );
	}

	/**
	 * Return the translated Power brand label.
	 *
	 * @return string
	 */
	public static function brand_name(): string {
		return __( 'WP Engine AI', 'power-base' );
	}

	/**
	 * Whether this build uses the PIS splash/install flow.
	 *
	 * @return bool
	 */
	public static function is_pis_build(): bool {
		return defined( 'POWER_PIS_BUILD' ) && POWER_PIS_BUILD;
	}

	/**
	 * Whether power is installed and active.
	 *
	 * @return bool
	 */
	public static function is_hub_active(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( self::HUB_BASENAME );
	}

	/**
	 * Whether the Power hub plugin is present on disk (installed), regardless of
	 * whether it is active.
	 *
	 * @return bool
	 */
	public static function is_hub_installed(): bool {
		return file_exists( WP_PLUGIN_DIR . '/' . self::HUB_BASENAME );
	}

	/**
	 * Whether Power (the hub) is available to satellite extensions.
	 *
	 * This is the single check an extension uses to decide whether to load its
	 * runtime: Power ships the shared runtime (the agents library, auth, gateway
	 * wiring) that satellites depend on, so when it is not active the extension
	 * must load nothing but its gated menu placeholder.
	 *
	 * Pass a minimum hub version when the extension needs APIs that landed after
	 * a given release (for example Coworker needing the `power/*` catalog).
	 * Omitting it keeps the historical "hub is active" check, so chatbot,
	 * connector, and labs are unchanged.
	 *
	 * @param string $min_power_version Minimum hub version, or empty for none.
	 * @return bool
	 */
	public static function is_power_available( string $min_power_version = '' ): bool {
		if ( ! self::is_hub_active() ) {
			return false;
		}

		return self::hub_meets_min_version( $min_power_version );
	}

	/**
	 * Installed hub plugin version.
	 *
	 * Prefers the version of the loaded hub (`POWER_HUB_VERSION`) when it is
	 * already active; otherwise reads the plugin header on disk.
	 *
	 * @return string Semver string, or empty when the hub is missing.
	 */
	public static function hub_version(): string {
		if ( defined( 'POWER_HUB_VERSION' ) && is_string( POWER_HUB_VERSION ) && '' !== POWER_HUB_VERSION ) {
			return POWER_HUB_VERSION;
		}

		return self::hub_header_version();
	}

	/**
	 * Whether the installed hub meets a minimum version.
	 *
	 * An empty minimum is always satisfied. An unreadable hub version fails
	 * closed so an extension that declared a requirement does not boot against
	 * an unknown hub.
	 *
	 * @param string $min_power_version Minimum hub version, or empty for none.
	 * @return bool
	 */
	public static function hub_meets_min_version( string $min_power_version ): bool {
		$min = self::sanitize_min_power_version( $min_power_version );
		if ( '' === $min ) {
			return true;
		}

		$current = self::hub_version();
		if ( '' === $current ) {
			return false;
		}

		return version_compare( $current, $min, '>=' );
	}

	/**
	 * Restrict a version string to a conservative semver shape.
	 *
	 * @param string $version Raw version from config or a request.
	 * @return string Sanitized version, or empty when invalid.
	 */
	public static function sanitize_min_power_version( string $version ): string {
		$version = trim( $version );
		if ( '' === $version ) {
			return '';
		}

		if ( 1 !== preg_match( '/^\d+(?:\.\d+)*(?:[+-][0-9A-Za-z\.-]+)?$/', $version ) ) {
			return '';
		}

		return $version;
	}

	/**
	 * Version header of the hub plugin file on disk.
	 *
	 * @return string
	 */
	private static function hub_header_version(): string {
		$file = WP_PLUGIN_DIR . '/' . self::HUB_BASENAME;
		if ( ! is_readable( $file ) || ! function_exists( 'get_file_data' ) ) {
			return '';
		}

		$data = get_file_data( $file, array( 'Version' => 'Version' ) );

		return isset( $data['Version'] ) ? (string) $data['Version'] : '';
	}

	/**
	 * Whether the gateway HTTP allowlist filters have been registered.
	 *
	 * @var bool
	 */
	private static $gateway_http_allowlist_registered = false;

	/**
	 * Whether the site is registered with Power.
	 *
	 * @return bool
	 */
	public static function is_hub_connected(): bool {
		// The auth library's check also recovers a flag a stale object cache hides.
		if ( function_exists( 'wpe_auth_is_connected' ) ) {
			return (bool) wpe_auth_is_connected();
		}

		$registered = (bool) get_option( 'wpe_auth_registered', false );
		$client_id  = (string) get_option( 'wpe_auth_client_id', '' );

		return $registered && '' !== $client_id;
	}

	/**
	 * Define POWER_AI_GATEWAY_URL from hub auth when the hub is connected.
	 *
	 * Extension plugins call this before gateway requests so the constant exists
	 * even when their plugins_loaded hook ran before auth helpers finished booting.
	 *
	 * @return bool True when POWER_AI_GATEWAY_URL is defined and non-empty.
	 */
	public static function ensure_ai_gateway_url(): bool {
		if ( ! defined( 'POWER_AI_GATEWAY_URL' ) ) {
			if ( ! self::is_hub_connected() || ! class_exists( 'WpeAuthCore' ) ) {
				return false;
			}

			define( 'POWER_AI_GATEWAY_URL', \WpeAuthCore::gateway_url() );
		}

		if ( ! is_string( POWER_AI_GATEWAY_URL ) || '' === POWER_AI_GATEWAY_URL ) {
			return false;
		}

		self::register_ai_gateway_http_allowlist();

		return true;
	}

	/**
	 * Allow wp_remote_* requests to the configured AI gateway host (and port).
	 *
	 * WordPress blocks HTTP calls to hosts it considers external unless they pass
	 * http_request_host_is_external. Local Docker stacks use hostnames like
	 * ai-api that must be allowlisted once POWER_AI_GATEWAY_URL is known.
	 *
	 * @return void
	 */
	public static function register_ai_gateway_http_allowlist(): void {
		if ( self::$gateway_http_allowlist_registered ) {
			return;
		}

		if ( ! defined( 'POWER_AI_GATEWAY_URL' ) || ! is_string( POWER_AI_GATEWAY_URL ) || '' === POWER_AI_GATEWAY_URL ) {
			return;
		}

		$parts = wp_parse_url( POWER_AI_GATEWAY_URL );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return;
		}

		self::$gateway_http_allowlist_registered = true;

		$gateway_port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;

		add_filter(
			'http_request_host_is_external',
			array( self::class, 'filter_ai_gateway_host_is_external' ),
			10,
			2
		);

		if ( $gateway_port > 0 ) {
			add_filter(
				'http_allowed_safe_ports',
				array( self::class, 'filter_ai_gateway_allowed_safe_ports' )
			);
		}
	}

	/**
	 * Allow HTTP requests to the configured AI gateway host.
	 *
	 * @param bool   $is_external Whether WordPress treats the host as external.
	 * @param string $host        Request host.
	 * @return bool
	 */
	public static function filter_ai_gateway_host_is_external( $is_external, $host ): bool {
		if ( ! defined( 'POWER_AI_GATEWAY_URL' ) || ! is_string( POWER_AI_GATEWAY_URL ) || '' === POWER_AI_GATEWAY_URL ) {
			return (bool) $is_external;
		}

		$parts = wp_parse_url( POWER_AI_GATEWAY_URL );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return (bool) $is_external;
		}

		if ( strtolower( (string) $host ) === strtolower( (string) $parts['host'] ) ) {
			return true;
		}

		return (bool) $is_external;
	}

	/**
	 * Allow HTTP requests to the configured AI gateway port.
	 *
	 * @param array<int>|mixed $ports Allowed safe ports.
	 * @return array<int>
	 */
	public static function filter_ai_gateway_allowed_safe_ports( $ports ): array {
		if ( ! is_array( $ports ) ) {
			$ports = array();
		}

		if ( ! defined( 'POWER_AI_GATEWAY_URL' ) || ! is_string( POWER_AI_GATEWAY_URL ) || '' === POWER_AI_GATEWAY_URL ) {
			return $ports;
		}

		$parts = wp_parse_url( POWER_AI_GATEWAY_URL );
		if ( ! is_array( $parts ) ) {
			return $ports;
		}

		$gateway_port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( $gateway_port <= 0 || in_array( $gateway_port, $ports, true ) ) {
			return $ports;
		}

		$ports[] = $gateway_port;

		return $ports;
	}

	/**
	 * Resets gateway allowlist registration state (tests only).
	 *
	 * @return void
	 */
	public static function reset_ai_gateway_http_allowlist_for_tests(): void {
		self::$gateway_http_allowlist_registered = false;
	}

	/**
	 * URL to the Overview connect page.
	 *
	 * @return string
	 */
	public static function overview_url(): string {
		return admin_url( 'admin.php?page=' . self::MENU_SLUG );
	}

	/**
	 * Resolve the current gate state for an extension page.
	 *
	 * @param string $extension_slug    Extension plugin slug.
	 * @param string $min_power_version Minimum hub version, or empty for none.
	 * @return string One of the GATE_* constants.
	 */
	public static function gate_state( string $extension_slug = '', string $min_power_version = '' ): string {
		if ( self::HUB_SLUG === $extension_slug ) {
			return self::GATE_OK;
		}

		// A missing/inactive hub is gated on every build: without Power active the
		// extension has no runtime, so the install/activate splash must show even
		// in dev/org builds (not just PIS installs). Distinguish "not installed"
		// (offer Install) from "installed but off" (offer Activate).
		if ( ! self::is_hub_installed() ) {
			return self::GATE_HUB_MISSING;
		}

		if ( ! self::is_hub_active() ) {
			return self::GATE_HUB_INACTIVE;
		}

		if ( ! self::hub_meets_min_version( $min_power_version ) ) {
			return self::GATE_HUB_OUTDATED;
		}

		// The "connect" splash is a PIS-install concern only.
		if ( ! self::is_pis_build() ) {
			return self::GATE_OK;
		}

		if ( ! self::is_hub_connected() ) {
			return self::GATE_NOT_CONNECTED;
		}

		return self::GATE_OK;
	}

	/**
	 * Whether an extension admin page should be gated.
	 *
	 * @param string $extension_slug    Extension plugin slug.
	 * @param string $min_power_version Minimum hub version, or empty for none.
	 * @return bool
	 */
	public static function should_gate( string $extension_slug, string $min_power_version = '' ): bool {
		return self::GATE_OK !== self::gate_state( $extension_slug, $min_power_version );
	}

	/**
	 * Normalise and wrap an extension registration config.
	 *
	 * @param array<string, mixed> $config Raw config from the caller.
	 * @return array<string, mixed>|null
	 */
	private static function normalize_extension_config( array $config ): ?array {
		$slug = isset( $config['slug'] ) ? sanitize_key( (string) $config['slug'] ) : '';
		if ( '' === $slug ) {
			return null;
		}

		$callback = $config['callback'] ?? null;
		if ( ! is_callable( $callback ) ) {
			return null;
		}

		$page_slug = isset( $config['page_slug'] ) ? sanitize_key( (string) $config['page_slug'] ) : self::MENU_SLUG;

		$min_power_version = '';
		if ( isset( $config['min_power_version'] ) ) {
			$min_power_version = self::sanitize_min_power_version( (string) $config['min_power_version'] );
		}

		return array(
			'slug'              => $slug,
			'page_slug'         => $page_slug,
			'page_title'        => (string) ( $config['page_title'] ?? '' ),
			'menu_title'        => (string) ( $config['menu_title'] ?? '' ),
			'capability'        => (string) ( $config['capability'] ?? self::REQUIRED_CAPABILITY ),
			'priority'          => isset( $config['priority'] ) ? (int) $config['priority'] : 10,
			'min_power_version' => $min_power_version,
			'callback'          => self::wrap_callback( $callback, $slug, (string) ( $config['menu_title'] ?? '' ), $min_power_version ),
		);
	}

	/**
	 * Wrap an extension page callback with the hub gate splash.
	 *
	 * @param callable $callback          Original page callback.
	 * @param string   $extension_slug    Extension plugin slug.
	 * @param string   $menu_title        Extension menu label for the splash.
	 * @param string   $min_power_version Minimum hub version, or empty for none.
	 * @return callable
	 */
	private static function wrap_callback( callable $callback, string $extension_slug, string $menu_title, string $min_power_version ): callable {
		return static function () use ( $callback, $extension_slug, $menu_title, $min_power_version ): void {
			if ( self::should_gate( $extension_slug, $min_power_version ) ) {
				Power_Base_Gate::render(
					array(
						'slug'              => $extension_slug,
						'menu_title'        => $menu_title,
						'min_power_version' => $min_power_version,
					)
				);
				return;
			}

			call_user_func( $callback );
		};
	}
}
