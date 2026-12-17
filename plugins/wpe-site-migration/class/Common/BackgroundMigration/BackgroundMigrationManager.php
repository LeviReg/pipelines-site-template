<?php

namespace DeliciousBrains\WPMDB\Common\BackgroundMigration;

use DeliciousBrains\WPMDB\Common\Http\Http;
use DeliciousBrains\WPMDB\Common\Http\WPMDBRestAPIServer;
use DeliciousBrains\WPMDB\Common\MigrationPersistence\Persistence;
use DeliciousBrains\WPMDB\Common\MigrationState\StateFactory;
use DeliciousBrains\WPMDB\Common\Settings\Settings;
use DeliciousBrains\WPMDB\Common\Transfers\Files\Transport\TransportManager;
use Exception;
use UnexpectedValueException;
use WP_Error;
use WP_REST_Request;

/**
 * Background Migration Manager
 *
 * Start, stop, pause, resume and get information about background migrations.
 */
class BackgroundMigrationManager {
	/**
	 * The cron schedule identifier used for health checks.
	 */
	const CRON_INTERVAL_IDENTIFIER = WPMDB_OPTION_PREFIX . 'migration_cron_interval';

	/**
	 * The last migration user meta key.
	 */
	const LAST_MIGRATION_IDENTIFIER = WPMDB_OPTION_PREFIX . "last_migration";

	/**
	 * @var WPMDBRestAPIServer
	 */
	private $rest_API_server;

	/**
	 * @var Http
	 */
	private $http;

	/**
	 * @var Settings
	 */
	private $settings;

	/**
	 * An array of registered migrations that can be run.
	 *
	 * @var BackgroundMigration[]
	 */
	private $migrations = [];

	/**
	 * @var bool|Callable
	 */
	private $callable_shutdown_handler = false;

	/**
	 * Instantiate the Background Migration Manager.
	 *
	 * @param WPMDBRestAPIServer $rest_API_server
	 * @param Http               $http
	 */
	public function __construct(
		WPMDBRestAPIServer $rest_API_server,
		Http $http,
		Settings $settings
	) {
		$this->rest_API_server = $rest_API_server;
		$this->http            = $http;
		$this->settings        = $settings;

		// Set a single cron schedule for all migration types as only one can be run at a time.
		add_filter( 'cron_schedules', array( $this, 'schedule_cron_healthcheck' ) );
		add_filter( self::CRON_INTERVAL_IDENTIFIER, [ $this, 'filter_get_cron_interval' ] );

		// Keep track of updates to the batch item.
		add_filter( 'wpmdb_task_item', [ $this, 'save_last_migration' ], 10, 3 );

		// Maybe add basic auth credentials to requests
		add_filter( 'http_request_args', [ $this, 'filter_basic_auth_credentials' ], 10, 2 );

		// Allow a background migration shutdown handler to be (un)registered.
		add_action( 'wpmdb_register_background_shutdown_handler', array( $this, 'register_shutdown_handler' ), 10, 2 );
		add_action( 'wpmdb_unregister_background_shutdown_handler', array( $this, 'unregister_shutdown_handler' ) );

		// Check whether migration is in a state where it needs to be forcefully terminated.
		add_filter( 'wpmdb_task_item', [ $this, 'maybe_terminate' ], 99, 3 );

		// Ensure last migration record is updated on cancel.
		add_action( 'wpmdb_migration_canceled', [ $this, 'handle_migration_canceled' ] );

		// Enable retrieving migration info from any part of the plugin.
		add_filter( 'wpmdb_get_background_migrations_info', [ $this, 'get_background_migrations_info' ], 5 );
		add_filter( 'wpmdb_get_stage_desc', [ $this, 'filter_get_stage_desc' ], 10, 4 );
	}

	/**
	 * Register the service provider.
	 *
	 * @return void
	 */
	public function register() {
		// Background migration processes must be instantiated early to handle dispatched callback.
		$this->register_migrations();

		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_filter( 'wpmdb_data', [ $this, 'filter_wpmdb_data' ] );
		add_filter( 'wpmdb_usage_tracking_update_data', [ $this, 'filter_wpmdb_usage_tracking_update_data' ] );
		add_action( 'wpmdb_recursive_scan', [ $this, 'refresh_process_lock' ] );
		add_action( 'wpmdb_transfer_table_chunk', [ $this, 'refresh_process_lock' ] );
		add_action( 'wpmdb_pre_process_table_data', [ $this, 'refresh_process_lock' ] );
		add_filter( 'wpmdb_should_continue', [ $this, 'filter_should_continue' ] );
	}

