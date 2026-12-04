<?php
/**
 * The only writer of the chatbot's gateway agent.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class AgentSync
 *
 * Owns the stored agent id, 404 recovery, the combined prompt + model +
 * tools update, the write lock and the retry flag's lifecycle. Every trigger
 * (save, KB binding change, Connect, admin page load) goes through ensure()
 * or sync().
 */
final class AgentSync {

	/**
	 * Option holding the gateway agent id. Kept out of the settings option so
	 * a settings save can never write back a stale id.
	 *
	 * @var string
	 */
	const OPTION_AGENT_ID = 'wpe_ai_chatbot_agent_id';

	/**
	 * HTTP status returned by the gateway when the agent no longer exists.
	 *
	 * @var int
	 */
	const HTTP_STATUS_NOT_FOUND = 404;

	/**
	 * Agent CRUD boundary.
	 *
	 * @var AgentsClient
	 */
	private AgentsClient $client;

	/**
	 * Cross-request write lock.
	 *
	 * @var AgentLock
	 */
	private AgentLock $lock;

	/**
	 * Adopt-or-create.
	 *
	 * @var AgentProvisioner
	 */
	private AgentProvisioner $provisioner;

	/**
	 * Retry flag value this request saw when it first took the lock, or last
	 * set itself while holding it; null when not held.
	 *
	 * @var string|null
	 */
	private ?string $pending_at_lock = null;

	/**
	 * Constructor.
	 *
	 * @since 0.14.0
	 * @param AgentsClient $client Agent CRUD boundary.
	 * @param AgentLock    $lock    Write lock shared with the settings save.
	 */
	public function __construct( AgentsClient $client, AgentLock $lock ) {
		$this->client      = $client;
		$this->lock        = $lock;
		$this->provisioner = new AgentProvisioner( $client );
	}

	/**
	 * Returns the stored agent id, or empty string when unset.
	 *
	 * @since 0.14.0
	 * @return string
	 */
	public static function agent_id(): string {
		return (string) get_option( self::OPTION_AGENT_ID, '' );
	}

	/**
	 * Stores the agent id, or clears it when empty.
	 *
	 * @since 0.14.0
	 * @param string $id Gateway agent id.
	 * @return void
	 */
	public static function store_agent_id( string $id ): void {
		if ( '' === $id ) {
			delete_option( self::OPTION_AGENT_ID );
			return;
		}

		update_option( self::OPTION_AGENT_ID, $id, true );
	}

	/**
	 * Takes the agent lock, or joins it when this request already holds it.
	 *
	 * Callers that write around a sync (a settings save, provisioning) take
	 * the lock here so the retry flag is read once, when it is first taken.
	 *
	 * @since 0.14.0
	 * @return bool Whether the lock is held after the call.
	 */
	public function acquire(): bool {
		$outermost = ! $this->lock->held();
		if ( ! $this->lock->acquire() ) {
			return false;
		}

		if ( $outermost ) {
			$this->pending_at_lock = AgentSyncFlag::read();
		}

		return true;
	}

	/**
	 * Leaves the lock taken by acquire().
	 *
	 * @since 0.14.0
	 * @return void
	 */
	public function release(): void {
		$this->lock->release();
		if ( ! $this->lock->held() ) {
			$this->pending_at_lock = null;
		}
	}

	/**
	 * Flags the agent as possibly out of sync from within this request's
	 * agent work. While this request holds the lock, its snapshot follows the
	 * new value, so a later successful sync in the same request clears it.
	 *
	 * @since 0.14.0
	 * @return void
	 */
	public function flag_pending(): void {
		$value = AgentSyncFlag::mark();
		if ( $this->lock->held() ) {
			$this->pending_at_lock = $value;
		}
	}

