<?php
/**
 * Read-only Knowledge Base grounding status for the chatbot agent.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

use WPE\AI\KnowledgeBase\Sync\Status;

/**
 * Class GroundingStatus
 *
 * Reports the stable `{state, code, message?}` grounding status shown in the
 * admin. Never writes to the gateway, kb-sync or options.
 */
final class GroundingStatus {

	/**
	 * Agent CRUD boundary (reads only).
	 *
	 * @var AgentsClient
	 */
	private AgentsClient $client;

	/**
	 * Write lock, to report an update running in another request.
	 *
	 * @var AgentLock
	 */
	private AgentLock $lock;

	/**
	 * Reads the local collection binding.
	 *
	 * @var callable
	 */
	private $collection_id;

	/**
	 * Reads the current sync state.
	 *
	 * @var callable
	 */
	private $sync_state;

	/**
	 * Reads shared sync enablement.
	 *
	 * @var callable
	 */
	private $sync_enabled;

	/**
	 * Constructor.
	 *
	 * Callable parameters are narrow test seams around the shared kb-sync
	 * singleton. Production callers omit them.
	 *
	 * @since 0.14.0
	 * @param AgentsClient           $client Agent CRUD boundary.
	 * @param AgentLock              $lock    Write lock.
	 * @param array<string,callable> $sync    Optional `collection_id`, `sync_state`, `sync_enabled` overrides.
	 */
	public function __construct( AgentsClient $client, AgentLock $lock, array $sync = array() ) {
		$calls               = KbSyncBoundary::calls( $sync );
		$this->client        = $client;
		$this->lock          = $lock;
		$this->collection_id = $calls['collection_id'];
		$this->sync_state    = $calls['sync_state'];
		$this->sync_enabled  = $calls['sync_enabled'];
	}

	/**
	 * Current grounding status for a settings snapshot.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings Settings snapshot.
	 * @return array<string,string>
	 */
	public function status( array $settings ): array {
		if ( $this->lock->held_elsewhere() ) {
			return self::state( 'updating', 'grounding_update_in_progress' );
		}

		$invalid_scope = self::invalid_scope( $settings );
		if ( null !== $invalid_scope ) {
			return $invalid_scope;
		}

		if ( AgentSyncFlag::is_set() ) {
			return self::state( 'agent_drift', 'grounding_sync_pending' );
		}

		$collection_id = (string) call_user_func( $this->collection_id );
		$local         = $this->local_status( $settings, $collection_id, (string) call_user_func( $this->sync_state ) );
		if ( null !== $local ) {
			return $local;
		}

		return $this->agent_status( $settings, $collection_id );
	}

	/**
	 * Whether the agent's KB tools match the collection and post-type scope.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings      Settings snapshot.
	 * @param string              $collection_id Expected collection id.
	 * @return array<string,string>
	 */
	public function agent_status( array $settings, string $collection_id ): array {
		$agent_id = AgentSync::agent_id();
		if ( '' === $agent_id ) {
			return self::state( 'agent_missing', 'agent_not_configured' );
		}

		$agent = $this->client->get( $agent_id );
		if ( is_wp_error( $agent ) ) {
			if ( AgentSync::HTTP_STATUS_NOT_FOUND === GatewayFailure::gateway_error_status( $agent ) ) {
				return self::state( 'agent_missing', 'agent_not_found' );
			}

			return self::state( 'unknown', 'agent_read_failed', __( 'Could not verify Knowledge Base grounding.', 'wpe-ai-chatbot' ) );
		}

		if ( ! self::grounding_matches( $agent, $collection_id, $settings ) ) {
			return self::state( 'agent_drift', 'grounding_mismatch' );
		}

		return self::state( 'connected', 'grounding_connected' );
	}

	/**
	 * The repairable status for a selected scope with no post types.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings Settings snapshot.
	 * @return array<string,string>|null
	 */
	public static function invalid_scope( array $settings ): ?array {
		if ( 'selected' === ( $settings['kb_post_type_scope'] ?? '' ) && array() === KbIndexing::retrieval_slugs_from( $settings ) ) {
			return self::state(
				'invalid_scope',
				'no_post_types_selected',
				__( 'Select at least one post type, or switch to all public post types.', 'wpe-ai-chatbot' )
			);
		}

		return null;
	}

	/**
	 * Builds a bounded public status payload.
	 *
	 * @since 0.14.0
	 * @param string $state   Stable state.
	 * @param string $code    Stable code.
	 * @param string $message Optional public message.
	 * @return array<string,string>
	 */
	public static function state( string $state, string $code, string $message = '' ): array {
		$result = array(
			'state' => $state,
			'code'  => $code,
		);
		if ( '' !== $message ) {
			$result['message'] = $message;
		}

		return $result;
	}

	/**
	 * Statuses that need no agent request.
	 *
	 * @param array<string,mixed> $settings      Settings snapshot.
	 * @param string              $collection_id Bound collection id.
	 * @param string              $sync_state    Current sync state.
	 * @return array<string,string>|null
	 */
	private function local_status( array $settings, string $collection_id, string $sync_state ): ?array {
		if ( ! KbIndexing::grounding_enabled_from( $settings ) ) {
			return self::state( 'disabled', '' === $collection_id ? 'never_grounded' : 'grounding_disabled' );
		}
		if ( Status::STATE_ERROR === $sync_state ) {
			return self::state( 'sync_error', 'index_failed', __( 'Knowledge Base indexing failed.', 'wpe-ai-chatbot' ) );
		}
		if ( '' === $collection_id ) {
			return self::state( 'unbound', 'collection_unbound' );
		}
		if ( ! (bool) call_user_func( $this->sync_enabled ) ) {
			return self::state( 'unbound', 'sync_disabled' );
		}
		if ( Status::STATE_IDLE === $sync_state ) {
			return self::state( 'unbound', 'index_idle' );
		}
		if ( Status::STATE_IN_PROGRESS === $sync_state ) {
			return self::state( 'indexing', 'index_in_progress' );
		}
		if ( Status::STATE_FINISHED !== $sync_state ) {
			return self::state( 'unknown', 'index_state_unknown' );
		}

		return null;
	}

	/**
	 * Compares exact collection and normalized post-type filters.
	 *
	 * @param array<string,mixed> $agent         Gateway agent.
	 * @param string              $collection_id Expected collection id.
	 * @param array<string,mixed> $settings      Settings snapshot.
	 * @return bool
	 */
	private static function grounding_matches( array $agent, string $collection_id, array $settings ): bool {
		$expected_types = KbIndexing::retrieval_slugs_from( $settings );
		sort( $expected_types );
		$kb_tools = array();

		foreach ( is_array( $agent['tools'] ?? null ) ? $agent['tools'] : array() as $tool ) {
			if ( ! is_array( $tool ) || 'knowledge_base' !== ( $tool['type'] ?? '' ) ) {
				continue;
			}
			$kb_tools[] = $tool;

			$actual_types = is_array( $tool['filters']['type'] ?? null ) ? array_values( $tool['filters']['type'] ) : array();
			$actual_types = array_values( array_unique( array_map( 'strval', $actual_types ) ) );
			sort( $actual_types );

			if ( (string) ( $tool['collection_id'] ?? '' ) === $collection_id && $actual_types === $expected_types ) {
				return true;
			}
		}

		return array() === $expected_types && array() === $kb_tools;
	}
}