	/**
	 * Register available background migrations.
	 *
	 * @return void
	 */
	private function register_migrations() {
		/**
		 * Register background migrations.
		 *
		 * @param BackgroundMigration[] $migrations
		 *
		 * @returns BackgroundMigration[]
		 */
		$migrations = apply_filters( 'wpmdb_register_background_migrations', [] );

		foreach ( $migrations as $type => $migration ) {
			if (
				is_a(
					$migration,
					'DeliciousBrains\WPMDB\Common\BackgroundMigration\BackgroundMigration'
				)
			) {
				$this->migrations[ $type ] = $migration;
			}
		}
	}

	/**
	 * Returns the file transport method name from the current migration state.
	 *
	 * @param string $migration_id
	 *
	 * @return mixed|null
	 */
	private function get_migration_file_transport_method( $migration_id ) {
		try {
			$current_migration = StateFactory::create( 'current_migration' )->load_state( $migration_id );

			return $current_migration->get( TransportManager::TRANSPORT_METHOD_PROPERTY );
		} catch ( UnexpectedValueException $exception ) {
			return null;
		}
	}

	/**
	 * Returns if the default transport method is confirmed to be working.
	 *
	 * @param string $migration_id
	 *
	 * @return bool|null
	 */
	private function get_migration_file_transport_default_method_confirmed( $migration_id ) {
		try {
			$current_migration = StateFactory::create( 'current_migration' )->load_state( $migration_id );

			return $current_migration->get( TransportManager::TRANSPORT_DEFAULT_METHOD_CONFIRMED );
		} catch ( UnexpectedValueException $exception ) {
			return null;
		}
	}

	/**
	 * Get the migration next health check schedule.
	 *
	 * @param string $identifier
	 *
	 * @return int|false
	 */
	private function get_migration_health_check_cron_schedule( $identifier ) {
		return wp_next_scheduled( $identifier . '_cron' );
	}

	/**
	 * Register the REST routes for the background migration manager.
	 *
	 * @return void
	 */
	public function register_routes() {
		$this->rest_API_server->registerRestRoute(
			'migration',
			[
				'methods'  => 'GET',
				'callback' => [ $this, 'ajax_get_migration' ],
			]
		);

		$this->rest_API_server->registerRestRoute(
			'migration',
			[
				'methods'  => 'POST',
				'callback' => [ $this, 'ajax_update_migration' ],
				'args'     => [
					'action'       => [
						'description' => esc_html__(
							'The action to perform, one of "start", "cancel", "pause_resume".',
							'wp-migrate-db'
						),
						'type'        => 'string',
						'required'    => true,
					],
					'type'         => [
						'description' => esc_html__(
							'The type of migration to perform the action on, e.g. "export", "find_replace" etc.',
							'wp-migrate-db'
						),
						'type'        => 'string',
						'required'    => true,
					],
					'migration_id' => [
						'description' => esc_html__(
							'The ID of the current migration, only required when starting a migration.',
							'wp-migrate-db'
						),
						'type'        => 'string',
						'required'    => false,
					],
				],
			]
		);

		// A DELETE endpoint to enable dismissing a user's last migration.
		$this->rest_API_server->registerRestRoute(
			'delete-migration',
			[
				'methods'  => 'POST',
				'callback' => [ $this, 'ajax_delete_migration' ],
				'args'     => [
					'migration_id' => [
						'description' => esc_html__(
							'The ID of the migration to be dismissed.',
							'wp-migrate-db'
						),
						'type'        => 'string',
						'required'    => true,
					],
				],
			]
		);
	}

	/**
	 * Get information about the currently running migration.
	 *
	 * @return void
	 */
	public function ajax_get_migration() {
		$info = $this->get_background_migrations_info();

		// Use this UI initiated request to potentially terminate an AWOL migration.
		if ( $this->maybe_terminate_awol_migration( $info ) ) {
			$info = $this->get_background_migrations_info();
		}

		$this->http->end_ajax( $info );
	}

	/**
	 * Control the currently running migration.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return void
	 */
	public function ajax_update_migration( WP_REST_Request $request ) {
		$data = $request->get_json_params();

		if ( empty( $data['action'] ) ) {
			$this->http->end_ajax(
				new WP_Error(
					'missing-action',
					__( 'Action not supplied.', 'wp-migrate-db' )
				)
			);

			return;
		}

		if ( empty( $data['type'] ) ) {
			$this->http->end_ajax(
				new WP_Error(
					'missing-type',
					__( 'Type not supplied.', 'wp-migrate-db' )
				)
			);

			return;
		}

		$data['migration_id'] = ! empty( $data['migration_id'] ) ? $data['migration_id'] : null;

		$result = $this->perform_action(
			$data['type'],
			$data['action'],
			$data['migration_id']
		);

		if ( is_wp_error( $result ) || ! is_bool( $result ) ) {
			$this->http->end_ajax( $result );

			return;
		}

		// Try and get currently active migration to respond with.
		$migration = $this->get_active_migration();

		if (
			is_a(
				$migration,
				'DeliciousBrains\WPMDB\Common\BackgroundMigration\BackgroundMigration'
			)
		) {
			$migration = $migration->get_info();
		} else {
			$migration = false;
		}

		$response = array(
			'ok'        => $result,
			'migration' => $migration,
		);

		$this->http->end_ajax( $response );
	}

