<?php
/**
 * Keeps the collection's index on the gateway's current schema.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * A new extractor can write fields an older index has no mapping for, such as
 * the element inventory, and the index rejects every such document. Before the
 * first write after an upgrade, or to a new collection, this asks the gateway
 * to bring the index up to its current schema, once per collection and
 * extractor version. The gateway owns the mapping; the plugin only says when.
 *
 * @since 0.4.0
 */
class IndexSchema {

	/**
	 * Option holding the collection and extractor version last synced, as
	 * "<collection>|<version>".
	 *
	 * @var string
	 */
	const OPTION = 'wpe_kb_sync_index_schema';

	/**
	 * Transient set after a failed sync, so writes do not each retry it.
	 *
	 * @var string
	 */
	const BACKOFF = 'wpe_kb_sync_index_schema_backoff';

	/**
	 * Seconds to wait after a failed sync before trying again.
	 *
	 * @var int
	 */
	const BACKOFF_TTL = 900;

	/**
	 * REST client.
	 *
	 * @var RestClient
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param RestClient $client REST client.
	 */
	public function __construct( RestClient $client ) {
		$this->client = $client;
	}

	/**
	 * Sync the collection's index schema unless it is already synced for this
	 * extractor version. A failure is logged and paused, never fatal: the
	 * write goes ahead, and a document the index rejects is recorded as failed
	 * and retried, as any rejection is.
	 *
	 * @param string $collection_id Collection ID.
	 *
	 * @return bool Whether the index is known to be on the current schema.
	 */
	public function ensure( string $collection_id ): bool {
		if ( '' === $collection_id ) {
			return false;
		}
		$key = $collection_id . '|' . DocumentBuilder::EXTRACTOR_VERSION;
		if ( get_option( self::OPTION, '' ) === $key ) {
			return true;
		}
		if ( false !== get_transient( self::BACKOFF ) ) {
			return false;
		}

		$response = $this->client->sync_collection_schema( $collection_id );
		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			Debug::log(
				'index_schema.sync_failed',
				array(
					'error'  => $response->get_error_code(),
					'status' => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0,
				)
			);
			set_transient( self::BACKOFF, time(), self::BACKOFF_TTL );

			return false;
		}

		update_option( self::OPTION, $key, false );
		delete_transient( self::BACKOFF );

		return true;
	}

	/**
	 * Forget the last sync, so the next write syncs again.
	 *
	 * @return void
	 */
	public function reset(): void {
		delete_option( self::OPTION );
		delete_transient( self::BACKOFF );
	}
}
