<?php
/**
 * Main plugin class for WPE AI Chatbot.
 *
 * Implements a singleton pattern to ensure only one instance of the plugin
 * is active at any time. Coordinates initialization of all sub-components.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use Power_Base;
use WpeCommon;

defined( 'ABSPATH' ) || exit;

/**
 * Class Plugin
 *
 * Central orchestrator for the WPE AI Chatbot plugin.
 */
class Plugin {

	/**
	 * Minimum Power hub version that ships `WPE\AI\Agents\GatewayError`.
	 *
	 * The session token mint error path calls it, and older hubs do not
	 * bundle it, so a failed mint would fatal for site visitors.
	 *
	 * @since 0.14.0
	 *
	 * @var string
	 */
	const MIN_POWER_VERSION = '0.21.0';

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?self $instance = null;

	/**
	 * Admin page controller. Null on frontend requests.
	 *
	 * @var Admin|null
	 */
	private ?Admin $admin = null;

	/**
	 * Frontend widget controller. Null on admin requests.
	 *
	 * @var Frontend|null
	 */
	private ?Frontend $frontend = null;

	/**
	 * Session auth controller (REST routes + recovery admin-ajax action).
	 *
	 * @var Session
	 */
	private Session $session;

	/**
	 * Settings persistence controller.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Provision-notice REST dismiss controller.
	 *
	 * Instantiated on every request so the route is available outside is_admin().
	 *
	 * @var ProvisionNotice
	 * @phpstan-ignore property.onlyWritten
	 */
	private ProvisionNotice $provision_notice;

	/**
	 * The request's agent object graph.
	 *
	 * @var AgentServices
	 */
	private AgentServices $agent_services;

	/**
	 * Agent side effects of settings saves.
	 *
	 * Stored to keep the save hooks alive (registered in constructor).
	 *
	 * @var SettingsSaveHooks
	 * @phpstan-ignore property.onlyWritten
	 */
	private SettingsSaveHooks $save_hooks;

	/**
	 * Knowledge Base indexing bridge (post-type filter + sync reconciliation).
	 *
	 * @var KbIndexing
	 */
	private KbIndexing $kb_indexing;

	/**
	 * AI-suggested settings endpoint.
	 *
	 * @var SettingsSuggest
	 * @phpstan-ignore property.onlyWritten
	 */
	private SettingsSuggest $suggest;

	/**
	 * Agent sync on KB collection binding changes.
	 *
	 * Stored to keep the option lifecycle hooks alive (registered in constructor).
	 *
	 * @var KbBindingHooks
	 * @phpstan-ignore property.onlyWritten
	 */
	private KbBindingHooks $kb_binding_hooks;

	/**
	 * Returns the singleton instance.
	 *
	 * @since 0.1.0
	 * @return Plugin
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor. Initializes sub-components.
	 *
	 * Private to enforce the singleton pattern.
	 *
	 * @since 0.1.0
	 */
	private function __construct() {
		// Registered before the migration so its chatbot_enabled write is observed.
		( new EnableMilestones() )->register();
		Settings::migrate_chatbot_enabled_default();
		SettingsMigrations::maybe_run();

		$this->agent_services   = AgentServices::instance();
		$this->save_hooks       = new SettingsSaveHooks(
			$this->agent_services->sync(),
			$this->agent_services->connector(),
			$this->agent_services->status()
		);
		$this->kb_binding_hooks = new KbBindingHooks( $this->agent_services->sync() );
		$this->settings         = new Settings( $this->save_hooks );
		$this->provision_notice = new ProvisionNotice();
		$this->suggest          = new SettingsSuggest();
		$this->kb_indexing      = new KbIndexing();
		$this->kb_indexing->register();

		add_action( 'wpe_ai_chatbot_settings_saved', array( Frontend::class, 'reset_cache' ), 10, 0 );
		add_action( 'wpe_ai_chatbot_settings_saved', array( SessionAllowance::class, 'reset_cache' ), 10, 0 );
		add_action( 'wpe_ai_chatbot_settings_saved', array( $this, 'schedule_purge_if_needed' ), 10, 2 );

		// The agent id lives outside the settings option; reset the same caches when it changes.
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $agent_id_hook ) {
			add_action( $agent_id_hook . AgentSync::OPTION_AGENT_ID, array( Frontend::class, 'reset_cache' ), 10, 0 );
			add_action( $agent_id_hook . AgentSync::OPTION_AGENT_ID, array( SessionAllowance::class, 'reset_cache' ), 10, 0 );
			add_action( $agent_id_hook . AgentSync::OPTION_AGENT_ID, array( __CLASS__, 'schedule_purge' ), 10, 0 );
		}

		if ( is_admin() ) {
			$this->admin = new Admin();

			// Register the menu on init — translating titles at plugins_loaded
			// triggers WP 6.7's "textdomain loaded too early" notice.
			add_action( 'init', array( $this, 'register_menu' ) );
		} else {
			$this->frontend = new Frontend();
		}

		add_action( 'init', array( $this, 'load_textdomain' ) );

		// Register the embedded chatbot block unconditionally (needed in both
		// admin/editor and frontend contexts).
		$block = new Block( $this->frontend );
		add_action( 'init', array( $block, 'register' ) );

