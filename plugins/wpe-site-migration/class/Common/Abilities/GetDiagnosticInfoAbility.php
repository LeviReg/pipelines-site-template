<?php

namespace DeliciousBrains\WPMDB\Common\Abilities;

use DeliciousBrains\WPMDB\Common\Error\ErrorLog;

/**
 * Returns the site's diagnostic information, as shown in the plugin's Help tab.
 */
class GetDiagnosticInfoAbility extends AbstractAbility {

	/**
	 * @var ErrorLog
	 */
	private $error_log;

	/**
	 * @param ErrorLog $error_log
	 */
	public function __construct( ErrorLog $error_log ) {
		$this->error_log = $error_log;
	}

	/**
	 * @inheritDoc
	 */
	public function get_name() {
		return 'get-diagnostic-info';
	}

	/**
	 * @inheritDoc
	 */
	public function get_label() {
		return __( 'Get diagnostic info', 'wp-migrate-db' );
	}

	/**
	 * @inheritDoc
	 */
	public function get_description() {
		return __(
			'Returns diagnostic information about this site and its server. Use it to check whether the site can run a migration or to troubleshoot one that failed.',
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
				'diagnostic_info' => [
					'type'        => 'object',
					'description' => __(
						'Diagnostic information grouped by topic: site URLs, database and database server, WordPress version, multisite setup, migration plugin versions and settings, web server, PHP limits and extensions, debug settings, relevant constants, the active theme, and active and must-use plugins.',
						'wp-migrate-db'
					),
				],
			],
			'required'             => [ 'diagnostic_info' ],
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
	 * Diagnostic information grouped by topic.
	 *
	 * @param array|null $input
	 *
	 * @return array
	 */
	public function execute( $input = null ) {
		return [
			'diagnostic_info' => $this->error_log->get_diagnostic_info(),
		];
	}
}
