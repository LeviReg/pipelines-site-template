<?php
/**
 * Persists audit events to a dedicated WordPress DB table.
 *
 * WordPress is the system of record for what actually happened on a given
 * site — ai-api's own logs cannot serve as independent evidence of what
 * a token was used for if ai-api itself is ever the thing under
 * investigation. This listens on the two audit action hooks
 * (wpe_auth_gateway_ability_used, wpe_auth_gateway_consent_attempt) fired by
 * GatewayVerifier and Consent, and writes every
 * attempt — success or failure — to a queryable table so a WP-admin page can
 * list them.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Class AuditLog
 */
class AuditLog {

	/**
	 * Current table schema version.
	 *
	 * @var string
	 */
	const SCHEMA_VERSION = '3';

	/**
	 * Schema version that added the `request` column.
	 *
	 * @var string
	 */
	const REQUEST_SCHEMA_VERSION = '2';

	/**
	 * Whether ensure_table() has already run this request.
	 *
	 * @var bool
	 */
	private $table_ensured = false;

	/**
	 * Event type: an ability list/run execution attempt.
	 *
	 * @var string
	 */
	const EVENT_ABILITY_USED = 'ability_used';

	/**
	 * Event type: a "Connect WordPress Account" consent bind attempt.
	 *
	 * @var string
	 */
	const EVENT_CONSENT_ATTEMPT = 'consent_attempt';

	/**
	 * Maximum number of rows retained. Oldest rows beyond this are pruned
	 * opportunistically, the same "no scheduled job as the sole mechanism"
	 * approach as the jti store, since WP-Cron cannot be relied on alone.
	 *
	 * @var int
	 */
	const MAX_ROWS = 10000;

	/**
	 * Maximum rows deleted per prune statement, matching the jti store batch cap.
	 *
	 * @var int
	 */
	const PRUNE_BATCH_SIZE = 500;

	/**
	 * Maximum delete batches run per maybe_prune() call so a large backlog
	 * is drained across multiple opportunistic calls instead of one request.
	 *
	 * @var int
	 */
	const MAX_PRUNE_BATCHES_PER_CALL = 5;

	/**
	 * VARCHAR column widths — keep insert payloads within schema limits so
	 * STRICT_TRANS_TABLES hosts do not silently drop audit rows.
	 */
	const MAX_EVENT_TYPE_LENGTH = 32;

	const MAX_ROUTE_TYPE_LENGTH = 16;

	const MAX_ABILITY_NAME_LENGTH = 255;

	const MAX_WPE_USER_SUBJECT_LENGTH = 191;

	const MAX_REASON_LENGTH = 191;

	const MAX_CLIENT_LENGTH = 32;

	const MAX_CLIENT_NAME_LENGTH = 64;

	/**
	 * Largest page {@see AuditLog::query_entries()} returns.
	 *
	 * @since 1.12.0
	 *
	 * @var int
	 */
	const MAX_QUERY_LIMIT = 500;

	/**
	 * Most rows {@see AuditLog::count_entries()} counts. The table is pruned
	 * to about MAX_ROWS, so this only bounds a backlog the pruner has not
	 * drained yet.
	 *
	 * @since 1.12.0
	 *
	 * @var int
	 */
	const MAX_COUNTED_ROWS = 50000;

	/**
	 * Columns {@see AuditLog::insert()} drops when the schema cannot hold them.
	 *
	 * @var array<string, string> Column name => schema version that added it.
	 */
	const OPTIONAL_COLUMNS = array(
		'request'     => self::REQUEST_SCHEMA_VERSION,
		'client'      => self::SCHEMA_VERSION,
		'client_name' => self::SCHEMA_VERSION,
	);

