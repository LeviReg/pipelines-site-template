<?php

namespace DeliciousBrains\WPMDB\Common\Abilities;

use DeliciousBrains\WPMDB\Common\Error\ErrorLog;
use DeliciousBrains\WPMDB\Common\Migration\MigrationHelper;

/**
 * Returns the site's migration error log, as shown in the plugin's Help tab.
 */
class GetErrorLogAbility extends AbstractAbility {

	/**
	 * @var MigrationHelper
	 */
	private $migration_helper;

	/**
	 * @var ErrorLog
	 */
	private $error_log;

	/**
	 * @param MigrationHelper $migration_helper
	 * @param ErrorLog        $error_log
	 */
	public function __construct( MigrationHelper $migration_helper, ErrorLog $error_log ) {
		$this->migration_helper = $migration_helper;
		$this->error_log        = $error_log;
	}

	/**
	 * @inheritDoc
	 */
	public function get_name() {
		return 'get-error-log';
	}

	/**
	 * @inheritDoc
	 */
	public function get_label() {
		return __( 'Get error log', 'wp-migrate-db' );
	}

	/**
	 * @inheritDoc
	 */
	public function get_description() {
		return __(
			'Returns the migration error log for this site. Use it to find out why a migration failed.',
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
				'error_log' => [
					'type'        => 'string',
					'description' => __(
						'The log, oldest entry first. Each entry starts with a dated header, then the migration ID, intent, stages, and the error. Older entries are dropped once the log reaches about 1MB.',
						'wp-migrate-db'
					),
				],
			],
			'required'             => [ 'error_log' ],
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
	 * The error log with this site's connection key redacted.
	 *
	 * @param array|null $input
	 *
	 * @return array
	 */
	public function execute( $input = null ) {
		$connection = $this->migration_helper->get_connection_info();
		$key        = isset( $connection[1] ) ? (string) $connection[1] : '';
		$log        = $this->error_log->load_error_log();

		return [
			'error_log' => self::redact_connection_key( is_string( $log ) ? $log : '', $key ),
		];
	}

	/**
	 * Replace every occurrence of a connection key in an error log.
	 *
	 * @param string $log
	 * @param string $key
	 *
	 * @return string
	 */
	private static function redact_connection_key( $log, $key ) {
		if ( ! is_string( $key ) || '' === $key ) {
			return $log;
		}

		return str_replace( $key, '[redacted]', $log );
	}
}
