<?php
/**
 * Persistent, resumable state and lock for the sync engine.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the sync engine's cursor/progress in a non-autoloaded option and a
 * short-lived transient lock that prevents two requests syncing at once.
 *
 * @since 0.1.0
 */
class SyncState {

	/**
	 * Non-autoloaded option holding the sync cursor and progress.
	 *
	 * @var string
	 */
	const OPTION = 'wpe_kb_sync_state';

	/**
	 * Option name prefix for one failed document, suffixed with its post ID.
	 *
	 * Each failure is its own option so concurrent saves and sync batches
	 * cannot overwrite each other's updates, and so save hooks cannot replace a
	 * crawl cursor.
	 *
	 * @since 0.4.0
	 *
	 * @var string
	 */
	const DOCUMENT_FAILURE_PREFIX = 'wpe_kb_sync_document_failure_';

	/**
	 * Most failed documents recorded individually; more set an overflow flag.
	 *
	 * @since 0.4.0
	 *
	 * @var int
	 */
	const MAX_DOCUMENT_FAILURES = 500;

	/**
	 * Most passes clear_document_failures() makes over the failure records.
	 *
	 * @var int
	 */
	const MAX_CLEAR_PASSES = 10;

	/**
	 * Option holding the failure count last sent to the gateway.
	 *
	 * @since 0.4.0
	 *
	 * @var string
	 */
	const REPORTED_FAILURES = 'wpe_kb_sync_reported_failures';

	/**
	 * Option set once the crawl state's legacy `failed` list has been copied
	 * into per-post failure records.
	 *
	 * @since 0.4.0
	 *
	 * @var string
	 */
	const LEGACY_FAILURES_MIGRATED = 'wpe_kb_sync_legacy_failures_migrated';

	/**
	 * Option set once failures exceed {@see self::MAX_DOCUMENT_FAILURES}, so
	 * the count is reported as "at least" instead of growing without bound.
	 *
	 * @since 0.4.0
	 *
	 * @var string
	 */
	const DOCUMENT_FAILURES_OVERFLOW = 'wpe_kb_sync_document_failures_overflow';

	/**
	 * Transient key for the rolling sync lock.
	 *
	 * @var string
	 */
	const LOCK = 'wpe_kb_sync_lock';

	/**
	 * Lock lifetime in seconds. One batch must fit even against a gateway that
	 * answers every request at its timeout: two failure deletes (15 s each),
	 * several byte-bounded bulk requests (30 s each) and the document builds.
	 * A worker that dies holds the lock no longer than this.
	 *
	 * @var int
	 */
	const LOCK_TTL = 300;

	/**
	 * Token of the lock this instance holds, or '' when it holds none.
	 *
	 * @var string
	 */
	private $lock_token = '';