	/**
	 * Makes sure an agent exists without changing an existing one.
	 *
	 * Verifies a stored id (keeping it unless the gateway confirms a 404) and
	 * otherwise adopts or creates the agent. Never pushes the prompt or
	 * grounding to an existing agent; Connect and saves own that. Reports
	 * PROVISIONED only when it created the agent, so callers can tell a
	 * current-spec agent from an adopted one.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings       Settings snapshot used if an agent is created.
	 * @param bool                $ignore_backoff Whether an explicit retry may bypass the backoff.
	 * @return AgentSyncResult
	 */
	public function ensure( array $settings, bool $ignore_backoff = false ): AgentSyncResult {
		if ( ! $this->acquire() ) {
			return new AgentSyncResult( AgentSyncResult::LOCKED );
		}

		try {
			$id = self::agent_id();
			if ( '' !== $id ) {
				$agent = $this->client->get( $id );
				if ( ! is_wp_error( $agent ) || self::HTTP_STATUS_NOT_FOUND !== GatewayFailure::gateway_error_status( $agent ) ) {
					if ( is_wp_error( $agent ) ) {
						self::debug_log( 'Agent existence check indeterminate, keeping stored id: ' . $agent->get_error_message() );
					}
					return new AgentSyncResult( AgentSyncResult::ENSURED, $id, true );
				}

				self::store_agent_id( '' );
			}

			$provisioned = $this->provision( AgentSpec::for_settings( $settings ), $ignore_backoff );
			if ( is_wp_error( $provisioned ) ) {
				return new AgentSyncResult( AgentSyncResult::PROVISION_FAILED, '', '' !== $id );
			}

			return new AgentSyncResult( $provisioned['created'] ? AgentSyncResult::PROVISIONED : AgentSyncResult::ENSURED, $provisioned['id'], '' !== $id );
		} finally {
			$this->release();
		}
	}

	/**
	 * Makes the agent match the settings: one update carrying the prompt,
	 * model and tools, creating or recovering the agent when needed.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings Settings snapshot.
	 * @return AgentSyncResult
	 */
	public function sync( array $settings ): AgentSyncResult {
		$spec = AgentSpec::for_settings( $settings );
		if ( $spec->exceeds_prompt_limit() ) {
			return $this->finish( new AgentSyncResult( AgentSyncResult::PROMPT_TOO_LONG, self::agent_id(), '' !== self::agent_id() ) );
		}

		if ( ! $this->acquire() ) {
			return $this->finish( new AgentSyncResult( AgentSyncResult::LOCKED, self::agent_id(), '' !== self::agent_id() ) );
		}

		try {
			return $this->finish( $this->sync_locked( $spec, KbIndexing::grounding_enabled_from( $settings ) && ! $spec->has_grounding() ), $this->pending_at_lock );
		} finally {
			$this->release();
		}
	}

	/**
	 * Pushes the prompt, model and output limit composed for the grounding the agent
	 * already has, leaving its tools untouched. Used by the page-load agent
	 * backfill, which must never attach or remove grounding.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings Settings snapshot.
	 * @return AgentSyncResult
	 */
	public function refresh_prompt( array $settings ): AgentSyncResult {
		$id = self::agent_id();
		if ( '' === $id || ! $this->acquire() ) {
			return new AgentSyncResult( '' === $id ? AgentSyncResult::PROVISION_FAILED : AgentSyncResult::LOCKED, $id, '' !== $id );
		}

		try {
			$agent = $this->client->get( $id );
			if ( is_wp_error( $agent ) ) {
				return new AgentSyncResult( self::failure_code( $agent ), $id, true, false, true );
			}

			$spec = AgentSpec::from_settings( $settings, self::kb_grounding( $agent ) );
			if ( $spec->exceeds_prompt_limit() ) {
				return new AgentSyncResult( AgentSyncResult::PROMPT_TOO_LONG, $id, true );
			}

			$written = $this->client->update(
				$id,
				array(
					'profile'       => 'chatbot-v1',
					'system_prompt' => $spec->system_prompt(),
					'model'         => $spec->model(),
					'max_tokens'    => AgentSpec::MAX_TOKENS,
				)
			);

			return new AgentSyncResult( is_wp_error( $written ) ? self::failure_code( $written ) : AgentSyncResult::UPDATED, $id, true );
		} finally {
			$this->release();
		}
	}

	/**
	 * Adopts an existing agent onto the server-owned Chatbot profile.
	 *
	 * @return AgentSyncResult
	 */
	public function adopt_profile(): AgentSyncResult {
		$id = self::agent_id();
		if ( '' === $id || ! $this->acquire() ) {
			return new AgentSyncResult( '' === $id ? AgentSyncResult::PROVISION_FAILED : AgentSyncResult::LOCKED, $id, '' !== $id );
		}

		try {
			$written = $this->client->update( $id, array( 'profile' => 'chatbot-v1' ) );
			return new AgentSyncResult( is_wp_error( $written ) ? self::failure_code( $written ) : AgentSyncResult::UPDATED, $id, true );
		} finally {
			$this->release();
		}
	}

