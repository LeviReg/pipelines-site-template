<?php
/**
 * The agent CRUD calls the chatbot makes.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Interface AgentsClient
 *
 * The agent CRUD calls the chatbot makes. Production wraps the shared
 * AgentManager; tests use an in-memory fake.
 */
interface AgentsClient {

	/**
	 * Fetch one agent.
	 *
	 * @since 0.14.0
	 * @param string $agent_id Agent id.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function get( string $agent_id );

	/**
	 * List agents matching a metadata filter.
	 *
	 * @since 0.14.0
	 * @param array<string,scalar> $query    Query parameters such as `next_page`.
	 * @param array<string,scalar> $metadata Single metadata key => value filter.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function list( array $query, array $metadata );

	/**
	 * Create an agent.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $fields     Agent fields.
	 * @param string              $created_by App identifier stamped into metadata.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function create( array $fields, string $created_by );

	/**
	 * Partially update an agent. `tools` replaces the whole tools[] array.
	 *
	 * @since 0.14.0
	 * @param string              $agent_id Agent id.
	 * @param array<string,mixed> $fields   Fields to update.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function update( string $agent_id, array $fields );
}
