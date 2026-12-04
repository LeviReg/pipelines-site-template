<?php
/**
 * Batched, resumable, idempotent Knowledge Base sync engine.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Post;

/**
 * Drives full (batched) and incremental indexing against the KB REST API.
 *
 * A full sync advances one batch per {@see SyncEngine::trigger()} call and
 * persists its cursor, so large sites are crawled across sequential calls
 * without ever exceeding a request budget or fataling the site.
 *
 * @since 0.1.0
 */
class SyncEngine {

	/**
	 * Page size for enumeration and the synchronous delete pass. The bulk index
	 * endpoint hard-caps a request at 100 documents, so this is also the ceiling
	 * for {@see SyncEngine::INDEX_BATCH_SIZE}.
	 *
	 * @var int
	 */
	const BATCH_SIZE = 100;

	/**
	 * Documents indexed (built, embedded, and bulk-upserted) per batch. Smaller
	 * than the bulk cap so the persisted cursor — and therefore the progress the
	 * UI polls — advances more often during a full crawl. Must be <= BATCH_SIZE.
	 *
	 * @var int
	 */
	const INDEX_BATCH_SIZE = 30;

	/**
	 * Encoded bytes per bulk request, under the gateway's 4 MiB body limit
	 * with room for the request envelope.
	 *
	 * @var int
	 */
	const MAX_BULK_BYTES = 3145728;

	/**
	 * Caller-driven retry attempts for a failing batch before it is skipped.
	 *
	 * @var int
	 */
	const MAX_RETRIES = 3;

	/**
	 * Upper bound on pages of documents deleted in a single synchronous
	 * empty_post_types() pass (MAX_EMPTY_PAGES * BATCH_SIZE documents). Caps the
	 * work done inside the admin save request so removing a post type from a very
	 * large site cannot time out; any remainder is left indexed and logged.
	 *
	 * @var int
	 */
	const MAX_EMPTY_PAGES = 100;

	/**
	 * REST client.
	 *
	 * @var RestClient
	 */
	private $client;

	/**
	 * Collection identity manager.
	 *
	 * @var CollectionManager
	 */
	private $collections;

	/**
	 * Document builder.
	 *
	 * @var DocumentBuilder
	 */
	private $builder;

	/**
	 * Post enumerator.
	 *
	 * @var PostQuery
	 */
	private $query;

	/**
	 * State + lock store.
	 *
	 * @var SyncState
	 */
	private $state;

	/**
	 * Posts whose documents the current bulk request carried.
	 *
	 * @var int[]
	 */
	private $sent_post_ids = array();

	/**
	 * Most failed posts rechecked per batch for removal or exclusion.
	 *
	 * @var int
	 */
	const SETTLE_PER_BATCH = 20;

	/**
	 * Transient set after a metadata report fails, so reports pause for
	 * {@see self::REPORT_BACKOFF_TTL} seconds.
	 *
	 * @since 0.4.0
	 *
	 * @var string
	 */
	const REPORT_BACKOFF = 'wpe_kb_sync_report_backoff';

	/**
	 * Seconds metadata reports pause after one fails.
	 *
	 * @since 0.4.0
	 *
	 * @var int
	 */
	const REPORT_BACKOFF_TTL = 900;

	/**
	 * Option holding the last post ID the reconcile's failure retry reached.
	 *
	 * @since 0.4.0
	 *
	 * @var string
	 */
	const RETRY_CURSOR = 'wpe_kb_sync_retry_after';

	/**
	 * Most gateway deletes one batch makes while settling failures, so their
	 * timeouts cannot outlast the sync lock.
	 *
	 * @var int
	 */
	const SETTLE_DELETES_PER_BATCH = 2;

	/**
	 * Settling deletes left in the current batch.
	 *
	 * @var int
	 */
	private $delete_budget = self::SETTLE_DELETES_PER_BATCH;

	/**
	 * Trigger-target parser.
	 *
	 * @var TargetParser
	 */
	private $target_parser;

	/**
	 * Keeps the collection's index on the gateway's current schema.
	 *
	 * @var IndexSchema
	 */
	private $index_schema;

	/**
	 * Constructor.
	 *
	 * @param RestClient        $client      REST client.
	 * @param CollectionManager $collections Collection identity manager.
	 * @param DocumentBuilder   $builder     Document builder.
	 * @param PostQuery         $query       Post enumerator.
	 * @param SyncState         $state       State + lock store.
	 */
	public function __construct(
		RestClient $client,
		CollectionManager $collections,
		DocumentBuilder $builder,
		PostQuery $query,
		SyncState $state
	) {
		$this->client        = $client;
		$this->collections   = $collections;
		$this->builder       = $builder;
		$this->query         = $query;
		$this->state         = $state;
		$this->target_parser = new TargetParser( $query );
		$this->index_schema  = new IndexSchema( $client );
	}

	/**
	 * Start or continue a full sync, advancing one batch, and return the status.
	 *
	 * @param mixed $target        `true` for everything, an array of post-type
	 *                             slugs, or an array of post IDs. Empty input is a no-op.
	 * @param bool  $continue_only When true, only advance a sync that is already
	 *                             in progress; a terminal/idle state is left
	 *                             untouched instead of starting a new sync. The
	 *                             cron continuation and the browser poll pass this
	 *                             so a call that races a just-finished sync cannot
	 *                             silently restart it (the endless re-sync bug).
	 * @param bool  $force_restart When true, replace any current sync with the
	 *                             requested target.
	 *
	 * @return Status The post-batch status.
	 */
	public function trigger( $target, bool $continue_only = false, bool $force_restart = false ): Status {
		$before = $this->extractor_report();
		try {
			return $this->advance( $target, $continue_only, $force_restart );
		} finally {
			if ( $before !== $this->extractor_report() || $this->state->failure_count_unreported() ) {
				$this->report_extractor_status();
			}
		}
	}

