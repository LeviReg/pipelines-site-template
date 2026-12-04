<?php
/**
 * Read-only Knowledge Base health state inspection.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Reads the gateway and local cache to classify Knowledge Base binding health.
 *
 * @since 0.2.3
 */
class HealthInspector {

	/**
	 * Gateway client.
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
		$this->client      = $client;
		$this->collections = $collections;
		$this->sync_state  = $sync_state ?? new SyncState();
	}

	/**
	 * Evaluate state without mutating WordPress, gateway, or sync state.
	 *
	 * @return array<string, mixed> Internal health state.
	 */
	public function inspect(): array {
		$generation       = $this->generation();
		$connection_state = $this->connection_state( $generation );
		if ( null !== $connection_state ) {
			return $connection_state;
		}

		$site = $this->client->get_site_read_only();
		if ( $this->site_is_unavailable( $site, $generation ) ) {
			return array( 'state' => 'unavailable' );
		}

		return $this->binding_state( $site, $generation );
	}

	/**
	 * Read current connection identity from uncached options.
	 *
	 * @return array{connected: bool, client_id: string, site_id: string, account_id: string, project_id: string, site_hash: string} Current generation.
	 */
	public function generation(): array {
		$this->clear_connection_option_cache();

		// Check the connection before reading the identity options: the auth
		// library's check also repairs a flag or client ID that a stale object
		// cache hides, and the reads below need the repaired values.
		$has_auth_check = function_exists( 'wpe_auth_is_connected' );
		$connected      = $has_auth_check && (bool) wpe_auth_is_connected();

		$client_id  = (string) get_option( 'wpe_auth_client_id', '' );
		$site_id    = (string) get_option( 'wpe_auth_site_id', '' );
		$account_id = SiteAccount::id();
		$project_id = (string) get_option( 'wpe_auth_project_id', '' );
		$site_url   = class_exists( '\WpeAuthCore' ) ? (string) \WpeAuthCore::canonical_site_url() : (string) get_option( 'siteurl', '' );

		if ( ! $has_auth_check ) {
			$connected = (bool) get_option( 'wpe_auth_registered', false ) && '' !== $client_id;
		}

		return array(
			'connected'  => $connected,
			'client_id'  => $client_id,
			'site_id'    => $site_id,
			'account_id' => $account_id,
			'project_id' => $project_id,
			'site_hash'  => substr( sha1( implode( '|', array( $account_id, $project_id, $site_url ) ) ), 0, CollectionManager::HASH_LENGTH ),
		);
	}

	/**
	 * Compare a captured generation to a freshly uncached one.
	 *
	 * @param array<string, mixed> $generation Captured generation.
	 *
	 * @return bool Whether the generation is still current.
	 * @phpstan-impure
	 */
	public function same_generation( array $generation ): bool {
		return $generation === $this->generation();
	}

	/**
	 * Check prerequisites before making a gateway health request.
	 *
	 * @param array<string, mixed> $generation Current connection generation.
	 *
	 * @return array<string, string>|null Terminal health state, or null when ready to inspect.
	 */
	private function connection_state( array $generation ): ?array {
		if ( ! $generation['connected'] || '' === $generation['project_id'] ) {
			return array( 'state' => 'unavailable' );
		}
		if ( ! Plugin::instance()->is_enabled() ) {
			return array( 'state' => 'setup_required' );
		}

		return null;
	}

	/**
	 * Determine whether a gateway site response is no longer safe to inspect.
	 *
	 * @param array<string, mixed>|WP_Error $site       Gateway site response.
	 * @param array<string, mixed>          $generation Current connection generation.
	 *
	 * @return bool Whether the response is unavailable or belongs to another generation.
	 */
	private function site_is_unavailable( $site, array $generation ): bool {
		return is_wp_error( $site )
			|| ! $this->same_generation( $generation )
			|| ! $this->site_matches( $site, $generation );
	}

