<?php
/**
 * The chatbot's agent object graph, built once per request.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class AgentServices
 *
 * Holds one agents client, lock, writer, status reader and connector so every
 * caller in a request shares the client's read cache and the lock's re-entrancy.
 */
final class AgentServices {

	/**
	 * Shared instance.
	 *
	 * @var AgentServices|null
	 */
	private static ?AgentServices $instance = null;

	/**
	 * Agent CRUD boundary.
	 *
	 * @var AgentsClient
	 */
	private AgentsClient $client;

	/**
	 * Write lock.
	 *
	 * @var AgentLock
	 */
	private AgentLock $lock;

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
	 * Explicit Knowledge Base Connect.
	 *
	 * @var KbConnector
	 */
	private KbConnector $connector;

	/**
	 * Constructor.
	 *
	 * @since 0.14.0
	 * @param AgentsClient|null      $client Agent CRUD boundary. Defaults to CachedAgentsClient.
	 * @param array<string,callable> $kb      Optional kb-sync boundary overrides, for tests.
	 */
	public function __construct( ?AgentsClient $client = null, array $kb = array() ) {
		$this->client    = $client ?? new CachedAgentsClient();
		$this->lock      = new AgentLock();
		$this->sync      = new AgentSync( $this->client, $this->lock );
		$this->status    = new GroundingStatus( $this->client, $this->lock, $kb );
		$this->connector = new KbConnector( $this->sync, $this->status, $kb );
	}

	/**
	 * The request's shared graph.
	 *
	 * @since 0.14.0
	 * @return AgentServices
	 */
	public static function instance(): AgentServices {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Replaces or clears the shared graph. For tests.
	 *
	 * @since 0.14.0
	 * @param AgentServices|null $services Replacement, or null to rebuild on next use.
	 * @return void
	 */
	public static function reset( ?AgentServices $services = null ): void {
		self::$instance = $services;
	}

	/**
	 * Agent writer.
	 *
	 * @since 0.14.0
	 * @return AgentSync
	 */
	public function sync(): AgentSync {
		return $this->sync;
	}

	/**
	 * Grounding status reader.
	 *
	 * @since 0.14.0
	 * @return GroundingStatus
	 */
	public function status(): GroundingStatus {
		return $this->status;
	}

	/**
	 * Explicit Knowledge Base Connect.
	 *
	 * @since 0.14.0
	 * @return KbConnector
	 */
	public function connector(): KbConnector {
		return $this->connector;
	}
}