	/**
	 * Sync body, run while holding the lock.
	 *
	 * @param AgentSpec $spec       Desired agent.
	 * @param bool      $ungrounded Whether grounding is enabled but unavailable.
	 * @return AgentSyncResult
	 */
	private function sync_locked( AgentSpec $spec, bool $ungrounded ): AgentSyncResult {
		$id = self::agent_id();

		if ( '' === $id ) {
			$provisioned = $this->provision( $spec );
			if ( is_wp_error( $provisioned ) ) {
				return new AgentSyncResult( AgentSyncResult::PROVISION_FAILED, '', false, $ungrounded );
			}
			if ( $provisioned['created'] ) {
				return new AgentSyncResult( AgentSyncResult::PROVISIONED, $provisioned['id'], false, $ungrounded );
			}

			return $this->update_existing( $provisioned['id'], $spec, false, $ungrounded );
		}

		return $this->update_existing( $id, $spec, true, $ungrounded );
	}

	/**
	 * Writes to a known agent, recovering once if it turns out to be gone.
	 *
	 * @param string    $id         Agent id.
	 * @param AgentSpec $spec       Desired agent.
	 * @param bool      $had_agent  Whether an id was stored before the call.
	 * @param bool      $ungrounded Whether grounding is enabled but unavailable.
	 * @return AgentSyncResult
	 */
	private function update_existing( string $id, AgentSpec $spec, bool $had_agent, bool $ungrounded ): AgentSyncResult {
		$agent = $this->client->get( $id );
		if ( is_wp_error( $agent ) && self::HTTP_STATUS_NOT_FOUND !== GatewayFailure::gateway_error_status( $agent ) ) {
			self::debug_log( 'Agent read failed: ' . $agent->get_error_message() );
			return new AgentSyncResult( self::failure_code( $agent ), $id, $had_agent, $ungrounded, true );
		}

		$written = is_wp_error( $agent ) ? $agent : $this->write( $id, $agent, $spec );
		if ( ! is_wp_error( $written ) ) {
			return new AgentSyncResult( AgentSyncResult::UPDATED, $id, $had_agent, $ungrounded );
		}

		if ( self::HTTP_STATUS_NOT_FOUND !== GatewayFailure::gateway_error_status( $written ) ) {
			self::debug_log( 'Agent update failed: ' . $written->get_error_message() );
			return new AgentSyncResult( self::failure_code( $written ), $id, $had_agent, $ungrounded );
		}

		return $this->recover( $spec, $had_agent, $ungrounded );
	}

	/**
	 * Replaces a deleted agent: clears the id, then adopts or creates once.
	 *
	 * @param AgentSpec $spec       Desired agent.
	 * @param bool      $had_agent  Whether an id was stored before the call.
	 * @param bool      $ungrounded Whether grounding is enabled but unavailable.
	 * @return AgentSyncResult
	 */
	private function recover( AgentSpec $spec, bool $had_agent, bool $ungrounded ): AgentSyncResult {
		self::debug_log( 'Agent not found (404), clearing stored ID and re-provisioning.' );
		self::store_agent_id( '' );

		$provisioned = $this->provision( $spec );
		if ( is_wp_error( $provisioned ) ) {
			return new AgentSyncResult( AgentSyncResult::PROVISION_FAILED_AFTER_404, '', $had_agent, $ungrounded );
		}

		if ( ! $provisioned['created'] ) {
			$agent   = $this->client->get( $provisioned['id'] );
			$written = is_wp_error( $agent ) ? $agent : $this->write( $provisioned['id'], $agent, $spec );
			if ( is_wp_error( $written ) ) {
				if ( self::HTTP_STATUS_NOT_FOUND === GatewayFailure::gateway_error_status( $written ) ) {
					self::store_agent_id( '' );
				}
				return new AgentSyncResult( AgentSyncResult::UPDATE_FAILED_AFTER_RECOVERY, self::agent_id(), $had_agent, $ungrounded );
			}
		}

		return new AgentSyncResult( AgentSyncResult::REPROVISIONED, $provisioned['id'], $had_agent, $ungrounded );
	}

