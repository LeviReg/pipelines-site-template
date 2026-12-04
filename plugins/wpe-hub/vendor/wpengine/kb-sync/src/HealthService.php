<?php
/**
 * Read-only Knowledge Base health checks and explicit binding repair.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Evaluates KB binding health without falling back to creation, then performs
 * a separately requested repair with a conditional gateway binding write.
 *
 * @since 0.2.3
 */
class HealthService {

	/**
	 * Temporary, non-autoloaded repair lock option.
	 *
	 * @var string
	 */
	const OPTION_LOCK = 'wpe_kb_sync_health_repair_lock';

	/**
	 * Maximum lifetime for a repair lock left by a terminated request.
	 *
	 * @var int
	 */
	const LOCK_TTL = 60;

	/**
	 * REST client.
	 *
	 * @var RestClient
	 */
	private $client;

	/**
	 * Local binding lifecycle.
	 *
	 * @var CollectionManager
	 */
	private $collections;

	/**
	 * Read-only health state inspector.
	 *
	 * @var HealthInspector
	 */
	private $inspector;

	/**
	 * Persistent sync state.
	 *
	 * @var SyncState
	 */
	private $sync_state;

	/**
	 * Constructor.
	 *
	 * @param RestClient        $client      Gateway client.
	 * @param CollectionManager $collections Local collection lifecycle.
	 * @param SyncState|null    $sync_state  Persistent sync state.
	 */
	public function __construct( RestClient $client, CollectionManager $collections, ?SyncState $sync_state = null ) {
		$sync_state        = $sync_state ?? new SyncState();
		$this->client      = $client;
		$this->collections = $collections;
		$this->inspector   = new HealthInspector( $client, $collections, $sync_state );
		$this->sync_state  = $sync_state;
	}

	/**
	 * Return the externally safe, read-only health state.
	 *
	 * @return array{state: string, retry?: bool, reason?: string, reindex?: string} Health response.
	 */
	public function get(): array {
		$inspection = $this->inspector->inspect();
		$response   = $this->health_response( $inspection['state'] );

		if ( isset( $inspection['reason'] ) ) {
			$response['reason'] = $inspection['reason'];
		}

		if ( 'reindex_required' === $inspection['state'] ) {
			$reindex = $this->reindex_progress( (string) ( $inspection['reason'] ?? '' ) );
			if ( '' !== $reindex ) {
				$response['reindex'] = $reindex;
			}
		}

		return $response;
	}

	/**
	 * Report a reindex already under way, so the admin need not offer one.
	 *
	 * @param string $reason Reindex reason from the inspection.
	 *
	 * @return string 'running', 'scheduled', or '' when neither.
	 */
	private function reindex_progress( string $reason ): string {
		// A whole-site sync does not refresh the collection metadata a site URL
		// change needs, so only an extractor reindex can be under way.
		if ( 'extractor_version' !== $reason ) {
			return '';
		}

		if ( $this->sync_state->current_whole_site_sync_running() ) {
			return 'running';
		}

		// An event long overdue means WP-Cron is not running here, so the
		// reindex is not actually coming.
		$next = wp_next_scheduled( ExtractorReindexCron::HOOK );
		if ( false !== $next && $next > time() - ExtractorReindexCron::MAX_DELAY ) {
			return 'scheduled';
		}

		return '';
	}

	/**
	 * Perform one explicit repair attempt.
	 *
	 * @return array{result: string, retry?: bool} Repair response.
	 */
	public function repair(): array {
		$lock = $this->acquire_lock();
		if ( '' === $lock ) {
			return $this->repair_response( 'unavailable' );
		}

		try {
			return $this->repair_locked();
		} finally {
			$this->release_lock( $lock );
		}
	}

	/**
	 * Carry out a repair after acquiring the process-wide lock.
	 *
	 * @return array{result: string, retry?: bool} Repair response.
	 */
	private function repair_locked(): array {
		$inspection = $this->inspector->inspect();

		if ( 'ready' === $inspection['state'] ) {
			return $this->repair_response( 'ready' );
		}
		if ( 'repairable' === $inspection['state'] ) {
			if ( ! $this->bind_if_current( $inspection['cache'], $inspection['generation'], $inspection['primary'], $inspection['binding'], false ) ) {
				return $this->response_after_binding_conflict();
			}

			return $inspection['requires_reindex']
				? $this->reindex( $inspection['cache'], $inspection['generation'], $inspection['binding'] )
				: $this->repair_response( 'repaired' );
		}
		if ( 'reindex_required' === $inspection['state'] ) {
			return $this->reindex( $inspection['primary'], $inspection['generation'], $inspection['binding'] );
		}
		if ( 'rebuild_required' === $inspection['state'] ) {
			return $this->rebuild( $inspection['primary'], $inspection['generation'], $inspection['binding'] );
		}
		if ( 'setup_required' === $inspection['state'] ) {
			return $this->repair_response( 'setup_required' );
		}

		return $this->repair_response( 'unavailable' );
	}