	/**
	 * Retry up to one batch of posts that could not be indexed, unless a crawl
	 * is running (it revisits them itself).
	 *
	 * Failures are otherwise retried only by a sync or a save of the post, so
	 * the daily reconcile calls this to repair what a gateway outage left
	 * behind without waiting for either. Only posts whose type is still
	 * indexed are retried: a post whose type was removed (or that is gone)
	 * has its document deleted and its failure cleared instead, so content
	 * the admin removed is not indexed again. The batch rotates through the
	 * failures, so posts that keep failing do not hold back the rest.
	 *
	 * @since 0.4.0
	 *
	 * @return Status|null The retry's status, or null when there was nothing to retry.
	 */
	public function retry_failures(): ?Status {
		if ( Status::STATE_IN_PROGRESS === $this->state->get()['status'] ) {
			return null;
		}
		$failures = $this->state->document_failures();
		if ( empty( $failures ) ) {
			return null;
		}

		$types               = $this->query->indexable_post_types();
		$retry               = array();
		$this->delete_budget = self::SETTLE_DELETES_PER_BATCH;
		foreach ( $failures as $post_id ) {
			$post = get_post( $post_id );
			if ( $post instanceof WP_Post && in_array( $post->post_type, $types, true ) ) {
				$retry[] = $post_id;
			} else {
				// Past the delete budget it stays for the next reconcile.
				$this->delete_failed_document( $post_id );
			}
		}
		if ( empty( $retry ) ) {
			return null;
		}

		return $this->trigger( $this->next_retry_batch( $retry ) );
	}

	/**
	 * The next batch of failures to retry, after the last one retried and
	 * wrapping to the start, so every failure gets a turn.
	 *
	 * @param int[] $post_ids Retryable failures, ascending.
	 *
	 * @return int[] Post IDs.
	 */
	private function next_retry_batch( array $post_ids ): array {
		$after = (int) get_option( self::RETRY_CURSOR, 0 );
		$later = array_values(
			array_filter(
				$post_ids,
				static function ( int $id ) use ( $after ): bool {
					return $id > $after;
				}
			)
		);
		$batch = array_slice( array_merge( $later, array_diff( $post_ids, $later ) ), 0, self::INDEX_BATCH_SIZE );
		update_option( self::RETRY_CURSOR, count( $later ) > self::INDEX_BATCH_SIZE ? (int) end( $batch ) : 0, false );

		return $batch;
	}

	/**
	 * Start or advance a crawl; the caller reports metadata after releasing locks.
	 *
	 * @param mixed $target        Sync target.
	 * @param bool  $continue_only Continue an existing crawl only.
	 * @param bool  $force_restart Replace an existing crawl.
	 *
	 * @return Status Current status.
	 */
	private function advance( $target, bool $continue_only, bool $force_restart ): Status {
		$current = $this->state->get();

		Debug::log(
			'engine.trigger',
			array(
				'state'         => (string) $current['status'],
				'synced'        => (int) $current['synced'],
				'total'         => (int) $current['total'],
				'continue_only' => $continue_only,
				'force_restart' => $force_restart,
			)
		);

		if ( $force_restart ) {
			if ( ! $this->state->acquire_lock() ) {
				return $this->status();
			}

			try {
				$begun = $this->begin( $target );
				if ( is_wp_error( $begun ) ) {
					return $this->fail( $begun->get_error_message() );
				}

				if ( ! $begun ) {
					return $this->status();
				}
			} finally {
				$this->state->release_lock();
			}

			return $this->process_batch();
		}

		if ( Status::STATE_IN_PROGRESS === $current['status'] ) {
			return $this->process_batch();
		}

		// A continuation (cron/poll) must never begin a new sync — only an
		// explicit start (enable toggle, "Sync now") may. Without this, a poll or
		// cron tick that lands just after a sync finishes would be treated as
		// "start a new sync", resetting progress to zero and looping forever.
		if ( $continue_only ) {
			return $this->status();
		}

		$begun = $this->begin( $target );

		if ( is_wp_error( $begun ) ) {
			return $this->fail( $begun->get_error_message() );
		}

		if ( ! $begun ) {
			return $this->status();
		}

		return $this->process_batch();
	}

	/**
	 * Index (upsert) a single post immediately.
	 *
	 * When the post is no longer eligible, its document is removed instead.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return bool|WP_Error True on success, false when skipped, WP_Error on failure.
	 */
	public function index_post( int $post_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$before = $this->extractor_report();
		$result = $this->index_single_post( $post_id );
		$this->state->record_document_result( $post_id, is_wp_error( $result ) );
		if ( $before !== $this->extractor_report() || $this->state->failure_count_unreported() ) {
			$this->schedule_extractor_status_report();
		}

		return $result;
	}