	/**
	 * Records the retry flag from a sync outcome.
	 *
	 * On success, clears only the flag value this request saw when it first
	 * took the lock (or last set itself), so a flag set meanwhile by a caller
	 * that found the lock busy survives.
	 *
	 * @param AgentSyncResult $result  Outcome.
	 * @param string|null     $pending Flag value this request last saw or set while holding the lock, or null.
	 * @return AgentSyncResult The same outcome.
	 */
	private function finish( AgentSyncResult $result, ?string $pending = null ): AgentSyncResult {
		if ( ! $result->ok() ) {
			$this->flag_pending();
			return $result;
		}

		// Grounding enabled but still unavailable is not in sync yet.
		if ( null !== $pending && ! $result->ungrounded() ) {
			AgentSyncFlag::clear( $pending );
		}

		return $result;
	}

	/**
	 * The KB grounding an agent currently carries, or null when it has none.
	 *
	 * @param array<string,mixed> $agent Gateway agent.
	 * @return \WPE\AI\Agents\KnowledgeBase|null
	 */
	private static function kb_grounding( array $agent ): ?\WPE\AI\Agents\KnowledgeBase {
		$grounding = null;
		foreach ( is_array( $agent['tools'] ?? null ) ? $agent['tools'] : array() as $tool ) {
			if ( is_array( $tool ) && 'knowledge_base' === ( $tool['type'] ?? '' ) ) {
				$grounding = $grounding ?? new \WPE\AI\Agents\KnowledgeBase();
				$grounding->add( (string) ( $tool['collection_id'] ?? '' ), (string) ( $tool['name'] ?? '' ), is_array( $tool['filters'] ?? null ) ? $tool['filters'] : null );
			}
		}

		return $grounding;
	}

	/**
	 * Updates an existing agent, keeping tools that are not KB grounding.
	 *
	 * @param string              $id    Agent id.
	 * @param array<string,mixed> $agent Agent as last read.
	 * @param AgentSpec           $spec  Desired agent.
	 * @return array<string,mixed>|WP_Error
	 */
	private function write( string $id, array $agent, AgentSpec $spec ) {
		return $this->client->update(
			$id,
			array(
				'profile'       => 'chatbot-v1',
				'system_prompt' => $spec->system_prompt(),
				'model'         => $spec->model(),
				'max_tokens'    => AgentSpec::MAX_TOKENS,
				'tools'         => self::non_kb_tools( $agent ),
				'grounding'     => $spec->grounding(),
			)
		);
	}

	/**
	 * Adopts or creates the agent and stores its id.
	 *
	 * @param AgentSpec $spec           Desired agent, used on create.
	 * @param bool      $ignore_backoff Whether to bypass the backoff.
	 * @return array{id: string, created: bool}|WP_Error
	 */
	private function provision( AgentSpec $spec, bool $ignore_backoff = false ) {
		$provisioned = $this->provisioner->provision( $spec, $ignore_backoff );
		if ( ! is_wp_error( $provisioned ) ) {
			self::store_agent_id( $provisioned['id'] );
		}

		return $provisioned;
	}

	/**
	 * Tools on an agent that are not KB grounding.
	 *
	 * @param array<string,mixed> $agent Gateway agent.
	 * @return array<int,mixed>
	 */
	private static function non_kb_tools( array $agent ): array {
		return array_values(
			array_filter(
				is_array( $agent['tools'] ?? null ) ? $agent['tools'] : array(),
				static function ( $tool ): bool {
					return ! is_array( $tool ) || 'knowledge_base' !== ( $tool['type'] ?? '' );
				}
			)
		);
	}

	/**
	 * HTTP status of a gateway HTTP error, or 0 for transport errors.
	 *
	 * @param WP_Error $error Gateway error.
	 * @return int
	 */
	private static function http_status( WP_Error $error ): int {
		return 'wpe_agents_http_error' === $error->get_error_code() ? GatewayFailure::gateway_error_status( $error ) : 0;
	}

	/**
	 * Outcome code for a failed write. Never carries the response body.
	 *
	 * @param WP_Error $error Gateway error.
	 * @return string
	 */
	private static function failure_code( WP_Error $error ): string {
		$status = self::http_status( $error );

		return 0 === $status ? AgentSyncResult::TRANSPORT_ERROR : 'http_' . $status;
	}

	/**
	 * Logs a diagnostic line when WP_DEBUG is on.
	 *
	 * @param string $message Message without secrets.
	 * @return void
	 */
	private static function debug_log( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic logging for agent sync.
			error_log( 'WPE AI Chatbot: ' . $message );
		}
	}
}