	/**
	 * Create or adopt, conditionally bind, and begin a full sync.
	 *
	 * @param string               $expected_primary Primary observed during health inspection.
	 * @param array<string, mixed> $generation       Connection generation observed during inspection.
	 * @param array<string, mixed> $binding_snapshot Local binding observed during inspection.
	 *
	 * @return array{result: string, retry?: bool} Repair response.
	 */
	private function rebuild( string $expected_primary, array $generation, array $binding_snapshot ): array {
		if ( ! $generation['connected'] || '' === $generation['project_id'] || ! Plugin::instance()->is_enabled() ) {
			return $this->repair_response( 'unavailable' );
		}
		if ( ! $this->inspector->same_generation( $generation ) ) {
			return $this->repair_response( 'unavailable' );
		}

		$collection = $this->collections->create_unbound_for_repair();
		if ( is_wp_error( $collection ) || ! $this->inspector->same_generation( $generation ) ) {
			return $this->repair_response( 'unavailable' );
		}
		if ( ! $this->bind_if_current( $collection, $generation, $expected_primary, $binding_snapshot, true ) ) {
			return $this->response_after_binding_conflict();
		}

		do_action( 'wpe/ai/knowledgebase/trigger_index', true, false, true );

		return $this->whole_site_sync_started( $collection, $generation )
			? $this->repair_response( 'rebuilt' )
			: $this->repair_response( 'unavailable' );
	}

	/**
	 * Refresh the live collection for the current site URL and begin a full sync.
	 *
	 * @param string               $collection_id Primary collection observed during inspection.
	 * @param array<string, mixed> $generation    Connection generation observed during inspection.
	 * @param array<string, mixed> $binding       Binding observed during inspection.
	 *
	 * @return array{result: string, retry?: bool} Repair response.
	 */
	private function reindex( string $collection_id, array $generation, array $binding ): array {
		if ( ! $this->inspector->same_generation( $generation ) ) {
			return $this->repair_response( 'unavailable' );
		}
		if ( ! $this->collections->store_repaired_binding_if_current(
			$collection_id,
			$generation['project_id'],
			$generation['site_hash'],
			$binding
		) ) {
			return $this->response_after_binding_conflict();
		}
		$metadata = $this->collections->refresh_metadata_for( $collection_id );
		if (
			is_wp_error( $metadata )
			|| ! $this->inspector->same_generation( $generation )
			|| ! $this->binding_matches( $collection_id, $generation )
		) {
			return $this->repair_response( 'unavailable' );
		}

		do_action( 'wpe/ai/knowledgebase/trigger_index', true, false, true );

		return $this->whole_site_sync_started( $collection_id, $generation )
			? $this->repair_response( 'reindexed' )
			: $this->repair_response( 'unavailable' );
	}

	/**
	 * Confirm the forced whole-site sync started for the inspected site URL.
	 *
	 * @param string               $collection_id Collection ID observed during inspection.
	 * @param array<string, mixed> $generation    Connection generation observed during inspection.
	 *
	 * @return bool Whether the expected whole-site sync is active or completed.
	 */
	private function whole_site_sync_started( string $collection_id, array $generation ): bool {
		if (
			! $this->inspector->same_generation( $generation )
			|| ! $this->binding_matches( $collection_id, $generation )
		) {
			return false;
		}

		$state = $this->sync_state->get();
		if (
			empty( $state['whole_site_sync'] )
			|| (string) $state['sync_site_hash'] !== (string) $generation['site_hash']
		) {
			return false;
		}

		return Status::STATE_IN_PROGRESS === $state['status']
			|| (
				Status::STATE_FINISHED === $state['status']
				&& (string) $state['last_full_sync_site_hash'] === (string) $generation['site_hash']
			);
	}

	/**
	 * Confirm the local binding still identifies the inspected collection and site.
	 *
	 * @param string               $collection_id Collection ID observed during inspection.
	 * @param array<string, mixed> $generation    Connection generation observed during inspection.
	 *
	 * @return bool Whether the binding remains current.
	 */
	private function binding_matches( string $collection_id, array $generation ): bool {
		$binding = $this->collections->binding();

		return $binding['collection_id'] === $collection_id
			&& $binding['project_id'] === $generation['project_id']
			&& $binding['site_hash'] === $generation['site_hash'];
	}

