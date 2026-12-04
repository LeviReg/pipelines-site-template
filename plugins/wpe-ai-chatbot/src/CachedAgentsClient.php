<?php
/**
 * AgentsClient backed by the shared AgentManager, with a per-request read cache.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class CachedAgentsClient
 *
 * Production AgentsClient. Agent reads are cached for the lifetime of the
 * instance, which the plugin builds once per request, so provisioning and
 * the grounding status read share one GET.
 */
final class CachedAgentsClient implements AgentsClient {

	/**
	 * Shared agent CRUD facade.
	 *
	 * @var \WPE\AI\Agents\AgentManager
	 */
	private \WPE\AI\Agents\AgentManager $agents;

	/**
	 * Agent reads keyed by id, including failed reads.
	 *
	 * @var array<string, array<string,mixed>|\WP_Error>
	 */
	private array $cache = array();

	/**
	 * Constructor.
	 *
	 * @since 0.14.0
	 * @param \WPE\AI\Agents\AgentManager|null $agents Agent facade. Defaults to the shared library instance.
	 */
	public function __construct( ?\WPE\AI\Agents\AgentManager $agents = null ) {
		$this->agents = $agents ?? \WPE\AI\Agents\Plugin::instance()->agents();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.14.0
	 * @param string $agent_id Agent id.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function get( string $agent_id ) {
		if ( ! array_key_exists( $agent_id, $this->cache ) ) {
			$this->cache[ $agent_id ] = $this->agents->get( $agent_id );
		}

		return $this->cache[ $agent_id ];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.14.0
	 * @param array<string,scalar> $query    Query parameters.
	 * @param array<string,scalar> $metadata Metadata filter.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function list( array $query, array $metadata ) {
		return $this->agents->list( $query, $metadata );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $fields     Agent fields.
	 * @param string              $created_by App identifier.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function create( array $fields, string $created_by ) {
		$created = $this->agents->create( $fields, $created_by );
		$this->remember( $created );

		return $created;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.14.0
	 * @param string              $agent_id Agent id.
	 * @param array<string,mixed> $fields   Fields to update.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function update( string $agent_id, array $fields ) {
		unset( $this->cache[ $agent_id ] );
		$updated = $this->agents->update( $agent_id, $fields );
		$this->remember( $updated );

		return $updated;
	}

	/**
	 * Cache a write response when it is a complete agent.
	 *
	 * @param array<string,mixed>|\WP_Error $agent Write response.
	 * @return void
	 */
	private function remember( $agent ): void {
		if ( is_array( $agent ) && is_string( $agent['id'] ?? null ) && array_key_exists( 'tools', $agent ) ) {
			$this->cache[ $agent['id'] ] = $agent;
		}
	}
}
