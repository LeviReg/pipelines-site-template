<?php
/**
 * The "WP Agent" admin page (React mount point).
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Coworker\Rest\Controller;

/**
 * Registers the WP Agent admin page and enqueues its React app, handing the app
 * its REST root, nonce, and bootstrap data.
 *
 * @since 0.1.0
 */
class AdminPage {

	/**
	 * This page's menu slug.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'power-coworker';

	/**
	 * Script/style handle for the app.
	 *
	 * @var string
	 */
	const HANDLE = 'power-coworker-app';

	/**
	 * Style handle for admin-shell overrides (WP chrome outside the React app).
	 *
	 * @var string
	 */
	const ADMIN_HANDLE = 'power-coworker-admin';

	/**
	 * Register the admin menu and asset hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'refresh_registration_state' ), 2 );
		add_filter( 'admin_body_class', array( $this, 'add_admin_body_class' ) );
		add_action( 'in_admin_header', array( $this, 'suppress_admin_notices' ) );
	}

	/**
	 * Refresh registration state before Coworker renders its admin app.
	 *
	 * @return void
	 */
	public function refresh_registration_state(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection; no state mutation from request input.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::MENU_SLUG !== $page || ! function_exists( 'wpe_auth_refresh_registration' ) ) {
			return;
		}

