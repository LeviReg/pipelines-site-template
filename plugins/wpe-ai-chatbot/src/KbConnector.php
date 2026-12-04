<?php
/**
 * Explicit Knowledge Base Connect/Reconnect for the chatbot.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

use WPE\AI\KnowledgeBase\Sync\Status;

/**
 * Class KbConnector
 *
 * Prepares shared indexing (enable sync, ensure the collection, start an
 * index when needed), then syncs the agent and reports grounding status.
 * The admin UI enables grounding only through this Connect action.
 */
final class KbConnector {

	/**
	 * Agent writer.
	 *
	 * @var AgentSync
	 */
	private AgentSync $sync;

	/**
	 * Grounding status reader.
	 *
	 * @var GroundingStatus
	 */
	private GroundingStatus $status;

	/**
	 * Reads the local collection binding.
	 *
	 * @var callable
	 */
	private $collection_id;

	/**
	 * Ensures the remote collection exists.
	 *
	 * @var callable
	 */
	private $ensure_collection;

	/**
	 * Reads the current sync state.
	 *
	 * @var callable
	 */
	private $sync_state;

	/**
	 * Starts a full index.
	 *
	 * @var callable
	 */
	private $start_index;

	/**
	 * Reads shared sync enablement.
	 *
	 * @var callable
	 */
	private $sync_enabled;

	/**
	 * Enables shared sync.
	 *
	 * @var callable
	 */
	private $enable_sync;

	/**
	 * Constructor.
	 *
	 * Callable parameters are narrow test seams around the shared kb-sync
	 * singleton. Production callers omit them.
	 *
	 * @since 0.14.0
	 * @param AgentSync              $sync   Agent writer.
	 * @param GroundingStatus        $status Grounding status reader.
	 * @param array<string,callable> $kb     Optional kb-sync boundary overrides.
	 */
	public function __construct( AgentSync $sync, GroundingStatus $status, array $kb = array() ) {
		$calls                   = KbSyncBoundary::calls( $kb );
		$this->sync              = $sync;
		$this->status            = $status;
		$this->collection_id     = $calls['collection_id'];
		$this->ensure_collection = $calls['ensure_collection'];
		$this->sync_state        = $calls['sync_state'];
		$this->start_index       = $calls['start_index'];
		$this->sync_enabled      = $calls['sync_enabled'];
		$this->enable_sync       = $calls['enable_sync'];
	}

	/**
	 * Connects or reconnects the Knowledge Base and grounds the agent.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings Persisted settings.
	 * @return array<string,string> Grounding status.
	 */
	public function connect( array $settings ): array {
		$invalid_scope = GroundingStatus::invalid_scope( $settings );
		if ( null !== $invalid_scope ) {
			return $invalid_scope;
		}

		if ( ! (bool) call_user_func( $this->sync_enabled ) ) {
			call_user_func( $this->enable_sync );
		}

		$sync_state    = (string) call_user_func( $this->sync_state );
		$collection_id = (string) call_user_func( $this->collection_id );
		$needs_index   = Status::STATE_IN_PROGRESS !== $sync_state
			&& ( '' === $collection_id || in_array( $sync_state, array( Status::STATE_IDLE, Status::STATE_ERROR ), true ) );

		if ( Status::STATE_IN_PROGRESS !== $sync_state ) {
			$ensured = call_user_func( $this->ensure_collection );
			if ( is_wp_error( $ensured ) || '' === (string) $ensured ) {
				return GroundingStatus::state( 'unknown', 'collection_ensure_failed', __( 'Could not prepare the Knowledge Base.', 'wpe-ai-chatbot' ) );
			}

			$collection_id = (string) $ensured;
		}

		if ( $needs_index ) {
			call_user_func( $this->start_index );
			$sync_state = (string) call_user_func( $this->sync_state );
		}

		if ( '' === $collection_id ) {
			return GroundingStatus::state( 'unbound', 'collection_unbound' );
		}

		$result = $this->sync->sync( $settings );
		if ( ! $result->ok() ) {
			return self::failure_status( $result );
		}

		if ( Status::STATE_IN_PROGRESS === $sync_state ) {
			return GroundingStatus::state( 'indexing', 'index_in_progress' );
		}

		return $this->status->agent_status( $settings, $collection_id );
	}

	/**
	 * Status for a failed agent sync during Connect.
	 *
	 * @param AgentSyncResult $result Failed sync outcome.
	 * @return array<string,string>
	 */
	private static function failure_status( AgentSyncResult $result ): array {
		if ( AgentSyncResult::LOCKED === $result->code() ) {
			return GroundingStatus::state( 'updating', 'grounding_update_in_progress' );
		}

		if ( $result->read_failed() ) {
			return GroundingStatus::state( 'unknown', 'agent_read_failed', __( 'Could not verify the Chatbot agent.', 'wpe-ai-chatbot' ) );
		}

		return GroundingStatus::state( 'unknown', 'agent_patch_failed', __( 'Could not repair Knowledge Base grounding.', 'wpe-ai-chatbot' ) );
	}
}