	/**
	 * Read the current state, normalised to a complete shape with defaults.
	 *
	 * @return array<string, mixed> Normalised state.
	 */
	public function get(): array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return array_merge( $this->defaults(), $stored );
	}

	/**
	 * Persist the state (non-autoloaded), stamping the change time.
	 *
	 * @param array<string, mixed> $state State to persist.
	 *
	 * @return array<string, mixed> The persisted state, including the stamped timestamp.
	 */
	public function save( array $state ): array {
		$state['timestamp'] = time();
		update_option( self::OPTION, $state, false );

		return $state;
	}

	/**
	 * Reset the state back to idle.
	 *
	 * @return void
	 */
	public function clear(): void {
		delete_option( self::OPTION );
		$this->clear_document_failures();
		// The reconcile's failure-retry cursor goes with the failures.
		delete_option( SyncEngine::RETRY_CURSOR );
	}

	/**
	 * Forget every recorded document failure and the overflow flag.
	 *
	 * @since 0.4.0
	 *
	 * @return void
	 */
	public function clear_document_failures(): void {
		// The cap is checked before a record is added, so concurrent saves can
		// leave a few more than document_failures() reads at once; read again
		// until none are left. Each pass deletes what it read, so this ends.
		for ( $pass = 0; $pass < self::MAX_CLEAR_PASSES; $pass++ ) {
			$post_ids = $this->document_failures();
			if ( empty( $post_ids ) ) {
				break;
			}
			foreach ( $post_ids as $post_id ) {
				delete_option( self::DOCUMENT_FAILURE_PREFIX . $post_id );
			}
		}
		delete_option( self::DOCUMENT_FAILURES_OVERFLOW );
	}

	/**
	 * Read unresolved document failures.
	 *
	 * @since 0.4.0
	 *
	 * @return int[] Post IDs to retry with a sync or post save.
	 */
	public function document_failures(): array {
		global $wpdb;

		$names = $wpdb->get_col(
			$wpdb->prepare(
				// Oldest first, so the records read are the same from call to call.
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT %d",
				$wpdb->esc_like( self::DOCUMENT_FAILURE_PREFIX ) . '%',
				self::MAX_DOCUMENT_FAILURES
			)
		);
		$ids = array();
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			$id = substr( (string) $name, strlen( self::DOCUMENT_FAILURE_PREFIX ) );
			if ( ctype_digit( $id ) && (int) $id > 0 ) {
				$ids[] = (int) $id;
			}
		}
		sort( $ids );

		return $ids;
	}

	/**
	 * Persist a document's latest outcome independently of the active crawl.
	 *
	 * @since 0.4.0
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $failed  Whether indexing failed.
	 *
	 * @return void
	 */
	public function record_document_result( int $post_id, bool $failed ): void {
		$option = self::DOCUMENT_FAILURE_PREFIX . $post_id;
		if ( ! $failed ) {
			delete_option( $option );

			return;
		}
		if ( false === get_option( $option, false ) && count( $this->document_failures() ) >= self::MAX_DOCUMENT_FAILURES ) {
			// The time it last overflowed, so a crawl can tell an overflow of its
			// own from one it found.
			update_option( self::DOCUMENT_FAILURES_OVERFLOW, time(), false );

			return;
		}
		// The document ID is kept so a post deleted before its document could be
		// removed can still be deleted from the index by that ID.
		$post     = get_post( $post_id );
		$existing = get_option( $option, false );
		$value    = is_string( $existing ) ? $existing : '';
		if ( $post instanceof \WP_Post ) {
			$value = DocumentBuilder::document_id( $post );
		}
		if ( $value !== $existing ) {
			update_option( $option, $value, false );
		}
	}

	/**
	 * The index document ID recorded with a post's failure.
	 *
	 * @since 0.4.0
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string Document ID, or empty when none was recorded.
	 */
	public function failure_document_id( int $post_id ): string {
		$value = get_option( self::DOCUMENT_FAILURE_PREFIX . $post_id, false );

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Copy failures an older plugin kept only in the crawl state into per-post
	 * records, once. Later failures are recorded per post as they happen, and a
	 * post repaired since then must not be marked failed again by a stale list.
	 *
	 * @since 0.4.0
	 *
	 * @param int[] $post_ids Failed post IDs from the crawl state.
	 *
	 * @return void
	 */
	public function migrate_legacy_failures( array $post_ids ): void {
		if ( false !== get_option( self::LEGACY_FAILURES_MIGRATED, false ) ) {
			return;
		}
		foreach ( $post_ids as $post_id ) {
			$this->record_document_result( $post_id, true );
		}
		update_option( self::LEGACY_FAILURES_MIGRATED, 1, false );
	}

	/**
	 * Mark many documents as indexed, touching only the ones that had failed.
	 *
	 * @since 0.4.0
	 *
	 * @param int[] $post_ids Post IDs that were indexed or no longer apply.
	 *
	 * @return void
	 */
	public function record_documents_succeeded( array $post_ids ): void {
		$failed = array_intersect( array_map( 'intval', $post_ids ), $this->document_failures() );
		foreach ( $failed as $post_id ) {
			delete_option( self::DOCUMENT_FAILURE_PREFIX . $post_id );
		}
	}

	/**
	 * Whether the failure count differs from the one last sent to the gateway.
	 * Never while a crawl runs: the count moves every batch and is reported once
	 * the crawl is over.
	 *
	 * @since 0.4.0
	 *
	 * @return bool
	 */
	public function failure_count_unreported(): bool {
		if ( Status::STATE_IN_PROGRESS === $this->get()['status'] ) {
			return false;
		}

		return self::failure_report( count( $this->document_failures() ), $this->document_failures_overflowed() )
			!== (string) get_option( self::REPORTED_FAILURES, '0' );
	}

	/**
	 * Remember the failure count the gateway now holds.
	 *
	 * @since 0.4.0
	 *
	 * @param int  $count Failure count in the metadata the gateway accepted.
	 * @param bool $more  Whether that metadata said more failed than were counted.
	 *
	 * @return void
	 */
	public function mark_failures_reported( int $count, bool $more = false ): void {
		update_option( self::REPORTED_FAILURES, self::failure_report( $count, $more ), false );
	}

	/**
	 * The failure report as stored: the count, and "+" when it is a minimum, so
	 * an overflow alone is a change to report.
	 *
	 * @param int  $count Failure count.
	 * @param bool $more  Whether more failed than were counted.
	 *
	 * @return string
	 */
	private static function failure_report( int $count, bool $more ): string {
		return $count . ( $more ? '+' : '' );
	}

	/**
	 * Whether failures overflowed at or after a time, such as during a crawl
	 * that started then.
	 *
	 * @since 0.4.0
	 *
	 * @param int $since Unix time.
	 *
	 * @return bool
	 */
	public function document_failures_overflowed_since( int $since ): bool {
		$stamp = get_option( self::DOCUMENT_FAILURES_OVERFLOW, false );

		return false !== $stamp && (int) $stamp >= $since;
	}

	/**
	 * Forget an overflow set before a time: a whole-site crawl that started
	 * then revisited every post, so it re-recorded whatever still fails.
	 *
	 * @since 0.4.0
	 *
	 * @param int $since Unix time the crawl started.
	 *
	 * @return void
	 */
	public function clear_failure_overflow_before( int $since ): void {
		if ( $this->document_failures_overflowed() && ! $this->document_failures_overflowed_since( $since ) ) {
			delete_option( self::DOCUMENT_FAILURES_OVERFLOW );
		}
	}

	/**
	 * Whether more documents failed than are recorded individually.
	 *
	 * @since 0.4.0
	 *
	 * @return bool
	 */
	public function document_failures_overflowed(): bool {
		return false !== get_option( self::DOCUMENT_FAILURES_OVERFLOW, false );
	}

	/**
	 * Whether every document carries the post identity
	 * (`metadata.wordpress_post_id`).
	 *
	 * @since 0.4.0
	 *
	 * @param array<string, mixed>|null $state State to judge, or null to read it.
	 *
	 * @return bool Whether a full sync with extractor 6 or later is recorded.
	 */
	public function post_identity_ready( ?array $state = null ): bool {
		$state = array_merge( $this->defaults(), $state ?? $this->get() );

		$version = is_string( $state['last_full_sync_extractor_version'] ) ? $state['last_full_sync_extractor_version'] : '';

		// Every document of a full sync from version 6 on carries the post ID; a
		// later extractor or element schema does not take it away.
		$number = ElementSchema::version_of( $version );

		return ctype_digit( $number ) && (int) $number >= DocumentBuilder::POST_IDENTITY_SINCE;
	}

	/**
	 * Return the site hash from the last successful whole-site sync.
	 *
	 * Incremental and partial syncs retain this marker so they cannot hide that
	 * documents still carry permalinks from an earlier site URL.
	 *
	 * @return string Last successful whole-site sync hash, or empty when unknown.
	 */
	public function last_full_sync_site_hash(): string {
		$state = $this->get();

		return is_string( $state['last_full_sync_site_hash'] ) ? $state['last_full_sync_site_hash'] : '';
	}

	/**
	 * Return the extractor version from the last successful whole-site sync.
	 *
	 * Empty for sites that have never completed a whole-site sync or that synced
	 * before extractor versioning was introduced.
	 *
	 * @return string Last extractor version, or empty string when unknown.
	 */
	public function last_full_sync_extractor_version(): string {
		$state = $this->get();

		return is_string( $state['last_full_sync_extractor_version'] ) ? $state['last_full_sync_extractor_version'] : '';
	}

	/**
	 * The element coverage of the last clean whole-site sync: the element
	 * schema and per-post cap every document was built with. Null when there
	 * was none, or when its extractor version is not the current one, so its
	 * documents may hold no elements at all. A schema changed since is a
	 * separate verdict, {@see SyncState::extractor_reindex_needed()}.
	 *
	 * @since 0.4.0
	 *
	 * @return array{elements: array<string, array<string, string>>, max: int}|null
	 */
	public function last_full_sync_element_coverage(): ?array {
		$state     = $this->get();
		$signature = is_string( $state['last_full_sync_extractor_version'] ) ? $state['last_full_sync_extractor_version'] : '';
		$coverage  = $state['last_full_sync_element_schema'];
		if (
			DocumentBuilder::EXTRACTOR_VERSION !== ElementSchema::version_of( $signature )
			|| ! is_array( $coverage ) || ! is_array( $coverage['elements'] ?? null ) || ! is_int( $coverage['max'] ?? null )
		) {
			return null;
		}

		return array(
			'elements' => $coverage['elements'],
			'max'      => $coverage['max'],
		);
	}

	/**
	 * Whether the indexed documents were built by another extractor than the
	 * current {@see ElementSchema::signature()} (the extractor version plus the
	 * element schema and limits) and need a reindex.
	 *
	 * Document failures are a separate signal ({@see self::document_failures()}):
	 * a reindex cannot fix a post the gateway keeps rejecting, so they must not
	 * keep the reindex request alive.
	 *
	 * The one source of this verdict: HealthInspector reports it as the
	 * `extractor_version` reindex reason and CollectionMetadata sends it to the
	 * gateway as `sync_status.reindex_needed`. A site URL change is a separate
	 * reason and does not count here.
	 *
	 * @since 0.4.0
	 *
	 * @param array<string, mixed>|null $state State to judge; null reads the stored state.
	 *
	 * @return bool Whether the documents need a reindex.
	 */
	public function extractor_reindex_needed( ?array $state = null ): bool {
		$state   = array_merge( $this->defaults(), $state ?? $this->get() );
		$version = is_string( $state['last_full_sync_extractor_version'] ) ? $state['last_full_sync_extractor_version'] : '';
		if ( '' !== $version ) {
			return ElementSchema::signature() !== $version;
		}

		// A whole-site sync recorded before extractor versioning existed.
		if ( '' !== (string) $state['last_full_sync_site_hash'] ) {
			return true;
		}

		return $this->documents_predate_extractor( $state );
	}

	/**
	 * Decide whether a site with no recorded whole-site sync holds documents
	 * built by an older extractor.
	 *
	 * The persisted provenance survives begin(), partial syncs, and restarts.
	 * Older markerless state is legacy unless it records a current-version
	 * first crawl; an empty state is a fresh site, not a legacy index.
	 *
	 * @since 0.4.0
	 *
	 * @param array<string, mixed>|null $state State to judge; null reads the stored state.
	 *
	 * @return bool Whether the documents need a reindex.
	 */
	public function documents_predate_extractor( ?array $state = null ): bool {
		$state = array_merge( $this->defaults(), $state ?? $this->get() );
		if ( null !== $state['documents_extractor_version'] ) {
			return ElementSchema::signature() !== (string) $state['documents_extractor_version'];
		}
		if ( 0 === (int) $state['timestamp'] ) {
			return false;
		}

		return empty( $state['whole_site_sync'] )
			|| ElementSchema::signature() !== (string) $state['sync_extractor_version'];
	}

	/**
	 * Whether a whole-site sync with the current extractor is in progress.
	 *
	 * @since 0.4.0
	 *
	 * @return bool
	 */
	public function current_whole_site_sync_running(): bool {
		$state = $this->get();

		return Status::STATE_IN_PROGRESS === $state['status']
			&& ! empty( $state['whole_site_sync'] )
			&& ElementSchema::signature() === (string) $state['sync_extractor_version'];
	}

	/**
	 * Attempt to acquire the sync lock.
	 *
	 * This is intentionally best-effort: the get/set transient pair is not
	 * atomic, so two concurrent WP-Cron workers can both pass the check and
	 * acquire the lock. The lock only guards against accidental overlap — the
	 * cost of a rare double-acquire is one batch page indexed twice, which is
	 * harmless because document upserts are idempotent (same id, same content).
	 * A self-expiring TTL guarantees the lock is never stuck if a worker dies.
	 *
	 * @return bool True when the lock was acquired, false when already held.
	 */
	public function acquire_lock(): bool {
		if ( false !== get_transient( self::LOCK ) ) {
			return false;
		}

		// A token per holder, so a worker whose lock expired cannot release the
		// lock another worker has taken since.
		$this->lock_token = bin2hex( random_bytes( 8 ) );
		set_transient( self::LOCK, $this->lock_token, self::LOCK_TTL );

		return true;
	}

	/**
	 * Whether this instance still holds the sync lock: it may have expired, and
	 * another worker taken it, during a slow batch.
	 *
	 * @since 0.4.0
	 *
	 * @return bool
	 */
	public function holds_lock(): bool {
		return '' !== $this->lock_token && get_transient( self::LOCK ) === $this->lock_token;
	}

	/**
	 * Release the sync lock, if this instance still holds it.
	 *
	 * @return void
	 */
	public function release_lock(): void {
		if ( $this->holds_lock() ) {
			delete_transient( self::LOCK );
		}
		$this->lock_token = '';
	}

	/**
	 * Default state shape.
	 *
	 * @return array<string, mixed> Defaults.
	 */
	private function defaults(): array {
		return array(
			'status'                           => Status::STATE_IDLE,
			'mode'                             => '',
			'post_types'                       => array(),
			'type_index'                       => 0,
			'page'                             => 1,
			'ids'                              => array(),
			'id_offset'                        => 0,
			'total'                            => 0,
			'synced'                           => 0,
			'rejected'                         => 0,
			'failed'                           => array(),
			'settle_after'                     => 0,
			'started_at'                       => 0,
			'batch_errors'                     => 0,
			'retries'                          => 0,
			'message'                          => '',
			'whole_site_sync'                  => false,
			'sync_site_hash'                   => '',
			'sync_extractor_version'           => '',
			'sync_element_schema'              => array(),
			'last_full_sync_site_hash'         => '',
			'last_full_sync_extractor_version' => '',
			'documents_extractor_version'      => null,
			'last_full_sync_element_schema'    => array(),
			'timestamp'                        => 0,
		);
	}
}
