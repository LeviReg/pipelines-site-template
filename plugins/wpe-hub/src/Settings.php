<?php
/**
 * Admin settings page for WP Engine Hub.
 *
 * Provides a settings page with connection management for off-platform
 * sites (Path B, Task 09), using a popup-based authorization flow,
 * callback handling, and disconnect functionality.
 *
 * @package WPE\AI\Power
 */

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Class Settings
 *
 * Registers the admin menu page, handles the popup-based OAuth flow,
 * and renders the connection management interface.
 *
 * Delegates debug panel rendering to DebugPanel and service
 * grid rendering to ServicesGrid.
 */
class Settings {

	/**
	 * The capability required to access the settings page.
	 *
	 * @var string
	 */
	const REQUIRED_CAPABILITY = 'manage_options';

	/**
	 * Menu slug for the settings page.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'power-overview';

	/**
	 * Nonce action for the disconnect form.
	 *
	 * @var string
	 */
	const DISCONNECT_NONCE_ACTION = 'wpe_hub_disconnect';

	/**
	 * Nonce action for the connect/popup flow.
	 *
	 * @var string
	 */
	const CONNECT_NONCE_ACTION = 'wpe_hub_connect';

	/**
	 * Admin menu position (float to avoid collisions with other plugins).
	 *
	 * @var float
	 */
	const MENU_POSITION = 80.742;

	/**
	 * WordPress admin page URL prefix used in redirects.
	 *
	 * @var string
	 */
	const ADMIN_PAGE_PREFIX = 'admin.php?page=';

	/**
	 * Registration handler for external callback processing.
	 *
	 * @var \WPE\AI\Auth\Register|null
	 * @phpstan-ignore property.onlyWritten (Stored for future use by subclasses/extensions)
	 */
	private $register;

	/**
	 * HTTP client for registration API calls.
	 *
	 * @var \WPE\AI\Auth\Client|null
	 * @phpstan-ignore property.onlyWritten (Stored for future use by subclasses/extensions)
	 */
	private $client;

	/**
	 * Token management component.
	 *
	 * @var \WPE\AI\Auth\Token|null
	 */
	private $token;

	/**
	 * Transient error message for display on the settings page.
	 *
	 * @var string
	 */
	private $error_message = '';

	/**
	 * Transient success message for display on the settings page.
	 *
	 * @var string
	 */
	private $success_message = '';

	/**
	 * True when the success message originated from the OAuth connect flow.
	 *
	 * Used to show the "Site connected!" / "WP Engine AI" copy instead of
	 * the raw (translated) auth-core message, avoiding a fragile string compare.
	 *
	 * @var bool
	 */
	private $is_connect_success = false;

	/**
	 * Title for the error message, or an empty string when it has none.
	 *
	 * Set for copy-detection resets, which the Overview renders as an expanded
	 * alert so the multi-sentence explanation gets body line-height.
	 *
	 * @var string
	 */
	private $error_title = '';

	/**
	 * Debug panel component.
	 *
	 * @var DebugPanel
	 */
	private $debug_panel;

	/**
	 * Services grid component.
	 *
	 * @var ServicesGrid
	 */
	private $services_grid;

	/**
	 * Project picker component (owned by the wpe-auth-core lib).
	 *
	 * @var \WPE\AI\Auth\ProjectPicker
	 */
	private $project_picker;