	/**
	 * Bind an existing collection if the gateway primary remains empty.
	 *
	 * @param string               $collection_id    Collection ID.
	 * @param array<string, mixed> $generation       Connection generation.
	 * @param string               $expected_primary Gateway primary observed during health inspection.
	 * @param array<string, mixed> $binding_snapshot Local binding observed during inspection.
	 * @param bool                 $store_binding    Whether the repair must replace the local binding.
	 *
	 * @return bool Whether the conditional repair completed.
	 */
	private function bind_if_current( string $collection_id, array $generation, string $expected_primary, array $binding_snapshot, bool $store_binding ): bool {
		if ( ! $this->inspector->same_generation( $generation ) ) {
			return false;
		}

		$result = $this->client->bind_primary_if_current(
			$collection_id,
			'' === $expected_primary ? null : $expected_primary
		);
		if ( is_wp_error( $result ) || ! $this->inspector->same_generation( $generation ) ) {
			return false;
		}
		if ( ! $store_binding ) {
			return $this->collections->binding_matches_snapshot( $binding_snapshot );
		}

		return $this->store_if_current( $collection_id, $generation, $binding_snapshot );
	}

	/**
	 * Store a local binding only after a fresh connection-generation read.
	 *
	 * @param string               $collection_id   Collection ID.
	 * @param array<string, mixed> $generation      Connection generation.
	 * @param array<string, mixed> $binding_snapshot Local binding observed during inspection.
	 *
	 * @return bool Whether the binding was stored.
	 */
	private function store_if_current( string $collection_id, array $generation, array $binding_snapshot ): bool {
		if ( ! $this->inspector->same_generation( $generation ) ) {
			return false;
		}

		return $this->collections->store_repaired_binding_if_current(
			$collection_id,
			$generation['project_id'],
			$generation['site_hash'],
			$binding_snapshot
		);
	}

	/**
	 * Re-read health after a conditional write conflict.
	 *
	 * @return array{result: string, retry?: bool} Repair response.
	 */
	private function response_after_binding_conflict(): array {
		$inspection = $this->inspector->inspect();
		if ( 'ready' === $inspection['state'] ) {
			return $this->repair_response( 'ready' );
		}

		return $this->repair_response( 'unavailable' );
	}

	/**
	 * Build the limited public health response shape.
	 *
	 * @param string $state Bounded state.
	 *
	 * @return array{state: string, retry?: bool} Public response.
	 */
	private function health_response( string $state ): array {
		$response = array( 'state' => $state );
		if ( 'unavailable' === $state ) {
			$response['retry'] = true;
		}

		return $response;
	}

	/**
	 * Build the limited public repair response shape.
	 *
	 * @param string $result Bounded repair result.
	 *
	 * @return array{result: string, retry?: bool} Public response.
	 */
	private function repair_response( string $result ): array {
		$response = array( 'result' => $result );
		if ( 'unavailable' === $result ) {
			$response['retry'] = true;
		}

		return $response;
	}

	/**
	 * Acquire the short-lived repair lock.
	 *
	 * @return string Lock token, or empty when another repair is active.
	 */
	private function acquire_lock(): string {
		$token = uniqid( 'wpe_kb_health_', true );

		if ( add_option(
			self::OPTION_LOCK,
			array(
				'token'      => $token,
				'created_at' => time(),
			),
			'',
			false
		) ) {
			return $token;
		}

		$current = get_option( self::OPTION_LOCK, array() );
		if (
			is_array( $current )
			&& isset( $current['created_at'] )
			&& (int) $current['created_at'] + self::LOCK_TTL < time()
		) {
			delete_option( self::OPTION_LOCK );
			return $this->acquire_replacement_lock( $token );
		}

		return '';
	}

	/**
	 * Acquire a replacement lock after clearing an expired entry.
	 *
	 * @param string $token New lock token.
	 *
	 * @return string Lock token, or empty when another request won the race.
	 */
	private function acquire_replacement_lock( string $token ): string {
		$locked = add_option(
			self::OPTION_LOCK,
			array(
				'token'      => $token,
				'created_at' => time(),
			),
			'',
			false
		);

		return $locked ? $token : '';
	}

	/**
	 * Release only the lock this request acquired.
	 *
	 * @param string $token Lock token.
	 *
	 * @return void
	 */
	private function release_lock( string $token ): void {
		$current = get_option( self::OPTION_LOCK, array() );
		if ( is_array( $current ) && isset( $current['token'] ) && $token === (string) $current['token'] ) {
			delete_option( self::OPTION_LOCK );
		}
	}
}