		// Registered unconditionally: OPTION_WIDGET_CONFIG may be written from an admin
		// form (is_admin() = true), so this must not live inside the else branch.
		// add_option_ covers the first-write path: update_option() delegates to add_option()
		// when the option does not yet exist, firing add_option_{key} instead of update_option_{key}.
		add_action( 'add_option_' . Frontend::OPTION_WIDGET_CONFIG, array( Frontend::class, 'reset_cache' ), 10, 0 );
		add_action( 'update_option_' . Frontend::OPTION_WIDGET_CONFIG, array( Frontend::class, 'reset_cache' ), 10, 0 );
		add_action( 'delete_option_' . Frontend::OPTION_WIDGET_CONFIG, array( Frontend::class, 'reset_cache' ), 10, 0 );
		add_action( 'add_option_' . Frontend::OPTION_WIDGET_CONFIG, array( __CLASS__, 'schedule_purge' ), 10, 0 );
		add_action( 'update_option_' . Frontend::OPTION_WIDGET_CONFIG, array( __CLASS__, 'schedule_purge' ), 10, 0 );
		add_action( 'delete_option_' . Frontend::OPTION_WIDGET_CONFIG, array( __CLASS__, 'schedule_purge' ), 10, 0 );

		$this->session = new Session();
		( new HeadlessSession() )->register();
	}

	/**
	 * Loads plugin translations from the global language directory first, then bundled files.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		$domain = 'wpe-ai-chatbot';
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();

		load_textdomain( $domain, WP_LANG_DIR . '/plugins/' . $domain . '-' . $locale . '.mo' );
		load_plugin_textdomain( $domain, false, dirname( plugin_basename( WPE_AI_CHATBOT_PLUGIN_DIR . 'wpe-ai-chatbot.php' ) ) . '/languages' );
	}

	/**
	 * Register the Chatbot page with the shared Power menu (hooked to init).
	 *
	 * @return void
	 */
	public function register_menu(): void {
		Power_Base::boot(
			array(
				'slug'              => 'chatbot',
				'page_slug'         => Admin::MENU_SLUG,
				'page_title'        => __( 'Chatbot', 'wpe-ai-chatbot' ),
				'menu_title'        => __( 'Chatbot', 'wpe-ai-chatbot' ),
				'callback'          => array( $this->admin, 'render_page' ),
				'priority'          => 14,
				'capability'        => self::required_capability(),
				'min_power_version' => self::MIN_POWER_VERSION,
			)
		);
	}

	/**
	 * Capability required to manage the Chatbot (admin pages, settings REST, preview).
	 *
	 * @since 0.16.0
	 *
	 * @return string WordPress capability.
	 */
	public static function required_capability(): string {
		$default = Admin::REQUIRED_CAPABILITY;

		/**
		 * Filters the capability required to manage the Chatbot.
		 *
		 * Gates the Chatbot admin pages, the settings, suggest, and provision
		 * notice REST routes, and the admin widget preview.
		 *
		 * @since 0.16.0
		 *
		 * @param string $capability WordPress capability. Default 'manage_options'.
		 */
		$capability = sanitize_key( apply_filters( 'wpe/ai/chatbot/capability', $default ) );

		return '' !== $capability ? $capability : $default;
	}

	/**
	 * Returns the Admin sub-component, or null on frontend requests.
	 *
	 * @since 0.1.0
	 * @return Admin|null
	 */
	public function admin(): ?Admin {
		return $this->admin;
	}

	/**
	 * Returns the Frontend sub-component, or null on admin requests.
	 *
	 * @since 0.1.0
	 * @return Frontend|null
	 */
	public function frontend(): ?Frontend {
		return $this->frontend;
	}

	/**
	 * Returns the session sub-component (REST routes + recovery admin-ajax action).
	 *
	 * @since 0.1.0
	 * @return Session
	 */
	public function session(): Session {
		return $this->session;
	}

	/**
	 * Returns the Settings sub-component.
	 *
	 * @since 0.1.0
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Returns the request's agent object graph.
	 *
	 * @since 0.14.0
	 * @return AgentServices
	 */
	public function agent_services(): AgentServices {
		return $this->agent_services;
	}

	/**
	 * Schedules a cache purge if settings changes affect rendered output.
	 *
	 * Hooked to wpe_ai_chatbot_settings_saved. Skips purge when only internal
	 * fields (e.g. agent sync state) changed. The actual purge runs on shutdown
	 * via CachePurge::execute().
	 *
	 * @since 0.15.0
	 * @param array<string,mixed> $effective The persisted settings with defaults.
	 * @param array<string,mixed> $existing  Settings with defaults prior to this save.
	 * @return void
	 */
	public function schedule_purge_if_needed( array $effective, array $existing ): void {
		if ( CachePurge::requires_purge( $effective, $existing ) ) {
			CachePurge::schedule();
		}
	}

	/**
	 * Schedules an unconditional cache purge.
	 *
	 * Used for agent-ID and WIDGET_CONFIG changes, which always affect output.
	 * The actual purge runs on shutdown via CachePurge::execute().
	 *
	 * @since 0.15.0
	 * @return void
	 */
	public static function schedule_purge(): void {
		CachePurge::schedule();
	}
}