	/**
	 * Dismiss the last migration's details.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return void
	 * @throws Exception
	 */
	public function ajax_delete_migration( WP_REST_Request $request ) {
		$data = $request->get_json_params();

		if ( empty( $data['migration_id'] ) ) {
			$this->http->end_ajax(
				new WP_Error(
					'missing-migration-id',
					__( 'Migration ID not supplied.', 'wp-migrate-db' )
				)
			);

			return;
		}

		$this->dismiss_and_delete_migration( $data['migration_id'] );

		// Reply with same data as GET migration, which will include updated last_migration.
		$this->ajax_get_migration();
	}

	/**
	 * Dismiss and delete the last migration.
	 *
	 * @param string|false $migration_id Optional migration ID to verify is last migration to dismiss.
	 *
	 * @return void
	 */
	public function dismiss_and_delete_migration( $migration_id = false ) {
		$last_migration = $this->get_last_migration();

		// Data not in a state that we can dismiss.
		if (
			! is_array( $last_migration ) ||
			empty( $last_migration['finished'] ) ||
			! empty( $last_migration['dismissed'] ) ||
			empty( $last_migration['migration_id'] )
		) {
			return;
		}

		// Validate migration ID if given.
		if ( ! empty( $migration_id ) && $migration_id !== $last_migration['migration_id'] ) {
			return;
		}

		$last_migration['dismissed'] = true;

		$this->update_last_migration( $last_migration );

		// Clean up the migration data.
		Persistence::cleanupStateOptions();

		$active_migration = $this->get_active_migration();

		if ( ! empty( $active_migration ) ) {
			$active_migration->delete();
		}

		// For anything that needs to be done after a migration is dismissed.
		do_action( 'wpmdb_migration_dismissed' );
	}

	/**
	 * Get currently registered background migrations.
	 *
	 * @return BackgroundMigration[]
	 */
	public function get_migrations() {
		return $this->migrations;
	}

	/**
	 * Get migration.
	 *
	 * @param string $type
	 *
	 * @return BackgroundMigration|false
	 */
	public function get_migration( $type ) {
		if ( empty( $type ) ) {
			return false;
		}

		if ( array_key_exists( $type, $this->migrations ) ) {
			return $this->migrations[ $type ];
		}

		return false;
	}

	/**
	 * Get the currently active migration, or false if none active.
	 *
	 * @return BackgroundMigration|false
	 */
	public function get_active_migration() {
		foreach ( $this->get_migrations() as $migration ) {
			if ( $migration->is_active() ) {
				return $migration;
			}
		}

		return false;
	}

	/**
	 * Try and perform the requested action for a migration identified by its type.
	 *
	 * @param string      $type         Migration type, e.g. "export", "find_replace" etc.
	 * @param string      $action       One of "start", "cancel" or "pause_resume".
	 * @param string|null $migration_id Optional Migration ID, required for "start" action.
	 *
	 * @return bool|WP_Error
	 */
	public function perform_action( $type, $action, $migration_id = null ) {
		$migration = $this->get_migration( $type );

		if (
			! is_a(
				$migration,
				'DeliciousBrains\WPMDB\Common\BackgroundMigration\BackgroundMigration'
			)
		) {
			return new WP_Error(
				'invalid-type',
				sprintf( __( 'Invalid migration type "%s" supplied.', 'wp-migrate-db' ), $type )
			);
		}

		if (
			! in_array( $action, array( 'start', 'cancel', 'pause_resume' ) ) ||
			! method_exists( $migration, 'handle_' . $action )
		) {
			return new WP_Error(
				'invalid-action',
				__( 'Invalid action supplied.', 'wp-migrate-db' )
			);
		}

		$active_migration = $this->get_active_migration();

		// Only one migration can be running or interacted with at once, noop out.
		if (
			! empty( $active_migration ) &&
			(
				'start' === $action ||
				$migration->get_type() !== $active_migration->get_type()
			)
		) {
			return false;
		}

		// When starting a background migration we need to set the Migration ID.
		if ( 'start' === $action ) {
			if ( empty( $migration_id ) ) {
				return new WP_Error(
					'missing-migration-id',
					__( 'Migration ID not supplied.', 'wp-migrate-db' )
				);
			}

			if ( false === $migration->set_current_migration_state( $migration_id ) ) {
				return new WP_Error(
					'invalid-migration-id',
					__(
						'Data for Migration ID could not be loaded.',
						'wp-migrate-db'
					)
				);
			}
		}

		// Set current migration state before handling the action
		if ( empty( $migration->get_current_migration_state() ) ) {
			$migration->set_current_migration_state( $migration_id );
		}

		call_user_func( array( $migration, 'handle_' . $action ) );

		return true;
	}