		wpe_auth_refresh_registration();
	}

	/**
	 * Drop admin notices on the Coworker screen.
	 *
	 * Notices above the full-viewport chat layout push it past the fold and
	 * create a double scrollbar. Hooked on `in_admin_header` to run after
	 * notices register and before they print.
	 *
	 * @since 0.12.0
	 *
	 * @return void
	 */
	public function suppress_admin_notices(): void {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || ! $this->is_coworker_screen( (string) $screen->id ) ) {
			return;
		}

		// Network and user-admin screens have `-network`/`-user` suffixes that
		// is_coworker_screen() excludes, so only site notice hooks apply here.
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
	}

	/**
	 * Whether an admin hook suffix or screen id identifies the Coworker page.
	 *
	 * Matches the `_page_<slug>` suffix because the prefix varies by translated
	 * parent menu title or standalone registration.
	 *
	 * @param string $hook_suffix Admin page hook suffix or screen id.
	 *
	 * @return bool
	 */
	private function is_coworker_screen( string $hook_suffix ): bool {
		$needle = '_page_' . self::MENU_SLUG;
		$offset = strlen( $hook_suffix ) - strlen( $needle );

		// `>= 0` (not `> 0`) allows a bare `_page_<slug>` when the parent title sanitizes to empty.
		return $offset >= 0 && strpos( $hook_suffix, $needle, $offset ) === $offset;
	}

	/**
	 * Append a stable body class on the Coworker screen for admin-shell CSS.
	 *
	 * @param string $classes Space-separated admin body classes.
	 *
	 * @return string Body classes with the Coworker class appended on our screen.
	 */
	public function add_admin_body_class( string $classes ): string {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return $classes;
		}

		$screen = get_current_screen();
		if ( null === $screen || ! $this->is_coworker_screen( (string) $screen->id ) ) {
			return $classes;
		}

		return trim( $classes . ' power-coworker-page' );
	}

	/**
	 * Render the page shell and React mount point.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( Plugin::required_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'power-coworker' ) );
		}

		echo '<div id="power-coworker-root"></div>';
	}

	/**
	 * Enqueue the app on its own page only.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! $this->is_coworker_screen( $hook_suffix ) ) {
			return;
		}

		wp_enqueue_style(
			self::ADMIN_HANDLE,
			POWER_COWORKER_PLUGIN_URL . 'admin/css/power-coworker-admin.css',
			array(),
			POWER_COWORKER_VERSION
		);

		if ( Assets::enqueue_app( self::HANDLE, 'app' ) ) {
			Assets::enqueue_abilities_bridge( self::HANDLE . '-abilities' );
			wp_localize_script( self::HANDLE, 'powerCoworker', self::bootstrap_data() );
		}
	}

	/**
	 * The PHP→JS bootstrap payload shared by the app and the popout.
	 *
	 * @return array<string, mixed>
	 */
	public static function bootstrap_data(): array {
		return array(
			'restUrl'               => esc_url_raw( rest_url( Controller::REST_NAMESPACE ) ),
			'nonce'                 => wp_create_nonce( 'wp_rest' ),
			'nonceRefreshUrl'       => esc_url_raw( admin_url( 'admin-ajax.php?action=rest-nonce' ) ),
			'wpAbilitiesUrl'        => esc_url_raw( rest_url( 'wp-abilities/v1/abilities' ) ),
			'adminUrl'              => esc_url_raw( admin_url() ),
			'pageUrl'               => esc_url_raw( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ),
			'siteName'              => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'siteUrl'               => esc_url_raw( home_url() ),
			'userFirstName'         => self::user_first_name(),
			// Opaque session owner id (never the WP user id).
			'currentUserId'         => SessionAccess::current_owner_id(),
			'acfActive'             => class_exists( 'ACF' ),
			'gatewayUrl'            => self::browser_gateway_url(),
			'kbRestUrl'             => esc_url_raw( rest_url( 'wpe-kb/v1' ) ),
			'hubUrl'                => esc_url_raw( \Power_Base::overview_url() ),
			// Mirrors Controller::site_client_id() option fallback so UI and REST agree.
			'clientId'              => function_exists( 'wpe_auth_get_client_id' )
				? (string) wpe_auth_get_client_id()
				: (string) get_option( 'wpe_auth_client_id', '' ),
			'popoutAgentId'         => PopoutAvailability::remembered_agent_id(),
			'connectMcpUrl'         => self::show_links_to_portal() ? self::connect_mcp_url() : '',
			'showLinksToPortal'     => self::show_links_to_portal(),
			'standaloneCoworkerUrl' => self::standalone_coworker_url(),
			'wpeHosted'             => self::wpe_hosted(),
			'debug'                 => defined( 'WPE_HUB_DEBUG' ) && WPE_HUB_DEBUG,
			'newRelicEnvironment'   => self::new_relic_environment(),
			// Used by error monitoring to attribute errors to Coworker scripts.
			'buildUrl'              => esc_url_raw( POWER_COWORKER_PLUGIN_URL . 'build/' ),
		);
	}

	/**
	 * The current user's first name, falling back to the first word of the
	 * display name (WordPress leaves `first_name` empty for many accounts).
	 *
	 * @since 0.10.0
	 *
	 * @return string Empty when no usable name is set.
	 */
	public static function user_first_name(): string {
		$user = wp_get_current_user();
		if ( 0 === $user->ID ) {
			return '';
		}
		$first = isset( $user->first_name ) ? trim( (string) $user->first_name ) : '';
		if ( '' !== $first ) {
			return $first;
		}
		$parts = preg_split( '/\s+/', trim( (string) $user->display_name ) );
		return is_array( $parts ) && isset( $parts[0] ) ? $parts[0] : '';
	}

	/**
	 * Select the New Relic environment from the CI-stamped update source.
	 *
	 * Uses the staging update source rather than WPE_HUB_DEBUG so staging
	 * installs report separately from local development.
	 *
	 * @return string New Relic environment name.
	 */
	private static function new_relic_environment(): string {
		if (
			defined( 'POWER_UPDATE_SOURCE' )
			&& is_string( POWER_UPDATE_SOURCE )
			&& false !== strpos( POWER_UPDATE_SOURCE, 'wp-product-info-staging.wpesvc.net' )
		) {
			return 'staging';
		}

		return 'production';
	}

	/**
	 * Build the Portal Coworker deep link that opens the MCP connection modal.
	 *
	 * @since 0.5.0
	 *
	 * @return string Absolute Portal URL, or '' when the Portal origin is unknown.
	 */
	private static function connect_mcp_url(): string {
		if ( ! class_exists( '\WpeAuthCore' ) ) {
			return '';
		}

		$portal = untrailingslashit( (string) \WpeAuthCore::portal_url() );
		if ( '' === $portal ) {
			return '';
		}

		return esc_url_raw( add_query_arg( self::with_account_arg( array( 'connect' => 'mcp' ) ), $portal . '/coworker' ) );
	}

	/**
	 * Add the site's owning account to Portal query args.
	 *
	 * Prevents Portal from reusing a multi-account user's last-selected account.
	 *
	 * @param array<string, string> $args Query args to extend.
	 * @return array<string, string> The args, plus `account` when the site has one.
	 */
	private static function with_account_arg( array $args ): array {
		// Reading the option before the site connects lists it in `notoptions`,
		// where an overlapping request can keep it hidden after the connect.
		if ( ! function_exists( 'wpe_auth_is_connected' ) || ! wpe_auth_is_connected() ) {
			return $args;
		}

		// The auth library's reader recovers an account ID a stale object cache hides.
		$account = class_exists( '\WPE\AI\Auth\AccountId' )
			? \WPE\AI\Auth\AccountId::get()
			: (string) get_option( 'wpe_auth_account_id', '' );
		$account = sanitize_text_field( $account );
		if ( '' !== $account ) {
			$args['account'] = $account;
		}

		return $args;
	}

	/**
	 * Whether Coworker shows the current user links to the WP Engine User Portal.
	 *
	 * @since 0.19.0
	 *
	 * @return bool
	 */
	public static function show_links_to_portal(): bool {
		// Documented in the WP Engine AI plugin (Hub), which also fires it.
		$default = (bool) apply_filters( 'wpe/ai/show_links_to_portal', current_user_can( 'manage_options' ) );

		/**
		 * Filters whether Coworker shows the current user links to the WP
		 * Engine User Portal.
		 *
		 * @since 0.19.0
		 *
		 * @param bool $show Whether to show the links. Defaults to the value of
		 *                   wpe/ai/show_links_to_portal.
		 */
		return (bool) apply_filters( 'wpe/ai/coworker/show_links_to_portal', $default );
	}

	/**
	 * Whether this site is hosted on WP Engine.
	 *
	 * @since 0.19.0
	 *
	 * @return bool
	 */
	private static function wpe_hosted(): bool {
		return defined( 'PWP_NAME' ) && is_string( PWP_NAME ) && '' !== PWP_NAME;
	}

	/**
	 * Standalone Coworker's Portal URL for WP Engine hosted sites.
	 *
	 * @since 0.16.0
	 *
	 * @return string Absolute Portal URL, or '' off WP Engine hosting or when unavailable.
	 */
	private static function standalone_coworker_url(): string {
		if ( ! self::wpe_hosted() ) {
			return '';
		}

		if ( ! class_exists( '\WpeAuthCore' ) ) {
			return '';
		}

		$portal = untrailingslashit( (string) \WpeAuthCore::portal_url() );
		if ( '' === $portal ) {
			return '';
		}

		$args = self::with_account_arg( array() );
		$url  = $portal . '/coworker';

		return esc_url_raw( array() === $args ? $url : add_query_arg( $args, $url ) );
	}

	/**
	 * Resolve the browser-reachable AI gateway base URL (no trailing slash).
	 *
	 * Prefers `wpe_ai_gateway_public_url` when browser and server hosts differ
	 * (local dev), falling back to `POWER_AI_GATEWAY_URL`.
	 *
	 * @return string Gateway base URL, or '' when unavailable.
	 */
	private static function browser_gateway_url(): string {
		$public = (string) get_option( 'wpe_ai_gateway_public_url', '' );
		if ( '' !== $public && class_exists( '\WpeAuthCoreUrlValidator' ) ) {
			$validated = \WpeAuthCoreUrlValidator::validate( $public, 'gateway' );
			if ( ! is_wp_error( $validated ) ) {
				return esc_url_raw( untrailingslashit( (string) $validated ) );
			}
		}

		if ( defined( 'POWER_AI_GATEWAY_URL' ) && is_string( POWER_AI_GATEWAY_URL ) && '' !== POWER_AI_GATEWAY_URL ) {
			return esc_url_raw( untrailingslashit( POWER_AI_GATEWAY_URL ) );
		}

		return '';
	}
}
