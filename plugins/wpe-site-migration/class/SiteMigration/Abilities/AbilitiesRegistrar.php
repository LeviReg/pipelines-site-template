<?php

namespace DeliciousBrains\WPMDB\SiteMigration\Abilities;

use DeliciousBrains\WPMDB\Common\Abilities\AbilitiesRegistrarBase;

/**
 * Registers WP Engine Site Migration's abilities.
 */
class AbilitiesRegistrar extends AbilitiesRegistrarBase {

	/**
	 * @inheritDoc
	 */
	public function get_category_label() {
		return __( 'WP Engine Site Migration', 'wp-migrate-db' );
	}

	/**
	 * @inheritDoc
	 */
	public function get_category_description() {
		return __( 'Inspect, run, and manage migrations of this site to WP Engine or Flywheel.', 'wp-migrate-db' );
	}
}