	/**
	 * Return the fully-qualified table name for the current site.
	 *
	 * @return string
	 */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'power_auth_gateway_audit_log';
	}

	/**
	 * Register the audit-hook listeners. Separate from the schema-creation
	 * activation step so tests can attach the listeners without touching the
	 * database.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'wpe_auth_gateway_ability_used', array( $this, 'record_ability_used' ) );
		add_action( 'wpe_auth_gateway_consent_attempt', array( $this, 'record_consent_attempt' ) );
	}

	/**
	 * Create (or upgrade) the audit log table. Idempotent.
	 *
	 * @return void
	 */
	public function activate() {
		if ( self::SCHEMA_VERSION === get_option( 'power_auth_audit_log_table_version', '' ) ) {
			return;
		}

		global $wpdb;

		// dbDelta() lives in wp-admin/includes/upgrade.php, which is not loaded
		// on a normal front-end request; require it only when it isn't already
		// available (this also lets the unit-test harness supply a stub).
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$table_name      = $this->table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_type VARCHAR(32) NOT NULL,
			success TINYINT(1) NOT NULL,
			wp_user_id BIGINT UNSIGNED NULL,
			route_type VARCHAR(16) NULL,
			ability_name VARCHAR(255) NULL,
			wpe_user_subject VARCHAR(191) NULL,
			reason VARCHAR(191) NULL,
			request longtext NULL,
			client VARCHAR(32) NULL,
			client_name VARCHAR(64) NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY event_type (event_type),
			KEY event_route_id (event_type,route_type,id)
		) {$charset_collate};";

		dbDelta( $sql );

		// Only record the schema version once the table and the newest columns
		// genuinely exist. On a host whose DB user lacks CREATE or ALTER
		// privilege, dbDelta() cannot create the table or add the column;
		// recording the version anyway would make ensure_table() short-circuit
		// forever, and every insert naming the missing column would fail.
		// Leaving the version unset lets a later request retry, and
		// has_column() keeps rows flowing without the columns meanwhile. A
		// table that only reached the request column records that version, so
		// request snapshots keep working while the client columns are retried.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Table-existence check by exact name ($wpdb->prefix + a hardcoded literal), not user input.
		if ( $table_name !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) ) {
			return;
		}

		$steps   = array(
			self::REQUEST_SCHEMA_VERSION => array( 'request' ),
			self::SCHEMA_VERSION         => array( 'client', 'client_name' ),
		);
		$reached = '';
		foreach ( $steps as $version => $columns ) {
			if ( ! $this->columns_exist( $table_name, $columns ) ) {
				break;
			}
			$reached = (string) $version;
		}

		if ( '' !== $reached ) {
			update_option( 'power_auth_audit_log_table_version', $reached, false );
		}
	}

	/**
	 * Whether every named column exists on the table.
	 *
	 * @param string        $table_name Table name.
	 * @param array<string> $columns    Column names.
	 *
	 * @return bool
	 */
	private function columns_exist( string $table_name, array $columns ): bool {
		global $wpdb;

		foreach ( $columns as $column ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Column-existence check by exact name ($wpdb->prefix + a hardcoded literal), not user input.
			if ( $column !== $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table_name, $column ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the table is known to have the `request` column.
	 *
	 * @return bool
	 */
	private function has_request_column(): bool {
		return $this->schema_reached( self::REQUEST_SCHEMA_VERSION );
	}

	/**
	 * Whether the table is known to have the `client` and `client_name` columns.
	 *
	 * @return bool
	 */
	private function has_client_columns(): bool {
		return $this->schema_reached( self::SCHEMA_VERSION );
	}

	/**
	 * Whether activate() has confirmed at least the given schema version.
	 *
	 * @param string $version Schema version.
	 *
	 * @return bool
	 */
	private function schema_reached( string $version ): bool {
		$recorded = (string) get_option( 'power_auth_audit_log_table_version', '' );

		return '' !== $recorded && version_compare( $recorded, $version, '>=' );
	}

	/**
	 * Lazily ensure the table exists, at most once per request, at the point
	 * of use rather than on every plugin load. activate() is idempotent and
	 * self-heals a stale schema left by, e.g., a Composer version bump that
	 * shipped a schema change without reactivation.
	 *
	 * @return void
	 */
	private function ensure_table() {
		if ( $this->table_ensured ) {
			return;
		}

		$this->activate();
		$this->table_ensured = true;
	}

	/**
	 * Drop the audit log table. Called from plugin uninstall cleanup.
	 *
	 * @return void
	 */
	public function uninstall() {
		global $wpdb;

		$table_name = $this->table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall-time table drop; table name is $wpdb->prefix + a hardcoded literal, not user input, and cannot be a prepared placeholder.
		$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );

		delete_option( 'power_auth_audit_log_table_version' );
	}

	/**
	 * Record an ability execution attempt (list/run).
	 *
	 * @param array<string, mixed> $context {success, route_type, ability_name, wp_user_id, reason, time, client?, client_name?}.
	 *
	 * @return void
	 */
	public function record_ability_used( array $context ) {
		$this->insert(
			$this->with_client(
				$this->with_request(
					array(
						'event_type'   => self::EVENT_ABILITY_USED,
						'success'      => ! empty( $context['success'] ) ? 1 : 0,
						'wp_user_id'   => isset( $context['wp_user_id'] ) ? (int) $context['wp_user_id'] : null,
						'route_type'   => isset( $context['route_type'] ) ? (string) $context['route_type'] : '',
						'ability_name' => isset( $context['ability_name'] ) ? (string) $context['ability_name'] : '',
						'reason'       => isset( $context['reason'] ) ? (string) $context['reason'] : '',
					),
					$context
				),
				$context
			)
		);
	}

	/**
	 * Record a "Connect WordPress Account" consent bind attempt.
	 *
	 * @param array<string, mixed> $context {success, wpe_user_subject, wp_user_id, reason, time}.
	 *
	 * @return void
	 */
	public function record_consent_attempt( array $context ) {
		$this->insert(
			$this->with_request(
				array(
					'event_type'       => self::EVENT_CONSENT_ATTEMPT,
					'success'          => ! empty( $context['success'] ) ? 1 : 0,
					'wp_user_id'       => isset( $context['wp_user_id'] ) && '' !== $context['wp_user_id'] ? (int) $context['wp_user_id'] : null,
					'wpe_user_subject' => isset( $context['wpe_user_subject'] ) ? (string) $context['wpe_user_subject'] : '',
					'reason'           => isset( $context['reason'] ) ? (string) $context['reason'] : '',
				),
				$context
			)
		);
	}

	/**
	 * Return the most recent audit log entries, newest first.
	 *
	 * @param int $limit Maximum rows to return.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function recent_entries( int $limit = 100 ): array {
		$this->ensure_table();

		global $wpdb;

		$table_name = $this->table_name();

		$columns = 'id, event_type, success, wp_user_id, route_type, ability_name, wpe_user_subject, reason, created_at';
		if ( $this->has_request_column() ) {
			$columns .= ', request';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading recent audit rows for the admin display; no WP API equivalent.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$columns} FROM {$table_name} ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and column list are hardcoded literals, not user input; interpolated separately from the prepared LIMIT value.
				max( 1, $limit )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Return one page of entries matching the filters, newest first.
	 *
	 * Filters (all optional):
	 * - `event_type`: exact event type, e.g. {@see AuditLog::EVENT_ABILITY_USED}.
	 * - `route_type`: exact route type, e.g. `run`.
	 * - `success`: true or false; omitted or null matches both.
	 * - `client`: exact client slug. Matches nothing on a table without the
	 *   client column.
	 * - `before_id`: only rows with a smaller id, for keyset batching.
	 *
	 * Every row has the client columns (null when not recorded or not yet in
	 * the schema). `request` is selected only when `$include_request` is true
	 * and the schema has it.
	 *
	 * @since 1.12.0
	 *
	 * @param array<string, mixed> $filters         Filters, see above.
	 * @param int                  $limit           Maximum rows, capped at MAX_QUERY_LIMIT.
	 * @param int                  $offset          Rows to skip.
	 * @param bool                 $include_request Whether to read stored request snapshots.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function query_entries( array $filters, int $limit, int $offset = 0, bool $include_request = false ): array {
		$this->ensure_table();

		$where = $this->where_args( $filters );
		if ( null === $where ) {
			return array();
		}

		global $wpdb;

		list( $event_type, $route_type, $success, $client, $before_id ) = $where;

		$table  = $this->table_name();
		$limit  = max( 1, min( self::MAX_QUERY_LIMIT, $limit ) );
		$offset = max( 0, $offset );

		// Each placeholder pair below is "(filter unset OR column matches)":
		// MySQL folds the constant half away, so the remaining predicate can
		// use the event_type/route_type/id index. A table not yet on the
		// client schema is read with SELECT * and no client predicate, so a
		// missing column cannot fail the query: MySQL resolves every column
		// name before folding, so even an unset client filter would. Its rows
		// simply lack client values.
		if ( ! $this->has_client_columns() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged read of the custom audit table for the admin display; no WP API equivalent.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ( '' = %s OR event_type = %s ) AND ( '' = %s OR route_type = %s ) AND ( -1 = %d OR success = %d ) AND ( 0 = %d OR id < %d ) ORDER BY id DESC LIMIT %d OFFSET %d", $table, $event_type, $event_type, $route_type, $route_type, $success, $success, $before_id, $before_id, $limit, $offset ), ARRAY_A );
		} elseif ( ! $include_request ) {
			// WHERE matches the SELECT * below and both queries in count_entries().
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged read of the custom audit table for the admin display; no WP API equivalent.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, event_type, success, wp_user_id, route_type, ability_name, wpe_user_subject, reason, client, client_name, created_at FROM %i WHERE ( '' = %s OR event_type = %s ) AND ( '' = %s OR route_type = %s ) AND ( -1 = %d OR success = %d ) AND ( '' = %s OR client = %s ) AND ( 0 = %d OR id < %d ) ORDER BY id DESC LIMIT %d OFFSET %d", $table, $event_type, $event_type, $route_type, $route_type, $success, $success, $client, $client, $before_id, $before_id, $limit, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged read of the custom audit table for the admin display; no WP API equivalent.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ( '' = %s OR event_type = %s ) AND ( '' = %s OR route_type = %s ) AND ( -1 = %d OR success = %d ) AND ( '' = %s OR client = %s ) AND ( 0 = %d OR id < %d ) ORDER BY id DESC LIMIT %d OFFSET %d", $table, $event_type, $event_type, $route_type, $route_type, $success, $success, $client, $client, $before_id, $before_id, $limit, $offset ), ARRAY_A );
		}

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$shaped = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$row += array(
				'client'      => null,
				'client_name' => null,
			);
			if ( ! $include_request ) {
				unset( $row['request'] );
			}
			$shaped[] = $row;
		}

		return $shaped;
	}

	/**
	 * Count entries matching the filters of {@see AuditLog::query_entries()},
	 * up to MAX_COUNTED_ROWS.
	 *
	 * The table is pruned to about MAX_ROWS rows, so the count reads a bounded
	 * slice of the event_type/route_type/id index.
	 *
	 * @since 1.12.0
	 *
	 * @param array<string, mixed> $filters Filters.
	 *
	 * @return int
	 */
	public function count_entries( array $filters ): int {
		$this->ensure_table();

		$where = $this->where_args( $filters );
		if ( null === $where ) {
			return 0;
		}

		global $wpdb;

		list( $event_type, $route_type, $success, $client, $before_id ) = $where;

		// As in query_entries(), a table without the client column is counted
		// with no client predicate.
		if ( $this->has_client_columns() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded count over the custom audit table for admin paging; no WP API equivalent.
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ( SELECT id FROM %i WHERE ( '' = %s OR event_type = %s ) AND ( '' = %s OR route_type = %s ) AND ( -1 = %d OR success = %d ) AND ( '' = %s OR client = %s ) AND ( 0 = %d OR id < %d ) LIMIT %d ) AS matched", $this->table_name(), $event_type, $event_type, $route_type, $route_type, $success, $success, $client, $client, $before_id, $before_id, self::MAX_COUNTED_ROWS ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded count over the custom audit table for admin paging; no WP API equivalent.
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ( SELECT id FROM %i WHERE ( '' = %s OR event_type = %s ) AND ( '' = %s OR route_type = %s ) AND ( -1 = %d OR success = %d ) AND ( 0 = %d OR id < %d ) LIMIT %d ) AS matched", $this->table_name(), $event_type, $event_type, $route_type, $route_type, $success, $success, $before_id, $before_id, self::MAX_COUNTED_ROWS ) );
		}

		return max( 0, (int) $count );
	}

	/**
	 * Placeholder values for the shared WHERE clause, or null when the filters
	 * can match nothing.
	 *
	 * @param array<string, mixed> $filters Filters.
	 *
	 * @return array{0: string, 1: string, 2: int, 3: string, 4: int}|null Event type, route type, success (-1 for either), client, before id.
	 */
	private function where_args( array $filters ): ?array {
		$event_type = isset( $filters['event_type'] ) && is_string( $filters['event_type'] ) ? $filters['event_type'] : '';
		$route_type = isset( $filters['route_type'] ) && is_string( $filters['route_type'] ) ? $filters['route_type'] : '';
		$client     = isset( $filters['client'] ) && is_string( $filters['client'] ) ? $filters['client'] : '';
		$success    = -1;
		if ( isset( $filters['success'] ) && is_bool( $filters['success'] ) ) {
			$success = $filters['success'] ? 1 : 0;
		}
		$before_id = isset( $filters['before_id'] ) && is_int( $filters['before_id'] ) ? max( 0, $filters['before_id'] ) : 0;

		if ( '' !== $client && ! $this->has_client_columns() ) {
			return null;
		}

		return array( $event_type, $route_type, $success, $client, $before_id );
	}

	/**
	 * Remove every stored request snapshot, keeping the rest of each row.
	 *
	 * Call this when request capture is turned off so parameters captured
	 * while it was on do not outlive the opt-in.
	 *
	 * @since 1.12.0
	 *
	 * @return bool False when the UPDATE failed, so stored snapshots may
	 *              remain. True otherwise, including when nothing was stored
	 *              or the table never had the column.
	 */
	public function clear_requests(): bool {
		$this->ensure_table();

		if ( ! $this->has_request_column() ) {
			return true;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk clear of one column on the custom audit table; no WP API equivalent. The table is an %i identifier placeholder.
		return false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET request = NULL WHERE request IS NOT NULL', $this->table_name() ) );
	}

	/**
	 * Attach encoded method parameters when the caller captured them.
	 *
	 * The capture itself is opt-in via `wpe_auth_audit_capture_request`. Rows
	 * written while that filter is off omit the column.
	 *
	 * @param array<string, mixed> $fields  Column values.
	 * @param array<string, mixed> $context Hook context.
	 * @return array<string, mixed>
	 */
	private function with_request( array $fields, array $context ): array {
		if ( ! isset( $context['request'] ) || ! is_array( $context['request'] ) ) {
			return $fields;
		}

		$encoded = RequestSnapshot::encode( $context['request'] );
		if ( '' === $encoded ) {
			return $fields;
		}

		$fields['request'] = $encoded;

		return $fields;
	}

	/**
	 * Attach the calling client named by the verified gateway token, if any.
	 *
	 * `client` is a short slug and is reduced to `[a-z0-9_-]`. `client_name`
	 * is display text with control characters removed. Both are capped to
	 * their column widths. Empty values leave the column NULL.
	 *
	 * @param array<string, mixed> $fields  Column values.
	 * @param array<string, mixed> $context Hook context.
	 * @return array<string, mixed>
	 */
	private function with_client( array $fields, array $context ): array {
		$client = isset( $context['client'] ) && is_string( $context['client'] ) ? (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $context['client'] ) ) : '';
		if ( '' !== $client ) {
			$fields['client'] = substr( $client, 0, self::MAX_CLIENT_LENGTH );
		}

		$name = isset( $context['client_name'] ) && is_string( $context['client_name'] ) ? sanitize_text_field( $context['client_name'] ) : '';
		if ( '' !== $name ) {
			$fields['client_name'] = $this->truncate_string( $name, self::MAX_CLIENT_NAME_LENGTH );
		}

		return $fields;
	}

	/**
	 * Insert one audit row, stamping created_at, and opportunistically prune
	 * old rows once the table exceeds MAX_ROWS.
	 *
	 * @param array<string, mixed> $fields Column values (created_at is added here).
	 *
	 * @return void
	 */
	private function insert( array $fields ) {
		$this->ensure_table();

		global $wpdb;

		$fields               = $this->sanitize_insert_fields( $fields );
		$fields['created_at'] = current_time( 'mysql', true );

		// The request and client columns are optional. Never lose the audit
		// row because of them: skip each until the schema is confirmed to have
		// it, and retry without all of them if the insert still fails.
		$minimal = $fields;
		foreach ( self::OPTIONAL_COLUMNS as $column => $version ) {
			unset( $minimal[ $column ] );
			if ( array_key_exists( $column, $fields ) && ! $this->schema_reached( $version ) ) {
				unset( $fields[ $column ] );
			}
		}
		$attempts = $minimal === $fields ? array( $fields ) : array( $fields, $minimal );

		$result = false;
		foreach ( $attempts as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit log write; no WP API equivalent for a custom table.
			$result = $wpdb->insert( $this->table_name(), $row );
			if ( false !== $result ) {
				break;
			}
		}

		if ( false === $result ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional server-side logging when audit persistence fails.
			error_log(
				sprintf(
					'wpe-auth-core audit log: insert failed for event_type=%1$s (last_error=%2$s)',
					$fields['event_type'] ?? '',
					$wpdb->last_error ?? ''
				)
			);
			return;
		}

		$this->maybe_prune();
	}

	/**
	 * Truncate string columns to their VARCHAR widths before insert.
	 *
	 * @param array<string, mixed> $fields Row data.
	 *
	 * @return array<string, mixed>
	 */
	private function sanitize_insert_fields( array $fields ): array {
		if ( isset( $fields['event_type'] ) ) {
			$fields['event_type'] = $this->truncate_string( (string) $fields['event_type'], self::MAX_EVENT_TYPE_LENGTH );
		}

		if ( isset( $fields['route_type'] ) ) {
			$fields['route_type'] = $this->truncate_string( (string) $fields['route_type'], self::MAX_ROUTE_TYPE_LENGTH );
		}

		if ( isset( $fields['ability_name'] ) ) {
			$fields['ability_name'] = $this->truncate_string( (string) $fields['ability_name'], self::MAX_ABILITY_NAME_LENGTH );
		}

		if ( isset( $fields['wpe_user_subject'] ) ) {
			$fields['wpe_user_subject'] = $this->truncate_string( (string) $fields['wpe_user_subject'], self::MAX_WPE_USER_SUBJECT_LENGTH );
		}

		if ( isset( $fields['reason'] ) ) {
			$fields['reason'] = $this->truncate_string( (string) $fields['reason'], self::MAX_REASON_LENGTH );
		}

		return $fields;
	}

	/**
	 * Truncate a string to a maximum length, appending ellipsis if truncated.
	 *
	 * @param string $value      The string to truncate.
	 * @param int    $max_length Maximum allowed length.
	 *
	 * @return string Truncated string.
	 */
	private function truncate_string( string $value, int $max_length ): string {
		if ( mb_strlen( $value ) <= $max_length ) {
			return $value;
		}

		return mb_substr( $value, 0, $max_length - 3 ) . '...';
	}

	/**
	 * Opportunistically prune the oldest rows once the table exceeds
	 * MAX_ROWS, on a small fraction of inserts.
	 *
	 * @return void
	 */
	private function maybe_prune() {
		if ( 0 !== wp_rand( 0, 49 ) ) {
			return;
		}

		global $wpdb;

		$table_name = $this->table_name();

		$batches = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opportunistic pruning to bound audit log table growth; no WP API equivalent.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table_name} WHERE id NOT IN (SELECT id FROM (SELECT id FROM {$table_name} ORDER BY id DESC LIMIT %d) AS keep_ids) LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is not user input; interpolated separately from the prepared values.
					self::MAX_ROWS,
					self::PRUNE_BATCH_SIZE
				)
			);
			++$batches;
		} while (
			false !== $deleted
			&& $deleted >= self::PRUNE_BATCH_SIZE
			&& $batches < self::MAX_PRUNE_BATCHES_PER_CALL
		);
	}
}
