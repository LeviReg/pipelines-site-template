<?php
/**
 * Owns the site's primary Knowledge Base collection identity.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Resolves (and creates, on first enable) the single KB collection a site
 * indexes into, and keeps it stable across reconnects.
 *
 * The gateway is the source of truth: the site's `kb_collection_id` (BEES-434)
 * is read on demand and bound at creation time via `set_primary`. A local,
 * non-autoloaded option caches the binding for fast reads and as a defensive
 * fallback. The collection name is derived deterministically from a site hash
 * so it can be re-discovered by name if needed.
 *
 * @since 0.1.0
 */
class CollectionManager {

	/**
	 * Non-autoloaded option storing the resolved binding.
	 *
	 * @var string
	 */
	const OPTION_BINDING = 'wpe_kb_sync_collection';

	/**
	 * Non-autoloaded option recording that the metadata backfill has run.
	 *
	 * Stores the schema version so reconciliation can be re-applied later if
	 * the rules change.
	 *
	 * @var string
	 */
	const OPTION_METADATA_RECONCILE_VERSION = 'wpe_kb_sync_collection_metadata_version';

	/**
	 * Current metadata-reconciliation schema version.
	 *
	 * @var string
	 */
	const METADATA_RECONCILE_VERSION = '1';

	/**
	 * Deterministic collection-name prefix.
	 *
	 * @var string
	 */
	const NAME_PREFIX = 'wpe-kb-';

	/**
	 * Length of the truncated site hash used in the collection name.
	 *
	 * @var int
	 */
	const HASH_LENGTH = 12;

	/**
	 * HTTP conflict status returned when a same-named collection already exists.
	 *
	 * @var int
	 */
	const HTTP_CONFLICT = 409;

	/**
	 * Actions bounding an explicit authoritative rebind.
	 *
	 * @var string
	 */
	const ACTION_REBIND_START = 'wpe/ai/knowledgebase/rebind_start';
	const ACTION_REBIND_END   = 'wpe/ai/knowledgebase/rebind_end';

	/**
	 * REST client.
	 *
	 * @var RestClient
	 */
	private $client;

	/**
	 * Post enumerator (resolves the indexed post types).
	 *
	 * @var PostQuery
	 */
	private $query;

	/**
	 * Grounding-description builder.
	 *
	 * @var CollectionDescription
	 */
	private $description;

	/**
	 * Structured metadata builder (site + post-type labels).
	 *
	 * @var CollectionMetadata
	 */
	private $metadata;

	/**
	 * Constructor.
	 *
	 * @param RestClient                 $client      REST client.
	 * @param PostQuery|null             $query       Post enumerator. Defaults to a new instance.
	 * @param CollectionMetadata|null    $metadata    Metadata builder. Defaults to a new instance.
	 * @param CollectionDescription|null $description Description builder. Defaults to a new instance.
	 */
	public function __construct( RestClient $client, ?PostQuery $query = null, ?CollectionMetadata $metadata = null, ?CollectionDescription $description = null ) {
		$this->client      = $client;
		$this->query       = $query ?? new PostQuery();
		$this->metadata    = $metadata ?? new CollectionMetadata();
		$this->description = $description ?? new CollectionDescription();
	}

	/**
	 * Resolve the site's primary collection ID, creating it if necessary.
	 *
	 * @return string|WP_Error Collection ID on success, WP_Error on failure.
	 */
	public function ensure() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$project_id = $this->project_id();
		$primary    = $this->client->get_primary_collection_id();

		if ( Debug::enabled() ) {
			$cached_binding = $this->binding();
			Debug::log(
				'collection.ensure',
				array(
					'project'     => $project_id,
					'primary'     => is_wp_error( $primary ) ? 'err:' . $primary->get_error_code() : (string) $primary,
					'cached'      => $cached_binding['collection_id'],
					'cached_proj' => $cached_binding['project_id'],
				)
			);
		}

		if ( ! is_wp_error( $primary ) && '' !== $primary ) {
			$this->store( $primary, $project_id );
			return $primary;
		}

		// A WP_Error here (e.g. a transient gateway/network failure) is
		// deliberately not returned: we fall through to the cached binding so an
		// already-bound site keeps working offline. With no usable cache we then
		// attempt create(), whose own WP_Error surfaces the failure to the caller.
		$cached = $this->binding();
		if ( '' !== $cached['collection_id'] && $cached['project_id'] === $project_id ) {
			return $cached['collection_id'];
		}

