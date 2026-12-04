<?php
/**
 * WPE WP Agent orchestrator.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Coworker\Rest\Agents;
use WPE\AI\Coworker\Rest\Catalog;
use WPE\AI\Coworker\Rest\Sessions;

/**
 * Singleton that wires the plugin's components and registers their hooks once:
 * the REST controllers, the admin page, and the always-on admin popout.
 *
 * @since 0.1.0
 */
class Plugin {

	/**
	 * Minimum Power hub version that ships the shared `power/*` catalog and
	 * `WPE\AI\Agents\GatewayError`.
	 *
	 * Older hubs have no registrar. Booting against them would reconcile an
	 * empty catalog onto stored agents and wipe their tools. Hubs before
	 * 0.21.0 lack GatewayError, which the session token mint error path calls.
	 * Hubs before 0.22.0 bundle a `wpengine/agents` without
	 * `CatalogManager::media_storage()`, which the media storage route calls,
	 * and an `upload-image-from-url` that cannot import staged chat images.
	 *
	 * @var string
	 */
	const MIN_POWER_VERSION = '0.22.0';

	/**
	 * Default capability when the site is connected: Editor and above.
	 *
	 * Authors have `edit_posts` but not this; Editors and Administrators do.
	 *
	 * @var string
	 */
	const CONNECTED_CAPABILITY = 'edit_others_posts';

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether hooks have been registered.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Admin page component (admin requests only).
	 *
	 * @var AdminPage|null
	 */
	private ?AdminPage $admin_page = null;

	/**
	 * Constructor — private to enforce the singleton.
	 */
	private function __construct() {}

	/**
	 * Returns the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register hooks once.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		KbIndexing::instance()->register();
		( new EmptyAbilityInput() )->register();

		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		if ( is_admin() ) {
			$this->admin_page = new AdminPage();

			// Register the menu on init — translating titles at plugins_loaded
			// triggers WP 6.7's "textdomain loaded too early" notice.
			add_action( 'init', array( $this, 'register_menu' ) );

			$this->admin_page->register();
			( new Popout() )->register();
			( new Commands() )->register();
		}
	}

	/**
	 * Register the Coworker page with the shared Power menu (hooked to init).
	 *
	 * @return void
	 */
	public function register_menu(): void {
		if ( null === $this->admin_page ) {
			return;
		}

		\Power_Base::boot(
			array(
				'slug'              => 'coworker',
				'page_slug'         => AdminPage::MENU_SLUG,
				'page_title'        => __( 'Coworker', 'power-coworker' ),
				'menu_title'        => __( 'Coworker', 'power-coworker' ),
				'callback'          => array( $this->admin_page, 'render' ),
				'priority'          => 13,
				'capability'        => self::required_capability(),
				'min_power_version' => self::MIN_POWER_VERSION,
			)
		);
	}

	/**
	 * Capability required to use Coworker (menu, popout, and REST).
	 *
	 * Unconnected sites stay on `manage_options` so only administrators can
	 * reach the connect flow. Connected sites default to Editor and above.
	 *
	 * @since 0.11.0
	 *
	 * @return string WordPress capability.
	 */
	public static function required_capability(): string {
		if ( ! \Power_Base::is_hub_connected() ) {
			return \Power_Base::REQUIRED_CAPABILITY;
		}

		$default = self::CONNECTED_CAPABILITY;

		/**
		 * Filters the capability required to use Coworker when the site is connected.
		 *
		 * @since 0.11.0
		 *
		 * @param string $capability WordPress capability. Default 'edit_others_posts'.
		 */
		$capability = sanitize_key( apply_filters( 'wpe/ai/coworker/capability', $default ) );

		return '' !== $capability ? $capability : $default;
	}

	/**
	 * Register every REST controller's routes. Hooked to `rest_api_init` (a named
	 * method rather than a closure so it can be unhooked by tests or other code).
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		( new Agents() )->register();
		( new Sessions() )->register();
		( new Catalog() )->register();
		( new Rest\KbGrounding() )->register();
	}
}
