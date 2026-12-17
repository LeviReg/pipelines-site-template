<?php

namespace DeliciousBrains\WPMDB\Common\Abilities;

use DeliciousBrains\WPMDB\Common\BackgroundMigration\BackgroundMigrationManager;

/**
 * Returns the active and last background migration as the background migration API reports them.
 */
class GetMigrationStatusAbility extends AbstractAbility {

	/**
	 * @var BackgroundMigrationManager
	 */
	private $background_migration_manager;

	/**
	 * @param BackgroundMigrationManager $background_migration_manager
	 */
	public function __construct( BackgroundMigrationManager $background_migration_manager ) {
		$this->background_migration_manager = $background_migration_manager;
	}

	/**
	 * @inheritDoc
	 */
	public function get_name() {
		return 'get-migration-status';
	}

	/**
	 * @inheritDoc
	 */
	public function get_label() {
		return __( 'Get migration status', 'wp-migrate-db' );
	}

	/**
	 * @inheritDoc
	 */
	public function get_description() {
		return __(
			'Returns the running migration and the most recent one, each false when there is none. Use it to check the progress or outcome of a migration. Never includes plugin settings or connection keys.',
			'wp-migrate-db'
		);
	}

	/**
	 * @inheritDoc
	 */
	public function get_output_schema() {
		return [
			'type'                 => 'object',
			'properties'           => [
				'active_migration' => [
					'type'        => [ 'object', 'boolean' ],
					'description' => __(
						'The running migration, or false. Has is_active, is_queued, is_processing, is_paused and is_cancelled, and the running task in current_task. current_task has current_stage, total processed_bytes and target_bytes, and stages with per-stage progress and errors.',
						'wp-migrate-db'
					),
				],
				'last_migration'   => [
					'type'        => [ 'object', 'boolean' ],
					'description' => __(
						'The most recent migration record, or false. It is kept after the migration finishes until the next one starts. Once finished, it has finished, success, and activity_status (failed, cancelled, incomplete or complete); errors are under stages[].errors. dismissed is true once the user has acknowledged the result in the UI.',
						'wp-migrate-db'
					),
				],
			],
			'required'             => [ 'active_migration', 'last_migration' ],
			'additionalProperties' => false,
		];
	}

	/**
	 * @inheritDoc
	 */
	public function get_annotations() {
		return [
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		];
	}

	/**
	 * Active and last migration, without the plugin settings the API returns alongside them.
	 *
	 * @param array|null $input
	 *
	 * @return array
	 */
	public function execute( $input = null ) {
		$info = $this->background_migration_manager->get_background_migrations_info();

		return [
			'active_migration' => empty( $info['active_migration'] ) ? false : $info['active_migration'],
			'last_migration'   => empty( $info['last_migration'] ) ? false : $info['last_migration'],
		];
	}
}
