<?php
/**
 * Admin page controller for WPE AI Chatbot.
 *
 * Registers the settings menu and mounts the React settings app.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use Power_Base;
use WpeAuthCore;

defined( 'ABSPATH' ) || exit;

/**
 * Class Admin
 *
 * Manages the WordPress admin settings page for the WPE AI Chatbot plugin.
 */
class Admin {

	/**
	 * Default capability required to access the settings page.
	 *
	 * Checks use Plugin::required_capability(), which applies the
	 * `wpe/ai/chatbot/capability` filter on top of this default.
	 *
	 * @var string
	 */
	const REQUIRED_CAPABILITY = 'manage_options';

	/**
	 * Admin menu slug.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'power-chatbot';

	/**
	 * Admin menu slug for the Settings tab (hidden route; same React app).
	 *
	 * @var string
	 */
	const SETTINGS_MENU_SLUG = 'power-chatbot-settings';

	/**
	 * Admin menu slug for the Personality tab (hidden route; same React app).
	 *
	 * @var string
	 */
	const PERSONALITY_MENU_SLUG = 'power-chatbot-personality';

	/**
	 * Retired settings tab slug — redirect to SETTINGS_MENU_SLUG.
	 *
	 * @var string
	 */
	const LEGACY_SETTINGS_MENU_SLUG = 'wpe-ai-chatbot-settings';

	/**
	 * User-meta key storing the provision error code dismissed by the user.
	 *
	 * @var string
	 */
	const PROVISION_NOTICE_DISMISSED_META = 'wpe_ai_chatbot_provision_notice_dismissed';

	/**
	 * Page-load provisioning.
	 *
	 * @var ProvisionRoutine
	 */
	private ProvisionRoutine $provision_routine;

	/**
	 * Cached result of is_connected() to avoid redundant token refreshes per request.
	 *
	 * @var bool|null
	 */
	private ?bool $is_connected_cache = null;

	/**
	 * Constructor. Registers WordPress admin hooks.
	 *
	 * @since 0.1.0
	 * @param ProvisionRoutine|null $provision_routine Page-load provisioning. Defaults to one on the shared agent graph.
	 */
	public function __construct( ?ProvisionRoutine $provision_routine = null ) {
		$this->provision_routine = $provision_routine ?? new ProvisionRoutine();
		add_action( 'admin_menu', array( $this, 'register_settings_page_route' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'redirect_legacy_settings_page_slug' ), 0 );
		add_action( 'admin_init', array( $this, 'remove_notice_url_params' ), 1 );
		add_action( 'admin_init', array( $this, 'refresh_registration_state' ), 2 );
		add_action( 'admin_init', array( $this, 'maybe_provision_default_agent' ) );
		add_filter( 'power_coworker_popout_excluded_pages', array( $this, 'exclude_from_agent_popout' ) );
		add_action( 'admin_notices', array( $this, 'suppress_empty_notices' ), 1 );
		add_filter( 'admin_body_class', array( $this, 'add_admin_body_class' ) );
	}

	/**
	 * Refresh registration state before Chatbot consumes connection state.
	 *
	 * @return void
	 */
	public function refresh_registration_state(): void {
		if ( ! self::is_plugin_page() || ! function_exists( 'wpe_auth_refresh_registration' ) ) {
			return;
		}

		wpe_auth_refresh_registration();
	}

	/**
	 * Append a stable body class on chatbot admin screens.
	 *
	 * Screen-specific classes WordPress generates vary with menu registration
	 * (standalone vs hub submenu) and translated parent titles. Admin-shell CSS
	 * needs one selector that holds in every case.
	 *
	 * @param string $classes Space-separated admin body classes.
	 * @return string Body classes with the chatbot class appended on our screens.
	 */
	public function add_admin_body_class( string $classes ): string {
		if ( ! self::is_plugin_page() ) {
			return $classes;
		}

		return trim( $classes . ' power-chatbot-admin-page' );
	}

	/**
	 * Adds the chatbot admin page to the list of pages where the agent pop-out
	 * launcher is suppressed.
	 *
	 * @param array<int, string> $pages Page slugs that already suppress the launcher.
	 * @return array<int, string>
	 */
	public function exclude_from_agent_popout( array $pages ): array {
		foreach ( self::admin_page_slugs() as $slug ) {
			$pages[] = $slug;
		}
		return array_values( array_unique( $pages ) );
	}

	/**
	 * All admin page slugs that mount the Chatbot React app.
	 *
	 * @return string[]
	 */
	public static function admin_page_slugs(): array {
		return array( self::MENU_SLUG, self::PERSONALITY_MENU_SLUG, self::SETTINGS_MENU_SLUG );
	}