	/**
	 * Build and send a single post without changing the crawl cursor.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return bool|WP_Error True on success, false on exclusion, error on failure.
	 */
	private function index_single_post( int $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		if ( ! $this->query->should_index( $post_id, $post ) ) {
			return $this->delete_post_document( $post );
		}

		$collection = $this->resolve_collection();

		if ( is_wp_error( $collection ) ) {
			return $collection;
		}

		$prev_uid = get_current_user_id();
		wp_set_current_user( 0 );

		try {
			$document = $this->build_document( $post );
		} finally {
			wp_set_current_user( $prev_uid );
		}

		if ( null === $document ) {
			return new WP_Error( 'kb_document_build_failed', __( 'The Knowledge Base document for this post could not be built.', 'wpe-kb-sync' ) );
		}

		// A save right after an upgrade can be the first write with new fields.
		$this->index_schema->ensure( $collection );
		$response = $this->client->index_document( $collection, $document );

		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Remove a single post's document from the index.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return bool|WP_Error True on success, false when nothing is indexed, WP_Error on failure.
	 */
	public function delete_post_document( WP_Post $post ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection = $this->collections->collection_id();

		if ( '' === $collection ) {
			return false;
		}

		$response = $this->client->delete_document( $collection, DocumentBuilder::document_id( $post ) );

		// A document that could not be removed stays a failure, with its ID, so
		// a later sync deletes it even after the post itself is gone.
		$this->state->record_document_result( $post->ID, is_wp_error( $response ) );
		if ( $this->state->failure_count_unreported() ) {
			// A delete from the trash or delete hooks changes the count too.
			$this->schedule_extractor_status_report();
		}

		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Remove the indexed document behind a recorded failure for a post that a
	 * crawl will not index: deleted, or no longer eligible. The failure clears
	 * only once the delete succeeds, and each batch spends a bounded number of
	 * deletes.
	 *
	 * @param int $post_id Post ID with a recorded failure.
	 *
	 * @return bool Whether this batch still had a delete to spend.
	 */
	private function delete_failed_document( int $post_id ): bool {
		$post        = get_post( $post_id );
		$document_id = $post instanceof WP_Post ? DocumentBuilder::document_id( $post ) : $this->state->failure_document_id( $post_id );
		$collection  = $this->collections->collection_id();
		if ( '' === $document_id || '' === $collection ) {
			// Nothing is known to be indexed under this post.
			$this->state->record_document_result( $post_id, false );

			return true;
		}
		if ( $this->delete_budget <= 0 ) {
			return false;
		}
		--$this->delete_budget;
		$response = $this->client->delete_document( $collection, $document_id );
		if ( ! is_wp_error( $response ) ) {
			$this->state->record_document_result( $post_id, false );
		}

		return true;
	}

	/**
	 * Empty the index for the given target.
	 *
	 * @param mixed $target `true`/`'all'` to clear everything (deletes the
	 *                      collection), or an array of post-type slugs to remove.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function empty_index( $target ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		if ( true === $target || 'all' === $target ) {
			return $this->empty_all();
		}

		if ( ! is_array( $target ) || empty( $target ) ) {
			return true;
		}

		$types = $this->target_parser->sanitize_types( $target );

		return empty( $types ) ? true : $this->empty_post_types( $types );
	}

	/**
	 * The current sync status.
	 *
	 * @return Status
	 */
	public function status(): Status {
		return $this->status_from_state( $this->state->get() );
	}

	/**
	 * Initialise fresh sync state for a target.
	 *
	 * @param mixed $target The trigger target.
	 *
	 * @return bool|WP_Error True when started, false on no-op, WP_Error on failure.
	 */
	private function begin( $target ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$current         = $this->state->get();
		$whole_site_sync = true === $target;
		$plan            = $this->target_parser->normalize( $target );

		if ( null === $plan ) {
			return false;
		}

		$this->state->migrate_legacy_failures( array_map( 'intval', (array) $current['failed'] ) );

		$collection = $this->collections->ensure();

		if ( is_wp_error( $collection ) ) {
			return $collection;
		}

		$total = 'ids' === $plan['mode'] ? count( $plan['ids'] ) : $this->query->count( $plan['post_types'] );

		Debug::log(
			'engine.begin',
			array(
				'mode'       => (string) $plan['mode'],
				'total'      => (int) $total,
				'collection' => (string) $collection,
				'types'      => $plan['post_types'],
			)
		);

		$this->state->save(
			array(
				'status'                           => Status::STATE_IN_PROGRESS,
				'mode'                             => $plan['mode'],
				'post_types'                       => $plan['post_types'],
				'ids'                              => $plan['ids'],
				'type_index'                       => 0,
				'page'                             => 1,
				'page_size'                        => self::INDEX_BATCH_SIZE,
				'id_offset'                        => 0,
				'total'                            => $total,
				'synced'                           => 0,
				'rejected'                         => 0,
				'failed'                           => array(),
				'settle_after'                     => 0,
				// finish() clears an overflow found at the start, keeps one of
				// its own, and counts batches it gave up on.
				'started_at'                       => time(),
				'batch_errors'                     => 0,
				'retries'                          => 0,
				'message'                          => '',
				'whole_site_sync'                  => $whole_site_sync,
				'sync_site_hash'                   => $whole_site_sync ? $this->collections->current_site_hash() : '',
				// The signature and schema this sync builds with; finish() records
				// them as the site's element coverage when it ends cleanly.
				'sync_extractor_version'           => $whole_site_sync ? ElementSchema::signature() : '',
				'sync_element_schema'              => $whole_site_sync ? self::element_coverage() : array(),
				'last_full_sync_site_hash'         => (string) $current['last_full_sync_site_hash'],
				'last_full_sync_extractor_version' => (string) $current['last_full_sync_extractor_version'],
				'documents_extractor_version'      => $this->state->documents_predate_extractor( $current ) ? '' : ElementSchema::signature(),
				'last_full_sync_element_schema'    => $current['last_full_sync_element_schema'],
			)
		);

		return true;
	}

	/**
	 * The element schema and cap a sync builds documents with.
	 *
	 * @return array{elements: array<string, array<string, string>>, max: int}
	 */
	private static function element_coverage(): array {
		return array(
			'elements' => ElementSchema::current(),
			'max'      => ElementSchema::max_elements(),
		);
	}

	/**
	 * Process exactly one batch under the sync lock.
	 *
	 * @return Status The post-batch status.
	 */
	private function process_batch(): Status {
		if ( ! $this->state->acquire_lock() ) {
			Debug::log( 'engine.batch.lock_busy' );
			return $this->status();
		}

		$state      = $this->state->get();
		$collection = $this->collections->collection_id();
		// A crawl an older plugin started continues here without begin(), and
		// its failures exist only in the crawl state; copy them before finish()
		// keeps only the per-post ones. A no-op once migrated.
		$this->state->migrate_legacy_failures( array_map( 'intval', (array) $state['failed'] ) );

		Debug::log(
			'engine.batch.enter',
			array(
				'collection' => (string) $collection,
				'synced'     => (int) $state['synced'],
				'total'      => (int) $state['total'],
				'page'       => (int) ( $state['page'] ?? 0 ),
				'type_index' => (int) ( $state['type_index'] ?? 0 ),
			)
		);

		if ( '' === $collection ) {
			// Persist the error state while still holding the lock, then release —
			// otherwise a concurrent worker could acquire the lock and overwrite
			// the state in the gap between release and fail().
			$status = $this->fail( __( 'No Knowledge Base collection is configured.', 'wpe-kb-sync' ) );
			$this->state->release_lock();
			return $status;
		}

		// A change to INDEX_BATCH_SIZE invalidates a persisted `page` cursor from a
		// sync that was already in flight: `paged=N` now points at a different
		// slice, silently skipping or reprocessing posts. When the recorded page
		// size no longer matches, restart the current type's pagination (page 1)
		// — `id_offset` is an absolute offset, so it stays valid across sizes.
		if ( self::INDEX_BATCH_SIZE !== (int) ( $state['page_size'] ?? 0 ) ) {
			$state['page']      = 1;
			$state['page_size'] = self::INDEX_BATCH_SIZE;
		}

		$this->delete_budget = self::SETTLE_DELETES_PER_BATCH;
		if ( ! empty( $state['whole_site_sync'] ) ) {
			$state = $this->settle_unretryable_failures( $state );
		}

		$next = 'ids' === $state['mode']
			? $this->batch_ids( $state, $collection )
			: $this->batch_types( $state, $collection );

		if ( ! $this->state->holds_lock() ) {
			// The lock expired during a slow batch and another worker may have
			// moved the cursor since: saving this batch's state would rewind it.
			// The documents it sent are stored; the next batch picks up from the
			// cursor as it stands.
			Debug::log( 'engine.batch.lock_lost' );
			$this->state->release_lock();

			return $this->status();
		}
		$next = $this->state->save( $next );
		$this->state->release_lock();

		Debug::log(
			'engine.batch.done',
			array(
				'status' => (string) $next['status'],
				'synced' => (int) $next['synced'],
				'total'  => (int) $next['total'],
			)
		);

		return $this->status_from_state( $next );
	}

	/**
	 * Process one batch in post-type crawl mode.
	 *
	 * @param array<string, mixed> $state      Current state.
	 * @param string               $collection Collection ID.
	 *
	 * @return array<string, mixed> Next state.
	 */
	private function batch_types( array $state, string $collection ): array {
		$types = $state['post_types'];

		if ( $state['type_index'] >= count( $types ) ) {
			return $this->finish( $state );
		}

		$ids = $this->query->get_ids( array( $types[ $state['type_index'] ] ), $state['page'], self::INDEX_BATCH_SIZE );

		if ( empty( $ids ) ) {
			++$state['type_index'];
			$state['page'] = 1;

			return $state['type_index'] >= count( $types ) ? $this->finish( $state ) : $state;
		}

		$result = $this->index_ids( $ids, $collection );

		if ( is_wp_error( $result ) ) {
			return $this->handle_batch_error( $state, $ids, $result );
		}

		$state['synced']   += $result[0];
		$state['rejected'] += $result[1];
		$state['retries']   = 0;

		// A short page means this was the last page of the type, so advance to the
		// next type now instead of spending another batch fetching an empty page
		// just to discover the type is exhausted.
		if ( count( $ids ) < self::INDEX_BATCH_SIZE ) {
			++$state['type_index'];
			$state['page'] = 1;

			return $state['type_index'] >= count( $types ) ? $this->finish( $state ) : $state;
		}

		++$state['page'];

		return $state;
	}

	/**
	 * Process one batch in explicit-ID mode.
	 *
	 * @param array<string, mixed> $state      Current state.
	 * @param string               $collection Collection ID.
	 *
	 * @return array<string, mixed> Next state.
	 */
	private function batch_ids( array $state, string $collection ): array {
		$slice = array_slice( $state['ids'], $state['id_offset'], self::INDEX_BATCH_SIZE );

		if ( empty( $slice ) ) {
			return $this->finish( $state );
		}

		$result = $this->index_ids( $slice, $collection );

		if ( is_wp_error( $result ) ) {
			return $this->handle_batch_error( $state, $slice, $result );
		}

		$state['id_offset'] += count( $slice );
		$state['synced']    += $result[0];
		$state['rejected']  += $result[1];
		$state['retries']    = 0;

		return $state['id_offset'] >= count( $state['ids'] ) ? $this->finish( $state ) : $state;
	}

	/**
	 * Build and bulk-index documents for a set of post IDs.
	 *
	 * S3776: three sequential steps with no nesting beyond the tally loop. The
	 * one extractable seam, the tally block, has a single call site.
	 *
	 * @param int[]  $ids        Post IDs.
	 * @param string $collection Collection ID.
	 *
	 * @return array{int, int}|WP_Error Tuple of [accepted, rejected] counts, or WP_Error on failure.
	 */
	private function index_ids( array $ids, string $collection ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type. NOSONAR S3776: see docblock.
		list( $documents, $post_ids ) = $this->build_documents( $ids );
		$this->sent_post_ids          = $post_ids;

		if ( empty( $documents ) ) {
			return array( 0, 0 );
		}

		// The first write after an upgrade, or to a new collection, brings the
		// index up to the schema these documents need.
		$this->index_schema->ensure( $collection );
		list( $items, $error ) = $this->send_documents( $documents, $collection );
		// Items line up with documents one to one, so the posts of the requests
		// that went through are settled even when a later request fails.
		$delivered = array_slice( $post_ids, 0, count( $items ) );
		$this->record_results( $delivered, $items );
		if ( null !== $error ) {
			// Only the posts of the failed request and those after it are retried
			// or, once retries run out, recorded as failures.
			$this->sent_post_ids = array_slice( $post_ids, count( $items ) );

			return $error;
		}

		$accepted = 0;
		$rejected = 0;
		foreach ( $items as $item ) {
			if ( self::item_succeeded( $item ) ) {
				++$accepted;
			} else {
				++$rejected;
				Debug::log(
					'engine.document_rejected',
					array(
						'id'    => isset( $item['id'] ) ? (string) $item['id'] : '',
						'error' => isset( $item['error'] ) ? (string) $item['error'] : '',
					)
				);
			}
		}

		return array( $accepted, $rejected );
	}

	/**
	 * Record each delivered post's outcome from its bulk item.
	 *
	 * @param int[]             $post_ids Posts, in the order their documents were sent.
	 * @param array<int, mixed> $items    One bulk item per post, in the same order.
	 *
	 * @return void
	 */
	private function record_results( array $post_ids, array $items ): void {
		$succeeded = array();
		foreach ( $post_ids as $offset => $post_id ) {
			if ( self::item_succeeded( $items[ $offset ] ?? null ) ) {
				$succeeded[] = $post_id;
			} else {
				$this->state->record_document_result( $post_id, true );
			}
		}
		$this->state->record_documents_succeeded( $succeeded );
	}

	/**
	 * Whether a bulk item reports a stored document.
	 *
	 * @param mixed $item Bulk response item.
	 *
	 * @return bool
	 */
	private static function item_succeeded( $item ): bool {
		return is_array( $item ) && isset( $item['status'] ) && $item['status'] >= 200 && $item['status'] < 300;
	}

	/**
	 * Bulk-index documents in requests of at most MAX_BULK_BYTES, so posts
	 * heavy with elements stay under the gateway's 4 MiB body limit.
	 *
	 * The items come back one per document sent, in order: a response without
	 * one item per document (an older gateway) counts its whole request as
	 * stored, as a single request always did. The first failed request stops
	 * the send, and the items cover only the requests before it.
	 *
	 * @param array<int, array<string, mixed>> $documents  Documents.
	 * @param string                           $collection Collection ID.
	 *
	 * @return array{array<int, mixed>, WP_Error|null} The delivered documents' items, and the failure that stopped the send.
	 */
	private function send_documents( array $documents, string $collection ): array {
		$items = array();
		foreach ( self::byte_batches( $documents ) as $batch ) {
			$response = $this->client->bulk_index_encoded( $collection, $batch );
			if ( is_wp_error( $response ) && self::is_oversized_document( $response, $batch ) ) {
				// One document over the gateway's body limit is that post's
				// problem, not an outage: record it as rejected and carry on,
				// so the crawl can still vouch for the index.
				$items[] = array(
					'status' => 413,
					'error'  => 'document_too_large',
				);
				continue;
			}
			if ( is_wp_error( $response ) ) {
				return array( $items, $response );
			}
			$batch_items = isset( $response['items'] ) && is_array( $response['items'] ) ? array_values( $response['items'] ) : array();
			if ( count( $batch_items ) !== count( $batch ) ) {
				Debug::log(
					'engine.bulk_response_missing_items',
					array(
						'documents_sent' => count( $batch ),
						'items'          => count( $batch_items ),
					)
				);
				$batch_items = array_fill( 0, count( $batch ), array( 'status' => 200 ) );
			}
			$items = array_merge( $items, $batch_items );
		}

		return array( $items, null );
	}

	/**
	 * Whether a failed request was a single document the gateway refused as
	 * too large (HTTP 413).
	 *
	 * @param WP_Error           $error Request error.
	 * @param array<int, string> $batch Encoded documents in the request.
	 *
	 * @return bool
	 */
	private static function is_oversized_document( WP_Error $error, array $batch ): bool {
		$data = $error->get_error_data();

		return 1 === count( $batch ) && is_array( $data ) && 413 === (int) ( $data['status'] ?? 0 );
	}

	/**
	 * Split documents into runs whose encoded size stays within
	 * MAX_BULK_BYTES. A document larger than that on its own goes alone and
	 * the gateway reports it.
	 *
	 * @param array<int, array<string, mixed>> $documents Documents.
	 *
	 * @return array<int, array<int, string>> Batches of JSON-encoded documents.
	 */
	private static function byte_batches( array $documents ): array {
		$batches = array();
		$batch   = array();
		$bytes   = 0;
		foreach ( $documents as $document ) {
			// Encoded once: the size decides the batch, and the request sends
			// these strings as they are.
			$encoded = (string) wp_json_encode( $document );
			$size    = strlen( $encoded );
			if ( array() !== $batch && $bytes + $size > self::MAX_BULK_BYTES ) {
				$batches[] = $batch;
				$batch     = array();
				$bytes     = 0;
			}
			$batch[] = $encoded;
			$bytes  += $size;
		}
		if ( array() !== $batch ) {
			$batches[] = $batch;
		}

		return $batches;
	}

	/**
	 * Build documents for the eligible posts among the given IDs.
	 *
	 * Build failures are persisted for a later sync, not treated as exclusions
	 * or gateway rejections, so healthy posts can continue.
	 *
	 * @param int[] $ids Post IDs.
	 *
	 * @return array{array<int, array<string, mixed>>, int[]} Documents and their source post IDs.
	 */
	private function build_documents( array $ids ): array {
		// Prime post, term, and meta caches for the whole batch in a few queries
		// so the per-post get_post()/get_the_terms()/get_fields() calls below hit
		// the cache instead of issuing an individual query each (PHP-49).
		_prime_post_caches( array_map( 'intval', $ids ), true, true );

		// Render as anonymous so dynamic blocks (Query Loop) cannot leak private
		// content into public documents. Switched once per batch, not per post.
		$prev_uid = get_current_user_id();
		wp_set_current_user( 0 );

		try {
			$documents = array();
			$post_ids  = array();
			$skipped   = array();

			foreach ( $ids as $id ) {
				$post = get_post( (int) $id );

				if ( ! $post instanceof WP_Post || ! $this->query->should_index( (int) $id, $post ) ) {
					$skipped[] = (int) $id;
					continue;
				}

				$document = $this->build_document( $post );
				if ( null === $document ) {
					$this->state->record_document_result( (int) $id, true );
				} else {
					$documents[] = $document;
					$post_ids[]  = (int) $id;
				}
			}
			$failures = $this->state->document_failures();
			foreach ( array_intersect( $skipped, $failures ) as $post_id ) {
				// Its document may still be indexed: remove it before the failure
				// clears. Past this batch's budget it stays for a later sync.
				$this->delete_failed_document( (int) $post_id );
			}
		} finally {
			wp_set_current_user( $prev_uid );
		}

		return array( $documents, $post_ids );
	}

	/**
	 * Build one post's document, or null when the build throws.
	 *
	 * The build runs site code (the `wpe/ai/knowledgebase/document` filter and the
	 * blocks and shortcodes it renders), so any Throwable is caught and logged.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return array<string, mixed>|null Document, or null on failure.
	 */
	private function build_document( WP_Post $post ): ?array {
		try {
			return $this->builder->build( $post );
		} catch ( \Throwable $e ) {
			Debug::log(
				'engine.document_build_failed',
				array(
					'post_id' => (int) $post->ID,
					'error'   => get_class( $e ) . ': ' . $e->getMessage(),
				)
			);

			return null;
		}
	}

	/**
	 * Apply caller-driven retry/skip logic after a failed batch.
	 *
	 * @param array<string, mixed> $state Current state.
	 * @param int[]                $ids   The IDs in the failed batch.
	 * @param WP_Error             $error The batch error.
	 *
	 * @return array<string, mixed> Next state.
	 */
	private function handle_batch_error( array $state, array $ids, WP_Error $error ): array {
		$state['message'] = $error->get_error_message();
		++$state['retries'];

		if ( $state['retries'] <= self::MAX_RETRIES ) {
			return $state;
		}

		// Only posts whose documents were in the failed request failed; the rest
		// of the batch was excluded or missing and has nothing to retry.
		$sent            = array_map( 'intval', $this->sent_post_ids );
		$state['failed'] = array_values( array_unique( array_merge( $state['failed'], $sent ) ) );
		foreach ( $sent as $id ) {
			$this->state->record_document_result( $id, true );
		}
		$state['retries'] = 0;
		// A request the gateway never answered says nothing about the posts, so
		// the crawl cannot vouch for the index (see finish()).
		$state['batch_errors'] = (int) ( $state['batch_errors'] ?? 0 ) + 1;

		if ( 'ids' === $state['mode'] ) {
			$state['id_offset'] += count( $ids );

			return $state['id_offset'] >= count( $state['ids'] ) ? $this->finish( $state ) : $state;
		}

		++$state['page'];

		return $state;
	}

	/**
	 * Settle a few failures per batch for posts a full crawl can no longer
	 * revisit, walking the failure list across batches so no one request
	 * rechecks them all. A deleted post is forgotten; a post that is no longer
	 * indexable has its document removed, and keeps its failure when that
	 * delete fails, so private content is never reported clean while it is
	 * still in the index.
	 *
	 * @param array<string, mixed> $state Current state.
	 *
	 * @return array<string, mixed> State with the walk position advanced.
	 */
	private function settle_unretryable_failures( array $state ): array {
		$failures = $this->state->document_failures();
		$after    = (int) $state['settle_after'];
		$window   = array_slice( array_values( array_filter( $failures, static fn ( $id ) => $id > $after ) ), 0, self::SETTLE_PER_BATCH );
		foreach ( $window as $post_id ) {
			$post        = get_post( $post_id );
			$unindexable = ! $post instanceof WP_Post
				|| ! in_array( $post->post_type, (array) $state['post_types'], true )
				|| ! $this->query->should_index( $post_id, $post );
			if ( $unindexable && ! $this->delete_failed_document( $post_id ) ) {
				// Out of deletes for this batch: resume here with the next one. Post
				// 1 resumes from -1, since 0 means the walk has wrapped.
				$state['settle_after'] = $post_id > 1 ? $post_id - 1 : -1;

				return $state;
			}
		}
		$state['settle_after'] = count( $window ) < self::SETTLE_PER_BATCH ? 0 : (int) end( $window );

		return $state;
	}

	/**
	 * Mark the sync finished.
	 *
	 * @param array<string, mixed> $state Current state.
	 *
	 * @return array<string, mixed> Finished state.
	 */
	private function finish( array $state ): array {
		if ( ! empty( $state['whole_site_sync'] ) && 0 !== (int) $state['settle_after'] ) {
			// The walk over recorded failures has not wrapped yet, so some posts
			// that can no longer be revisited are still unchecked. Carry on, with
			// the next batch settling the next few, before the crawl is final.
			$state['status'] = Status::STATE_IN_PROGRESS;

			return $state;
		}
		// A post repaired by an editor save is no longer a failure of this crawl.
		$failures        = $this->state->document_failures();
		$state['failed'] = array_values( array_intersect( array_map( 'intval', $state['failed'] ), $failures ) );
		// Outstanding failures show as an error through status_from_state(), so
		// the crawl itself is stored as finished and a repair needs no rewrite.
		$state['status'] = Status::STATE_FINISHED;
		// The marker records that the crawl ran to the end with the current
		// extractor. Posts the gateway rejected are per-post state, reported
		// separately, because a reindex cannot fix them. A batch given up on
		// after retries (the gateway down or unreachable) or more failures than
		// can be recorded is different: the index may still hold old documents,
		// so the marker stays and the site keeps asking for a reindex.
		// A crawl an older plugin started has no start time, so whether an
		// overflow happened during it is unknown: it neither blocks the marker
		// nor is cleared, and given-up batches still count.
		$started    = (int) ( $state['started_at'] ?? 0 );
		$overflowed = $started > 0 && $this->state->document_failures_overflowed_since( $started );
		$vouched    = 0 === (int) ( $state['batch_errors'] ?? 0 ) && ! $overflowed;
		if ( $started > 0 && ! empty( $state['whole_site_sync'] ) ) {
			$this->state->clear_failure_overflow_before( $started );
		}
		if ( ! $vouched ) {
			Debug::log( 'engine.finish_unvouched', array( 'batch_errors' => (int) ( $state['batch_errors'] ?? 0 ) ) );
		}
		if ( $vouched && ! empty( $state['whole_site_sync'] ) && '' !== (string) $state['sync_site_hash'] ) {
			$first_full_sync = '' === (string) ( $state['last_full_sync_site_hash'] ?? '' );

			$state['last_full_sync_site_hash']         = (string) $state['sync_site_hash'];
			$state['last_full_sync_extractor_version'] = (string) $state['sync_extractor_version'];
			$state['documents_extractor_version']      = (string) $state['sync_extractor_version'];
			$state['last_full_sync_element_schema']    = $state['sync_element_schema'] ?? array();

			if ( $first_full_sync && empty( $failures ) ) {
				$this->signal_initial_index_complete();
			}
		}

		Debug::log(
			'engine.finish',
			array(
				'synced'   => (int) $state['synced'],
				'rejected' => isset( $state['rejected'] ) ? (int) $state['rejected'] : 0,
				'total'    => (int) $state['total'],
			)
		);

		return $state;
	}

	/**
	 * Snapshot the reported verdict before any begin/batch/incremental changes.
	 *
	 * @return array<string, bool|string> Reported sync metadata.
	 */
	private function extractor_report(): array {
		$state = $this->state->get();

		return array(
			'version' => (string) $state['last_full_sync_extractor_version'],
			'reindex' => $this->state->extractor_reindex_needed( $state ),
			'ready'   => $this->state->post_identity_ready( $state ),
		);
	}

	/**
	 * Tell the gateway the extractor verdict changed. Runs after the lock is
	 * released so the blocking PATCH never holds it. A failure is logged, not
	 * fatal: the daily reconcile sends the same metadata later.
	 *
	 * @return void
	 */
	private function report_extractor_status(): void {
		if ( false !== get_transient( self::REPORT_BACKOFF ) ) {
			// A report failed recently; the reconcile queued then sends this one.
			Debug::log( 'engine.extractor_status_report_deferred' );

			return;
		}
		$result = $this->collections->refresh_metadata();
		if ( is_wp_error( $result ) ) {
			Debug::log( 'engine.extractor_status_report_failed', array( 'error' => $result->get_error_code() ) );
			// With the gateway down, every trigger (and every save where WP-Cron
			// is disabled) would make another blocking PATCH. Hold off, and let the
			// reconcile, which PATCHes only what differs, catch up afterwards.
			set_transient( self::REPORT_BACKOFF, time(), self::REPORT_BACKOFF_TTL );
			wp_schedule_single_event( time() + self::REPORT_BACKOFF_TTL, CollectionReconcileCron::HOOK );

			return;
		}
		delete_transient( self::REPORT_BACKOFF );
	}

	/**
	 * Queue the verdict report for WP-Cron instead of sending it on the request
	 * that changed it, so an editor save never waits on a second blocking
	 * gateway call. The reconcile event PATCHes metadata only when it differs.
	 * Where WP-Cron is disabled the report is sent directly, since no event
	 * would ever run.
	 *
	 * @return void
	 */
	private function schedule_extractor_status_report(): void {
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			// Nothing would run the event, so ai-api would keep a stale "ready".
			$this->report_extractor_status();

			return;
		}
		wp_schedule_single_event( time() + 30, CollectionReconcileCron::HOOK );
	}

	/**
	 * Tell the gateway the collection's initial index is complete.
	 *
	 * Ends the collection's onboarding window after the site's first
	 * clean whole-site sync. Best effort: one request, no retry, and a failure
	 * never affects the sync; the gateway closes the window on its own after a
	 * fixed period when this signal never arrives.
	 *
	 * @return void
	 */
	private function signal_initial_index_complete(): void {
		$collection = $this->collections->collection_id();

		if ( '' === $collection ) {
			return;
		}

		$response = $this->client->update_collection( $collection, array( 'initial_index_complete' => true ) );

		if ( is_wp_error( $response ) ) {
			Debug::log(
				'engine.initial_index_signal_failed',
				array(
					'collection' => $collection,
					'code'       => (string) $response->get_error_code(),
					'message'    => $response->get_error_message(),
				)
			);
		}
	}

	/**
	 * Persist an error status and return it.
	 *
	 * @param string $message Translated error message.
	 *
	 * @return Status
	 */
	private function fail( string $message ): Status {
		$state            = $this->state->get();
		$state['status']  = Status::STATE_ERROR;
		$state['message'] = $message;
		$state            = $this->state->save( $state );

		Debug::log( 'engine.fail', array( 'message' => $message ) );

		return $this->status_from_state( $state );
	}

	/**
	 * Delete the collection and forget all local state.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	private function empty_all() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection = $this->collections->collection_id();

		if ( '' !== $collection ) {
			$response = $this->client->delete_collection( $collection );

			if ( is_wp_error( $response ) ) {
				return $response;
			}
		}

		$this->collections->clear();
		$this->state->clear();

		return true;
	}

	/**
	 * Best-effort removal of all documents for the given post types.
	 *
	 * @param string[] $types Post-type slugs.
	 *
	 * @return bool Always true (deletions are best-effort).
	 */
	private function empty_post_types( array $types ): bool {
		$collection = $this->collections->collection_id();

		if ( '' === $collection ) {
			return true;
		}

		$page = 1;
		$ids  = $this->query->get_ids( $types, $page, self::BATCH_SIZE );

		// Bound the synchronous work: this runs in the admin save request, so a
		// site with very many posts of a removed type must not delete one-by-one
		// until the request times out. Stop after MAX_EMPTY_PAGES and log any
		// remainder rather than silently leaving it undeleted.
		while ( ! empty( $ids ) && $page <= self::MAX_EMPTY_PAGES ) {
			$this->delete_documents( $ids, $collection );
			++$page;
			$ids = $this->query->get_ids( $types, $page, self::BATCH_SIZE );
		}

		if ( ! empty( $ids ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Surface an incomplete best-effort cleanup so it is not silent; slugs only, no PII.
			error_log( sprintf( 'wpe-kb-sync: document cleanup hit the %d-page cap for post type(s) "%s"; remaining documents were left indexed.', self::MAX_EMPTY_PAGES, implode( ', ', $types ) ) );
		}

		return true;
	}

	/**
	 * Delete documents for the given post IDs (errors ignored, best-effort).
	 *
	 * @param int[]  $ids        Post IDs.
	 * @param string $collection Collection ID.
	 *
	 * @return void
	 */
	private function delete_documents( array $ids, string $collection ): void {
		// Prime post objects for the batch so the per-ID get_post() below (needed
		// only to read the post type for the document ID) hits the cache (PHP-49).
		_prime_post_caches( array_map( 'intval', $ids ), false, false );

		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );

			if ( $post instanceof WP_Post ) {
				$this->client->delete_document( $collection, DocumentBuilder::document_id( $post ) );
			}
		}
	}