	/**
	 * Determine health from a verified gateway site response and the local cache.
	 *
	 * @param array<string, mixed> $site       Verified gateway site response.
	 * @param array<string, mixed> $generation Current connection generation.
	 *
	 * @return array<string, mixed> Internal health state.
	 */
	private function binding_state( array $site, array $generation ): array {
		$primary = isset( $site['kb_collection_id'] ) ? (string) $site['kb_collection_id'] : '';
		if ( '' !== $primary ) {
			$primary_live = $this->collection_is_live( $primary );
			if ( is_wp_error( $primary_live ) ) {
				return array( 'state' => 'unavailable' );
			}
			if ( $primary_live ) {
				$binding_snapshot = $this->collections->binding_snapshot();
				$reindex_reason   = $this->reindex_reason( $generation );
				if ( '' !== $reindex_reason ) {
					return array(
						'state'      => 'reindex_required',
						'reason'     => $reindex_reason,
						'generation' => $generation,
						'primary'    => $primary,
						'binding'    => $binding_snapshot,
					);
				}

				return array(
					'state'      => 'ready',
					'generation' => $generation,
					'primary'    => $primary,
				);
			}
		}

		$binding_snapshot = $this->collections->binding_snapshot();
		$cache            = $binding_snapshot['binding'];
		if ( $this->cache_matches( $cache, $generation ) ) {
			$cache_live = $this->collection_is_live( $cache['collection_id'] );
			if ( is_wp_error( $cache_live ) ) {
				return array( 'state' => 'unavailable' );
			}
			if ( $cache_live ) {
				$reindex_reason = $this->reindex_reason( $generation );

				return array(
					'state'            => 'repairable',
					'generation'       => $generation,
					'cache'            => $cache['collection_id'],
					'primary'          => $primary,
					'binding'          => $binding_snapshot,
					'requires_reindex' => '' !== $reindex_reason,
					'reindex_reason'   => $reindex_reason,
				);
			}
		}

		return array(
			'state'      => 'rebuild_required',
			'generation' => $generation,
			'primary'    => $primary,
			'binding'    => $binding_snapshot,
		);
	}

	/**
	 * Return the reason a reindex is needed, or '' when it is not.
	 *
	 * @param array<string, mixed> $generation Current connection generation.
	 *
	 * @return string 'site_url'|'extractor_version'|'' (empty = no reindex).
	 */
	private function reindex_reason( array $generation ): string {
		$last_site_hash = $this->sync_state->last_full_sync_site_hash();
		if ( '' !== $last_site_hash && ! hash_equals( $last_site_hash, (string) $generation['site_hash'] ) ) {
			return 'site_url';
		}

		return $this->sync_state->extractor_reindex_needed() ? 'extractor_version' : '';
	}

	/**
	 * Confirm a collection remains visible to the connected project.
	 *
	 * @param string $collection_id Collection ID.
	 *
	 * @return bool|WP_Error True when live, false when missing, WP_Error on transport failure.
	 */
	private function collection_is_live( string $collection_id ) {
		$result = $this->client->get_collection( $collection_id );
		if ( ! is_wp_error( $result ) ) {
			return true;
		}

		$data = $result->get_error_data();
		if ( is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) {
			return false;
		}

		return $result;
	}

	/**
	 * Delete request-local option entries before each generation read.
	 *
	 * @return void
	 */
	private function clear_connection_option_cache(): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}

		foreach ( array( 'wpe_auth_registered', 'wpe_auth_client_id', 'wpe_auth_site_id', 'wpe_auth_account_id', 'wpe_auth_project_id', 'siteurl' ) as $option ) {
			wp_cache_delete( $option, 'options' );
		}
	}

	/**
	 * Confirm the gateway response describes the freshly read connection.
	 *
	 * @param array<string, mixed> $site       Gateway site response.
	 * @param array<string, mixed> $generation Current generation.
	 *
	 * @return bool Whether the site response belongs to this generation.
	 */
	private function site_matches( array $site, array $generation ): bool {
		return isset( $site['client_id'], $site['account_id'], $site['project_id'] )
			&& $generation['client_id'] === (string) $site['client_id']
			&& $generation['account_id'] === (string) $site['account_id']
			&& $generation['project_id'] === (string) $site['project_id']
			&& ( '' === $generation['site_id'] || ( isset( $site['site_id'] ) && $generation['site_id'] === (string) $site['site_id'] ) );
	}

	/**
	 * Validate that a cached binding belongs to the freshly read site generation.
	 *
	 * @param array<string, string> $binding    Local binding.
	 * @param array<string, mixed>  $generation Current generation.
	 *
	 * @return bool Whether the cache can be checked remotely.
	 */
	private function cache_matches( array $binding, array $generation ): bool {
		return '' !== $binding['collection_id']
			&& $generation['project_id'] === $binding['project_id']
			&& $generation['site_hash'] === $binding['site_hash'];
	}
}