	/**
	 * Constructor.
	 *
	 * @param \WPE\AI\Auth\Register|null $register Registration handler instance.
	 * @param \WPE\AI\Auth\Client|null   $client   HTTP client instance.
	 * @param \WPE\AI\Auth\Token|null    $token    Token management instance.
	 */
	public function __construct( $register = null, $client = null, $token = null ) {
		$this->register       = $register;
		$this->client         = $client;
		$this->token          = $token;
		$this->debug_panel    = new DebugPanel();
		$this->services_grid  = new ServicesGrid();
		$this->project_picker = \WPE\AI\Auth\Core::instance()->project_picker();

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'wpe_auth_core_connect_page', array( $this, 'override_connect_page_slug' ) );
		add_action( 'admin_bar_menu', array( $this->debug_panel, 'add_debug_admin_bar_button' ), 999 );
		add_action( 'admin_enqueue_scripts', array( $this->debug_panel, 'enqueue_debug_modal_assets' ) );
		add_action( 'admin_footer', array( $this->debug_panel, 'render_debug_modal' ) );
		add_action(
			'admin_post_' . DebugPanel::SAVE_ACTIVE_ENVIRONMENT_ACTION,
			array( $this->debug_panel, 'handle_active_environment_save' )
		);
		add_action( 'wpe_auth_core_notice', array( $this, 'render_core_notice' ), 10, 2 );
	}

	/**
	 * Initialize early hooks for callback and action handling.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'admin_init', array( $this, 'handle_disconnect' ) );
		add_action( 'admin_init', array( $this, 'handle_retry' ) );
		add_action( 'admin_init', array( $this, 'maybe_enforce_valid_registration' ) );
	}

	/**
	 * Override the vendor-lib connect page slug so the OAuth flow
	 * targets Overview when Power is active.
	 *
	 * @param string $slug The default slug from vendor-lib.
	 * @return string
	 */
	public function override_connect_page_slug( $slug ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- NOSONAR S1172: WordPress filter callback; $slug unused because Hub always wins.
		return \Power_Base::MENU_SLUG;
	}

	/**
	 * Script/style handle for the bds-react Overview app.
	 *
	 * @var string
	 */
	const HANDLE = 'power-hub-app';

	/**
	 * Enqueue admin assets on the Overview page only.
	 *
	 * The connected / disconnected / first-run / overview states are rendered by
	 * the bds-react app (build/admin.js).
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ) {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook_suffix ) {
			return;
		}

		$asset_file = POWER_HUB_PLUGIN_DIR . 'admin/build/admin.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file; // NOSONAR -- include's return value (the wp-scripts manifest) is required.
		if ( ! is_array( $asset ) ) {
			return;
		}

		$dependencies = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$version      = isset( $asset['version'] ) ? (string) $asset['version'] : POWER_HUB_VERSION;

		if ( file_exists( POWER_HUB_PLUGIN_DIR . 'admin/build/admin.css' ) ) {
			wp_enqueue_style(
				self::HANDLE,
				POWER_HUB_PLUGIN_URL . 'admin/build/admin.css',
				array(),
				$version
			);
		}

		wp_enqueue_script(
			self::HANDLE,
			POWER_HUB_PLUGIN_URL . 'admin/build/admin.js',
			$dependencies,
			$version,
			true
		);

		$this->load_transient_messages();

		wp_localize_script( self::HANDLE, 'powerHub', $this->bootstrap_data() );
	}

	/**
	 * The WP Engine account ID the site belongs to, or '' when it has none.
	 *
	 * Goes through the auth library when it provides AccountId, which recovers
	 * an ID that a stale object cache hides; older copies have only the option.
	 *
	 * @since 0.26.1
	 *
	 * @return string
	 */
	public static function site_account_id(): string {
		if ( class_exists( '\WPE\AI\Auth\AccountId' ) ) {
			return \WPE\AI\Auth\AccountId::get();
		}

		return (string) get_option( 'wpe_auth_account_id', '' );
	}

	/**
	 * Whether to show the current user links to the WP Engine User Portal.
	 *
	 * The Overview hides its "Open Portal" and "Open in Portal" links when the
	 * Portal URL is empty, and leaves out the MCP card, which links to
	 * Coworker in the User Portal. Administrators get them by default, on the
	 * assumption that the site's other users have no User Portal login.
	 *
	 * @since 0.25.0
	 *
	 * @return bool
	 */
	public static function show_links_to_portal(): bool {
		/**
		 * Filters whether to show the current user links to the WP Engine User
		 * Portal.
		 *
		 * @since 0.25.0
		 *
		 * @param bool $show Whether to show the links. Default true for users
		 *                   who can manage_options (administrators).
		 */
		return (bool) apply_filters( 'wpe/ai/show_links_to_portal', current_user_can( 'manage_options' ) );
	}

	/**
	 * Build the PHP → JS bootstrap payload for the Overview React app.
	 *
	 * @return array<string, mixed>
	 */
	private function bootstrap_data(): array {
		$connect_processing = $this->project_picker->connect_processing_payload();
		if ( null !== $connect_processing ) {
			return array(
				'view'              => 'connectProcessing',
				'connectProcessing' => $connect_processing,
				'messages'          => $this->messages_payload(),
				'pluginVersion'     => POWER_HUB_VERSION,
				'restUrl'           => esc_url_raw( rest_url( Rest\Controller::REST_NAMESPACE ) ),
				'restNonce'         => wp_create_nonce( 'wp_rest' ),
			);
		}

		$is_connected = $this->is_connected();
		$has_error    = (bool) get_option( 'wpe_auth_registration_error', false );

		/*
		 * First-run is connection-scoped, so only a connected site resolves it —
		 * that call completes onboarding when every tool the flow offers is
		 * already active, and a disconnected site must not burn it. Reading the
		 * stored flag while disconnected keeps the reported value honest.
		 */
		$first_run_completed = $is_connected ? FirstRun::resolve_completed() : FirstRun::is_completed();

		if ( ! $is_connected && $has_error ) {
			$state = 'error';
		} elseif ( ! $is_connected ) {
			$state = 'disconnected';
		} elseif ( ! $first_run_completed ) {
			$state = 'firstRun';
		} else {
			$state = 'overview';
		}

		$console_base = $is_connected ? rtrim( \WPE\AI\Auth\Core::console_url(), '/' ) : '';
		$site_host    = wp_parse_url( home_url(), PHP_URL_HOST );

		return array(
			'state'                    => $state,
			'restUrl'                  => esc_url_raw( rest_url( Rest\Controller::REST_NAMESPACE ) ),
			'restNonce'                => wp_create_nonce( 'wp_rest' ),
			'kbHealthUrl'              => esc_url_raw( rest_url( 'wpe-kb/v1/health' ) ),
			'kbStatusUrl'              => esc_url_raw( rest_url( 'wpe-kb/v1/status' ) ),
			'kbSyncUrl'                => esc_url_raw( rest_url( 'wpe-kb/v1/sync' ) ),
			'pageUrl'                  => esc_url_raw( admin_url( self::ADMIN_PAGE_PREFIX . self::MENU_SLUG ) ),
			'connectUrl'               => esc_url_raw( \WPE\AI\Auth\Connect::start_url() ),
			'consoleUrl'               => $is_connected ? esc_url_raw( \WPE\AI\Auth\Core::console_url() ) : '',
			'portalUrl'                => $is_connected && self::show_links_to_portal() ? esc_url_raw( \WPE\AI\Auth\Core::portal_ai_url() ) : '',
			'feedbackUrl'              => '' !== $console_base ? esc_url_raw( $console_base . '/feedback' ) : '',
			'firstRunCompleted'        => $first_run_completed,
			'siteDomain'               => is_string( $site_host ) ? $site_host : '',
			'pluginVersion'            => POWER_HUB_VERSION,
			'footerLinks'              => array(
				'documentation' => 'https://developers.wpengine.com/docs/ai/api/',
				'support'       => 'https://wpengine.com/support/',
				'feedback'      => '' !== $console_base ? esc_url_raw( $console_base . '/feedback' ) : '',
				'powerBeta'     => 'https://wpengine.com/power/',
			),
			'connection'               => array(
				'connected'   => $is_connected,
				'projectName' => (string) get_option( 'wpe_auth_project_name', '' ),
				'hasError'    => $has_error,
			),
			'messages'                 => $this->messages_payload(),
			'wpAccountConnectSuccess'  => $this->is_wp_account_connect_success_return(),
			'disconnectNonce'          => wp_create_nonce( self::DISCONNECT_NONCE_ACTION ),
			'retryNonce'               => wp_create_nonce( 'wpe_hub_retry' ),
			'services'                 => $this->services_grid->services_payload(),
			'debugConnectWpAccountUrl' => $this->debug_connect_wp_account_url(),
			'debugWpAccountConnected'  => $this->debug_wp_account_connected(),
		);
	}

	/**
	 * Whether the WPE_HUB_DEBUG overview should show the Level 2 connected label.
	 *
	 * @return bool
	 */
	private function debug_wp_account_connected(): bool {
		if ( ! ( defined( 'WPE_HUB_DEBUG' ) && WPE_HUB_DEBUG ) ) {
			return false;
		}

		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return false;
		}

		if ( ! $this->is_connected() ) {
			return false;
		}

		if ( ! class_exists( \WPE\AI\Auth\Consent::class ) ) {
			return false;
		}

		return \WPE\AI\Auth\Consent::is_wp_account_connected();
	}

	/**
	 * Nonced Level 2 start URL for the WPE_HUB_DEBUG overview button.
	 *
	 * Temporary dev entry point while the console-side flow is in development.
	 * Omitted unless the debug flag is on, the viewer is an admin, the site is
	 * connected, and the current user has not already completed Level 2.
	 *
	 * @return string Escaped URL, or empty when the button should not render.
	 */
	private function debug_connect_wp_account_url(): string {
		if ( ! ( defined( 'WPE_HUB_DEBUG' ) && WPE_HUB_DEBUG ) ) {
			return '';
		}

		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return '';
		}

		if ( ! $this->is_connected() ) {
			return '';
		}

		if ( ! class_exists( \WPE\AI\Auth\Consent::class ) ) {
			return '';
		}

		if ( \WPE\AI\Auth\Consent::is_wp_account_connected() ) {
			return '';
		}

		return esc_url_raw( \WPE\AI\Auth\Consent::start_url() );
	}

	/**
	 * Builds the success/error message payload for the Overview React app.
	 *
	 * @return array{error: string, errorTitle: string, success: string, isConnectSuccess: bool}
	 */
	private function messages_payload(): array {
		return array(
			'error'            => $this->error_message,
			'errorTitle'       => $this->error_title,
			'success'          => $this->success_message,
			'isConnectSuccess' => $this->is_connect_success,
		);
	}

	/**
	 * Whether the current request is the post-Level-2 success redirect.
	 *
	 * @return bool
	 */
	private function is_wp_account_connect_success_return(): bool {
		if ( ! class_exists( \WPE\AI\Auth\Consent::class ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bare display-only flag; see Consent.
		return isset( $_GET[ \WPE\AI\Auth\Consent::WP_ACCOUNT_CONNECT_SUCCESS_FLAG ] ) && '1' === sanitize_text_field( wp_unslash( $_GET[ \WPE\AI\Auth\Consent::WP_ACCOUNT_CONNECT_SUCCESS_FLAG ] ) );
	}

	/**
	 * Whether the site is connected (registered with a client ID).
	 *
	 * @return bool
	 */
	private function is_connected(): bool {
		// The library's check also recovers a flag a stale object cache hides.
		if ( function_exists( 'wpe_auth_is_connected' ) ) {
			return (bool) wpe_auth_is_connected();
		}

		$client_id = get_option( 'wpe_auth_client_id', '' );
		return (bool) get_option( 'wpe_auth_registered', false ) && ! empty( $client_id );
	}

	/**
	 * Handle the "Try Again" form submission for failed platform registrations.
	 *
	 * @return void
	 */
	public function handle_retry() {
		if ( ! isset( $_POST['wpe_hub_action'] ) || 'retry' !== $_POST['wpe_hub_action'] ) {
			return;
		}

		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return;
		}

		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'wpe_hub_retry' ) ) {
			wp_die(
				esc_html__( 'Security check failed. Please try again.', 'power' ),
				esc_html__( 'Error', 'power' ),
				array( 'back_link' => true )
			);
		}

		delete_option( 'wpe_auth_registration_error' );

		$this->set_transient_message( 'success', __( 'Registration retry has been reset.', 'power' ) );
		\WPE\AI\Auth\AdminRedirect::to( admin_url( self::ADMIN_PAGE_PREFIX . self::MENU_SLUG ) );
		exit;
	}

	/**
	 * Handle the disconnect form submission.
	 *
	 * @return void
	 */
	public function handle_disconnect() {
		if ( ! isset( $_POST['wpe_hub_action'] ) || 'disconnect' !== $_POST['wpe_hub_action'] ) {
			return;
		}

		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return;
		}

		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::DISCONNECT_NONCE_ACTION ) ) {
			wp_die(
				esc_html__( 'Security check failed. Please try again.', 'power' ),
				esc_html__( 'Error', 'power' ),
				array( 'back_link' => true )
			);
		}

		if ( is_wp_error( \WPE\AI\Auth\Core::disconnect() ) ) {
			$this->set_transient_message(
				'error',
				__( 'Could not disconnect from WP Engine. Your site is still connected — please try again.', 'power' )
			);
			\WPE\AI\Auth\AdminRedirect::to( admin_url( self::ADMIN_PAGE_PREFIX . self::MENU_SLUG ) );
			exit;
		}

		// First-run is connection-scoped: an explicit disconnect means the next
		// connection is a fresh onboarding. Automatic credential wipes (site-copy
		// detection in wpe-auth-core) deliberately do not call this — they are
		// recoverable failures, not a decision to start over.
		FirstRun::reset();

		\WPE\AI\Auth\AdminRedirect::to( admin_url( self::ADMIN_PAGE_PREFIX . self::MENU_SLUG ) );
		exit;
	}

	/**
	 * Enforce registration validity on the Hub settings page load.
	 *
	 * Copy-detection otherwise only fires when something mints a token, so the
	 * Hub could report "connected" until another screen forced the check. The
	 * registration refresh performs a bounded synchronous heartbeat, subject to
	 * its 60-second cooldown and five-second gateway timeout, before the page
	 * renders so the indicator and explanatory message stay in sync.
	 *
	 * @return void
	 */
	public function maybe_enforce_valid_registration(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection; no state mutated from request input.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';

		if ( self::MENU_SLUG !== $page ) {
			return;
		}

		if ( function_exists( 'wpe_auth_refresh_registration' ) ) {
			wpe_auth_refresh_registration();
		}

		if ( null === $this->token ) {
			return;
		}

		$this->token->enforce_valid_registration();
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public function render_settings() {
		if ( ! current_user_can( Plugin::required_capability() ) ) {
			return;
		}

		?>
		<div id="power-hub-root"></div>
		<?php
	}

	/**
	 * Render an admin notice from wpe-auth-core using design system markup.
	 *
	 * @param string $type    Notice type: 'error', 'warning', 'success', or 'info'.
	 * @param string $message The notice message text.
	 *
	 * @return void
	 */
	public function render_core_notice( string $type, string $message ) {
		$allowed_types = array( 'error', 'warning', 'success', 'info' );

		if ( ! in_array( $type, $allowed_types, true ) ) {
			$type = 'info';
		}

		// Errors and warnings interrupt assertively; success/info announce politely.
		$role = ( 'error' === $type || 'warning' === $type ) ? 'alert' : 'status';
		?>
		<div class="wpe-notice wpe-notice-<?php echo esc_attr( $type ); ?> wpe-notice-fluid" role="<?php echo esc_attr( $role ); ?>">
			<div class="wpe-notice-content">
				<div class="wpe-notice-body">
					<div class="wpe-notice-text">
						<p class="wpe-notice-title"><?php echo esc_html__( 'WP Engine Hub:', 'power' ); ?></p>
						<p class="wpe-notice-message"><?php echo esc_html( $message ); ?></p>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Store a transient message for display after redirect.
	 *
	 * @param string $type    Message type: 'error' or 'success'.
	 * @param string $message The message text.
	 *
	 * @return void
	 */
	private function set_transient_message( string $type, string $message ) {
		set_transient( 'wpe_hub_admin_' . $type . '_' . get_current_user_id(), $message, 60 );
	}

	/**
	 * Load and clear transient messages for display.
	 *
	 * @return void
	 */
	private function load_transient_messages() {
		/*
		 * Check both wpe_hub_admin_*_<uid> (plugin-internal) and
		 * wpe_auth_admin_*_<uid> (written by wpe-auth-core's
		 * \WPE\AI\Auth\Connect::redirect_with_error). The auth-core
		 * library owns those writes and cannot be renamed, so we
		 * consume both key families here. Both use per-user suffixes
		 * so an admin only sees messages they triggered.
		 */
		$user_id = get_current_user_id();

		$error = $this->take_error_message( $user_id );

		if ( '' !== $error ) {
			$this->error_message = $error;
		}

		$success = $this->take_success_message( $user_id );

		if ( '' !== $success ) {
			$this->success_message = $success;
		}
	}

	/**
	 * Consume the highest-priority pending error message for a user.
	 *
	 * Transients are consumed (deleted) so a message is shown once; the option
	 * fallbacks are only read, because the conditions they describe — a detected
	 * site copy, a revoked authorization — persist until the site is reconnected
	 * and must keep being surfaced until then.
	 *
	 * @param int $user_id Current user ID.
	 *
	 * @return string Message text, or an empty string when there is none.
	 */
	private function take_error_message( int $user_id ): string {
		foreach ( array( 'wpe_hub_admin_error_', 'wpe_auth_admin_error_' ) as $prefix ) {
			$key   = $prefix . $user_id;
			$value = get_transient( $key );

			if ( false !== $value ) {
				delete_transient( $key );

				if ( 'wpe_auth_admin_error_' === $prefix ) {
					$this->take_auth_error_title( $user_id );
				}

				return (string) $value;
			}
		}

		$copy_message = get_option( 'wpe_auth_copy_detected', false );

		if ( false !== $copy_message ) {
			$this->error_title = __( 'Connection reset for security', 'power' );

			return self::format_copy_reset_message( (string) $copy_message );
		}

		$revocation_reason = get_option( \WPE\AI\Auth\Heartbeat::OPTION_REVOCATION_REASON, false );

		if ( false !== $revocation_reason ) {
			return (string) $revocation_reason;
		}

		return '';
	}

	/**
	 * Consume the title the auth library may store beside its error.
	 *
	 * Read together with the auth message, so a pending auth error keeps its
	 * title while a Hub error is shown first. Writers of an untitled auth
	 * error clear any stale title, and the transient expires with the message.
	 *
	 * @param int $user_id Current user ID.
	 *
	 * @return void
	 */
	private function take_auth_error_title( int $user_id ): void {
		$title_key = 'wpe_auth_admin_error_title_' . $user_id;
		$title     = get_transient( $title_key );

		if ( false === $title ) {
			return;
		}

		delete_transient( $title_key );

		if ( is_string( $title ) ) {
			$this->error_title = $title;
		}
	}

	/**
	 * Shape a copy-detection message for the titled Overview alert.
	 *
	 * The auth library writes the fingerprint notice with "Connection reset
	 * for security." as its opening sentence, and sites that already hit a
	 * reset have it saved in `wpe_auth_copy_detected`. The Overview shows that
	 * sentence as the alert title, so it is dropped from the body. The closing
	 * "Please click…" call to action starts its own paragraph, marked by a
	 * blank line the Overview renders as a paragraph break.
	 *
	 * @param string $message Saved copy-detection message.
	 *
	 * @return string Message body without the title sentence.
	 */
	private static function format_copy_reset_message( string $message ): string {
		$prefix = 'Connection reset for security.';

		if ( 0 === strpos( $message, $prefix ) ) {
			$message = ltrim( substr( $message, strlen( $prefix ) ) );
		}

		return (string) preg_replace( '/\s+(?=Please click\b)/', "\n\n", $message, 1 );
	}

	/**
	 * Consume the pending success message for a user.
	 *
	 * A success written by the auth-core library means a connection completed,
	 * which the page renders differently from a plain success notice.
	 *
	 * @param int $user_id Current user ID.
	 *
	 * @return string Message text, or an empty string when there is none.
	 */
	private function take_success_message( int $user_id ): string {
		$hub = get_transient( 'wpe_hub_admin_success_' . $user_id );

		if ( false !== $hub ) {
			delete_transient( 'wpe_hub_admin_success_' . $user_id );

			return (string) $hub;
		}

		$auth = get_transient( 'wpe_auth_admin_success_' . $user_id );

		if ( false !== $auth ) {
			delete_transient( 'wpe_auth_admin_success_' . $user_id );
			$this->is_connect_success = true;

			return (string) $auth;
		}

		return '';
	}
}
