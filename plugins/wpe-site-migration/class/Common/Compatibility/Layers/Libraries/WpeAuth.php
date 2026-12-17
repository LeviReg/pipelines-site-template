<?php

namespace DeliciousBrains\WPMDB\Common\Compatibility\Layers\Libraries;

/**
 * Library compatibility for wpe-auth.
 *
 * Will be loaded from the common LibraryCompatibilityManager.
 */
class WpeAuth extends AbstractLibrary {
	/**
	 * Option names written by wpe-auth. These describe this site's connection
	 * and hold key material, so they must not be copied to another site.
	 *
	 * @var string[]
	 */
	const OPTION_NAMES = [
		// Identity and key material.
		'wpe_auth_private_key',
		'wpe_auth_public_key',
		'wpe_auth_algorithm',
		'wpe_auth_keypair_format_version',
		'wpe_auth_client_id',
		'wpe_auth_key_id',
		'wpe_auth_registered',
		'wpe_auth_client_scope',
		'wpe_auth_registered_site_url',
		'wpe_auth_project_id',
		'wpe_auth_project_name',
		'wpe_auth_registration_access_token',
		'wpe_auth_registration_client_uri',
		'wpe_auth_site_id',
		'wpe_auth_site_hmac_secret',
		'wpe_auth_connection_milestones',
		'wpe_auth_account_id',

		// Per-site state and environment.
		'wpe_auth_known_scopes',
		'wpe_auth_dismissed_scopes',
		'wpe_auth_copy_detected',
		'wpe_auth_revocation_reason',
		'wpe_auth_heartbeat_last_attempt',
		'wpe_auth_heartbeat_last_success',
		'wpe_auth_heartbeat_lock',
		'wpe_auth_registration_last_refresh',
		'wpe_auth_abilities_dirty',
		'wpe_auth_abilities_hash',
		'wpe_auth_abilities_last_sync',
		'wpe_auth_active_environment',
		'wpe_auth_service_url',
		'wpe_auth_service_public_url',
		'wpe_auth_oauth_ext_base_url',
		'wpe_auth_console_url',
		'wpe_ai_gateway_url',
		'wpe_auth_lifecycle_buffer',
		'wpe_auth_autoload_migrated',

		// wpe-auth only creates its tables when these are unset, so they must
		// stay with TABLE_NAMES.
		'power_auth_jti_table_version',
		'power_auth_audit_log_table_version',

		// Cached access token, copied if the user turns off "Exclude transients".
		'_transient_wpe_auth_access_token',
		'_transient_timeout_wpe_auth_access_token',
	];

	/**
	 * Table names (without the DB prefix) created by wpe-auth. These hold
	 * site-specific data, so they must not be copied to another site.
	 *
	 * @var string[]
	 */
	const TABLE_NAMES = [
		'power_auth_gateway_audit_log',
		'power_auth_gateway_jti',
	];

	/**
	 * Initialise the compatibility.
	 *
	 * Registers even when the library is not loaded. Compatibility mode can
	 * deactivate plugins during a migration.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'wpmdb_excluded_options', [ $this, 'filter_excluded_options' ] );
		add_filter( 'wpmdb_preserved_options', [ $this, 'filter_preserved_options' ] );
		add_filter( 'wpmdb_always_exclude_table_any_site', [ $this, 'filter_always_exclude_table_any_site' ] );
	}

	/**
	 * Exclude wpe-auth options from migration and export.
	 *
	 * @param array $options
	 *
	 * @return array
	 * @handles wpmdb_excluded_options
	 */
	public function filter_excluded_options( $options ) {
		return $this->append_option_names( $options );
	}

	/**
	 * Preserve wpe-auth options on the destination.
	 *
	 * @param array $options
	 *
	 * @return array
	 * @handles wpmdb_preserved_options
	 */
	public function filter_preserved_options( $options ) {
		return $this->append_option_names( $options );
	}

	/**
	 * Exclude wpe-auth tables for every site from all migration operations.
	 *
	 * @param array $names
	 *
	 * @return array
	 * @handles wpmdb_always_exclude_table_any_site
	 */
	public function filter_always_exclude_table_any_site( $names ) {
		if ( ! is_array( $names ) ) {
			return $names;
		}

		$names = array_merge( $names, self::TABLE_NAMES );

		return array_values( array_unique( $names ) );
	}

	/**
	 * Append the wpe-auth option names, skipping any that are already present.
	 *
	 * @param array $options
	 *
	 * @return array
	 */
	private function append_option_names( $options ) {
		if ( ! is_array( $options ) ) {
			return $options;
		}

		$options = array_merge( $options, self::OPTION_NAMES );

		return array_values( array_unique( $options ) );
	}
}
