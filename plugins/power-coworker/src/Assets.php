<?php
/**
 * Built-asset enqueue helper.
 *
 * Reads the wp-scripts manifest (`build/<entry>.asset.php`) so the externalized
 * dependencies (notably `wp-element` — WordPress's shared React 18/19; we never
 * bundle our own) and the content-hash version are wired up correctly.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless helper for enqueueing a built React entrypoint.
 *
 * @since 0.1.0
 */
class Assets {

	/**
	 * Nonce action that binds the bridge's `X-WPE-Ability-Client` header to
	 * this page load and signed-in user.
	 *
	 * Must match WPE\AI\Auth\CookieAbilityAudit::COWORKER_NONCE_ACTION in
	 * wordpress/lib/auth/src/CookieAbilityAudit.php, which verifies it. This
	 * plugin does not depend on lib/auth, so the string is mirrored here.
	 *
	 * @since 0.15.0
	 *
	 * @var string
	 */
	const ABILITY_CLIENT_NONCE_ACTION = 'wpe_ability_client_coworker';

	/**
	 * Enqueue a built entrypoint's script and (when present) its stylesheet.
	 *
	 * @param string   $handle Script/style handle.
	 * @param string   $entry  Entry basename (e.g. `app`, `popout`).
	 * @param string[] $extra  Core script handles the entry reads from globals
	 *                         rather than imports, so the manifest cannot list
	 *                         them (since next).
	 *
	 * @return bool True when the script was enqueued, false when the build is missing.
	 */
	public static function enqueue_app( string $handle, string $entry, array $extra = array() ): bool {
		$manifest = self::manifest( $entry );
		if ( null === $manifest ) {
			return false;
		}

		wp_enqueue_script(
			$handle,
			POWER_COWORKER_PLUGIN_URL . 'build/' . $entry . '.js',
			array_values( array_unique( array_merge( $manifest['dependencies'], $extra ) ) ),
			$manifest['version'],
			true
		);

		$style_path = POWER_COWORKER_PLUGIN_DIR . 'build/' . $entry . '.css';
		if ( is_readable( $style_path ) ) {
			$style_version = (string) filemtime( $style_path );
			wp_enqueue_style(
				$handle,
				POWER_COWORKER_PLUGIN_URL . 'build/' . $entry . '.css',
				array(),
				'' !== $style_version ? $style_version : $manifest['version']
			);
		}

		return true;
	}

	/**
	 * Register + enqueue the client-side Abilities bridge (a script module).
	 *
	 * The bridge (assets/js/power-coworker-abilities.js) pulls in the WordPress 7.0
	 * abilities script modules and exposes them to the classic app. The bare
	 * `@wordpress/*` specifiers are resolved by WordPress's import map, declared
	 * here as static module dependencies. The classic `wp.*` globals those
	 * modules read (window.wp.data / i18n / apiFetch / url) are enqueued first.
	 * The module's data carries the ability-client nonce (abilities_bridge_data()).
	 *
	 * @param string $handle Script-module handle.
	 *
	 * @return void
	 */
	public static function enqueue_abilities_bridge( string $handle ): void {
		if ( ! function_exists( 'wp_register_script_module' ) || ! function_exists( 'wp_enqueue_script_module' ) ) {
			return;
		}

		foreach ( array( 'wp-data', 'wp-i18n', 'wp-api-fetch', 'wp-url' ) as $classic_dep ) {
			wp_enqueue_script( $classic_dep );
		}

		wp_register_script_module(
			$handle,
			POWER_COWORKER_PLUGIN_URL . 'assets/js/power-coworker-abilities.js',
			array(
				array(
					'id'     => '@wordpress/abilities',
					'import' => 'static',
				),
				array(
					'id'     => '@wordpress/core-abilities',
					'import' => 'static',
				),
			),
			POWER_COWORKER_VERSION
		);

		add_filter( 'script_module_data_' . $handle, array( self::class, 'abilities_bridge_data' ) );

		wp_enqueue_script_module( $handle );
	}

	/**
	 * Data printed for the bridge module (WordPress 6.7+ prints it as
	 * `<script type="application/json" id="wp-script-module-data-{handle}">`).
	 *
	 * The nonce is issued only on pages that load the bridge, for the
	 * signed-in user's session; the site's ability log verifies it before it
	 * labels a run as Coworker's.
	 *
	 * @since 0.15.0
	 *
	 * @param mixed $data Data other callbacks added (an array from core).
	 *
	 * @return array<string, mixed>
	 */
	public static function abilities_bridge_data( $data ): array {
		$data = is_array( $data ) ? $data : array();

		$data['abilityClientNonce'] = wp_create_nonce( self::ABILITY_CLIENT_NONCE_ACTION );

		return $data;
	}

	/**
	 * Read a built entry's manifest (dependencies + version), if present.
	 *
	 * @param string $entry Entry basename.
	 *
	 * @return array{dependencies: string[], version: string}|null
	 */
	private static function manifest( string $entry ): ?array {
		$script = POWER_COWORKER_PLUGIN_DIR . 'build/' . $entry . '.js';
		$asset  = POWER_COWORKER_PLUGIN_DIR . 'build/' . $entry . '.asset.php';

		if ( ! is_readable( $script ) || ! is_readable( $asset ) ) {
			return null;
		}

		$manifest = include $asset; // NOSONAR -- include's return value (the wp-scripts manifest) is required.
		if ( ! is_array( $manifest ) ) {
			return null;
		}

		return array(
			'dependencies' => isset( $manifest['dependencies'] ) && is_array( $manifest['dependencies'] ) ? $manifest['dependencies'] : array(),
			'version'      => isset( $manifest['version'] ) ? (string) $manifest['version'] : POWER_COWORKER_VERSION,
		);
	}
}