	/**
	 * Resolve the collection ID for an incremental write, creating if needed.
	 *
	 * @return string|WP_Error Collection ID, or WP_Error on failure.
	 */
	private function resolve_collection() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$collection = $this->collections->collection_id();

		return '' !== $collection ? $collection : $this->collections->ensure();
	}

	/**
	 * Build a Status object from a state array.
	 *
	 * @param array<string, mixed> $state State.
	 *
	 * @return Status
	 */
	private function status_from_state( array $state ): Status {
		// Posts that could not be indexed are per-post state, not a failed sync:
		// a reindex cannot fix them, so they leave the state alone (callers such
		// as Chatbot Connect start a whole-site reindex on an error) and are only
		// noted. A sync that itself failed keeps its own message.
		// The note waits for the crawl to end, so it never hides progress.
		$settled = ! in_array( $state['status'], array( Status::STATE_ERROR, Status::STATE_IN_PROGRESS ), true );
		$failed  = $settled ? count( $this->state->document_failures() ) : 0;
		$more    = $settled && $this->state->document_failures_overflowed();
		if ( $failed > 0 || $more ) {
			// Covers both causes: an outage (a sync fixes it) and a post that keeps failing.
			$state['message'] = __( 'Some posts could not be indexed. Run a sync or save the post to retry; if it keeps failing, check the post or any code that filters its document.', 'wpe-kb-sync' );
		}
		// The counts let a settings screen say "finished, but N posts were not
		// indexed" without reading the message.
		$status = new Status(
			(string) $state['status'],
			(int) $state['synced'],
			(int) $state['total'],
			(int) $state['timestamp'],
			(string) $state['message'],
			isset( $state['rejected'] ) ? (int) $state['rejected'] : 0
		);

		return $status->with_failed_documents( $failed, $more );
	}
}
