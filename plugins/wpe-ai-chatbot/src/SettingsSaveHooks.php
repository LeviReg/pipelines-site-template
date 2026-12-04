<?php
/**
 * Agent side effects of a settings save.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class SettingsSaveHooks
 *
 * Locks agent-affecting saves, syncs the agent before index side effects run,
 * and adds the response-only `agent_update`, `kb_grounding_sync` and
 * `kb_grounding_state` keys.
 */
final class SettingsSaveHooks {

	/**
	 * Agent writer.
	 *
	 * @var AgentSync
	 */
	private AgentSync $sync;

	/**
	 * Explicit Knowledge Base Connect.
	 *
	 * @var KbConnector
	 */
	private KbConnector $connector;

	/**
	 * Grounding status reader.
	 *
	 * @var GroundingStatus
	 */
	private GroundingStatus $status;

	/**
	 * Sync outcome of the current save, if one ran.
	 *
	 * @var AgentSyncResult|null
	 */
	private ?AgentSyncResult $result = null;

	/**
	 * Whether the current save changed grounding inputs or retried a pending sync.
	 *
	 * @var bool
	 */
	private bool $grounding_synced = false;

	/**
	 * Constructor. Registers the response filter; Settings calls
	 * after_persist() directly, before the saved action, so the agent's
	 * grounding narrows before KbIndexing starts index changes.
	 *
	 * @since 0.14.0
	 * @param AgentSync       $sync      Agent writer.
	 * @param KbConnector     $connector Explicit Connect.
	 * @param GroundingStatus $status    Grounding status reader.
	 */
	public function __construct( AgentSync $sync, KbConnector $connector, GroundingStatus $status ) {
		$this->sync      = $sync;
		$this->connector = $connector;
		$this->status    = $status;
		add_filter( 'wpe_ai_chatbot_settings_response', array( $this, 'filter_response' ), 10, 3 );
	}

	/**
	 * Takes the agent lock before an agent-affecting save is persisted.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $effective     Settings about to be persisted, with defaults.
	 * @param array<string,mixed> $existing      Settings before this save, with defaults.
	 * @param array<string,bool>  $action_params Save actions such as `kb_reconnect`.
	 * @return bool|\WP_Error True when the lock was taken, false when none is needed, or a 409.
	 */
	public function begin( array $effective, array $existing, array $action_params ) {
		$reconnect = true === ( $action_params['kb_reconnect'] ?? false );
		if ( ! $reconnect && ! self::grounding_changed( $effective, $existing ) && ! self::spec_changed( $effective, $existing ) && ! AgentSyncFlag::is_set() ) {
			return false;
		}

		if ( $this->sync->acquire() ) {
			return true;
		}

		return new \WP_Error(
			'grounding_update_in_progress',
			__( 'The chatbot agent is already being updated. Try again in a moment.', 'wpe-ai-chatbot' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Releases the lock taken by begin().
	 *
	 * @since 0.14.0
	 * @param bool $locked Value returned by begin().
	 * @return void
	 */
	public function end( bool $locked ): void {
		if ( $locked ) {
			$this->sync->release();
		}
	}

	/**
	 * Syncs the agent when the save changed it or a previous sync is pending.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $sanitized Persisted settings with defaults.
	 * @param array<string,mixed> $existing  Settings before this save, with defaults.
	 * @return void
	 */
	public function after_persist( array $sanitized, array $existing ): void {
		$this->result           = null;
		$pending                = AgentSyncFlag::is_set();
		$this->grounding_synced = self::grounding_changed( $sanitized, $existing )
			|| ( $pending && KbIndexing::grounding_enabled_from( $sanitized ) );
		if ( ! $this->grounding_synced && ! $pending && ! self::spec_changed( $sanitized, $existing ) ) {
			return;
		}

		$this->result = $this->sync->sync( $sanitized );

		// Grounding switched on with nothing to bind stays pending until Connect.
		if ( $this->grounding_synced && $this->result->ok() && $this->result->ungrounded() ) {
			$this->sync->flag_pending();
		}
	}

	/**
	 * Adds the response-only agent and grounding keys.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $sanitized Persisted settings.
	 * @param array<string,mixed> $existing  Settings before this save.
	 * @param array<string,mixed> $params    Request params, including actions.
	 * @return array<string,mixed>
	 */
	public function filter_response( array $sanitized, array $existing, array $params ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- NOSONAR S1172: settings_response filter signature.
		if ( null !== $this->result ) {
			$sanitized['agent_update'] = $this->result->agent_update();
		}

		if ( true === ( $params['kb_reconnect'] ?? false ) && true === ( $sanitized['kb_grounding_enabled'] ?? false ) ) {
			$sanitized['kb_grounding_state'] = $this->connector->connect( $sanitized );
			return $sanitized;
		}

		if ( null !== $this->result && $this->grounding_synced ) {
			$sanitized['kb_grounding_sync'] = $this->result->grounding_sync();
		}

		$sanitized['kb_grounding_state'] = $this->status->status( $sanitized );

		return $sanitized;
	}

	/**
	 * Whether grounding enablement or the retrieval scope changed.
	 *
	 * @param array<string,mixed> $sanitized New settings.
	 * @param array<string,mixed> $existing  Previous settings.
	 * @return bool
	 */
	private static function grounding_changed( array $sanitized, array $existing ): bool {
		return KbIndexing::grounding_enabled_from( $existing ) !== KbIndexing::grounding_enabled_from( $sanitized )
			|| KbIndexing::retrieval_slugs_from( $existing ) !== KbIndexing::retrieval_slugs_from( $sanitized );
	}

	/**
	 * Whether the agent the settings describe changed.
	 *
	 * @param array<string,mixed> $sanitized New settings.
	 * @param array<string,mixed> $existing  Previous settings.
	 * @return bool
	 */
	private static function spec_changed( array $sanitized, array $existing ): bool {
		$before = AgentSpec::for_settings( $existing );
		$after  = AgentSpec::for_settings( $sanitized );

		return $before->system_prompt() !== $after->system_prompt() || $before->model() !== $after->model();
	}
}
