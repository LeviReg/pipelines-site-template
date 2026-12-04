<?php
/**
 * Coworker in the WordPress command palette.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

/**
 * Adds Coworker's commands to the WordPress command palette (Cmd+K / Ctrl+K)
 * on every admin page: start a new session, search sessions, and open one of
 * the user's sessions by name.
 *
 * @since 0.17.0
 */
final class Commands {

	/**
	 * Script handle.
	 *
	 * @since 0.17.0
	 *
	 * @var string
	 */
	const HANDLE = 'power-coworker-commands';

	/**
	 * Hook into wp-admin.
	 *
	 * @since 0.17.0
	 *
	 * @return void
	 */
	public function register(): void {
		// After core's own palette enqueue (default priority), so enqueue()
		// can see whether this screen has a palette at all.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
	}

	/**
	 * Enqueue the commands for users who can use Coworker, on screens where
	 * WordPress has loaded its command palette.
	 *
	 * Only where core already enqueued it: every admin screen from WordPress
	 * 6.9, the editors before that. Depending on `wp-commands` anywhere else
	 * would load the palette and its component library onto screens that do
	 * not show one, just to register commands nobody can reach.
	 *
	 * @since 0.17.0
	 *
	 * @return void
	 */
	public function enqueue(): void {
		if ( ! current_user_can( Plugin::required_capability() ) ) {
			return;
		}
		// `enqueued` counts a handle another queued script depends on, which
		// is how the editors pull the palette in.
		if ( ! wp_script_is( 'wp-core-commands', 'enqueued' ) ) {
			return;
		}
		if ( ! Assets::enqueue_app( self::HANDLE, 'commands', array( 'wp-commands', 'wp-data', 'wp-api-fetch' ) ) ) {
			return;
		}

		wp_add_inline_script(
			self::HANDLE,
			'window.powerCoworkerCommands = ' . wp_json_encode(
				array( 'appUrl' => admin_url( 'admin.php?page=' . AdminPage::MENU_SLUG ) )
			) . ';',
			'before'
		);
	}
}