	/**
	 * Register a hidden admin route for the Settings tab URL.
	 *
	 * @return void
	 */
	public function register_settings_page_route(): void {
		$settings_hook = add_submenu_page(
			null,
			__( 'Chatbot Settings', 'wpe-ai-chatbot' ),
			'',
			Plugin::required_capability(),
			self::SETTINGS_MENU_SLUG,
			array( $this, 'render_page' )
		);

		if ( false !== $settings_hook ) {
			add_action( 'load-' . $settings_hook, array( $this, 'prepare_settings_page' ) );
		}

		$personality_hook = add_submenu_page(
			null,
			__( 'Chatbot Personality', 'wpe-ai-chatbot' ),
			'',
			Plugin::required_capability(),
			self::PERSONALITY_MENU_SLUG,
			array( $this, 'render_page' )
		);

		if ( false !== $personality_hook ) {
			add_action( 'load-' . $personality_hook, array( $this, 'prepare_personality_page' ) );
		}
	}

	/**
	 * Seed the admin page title for the hidden Settings route.
	 *
	 * Hidden pages (parent_slug=null) are not in $menu, so get_admin_page_title()
	 * returns null and admin-header.php's strip_tags( $title ) triggers a PHP
	 * 8.1+ deprecation.
	 *
	 * @return void
	 */
	public function prepare_settings_page(): void {
		if ( ! current_user_can( Plugin::required_capability() ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'wpe-ai-chatbot' ) );
		}

