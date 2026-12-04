<?php

namespace NitroPack\WordPress;

use NitroPack\WordPress\Abilities\AbstractGroup;

defined( 'ABSPATH' ) || exit;

/**
 * Registers NitroPack abilities with the WordPress Abilities API.
 *
 * The abilities themselves live in the Abilities\ namespace, one group per feature area.
 * To add a new group, create a class extending AbstractGroup and list it in groups().
 */
class Abilities {
	private static $instance = null;

	public static function getInstance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_abilities_api_categories_init', [ $this, 'register_categories' ] );
		add_action( 'wp_abilities_api_init', [ $this, 'register' ] );
	}

	public function register_categories(): void {
		if ( ! $this->is_enabled() || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			AbstractGroup::CATEGORY,
			[
				'label' => __( 'Performance', 'nitropack' ),
				'description' => __( 'Abilities that manage caching, optimization, and site performance.', 'nitropack' ),
			]
		);
	}

	public function register(): void {
		if ( ! $this->is_enabled() || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		foreach ( $this->groups() as $group ) {
			$group->register();
		}
	}

	/** Controlled by the "AI Agent Access" toggle in the dashboard; off by default. */
	private function is_enabled(): bool {
		if ( ! get_nitropack()->isConnected() ) {
			return false;
		}
		return (bool) get_option( 'nitropack-abilitiesAPI', 0 );
	}

	/**
	 * @return AbstractGroup[]
	 */
	private function groups(): array {
		return [
			new Abilities\Cache(),
			new Abilities\SafeMode(),
			new Abilities\OptimizationMode(),
			new Abilities\Warmup(),
			new Abilities\Excludes(),
			new Abilities\ExcludedUrls(),
			new Abilities\Tags(),
			new Abilities\Stats(),
		];
	}
}