	/**
	 * Schedule the cron healthcheck job.
	 *
	 * @handles cron_schedules
	 *
	 * @param mixed $schedules Schedules.
	 *
	 * @return mixed
	 */
	public function schedule_cron_healthcheck( $schedules ) {
		if ( property_exists( $this, 'cron_interval' ) ) {
			$interval = apply_filters( self::CRON_INTERVAL_IDENTIFIER, $this->cron_interval );
		} else {
			$interval = apply_filters( self::CRON_INTERVAL_IDENTIFIER, 1 );
		}

		$interval = is_int( $interval ) && 0 < $interval ? $interval : 1;

		if ( 1 === $interval ) {
			$display = __( 'Every Minute' );
		} else {
			$display = sprintf( __( 'Every %d Minutes' ), $interval );
		}

		// Adds an "Every NNN Minute(s)" schedule to the existing cron schedules.
		$schedules[ self::CRON_INTERVAL_IDENTIFIER ] = array(
			'interval' => MINUTE_IN_SECONDS * $interval,
			'display'  => $display,
		);

		return $schedules;
	}

	/**
	 * Ensure healthcheck cron interval is set to 1 minute by default.
	 *
	 * @param int $interval
	 *
	 * @return int
	 */
	public function filter_get_cron_interval( $interval ) {
		return 1;
	}

	/**
	 * Parse a task item value that is about to be updated to save the last migration for the initiating user.
	 *
	 * @param array|bool|WP_Error      $item       The background migration batch item.
	 * @param BackgroundMigration|null $migration  The background migration.
	 * @param string                   $identifier The background migration process identifier.
	 *
	 * @return array|bool|WP_Error
	 */
	public function save_last_migration( $item, $migration, $identifier ) {
		if (
			is_wp_error( $item ) ||
			! is_array( $item ) ||
			! isset( $item['started_by'], $item['started_at'], $item['migration_id'], $item['total'], $item['stages'] ) ||
			empty( $migration )
		) {
			return $item;
		}

		$last_migration  = $this->get_last_migration();
		$processed_bytes = 0;
		$target_bytes    = 0;

		if (
			empty( $last_migration ) ||
			! is_array( $last_migration ) ||
			empty( $last_migration['migration_id'] ) ||
			$last_migration['migration_id'] !== $item['migration_id']
		) {
			$last_migration              = $item;
			$last_migration['type']      = $migration::get_type();
			$last_migration['dismissed'] = false;
		} else {
			$target_bytes    = $last_migration['total']['target_bytes'];
			$processed_bytes = $last_migration['total']['processed_bytes'];
			$last_migration  = array_merge( $last_migration, $item );
		}

		$last_migration['updated_at'] = time();

		// Calculate the target bytes change
		if ( $target_bytes !== $item['total']['target_bytes'] ) {
			$last_migration['target_bytes_change']     = $item['total']['target_bytes'] - $target_bytes;
			$last_migration['target_bytes_changed_at'] = $last_migration['updated_at'];
		}

		// Calculate the processed bytes change
		if ( $processed_bytes !== $item['total']['processed_bytes'] ) {
			$last_migration['processed_bytes_change']     = $item['total']['processed_bytes'] - $processed_bytes;
			$last_migration['processed_bytes_changed_at'] = $last_migration['updated_at'];
		}

		// Check if the process lock exists
		$process_lock_value = BackgroundMigrationProcess::get_migration_process_lock( $identifier );

		if ( ! empty( $process_lock_value ) ) {
			$last_migration['process_locked_at'] = (int) array_slice( explode( ' ', $process_lock_value ), -1 )[0];
			$last_migration['process_locked']    = true;
		} else {
			$last_migration['process_locked'] = false;
		}

		// Check if the health check cron is scheduled
		$health_check_schedule = $this->get_migration_health_check_cron_schedule( $identifier );

		if ( ! empty( $health_check_schedule ) ) {
			$last_migration['healthcheck_cron_scheduled_for'] = $health_check_schedule;
			$last_migration['healthcheck_cron_scheduled']     = true;
		} else {
			$last_migration['healthcheck_cron_scheduled'] = false;
		}

		$last_migration['file_transport_method'] = $this->get_migration_file_transport_method( $item['migration_id'] );

		$last_migration['file_transport_default_method_confirmed'] = $this->get_migration_file_transport_default_method_confirmed( $item['migration_id'] );

		// Catch last update where migration either completed or errored out.
		if ( empty( $last_migration['finished'] ) && ( BackgroundMigrationProcess::all_stages_processed( $item ) || BackgroundMigrationProcess::has_errors( $item ) ) ) {
			$last_migration['finished']    = true;
			$last_migration['finished_at'] = $last_migration['updated_at'];
			$last_migration['success']     = BackgroundMigrationProcess::all_stages_processed( $item );
		}

		$this->update_last_migration( $last_migration );

		return $item;
	}