		global $title;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional: seeding $title for admin-header.php on a hidden page.
		$title = __( 'Chatbot Settings', 'wpe-ai-chatbot' );
	}

	/**
	 * Seed the admin page title for the hidden Personality route.
	 *
	 * @return void
	 */
	public function prepare_personality_page(): void {
		if ( ! current_user_can( Plugin::required_capability() ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'wpe-ai-chatbot' ) );
		}

		global $title;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional: seeding $title for admin-header.php on a hidden page.
		$title = __( 'Chatbot Personality', 'wpe-ai-chatbot' );
	}

	/**
	 * Redirect the retired settings slug to the Power-prefixed route.
	 *
	 * @return void
	 */
	public function redirect_legacy_settings_page_slug(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect guard.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::LEGACY_SETTINGS_MENU_SLUG !== $page ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SETTINGS_MENU_SLUG ) );
		exit;
	}

	/**
	 * Whether an admin hook suffix (or screen id) identifies the Chatbot page.
	 *
	 * WordPress derives a submenu's hook suffix from the *translated* parent menu
	 * title — `get_plugin_page_hookname()` builds
	 * `sanitize_title( $admin_page_hooks[ $parent ] ) . '_page_' . $slug`, and the
	 * hub registers its parent with `Power_Base::brand_name()`, i.e.
	 * `__( 'WP Engine AI', 'power-base' )`. Hard-coding `power_page_…` therefore matched
	 * only on English installs; everywhere else assets never enqueued and the page
	 * rendered blank. The prefix also changes with how the page is registered
	 * (`toplevel_page_…` when standalone).
	 *
	 * Match on the suffix instead, which is stable across both. The menu slug is
	 * ours alone, so `*_page_power-chatbot` cannot collide.
	 *
	 * @param string $hook_suffix Admin page hook suffix or screen id.
	 * @return bool True when the suffix belongs to the Chatbot page.
	 */
	private function is_chatbot_screen( string $hook_suffix ): bool {
		foreach ( self::admin_page_slugs() as $slug ) {
			$needle = '_page_' . $slug;
			$offset = strlen( $hook_suffix ) - strlen( $needle );

			// `>= 0`, not `> 0`: a parent menu title that sanitizes to an empty string
			// yields a bare `_page_<slug>` suffix, and rejecting that would reinstate the
			// blank admin page this match exists to prevent. A negative offset would also
			// make strpos() search from the end (ValueError past the string length).
			if ( $offset >= 0 && strpos( $hook_suffix, $needle, $offset ) === $offset ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks whether the current admin page belongs to this plugin.
	 *
	 * @return bool True when viewing a plugin-owned admin page.
	 */
	private static function is_plugin_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection, no state mutation.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return in_array( $page, self::admin_page_slugs(), true );
	}

	/**
	 * Checks if the site is connected to WP Engine.
	 *
	 * @since 0.2.0
	 * @return bool True if connected, false otherwise.
	 */
	private function is_connected(): bool {
		if ( null !== $this->is_connected_cache ) {
			return $this->is_connected_cache;
		}

		$this->is_connected_cache = ProvisionRoutine::is_site_connected();
		return $this->is_connected_cache;
	}

	/**
	 * Enqueues admin CSS and JS on the plugin page only.
	 *
	 * @since 0.1.0
	 * @param string $hook_suffix The current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! $this->is_chatbot_screen( $hook_suffix ) ) {
			return;
		}

		$asset_file = WPE_AI_CHATBOT_PLUGIN_DIR . 'admin/build/admin.asset.php';
		$asset      = is_readable( $asset_file )
			? require_once $asset_file
			: array(
				'dependencies' => array(),
				'version'      => WPE_AI_CHATBOT_VERSION,
			);
		if ( ! is_array( $asset ) ) {
			$asset = array(
				'dependencies' => array(),
				'version'      => WPE_AI_CHATBOT_VERSION,
			);
		}

		$shell_css = WPE_AI_CHATBOT_PLUGIN_DIR . 'admin/css/power-chatbot-admin-shell.css';
		if ( file_exists( $shell_css ) ) {
			wp_enqueue_style(
				'power-chatbot-admin-shell',
				WPE_AI_CHATBOT_PLUGIN_URL . 'admin/css/power-chatbot-admin-shell.css',
				array(),
				WPE_AI_CHATBOT_VERSION
			);
		}

		// Enqueue the admin CSS.
		if ( file_exists( WPE_AI_CHATBOT_PLUGIN_DIR . 'admin/build/admin.css' ) ) {
			wp_enqueue_style(
				'power-chatbot-admin',
				WPE_AI_CHATBOT_PLUGIN_URL . 'admin/build/admin.css',
				array( 'power-chatbot-admin-shell' ),
				(string) $asset['version']
			);
		}

		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		wp_enqueue_script(
			'power-chatbot-admin',
			WPE_AI_CHATBOT_PLUGIN_URL . 'admin/build/admin.js',
			(array) $asset['dependencies'],
			(string) $asset['version'],
			true
		);

		wp_localize_script(
			'power-chatbot-admin',
			'wpeAiChatbotSettings',
			AdminConfig::build_script_settings( $this->should_show_provision_notice() )
		);
	}

	/**
	 * Remove URL parameters that trigger WordPress notices.
	 *
	 * WordPress displays notices based on URL parameters like settings-updated.
	 * This method removes those parameters with a redirect on our settings page.
	 *
	 * @since 0.2.0
	 * @return void
	 */
	public function remove_notice_url_params(): void {
		// Only run on our settings page.
		if ( ! self::is_plugin_page() ) {
			return;
		}

		// Check if there are any notice-triggering parameters.
		$notice_params = array( 'settings-updated', 'updated', 'message', 'error' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only detection.
		if ( ! array_intersect_key( array_flip( $notice_params ), $_GET ) ) {
			return;
		}

		// Redirect to clean URL without notice parameters, preserving the current page slug.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection.
		$current_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : self::MENU_SLUG;
		$clean_url    = add_query_arg( array( 'page' => $current_page ), admin_url( 'admin.php' ) );
		wp_safe_redirect( $clean_url );
		exit;
	}

	/**
	 * Suppress empty WordPress admin notices on our settings page.
	 *
	 * Uses CSS to hide notices with empty paragraphs immediately, preventing any flash.
	 *
	 * @since 0.2.0
	 * @return void
	 */
	public function suppress_empty_notices(): void {
		// Only run on our settings page.
		if ( ! self::is_plugin_page() ) {
			return;
		}

		// Inject inline CSS to hide empty notices immediately - no JavaScript delay.
		?>
		<style type="text/css">
			/* Hide notices that contain only empty paragraphs */
			.notice.is-dismissible:not(:has(p:not(:empty))) {
				display: none !important;
			}
			/* Fallback for browsers without :has() support */
			@supports not (selector(:has(*))) {
				.notice.is-dismissible p:empty {
					display: none;
				}
			}
		</style>
		<?php
	}

	/**
	 * Renders the plugin settings page.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( Plugin::required_capability() ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'wpe-ai-chatbot' ) );
		}

		echo '<div class="power-chatbot-page">';
		echo '<div id="power-chatbot-app"></div>';
		echo '</div>';
	}

	/**
	 * Provisions the default gateway agent when none is stored yet.
	 *
	 * Runs on admin_init, which also fires for admin-ajax.php and admin-post.php,
	 * so it is gated to authorized users on the chatbot settings screen to keep
	 * the gateway side effect out of unprivileged or non-interactive contexts.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function maybe_provision_default_agent(): void {
		if ( ! current_user_can( Plugin::required_capability() ) ) {
			return;
		}

		if ( ! self::is_plugin_page() ) {
			return;
		}

		if ( ! $this->is_connected() ) {
			return;
		}

		if ( AgentProvisioner::in_backoff() ) {
			return;
		}

		$this->provision_routine->run();
	}

	/**
	 * Whether the current user has dismissed the active provision error notice.
	 *
	 * @since 0.1.0
	 * @return bool
	 */
	public function provision_notice_dismissed(): bool {
		$error = get_transient( AgentProvisioner::TRANSIENT_PROVISION_ERROR );
		if ( false === $error ) {
			return true;
		}

		$dismissed = get_user_meta( get_current_user_id(), self::PROVISION_NOTICE_DISMISSED_META, true );

		return $dismissed === $error;
	}

	/**
	 * Whether the provision error notice should render for this request.
	 *
	 * @since 0.1.0
	 * @return bool
	 */
	public function should_show_provision_notice(): bool {
		if ( ! current_user_can( Plugin::required_capability() ) ) {
			return false;
		}

		if ( ! self::is_plugin_page() ) {
			return false;
		}

		// Only show provision errors when connected.
		if ( ! $this->is_connected() ) {
			return false;
		}

		if ( false === get_transient( AgentProvisioner::TRANSIENT_PROVISION_ERROR ) ) {
			return false;
		}

		return ! $this->provision_notice_dismissed();
	}
}