		return $this->create( $project_id );
	}

	/**
	 * Ensure the collection inside an explicit reconnect transaction.
	 *
	 * Consumers may suppress intermediate binding side effects between these
	 * narrowly-scoped actions while still observing ordinary collection changes.
	 *
	 * @return string|WP_Error Collection ID on success, WP_Error on failure.
	 */
	public function ensure_for_reconnect() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		do_action( self::ACTION_REBIND_START ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Constant contains the prefixed hook literal.
		do_action_deprecated( 'wpe/knowledgebase/rebind_start', array(), LegacyHooks::RENAMED_IN, self::ACTION_REBIND_START );
		$previous = $this->binding();
		try {
			delete_option( self::OPTION_BINDING );
			$result = $this->ensure();
			if ( is_wp_error( $result ) && '' !== $previous['collection_id'] ) {
				$this->store( $previous['collection_id'], $previous['project_id'] );
			}

			return $result;
		} finally {
			do_action( self::ACTION_REBIND_END ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Constant contains the prefixed hook literal.
			do_action_deprecated( 'wpe/knowledgebase/rebind_end', array(), LegacyHooks::RENAMED_IN, self::ACTION_REBIND_END );
		}
	}

	/**
	 * Return the cached collection ID without any network call.
	 *
	 * @return string Collection ID, or empty string when unbound.
	 */
	public function collection_id(): string {
		return $this->binding()['collection_id'];
	}

	/**
	 * Return the current deterministic site hash for health validation.
	 *
	 * @return string Truncated site hash.
	 */
	public function current_site_hash(): string {
		return $this->site_hash();
	}

	/**
	 * Create or adopt this site's deterministic collection without changing a
	 * local or gateway primary binding. Used only by the explicit repair flow,
	 * which establishes the gateway binding through a conditional write.
	 *
	 * @return string|WP_Error Collection ID on success, WP_Error on failure.
	 */
	public function create_unbound_for_repair() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		return $this->create( $this->project_id(), false, false );
	}

	/**
	 * Persist a repaired binding only if its inspected local state is unchanged.
	 *
	 * @param string               $collection_id Collection ID.
	 * @param string               $project_id    Current project ID.
	 * @param string               $site_hash     Site hash observed during inspection.
	 * @param array<string, mixed> $snapshot      Binding observed during inspection.
	 *
	 * @return bool Whether this repair won the local binding race.
	 */
	public function store_repaired_binding_if_current( string $collection_id, string $project_id, string $site_hash, array $snapshot ): bool {
		$value = $this->binding_value( $collection_id, $project_id, $site_hash );
		if ( ! $snapshot['exists'] ) {
			return add_option( self::OPTION_BINDING, $value, '', false );
		}
		if ( maybe_serialize( $snapshot['value'] ) === maybe_serialize( $value ) ) {
			return $this->binding_matches_snapshot( $snapshot );
		}

		return $this->replace_binding_if_current( $snapshot['value'], $value );
	}

	/**
	 * Check whether the local binding still matches an inspected snapshot.
	 *
	 * @param array<string, mixed> $snapshot Binding observed during inspection.
	 *
	 * @return bool Whether no other request has changed the binding.
	 */
	public function binding_matches_snapshot( array $snapshot ): bool {
		wp_cache_delete( self::OPTION_BINDING, 'options' );
		$current = get_option( self::OPTION_BINDING, null );

		return ( null !== $current ) === $snapshot['exists']
			&& maybe_serialize( $current ) === maybe_serialize( $snapshot['value'] );
	}

	/**
	 * Forget the local binding (e.g. after the collection is deleted).
	 *
	 * @return void
	 */
	public function clear(): void {
		delete_option( self::OPTION_BINDING );

		// An unbound collection has nothing to reconcile, so drop the daily
		// repair event instead of letting it fire (as a no-op) forever after a
		// disconnect or full empty. CollectionReconcileCron re-arms it on the
		// next request once a collection is bound again.
		wp_clear_scheduled_hook( CollectionReconcileCron::HOOK );

		// A pending reindex belongs to the forgotten collection.
		wp_clear_scheduled_hook( ExtractorReindexCron::HOOK );
	}

	/**
	 * Refresh the bound collection's grounding description.
	 *
	 * Retains the pre-metadata behavior while older gateway/plugin versions may
	 * still consume the description field.
	 *
	 * @return bool|WP_Error True on success, false when unbound, WP_Error on failure.
	 */
	public function refresh_description() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection_id = $this->collection_id();

		if ( '' === $collection_id ) {
			return false;
		}

		$response = $this->client->update_collection(
			$collection_id,
			array( 'description' => $this->build_description() )
		);

		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Refresh the bound collection's structured metadata and legacy description.
	 *
	 * Rebuilds the metadata payload (site + post-type labels) from the current
	 * WordPress state and pushes it with the description retained from the
	 * pre-metadata behavior. Intended to be called when indexing settings change.
	 *
	 * @return bool|WP_Error True on success, false when no collection is bound, WP_Error on failure.
	 */
	public function refresh_metadata() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection_id = $this->collection_id();

		if ( '' === $collection_id ) {
			return false;
		}

		return $this->refresh_metadata_for( $collection_id );
	}

	/**
	 * Refresh structured metadata and legacy description for a specific collection.
	 *
	 * @param string $collection_id Collection ID.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function refresh_metadata_for( string $collection_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$metadata = $this->build_metadata();
		if ( empty( $metadata ) ) {
			// Nothing structured to push (no site fields, no indexed post
			// types).
			return true;
		}

		$response = $this->client->update_collection(
			$collection_id,
			array(
				'description' => $this->build_description(),
				'metadata'    => $metadata,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$this->failures_reported( $metadata );

		return true;
	}

	/**
	 * Remember the failure count the gateway now holds, so a sync does not send
	 * it again.
	 *
	 * @param array<string, mixed> $metadata Metadata the gateway holds.
	 *
	 * @return void
	 */
	private function failures_reported( array $metadata ): void {
		( new SyncState() )->mark_failures_reported(
			(int) ( $metadata['sync_status']['failed_documents'] ?? 0 ),
			! empty( $metadata['sync_status']['failed_documents_more'] )
		);
	}

	/**
	 * Whether the gateway's stored metadata differs from the local payload.
	 *
	 * @return bool|WP_Error True when a PATCH is needed, false when already in
	 *                       sync or when no collection is bound, WP_Error on
	 *                       gateway failure.
	 */
	public function metadata_is_stale() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection_id = $this->collection_id();

		if ( '' === $collection_id ) {
			return false;
		}

		$response = $this->client->get_collection( $collection_id );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$stored = array();
		if ( isset( $response['metadata'] ) && is_array( $response['metadata'] ) ) {
			$stored = $response['metadata'];
		}

		$local = $this->build_metadata();
		if ( ! $this->metadata_matches( $local, $stored ) ) {
			return true;
		}
		$this->failures_reported( $local );

		return false;
	}

	/**
	 * Backfill collection metadata when the gateway copy is stale.
	 *
	 * Intended for one-shot upgrade reconciliation (BEES-556): compares the
	 * stored metadata with the locally-built payload and PATCHes only when they
	 * differ.
	 *
	 * @return bool|WP_Error True when fresh or successfully patched, false when
	 *                       no collection is bound, WP_Error on failure.
	 */
	public function reconcile_metadata() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection_id = $this->collection_id();

		if ( '' === $collection_id ) {
			return false;
		}

		$stale = $this->metadata_is_stale();

		if ( is_wp_error( $stale ) ) {
			return $stale;
		}

		if ( ! $stale ) {
			return true;
		}

		return $this->refresh_metadata();
	}

	/**
	 * Whether the one-shot metadata backfill has already completed.
	 *
	 * @return bool
	 */
	public function metadata_reconcile_complete(): bool {
		return self::METADATA_RECONCILE_VERSION === (string) get_option( self::OPTION_METADATA_RECONCILE_VERSION, '' );
	}

	/**
	 * Record that the metadata backfill completed successfully.
	 *
	 * @return void
	 */
	public function mark_metadata_reconciled(): void {
		// PHP-46: not autoloaded — only consulted until the backfill completes.
		update_option( self::OPTION_METADATA_RECONCILE_VERSION, self::METADATA_RECONCILE_VERSION, false );
	}

	/**
	 * Compare two metadata payloads after normalising key order.
	 *
	 * @param array<string, mixed> $expected Locally-built metadata.
	 * @param array<string, mixed> $stored   Gateway metadata.
	 *
	 * @return bool True when the payloads are equivalent.
	 */
	public function metadata_matches( array $expected, array $stored ): bool {
		return CollectionMetadataNormalizer::normalize( $expected ) === CollectionMetadataNormalizer::normalize( $stored );
	}

	/**
	 * Build the structured metadata payload (site + post-type labels)
	 * from the current WordPress state.
	 *
	 * @return array<string, mixed> Metadata payload.
	 */
	private function build_metadata(): array {
		return $this->metadata->build( $this->query->indexable_post_types() );
	}

	/**
	 * Build the grounding description from the current indexed post types.
	 *
	 * @return string Description.
	 */
	private function build_description(): string {
		return $this->description->build( $this->query->indexable_post_types() );
	}

	/**
	 * Create the primary collection (or adopt an existing same-named one).
	 *
	 * @param string $project_id    The current project ID.
	 * @param bool   $set_primary   Whether to bind at create time.
	 * @param bool   $store_binding Whether to persist the local binding.
	 *
	 * @return string|WP_Error Collection ID on success, WP_Error on failure.
	 */
	private function create( string $project_id, bool $set_primary = true, bool $store_binding = true ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$name     = $this->collection_name();
		$response = $this->client->create_collection( $name, $set_primary, $this->build_description(), $this->build_metadata() );

		if ( is_wp_error( $response ) ) {
			$data   = $response->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

			if ( self::HTTP_CONFLICT === $status ) {
				return $this->adopt_by_name( $name, $project_id, $store_binding );
			}

			return $response;
		}

		$id = isset( $response['id'] ) ? (string) $response['id'] : '';

		if ( '' === $id ) {
			return new WP_Error(
				'wpe_kb_sync_collection_missing_id',
				__( 'The Knowledge Base did not return a collection ID.', 'wpe-kb-sync' )
			);
		}

		if ( $store_binding ) {
			$this->store( $id, $project_id );
		}

		return $id;
	}

	/**
	 * Adopt an existing collection that matches the deterministic name.
	 *
	 * @param string $name          The deterministic collection name.
	 * @param string $project_id    The current project ID.
	 * @param bool   $store_binding Whether to persist the local binding.
	 *
	 * @return string|WP_Error Collection ID on success, WP_Error on failure.
	 */
	private function adopt_by_name( string $name, string $project_id, bool $store_binding = true ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$response = $this->client->list_collections();

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// The gateway returns the list under `collections` (see the
		// ListCollectionsResponse schema); tolerate a `data` envelope as a
		// fallback. Reading only `data` here meant a 409-conflict adoption never
		// found the existing collection and always failed with
		// wpe_kb_sync_collection_not_found.
		if ( isset( $response['collections'] ) && is_array( $response['collections'] ) ) {
			$collections = $response['collections'];
		} elseif ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
			$collections = $response['data'];
		} else {
			$collections = array();
		}

		foreach ( $collections as $collection ) {
			if ( isset( $collection['name'], $collection['id'] ) && $name === $collection['name'] ) {
				$id = (string) $collection['id'];
				if ( $store_binding ) {
					$this->store( $id, $project_id );
				}
				return $id;
			}
		}

		return new WP_Error(
			'wpe_kb_sync_collection_not_found',
			__( 'Could not locate the existing Knowledge Base collection for this site.', 'wpe-kb-sync' )
		);
	}

	/**
	 * Build the deterministic collection name for this site.
	 *
	 * Public so callers (e.g. a full reset) can scope operations to this site's
	 * own collection rather than every collection in the shared project.
	 *
	 * @return string Collection name.
	 */
	public function collection_name(): string {
		return self::NAME_PREFIX . $this->site_hash();
	}

	/**
	 * Derive a stable site hash from account, project, and site URL.
	 *
	 * @return string Truncated hex hash.
	 */
	private function site_hash(): string {
		$account_id = SiteAccount::id();
		$site_url   = class_exists( '\WpeAuthCore' )
			? (string) \WpeAuthCore::canonical_site_url()
			: (string) get_option( 'siteurl', '' );

		$seed = implode( '|', array( $account_id, $this->project_id(), $site_url ) );

		return substr( sha1( $seed ), 0, self::HASH_LENGTH );
	}

	/**
	 * Resolve the current project ID.
	 *
	 * @return string Project ID, or empty string when unset.
	 */
	private function project_id(): string {
		if ( function_exists( 'wpe_auth_get_project_id' ) ) {
			return (string) wpe_auth_get_project_id();
		}

		return (string) get_option( 'wpe_auth_project_id', '' );
	}

	/**
	 * Read the stored binding, normalised to a fixed shape.
	 *
	 * Public so consumers (e.g. the settings debug panel) can inspect the
	 * site's collection binding without a network call.
	 *
	 * @return array{collection_id: string, project_id: string, site_hash: string}
	 */
	public function binding(): array {
		$snapshot = $this->binding_snapshot();

		return $snapshot['binding'];
	}

	/**
	 * Read the exact option state alongside its normalised binding.
	 *
	 * @return array{exists: bool, value: mixed, binding: array{collection_id: string, project_id: string, site_hash: string}}
	 */
	public function binding_snapshot(): array {
		$stored = get_option( self::OPTION_BINDING, null );
		$value  = is_array( $stored ) ? $stored : array();

		return array(
			'exists'  => null !== $stored,
			'value'   => $stored,
			'binding' => array(
				'collection_id' => isset( $value['collection_id'] ) ? (string) $value['collection_id'] : '',
				'project_id'    => isset( $value['project_id'] ) ? (string) $value['project_id'] : '',
				'site_hash'     => isset( $value['site_hash'] ) ? (string) $value['site_hash'] : '',
			),
		);
	}

	/**
	 * Atomically replace an existing option value and notify post-update listeners.
	 *
	 * WordPress has no compare-and-swap option API. Pre-update hooks cannot run
	 * safely because the conditional write may lose; successful writes emit the
	 * corresponding post-update notifications after invalidating the cache.
	 *
	 * @param mixed                 $expected Expected raw option value.
	 * @param array<string, string> $value    Replacement binding.
	 *
	 * @return bool Whether the expected value was replaced.
	 */
	private function replace_binding_if_current( $expected, array $value ): bool {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options}
				SET option_value = %s
				WHERE option_name = %s
					AND BINARY option_value = BINARY %s",
				maybe_serialize( $value ),
				self::OPTION_BINDING,
				maybe_serialize( $expected )
			)
		);
		if ( 1 !== $updated ) {
			return false;
		}

		wp_cache_delete( self::OPTION_BINDING, 'options' );
		do_action( 'updated_option_' . self::OPTION_BINDING, $expected, $value, self::OPTION_BINDING );
		do_action( 'updated_option', self::OPTION_BINDING, $expected, $value );

		return true;
	}

	/**
	 * Build the persisted binding shape.
	 *
	 * @param string $collection_id Collection ID.
	 * @param string $project_id    Current project ID.
	 * @param string $site_hash     Site identity hash.
	 *
	 * @return array{collection_id: string, project_id: string, site_hash: string}
	 */
	private function binding_value( string $collection_id, string $project_id, string $site_hash ): array {
		return array(
			'collection_id' => $collection_id,
			'project_id'    => $project_id,
			'site_hash'     => $site_hash,
		);
	}

	/**
	 * Persist the binding (non-autoloaded).
	 *
	 * @param string $collection_id The resolved collection ID.
	 * @param string $project_id    The project the collection belongs to.
	 *
	 * @return void
	 */
	private function store( string $collection_id, string $project_id ): void {
		if ( Debug::enabled() ) {
			$existing = get_option( self::OPTION_BINDING, array() );
			$old_id   = is_array( $existing ) && isset( $existing['collection_id'] ) ? (string) $existing['collection_id'] : '';

			Debug::log(
				'collection.store',
				array(
					'new'     => $collection_id,
					'old'     => $old_id,
					'project' => $project_id,
					'changed' => $old_id !== $collection_id,
				)
			);
		}

		update_option(
			self::OPTION_BINDING,
			$this->binding_value( $collection_id, $project_id, $this->site_hash() ),
			false
		);
	}
}