	/**
	 * Get last migration's data if it exists.
	 *
	 * NOTE: Directly queries the database so that parallel processes can see
	 *       the changes without caching getting in the way.
	 *
	 * @return false|array
	 */
	private function get_last_migration() {
		global $wpdb;

		if ( is_multisite() ) {
			$last_migration = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_value FROM $wpdb->sitemeta WHERE meta_key = %s LIMIT 1",
					self::LAST_MIGRATION_IDENTIFIER
				)
			);
		} else {
			$last_migration = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM $wpdb->options WHERE option_name = %s LIMIT 1",
					self::LAST_MIGRATION_IDENTIFIER
				)
			);
		}

		if ( ! empty( $last_migration ) && is_string( $last_migration ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			$last_migration = @unserialize( $last_migration );
		}

		if ( empty( $last_migration ) || ! is_array( $last_migration ) ) {
			return false;
		}

		return $last_migration;
	}

	/**
	 * Updates the last migration user meta entry.
	 *
	 * @param array $data Data to be saved.
	 *
	 * @return void
	 */
	private function update_last_migration( $data ) {
		// Bust the cache by deleting and then updating, otherwise later routines won't see changes.
		delete_site_option( self::LAST_MIGRATION_IDENTIFIER );
		update_site_option( self::LAST_MIGRATION_IDENTIFIER, $data );
	}

	/**
	 * Get data for both the active migration, and the last migration.
	 *
	 * @handles wpmdb_get_background_migrations_info
	 *
	 * @param array|mixed $info Filtered info.
	 *
	 * @return array
	 */
	public function get_background_migrations_info( $info = [] ) {
		$data = [
			'active_migration' => false,
			'last_migration'   => $this->get_last_migration(),
			'settings'         => $this->settings->get_settings(),
		];

		// This function should be the start of the possibly filtered data,
		// and it's priority is early, but to be safe, we'll merge possible
		// existing data.
		if ( ! empty( $info ) && is_array( $info ) ) {
			$data = array_merge( $info, $data );
		}

		// Add a couple of pseudo settings.
		$data['settings']['key_expires_timestamp']    = Settings::key_expires_timestamp();
		$data['settings']['key_expires_sql_datetime'] = Settings::key_expires_sql_datetime();

		$active_migration = $this->get_active_migration();

		if (
			! empty( $active_migration ) &&
			is_a(
				$active_migration,
				'DeliciousBrains\WPMDB\Common\BackgroundMigration\BackgroundMigration'
			)
		) {
			$data['active_migration'] = $active_migration->get_info();
		}

		if ( ! empty( $data['last_migration']['type'] ) ) {
			$last_migration = $this->get_migration( $data['last_migration']['type'] );

			$data['last_migration'] = $this->add_display_info_to_task_item(
				$data['last_migration'],
				$last_migration
			);
		}

		if ( ! empty( $data['active_migration']['current_task'] ) ) {
			$data['active_migration']['current_task'] = $this->add_display_info_to_task_item(
				$data['active_migration']['current_task'],
				$active_migration
			);
		}

		return $data;
	}

	/**
	 * Add information useful for display to a task item.
	 *
	 * @param array               $task_item Task data to be updated with display info.
	 * @param BackgroundMigration $migration Background migration instance for task.
	 *
	 * @return array
	 */
	private function add_display_info_to_task_item( array $task_item, BackgroundMigration $migration ) {
		$task_item['type']                            = $migration->get_type();
		$task_item['strings']['type_name']            = $migration->get_type_name();
		$task_item['phase']                           = BackgroundMigration::get_current_phase( $task_item );
		$task_item['strings']['phase_name']           = BackgroundMigration::get_current_phase_name( $task_item['phase'] );
		$task_item['current_stage']                   = BackgroundMigration::get_current_stage( $task_item );
		$task_item['strings']['current_stage_name']   = BackgroundMigration::get_current_stage_name( $task_item );
		$task_item['strings']['current_stage_desc']   = $migration->get_stage_desc(
			$task_item['phase'],
			$task_item['current_stage']
		);
		$task_item['last_phase']                      = BackgroundMigration::get_last_phase( $task_item );
		$task_item['strings']['last_phase_name']      = BackgroundMigration::get_last_phase_name( $task_item );
		$task_item['last_stage']                      = BackgroundMigration::get_last_stage( $task_item );
		$task_item['strings']['last_stage_name']      = BackgroundMigration::get_last_stage_name( $task_item );
		$task_item['strings']['last_stage_desc']      = $migration->get_stage_desc(
			$task_item['last_phase'],
			$task_item['last_stage']
		);
		$task_item['activity_status']                 = $migration->get_activity_status();
		$task_item['strings']['activity_status_name'] = BackgroundMigration::get_activity_status_name( $task_item['activity_status'] );

		$current_migration = StateFactory::create( 'current_migration' )->load_state( $task_item['migration_id'] )->get_state();

		if ( ! empty( $current_migration['selected_existing_profile'] ) && ! empty( $current_migration['profile_name'] ) ) {
			$task_item['profile_id']   = $current_migration['selected_existing_profile'];
			$task_item['profile_name'] = $current_migration['profile_name'];
		}

		$state_data = Persistence::getStateData();

		if ( ! empty( $state_data['url'] ) ) {
			$task_item['url'] = $state_data['url'];
		}

		// If the migration is finished, update the activity status with the result.
		if ( ! empty( $task_item['finished'] ) ) {
			if ( empty( $task_item['success'] ) && BackgroundMigrationProcess::has_errors( $task_item ) ) {
				$task_item['activity_status']                 = 'failed';
				$task_item['strings']['activity_status_name'] = _x( 'Failed', 'Completion state', 'wp-migrate-db' );
			} elseif ( empty( $task_item['success'] ) && ! empty( $task_item['cancelled'] ) ) {
				$task_item['activity_status']                 = 'cancelled';
				$task_item['strings']['activity_status_name'] = _x( 'Cancelled', 'Completion state', 'wp-migrate-db' );
			} elseif ( empty( $task_item['success'] ) ) {
				$task_item['activity_status']                 = 'incomplete';
				$task_item['strings']['activity_status_name'] = _x( 'Incomplete', 'Completion state', 'wp-migrate-db' );
			} else {
				$task_item['activity_status']                 = 'complete';
				$task_item['strings']['activity_status_name'] = _x( 'Complete', 'Completion state', 'wp-migrate-db' );
			}
		}

		return $task_item;
	}

	/**
	 * Adds the currently active migration info to the wpmdb_data localized object.
	 *
	 * @param array $data
	 *
	 * @return array
	 * @handles wpmdb_data
	 */
	public function filter_wpmdb_data( $data ) {
		$migration_id = null;
		$info         = $this->get_background_migrations_info();

		if ( $this->maybe_terminate_awol_migration( $info ) ) {
			$info = $this->get_background_migrations_info();
		}

		$data = array_merge( $data, $info );

		if ( ! empty( $data['active_migration']['current_task']['migration_id'] ) ) {
			$migration_id = $data['active_migration']['current_task']['migration_id'];
		} elseif ( ! empty( $data['last_migration']['migration_id'] ) ) {
			$migration_id = $data['last_migration']['migration_id'];
		}

		if ( ! empty( $migration_id ) ) {
			$data['migration_state'] = [
				'current_migration' => StateFactory::create( 'current_migration' )->load_state( $migration_id )->get_state(),
				'remote_site'       => StateFactory::create( 'remote_site' )->load_state( $migration_id )->get_state(),
			];
		}

		return $data;
	}

	/**
	 * Filters http request arguments and adds the current request's basic auth credentials to the
	 * site's own loopback requests (queue dispatch and WP-Cron), so they get past a basic auth prompt.
	 *
	 * The credentials come from PHP_AUTH_USER/PHP_AUTH_PW on the request being handled and are never
	 * stored. Each request in a chain therefore passes them on to the next one.
	 *
	 * @param array  $r
	 * @param string $url
	 *
	 * @handle http_request_args
	 *
	 * @return array
	 */
	public function filter_basic_auth_credentials( $r, $url ) {
		if ( ! isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
			return $r;
		}

		$user     = (string) $_SERVER['PHP_AUTH_USER'];
		$password = (string) $_SERVER['PHP_AUTH_PW'];

		if ( '' === $user || '' === $password ) {
			return $r;
		}

		// This filter sees every outgoing request, so only send credentials to this site's own host.
		// Comparing the whole host (not a prefix) rejects hosts like "example.org.attacker.test".
		$host      = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$home_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$site_host = strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) );

		if ( '' === $host || ( $host !== $home_host && $host !== $site_host ) ) {
			return $r;
		}

		$headers = isset( $r['headers'] ) ? $r['headers'] : [];

		if ( ! is_array( $headers ) ) {
			return $r;
		}

		// Never replace an Authorization header that is already on the request.
		foreach ( array_keys( $headers ) as $name ) {
			if ( 'authorization' === strtolower( (string) $name ) ) {
				return $r;
			}
		}

		$r['headers']['Authorization'] = 'Basic ' . base64_encode( $user . ':' . $password );

		return $r;
	}

	/**
	 * Filters batch information into the usage tracking data.
	 *
	 * @param array $data
	 *
	 * @handle wpmdb_usage_tracking_update_data
	 *
	 * @return array
	 */
	public function filter_wpmdb_usage_tracking_update_data( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$data['batch_data'] = $this->get_last_migration();

		return $data;
	}

	/**
	 * Register a shutdown handler.
	 *
	 * @param Callable $callable
	 * @param array    $args
	 *
	 * @return void
	 */
	public function register_shutdown_handler( $callable, $args ) {
		if ( is_callable( $callable ) ) {
			$this->callable_shutdown_handler = $callable;

			register_shutdown_function( array( $this, 'shutdown_handler' ), $args );
		} else {
			$this->unregister_shutdown_handler();
		}
	}

	/**
	 * Unregister the current shutdown handler.
	 *
	 * @return void
	 */
	public function unregister_shutdown_handler() {
		$this->callable_shutdown_handler = false;
	}

	/**
	 * Proxy shutdown handler that calls the real shutdown handler.
	 *
	 * @param array $args
	 *
	 * @return void
	 */
	public function shutdown_handler( $args ) {
		if ( false !== $this->callable_shutdown_handler && is_callable( $this->callable_shutdown_handler ) ) {
			$callable = $this->callable_shutdown_handler;
			$callable( $args );
		}
	}

	/**
	 * Get the user that started the currently active migration.
	 *
	 * Will fall back to current user.
	 *
	 * @return int
	 */
	public function active_migration_started_by() {
		$user_id          = get_current_user_id();
		$active_migration = $this->get_active_migration();

		if ( empty( $active_migration ) ) {
			return $user_id;
		}

		if ( ! is_a( $active_migration, BackgroundMigration::class ) ) {
			return $user_id;
		}

		$migration_info = $active_migration->get_info();

		if ( is_array( $migration_info ) && ! empty( $migration_info['current_task']['started_by'] ) ) {
			$user_id = $migration_info['current_task']['started_by'];
		}

		return $user_id;
	}

	/**
	 * Should the current migration be terminated?
	 *
	 * @param array|bool|WP_Error      $item       The background migration batch item.
	 * @param BackgroundMigration|null $migration  The background migration.
	 * @param string                   $identifier The background migration process identifier.
	 *
	 * @return array|bool|WP_Error
	 */
	public function maybe_terminate( $item, $migration, $identifier ) {
		if ( ! is_array( $item ) || empty( $item ) ) {
			return $item;
		}

		$last_migration = $this->get_last_migration();

		$limit = min(
			max(
				(int) apply_filters( 'wpmdb_stuck_timeout_minutes', 4 ) * MINUTE_IN_SECONDS,
				2 * MINUTE_IN_SECONDS
			),
			HOUR_IN_SECONDS
		);

		if ( $this->is_stuck( $last_migration, $limit ) ) {
			$error = new WP_Error(
				'migration-stuck',
				sprintf(
					__( 'The migration was terminated after %d minutes without progress.', 'wp-migrate-db' ),
					$limit / MINUTE_IN_SECONDS
				),
				$last_migration
			);

			BackgroundMigrationProcess::add_error_to_item( $error, $item );
			$item = $this->save_last_migration( $item, $migration, $identifier );
		}

		return $item;
	}

	/**
	 * Check last migration if active migration missing to see if it needs terminating.
	 *
	 * @param array $info
	 *
	 * @return bool
	 */
	private function maybe_terminate_awol_migration( $info ) {
		// Make sure we're ok to proceed, and that last migration has
		// all the data we'd normally need from a task item in order to
		// check and terminate the migration.
		if (
			! empty( $info['active_migration'] ) ||
			! empty( $info['last_migration']['finished'] ) ||
			! empty( $info['last_migration']['dismissed'] ) ||
			empty( $info['last_migration']['started_by'] ) ||
			empty( $info['last_migration']['started_at'] ) ||
			empty( $info['last_migration']['updated_at'] ) ||
			empty( $info['last_migration']['migration_id'] ) ||
			empty( $info['last_migration']['type'] ) ||
			empty( $info['last_migration']['stages'] ) ||
			! isset( $info['last_migration']['total'] )
		) {
			return false;
		}

		$item      = $info['last_migration'];
		$migration = $this->get_migration( $item['type'] );

		if ( empty( $migration ) ) {
			return false;
		}

		$identifier = $migration->get_background_process_identifier();

		if ( empty( $identifier ) ) {
			return false;
		}

		// Pretend task/cron just fired and updated the item/last migration.
		// This ensures timestamps are as needed, and validates/upgrades data.
		$item = $this->save_last_migration( $item, $migration, $identifier );

		if ( empty( $item ) || ! is_array( $item ) ) {
			return false;
		}

		// Now we can try and terminate the stale migration.
		$item = $this->maybe_terminate( $item, $migration, $identifier );

		// No error, nothing changed.
		if ( empty( $item ) || ! is_array( $item ) || ! BackgroundMigrationProcess::has_errors( $item ) ) {
			return false;
		}

		// Make absolutely sure the last migration is now finished too.
		$last_migration = $this->get_last_migration();

		if ( ! empty( $last_migration['finished'] ) ) {
			do_action( 'wpmdb_track_migration_error', BackgroundMigrationProcess::get_error( $item ) );
			do_action( 'wpmdb_migration_failed', $item['migration_id'] );

			return true;
		}

		return false;
	}

	/**
	 * Does the migration look to be stuck?
	 *
	 * @param array|bool $last_migration
	 * @param int        $limit          How many minutes without progress is considered stuck.
	 *
	 * @return bool
	 */
	private function is_stuck( $last_migration, $limit ) {
		// Sanity check to make sure we don't accidentally terminate too early.
		if (
			empty( $last_migration ) ||
			! is_array( $last_migration ) ||
			! empty( $last_migration['finished'] ) ||
			empty( $last_migration['started_at'] ) ||
			! is_int( $last_migration['started_at'] ) ||
			empty( $last_migration['updated_at'] ) ||
			! is_int( $last_migration['updated_at'] ) ||
			empty( $limit ) ||
			! is_int( $limit )
		) {
			return false;
		}

		$timeout = $last_migration['updated_at'] - $limit;

		// Not stuck, started more recently than timeout.
		if ( $last_migration['started_at'] > $timeout ) {
			return false;
		}

		// Stuck, no target bytes or processing recorded since start.
		if (
			empty( $last_migration['target_bytes_changed_at'] ) &&
			empty( $last_migration['processed_bytes_changed_at'] )
		) {
			return true;
		}

		// Stuck, target bytes has invalid format.
		if (
			! empty( $last_migration['target_bytes_changed_at'] ) &&
			! is_int( $last_migration['target_bytes_changed_at'] )
		) {
			return true;
		}

		// Stuck, processed bytes has invalid format.
		if (
			! empty( $last_migration['processed_bytes_changed_at'] ) &&
			! is_int( $last_migration['processed_bytes_changed_at'] )
		) {
			return true;
		}

		// Stuck, no target bytes within timeout and processing not started.
		if (
			! empty( $last_migration['target_bytes_changed_at'] ) &&
			empty( $last_migration['processed_bytes_changed_at'] ) &&
			$last_migration['target_bytes_changed_at'] < $timeout
		) {
			return true;
		}

		// Stuck, processing started but there have been no updates within timeout.
		if (
			! empty( $last_migration['target_bytes_changed_at'] ) &&
			! empty( $last_migration['processed_bytes_changed_at'] ) &&
			$last_migration['processed_bytes_changed_at'] < $timeout
		) {
			return true;
		}

		return false;
	}

	/**
	 * If there is an active migration, refresh its process lock.
	 *
	 * This should only be called when there's a long-running process
	 * that can't be safely paused and resumed and might end up conflicting
	 * with a healthcheck run.
	 *
	 * @return void
	 *
	 * @handles wpmdb_recursive_scan
	 * @handles wpmdb_transfer_table_chunk
	 * @handles wpmdb_pre_process_table_data
	 */
	public function refresh_process_lock() {
		$migration = $this->get_active_migration();

		if ( ! empty( $migration ) ) {
			$migration->refresh_process_lock();
		}
	}

	/**
	 * Should any processing continue?
	 *
	 * @param bool $continue
	 *
	 * @return bool
	 *
	 * @handles wpmdb_should_continue
	 */
	public function filter_should_continue( $continue ) {
		$migration = $this->get_active_migration();

		if ( ! empty( $migration ) ) {
			return $migration->should_continue();
		}

		return $continue;
	}

	/**
	 * When cancelling, the last migration record doesn't get a chance
	 * to be updated as finished, so we need to do it here.
	 *
	 * @handles wpmdb_migration_canceled
	 *
	 * @return void
	 */
	public function handle_migration_canceled() {
		$last_migration = $this->get_last_migration();

		if ( ! empty( $last_migration['started_by'] ) && empty( $last_migration['finished'] ) ) {
			$last_migration['updated_at']  = time();
			$last_migration['finished']    = true;
			$last_migration['finished_at'] = $last_migration['updated_at'];
			$last_migration['success']     = false;
			$last_migration['cancelled']   = true;
			$this->update_last_migration( $last_migration );
		}
	}

	/**
	 * Get a string that describes the stage in the context of the phase and the type of migration.
	 *
	 * @handles wpmdb_get_stage_desc
	 *
	 * @param mixed  $desc  Filter description for stage.
	 * @param string $type  Migration type, a.k.a key.
	 * @param string $phase Phase name, a.k.a. key.
	 * @param string $stage Stage name, a.k.a. key.
	 *
	 * @return mixed|string
	 */
	public function filter_get_stage_desc( $desc, $type, $phase, $stage ) {
		if ( empty( $type ) || empty( $phase ) || empty( $stage ) ) {
			return $desc;
		}

		$migration = $this->get_migration( $type );

		if ( empty( $migration ) ) {
			return $desc;
		}

		return $migration->get_stage_desc( $phase, $stage );
	}
}
