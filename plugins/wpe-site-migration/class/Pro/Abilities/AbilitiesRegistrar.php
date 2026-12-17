<?php

namespace DeliciousBrains\WPMDB\Pro\Abilities;

use DeliciousBrains\WPMDB\Common\Abilities\AbilitiesRegistrarBase;

/**
 * Registers WP Migrate's abilities.
 */
class AbilitiesRegistrar extends AbilitiesRegistrarBase {

	/**
	 * @inheritDoc
	 */
	public function get_category_label() {
		return __( 'WP Migrate', 'wp-migrate-db' );
	}

	/**
	 * @inheritDoc
	 */
	public function get_category_description() {
		return __( 'Inspect, run, and manage site migrations.', 'wp-migrate-db' );
	}
}
