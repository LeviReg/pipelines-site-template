<?php
/**
 * Power plugin abilities catalog boot.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\Registrar;

/**
 * Wires the hub-owned abilities catalog onto the WordPress Abilities API.
 *
 * @since 0.16.2
 */
class Abilities {

	/**
	 * Ability category slug.
	 */
	const CATEGORY = 'power';

	/**
	 * Register Abilities API hooks.
	 *
	 * @since 0.16.2
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register ability categories used by the catalog.
	 *
	 * @since 0.16.2
	 *
	 * @return void
	 */
	public function register_category(): void {
		Registrar::register_categories();
	}

	/**
	 * Discover and register Power abilities.
	 *
	 * @since 0.16.2
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		Registrar::register();
	}
}
