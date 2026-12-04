<?php
/**
 * Outcome of an AgentSync call.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class AgentSyncResult
 *
 * Carries one stable outcome code and maps it to the REST `agent_update` and
 * `kb_grounding_sync` payloads.
 */
final class AgentSyncResult {

	const PROVISIONED                  = 'provisioned';
	const UPDATED                      = 'updated';
	const REPROVISIONED                = 'reprovisioned';
	const ENSURED                      = 'ensured';
	const PROVISION_FAILED             = 'provision_failed';
	const PROMPT_TOO_LONG              = 'prompt_too_long';
	const TRANSPORT_ERROR              = 'transport_error';
	const PROVISION_FAILED_AFTER_404   = 'provision_failed_after_404';
	const UPDATE_FAILED_AFTER_RECOVERY = 'update_failed_after_recovery';
	const LOCKED                       = 'agent_update_in_progress';

	/**
	 * Outcome code; `http_<status>` for a gateway status failure.
	 *
	 * @var string
	 */
	private string $code;

	/**
	 * Agent id after the call, or empty.
	 *
	 * @var string
	 */
	private string $agent_id;

	/**
	 * Whether an agent id was stored before the call.
	 *
	 * @var bool
	 */
	private bool $had_agent;

	/**
	 * Whether grounding was enabled but could not be built.
	 *
	 * @var bool
	 */
	private bool $ungrounded;

	/**
	 * Whether the failure happened reading the agent, before any write.
	 *
	 * @var bool
	 */
	private bool $read_failed;

	/**
	 * Constructor.
	 *
	 * @since 0.14.0
	 * @param string $code        Outcome code.
	 * @param string $agent_id    Agent id after the call.
	 * @param bool   $had_agent   Whether an id was stored before the call.
	 * @param bool   $ungrounded  Whether grounding was enabled but unavailable.
	 * @param bool   $read_failed Whether reading the agent failed.
	 */
	public function __construct( string $code, string $agent_id = '', bool $had_agent = false, bool $ungrounded = false, bool $read_failed = false ) {
		$this->code        = $code;
		$this->agent_id    = $agent_id;
		$this->had_agent   = $had_agent;
		$this->ungrounded  = $ungrounded;
		$this->read_failed = $read_failed;
	}

	/**
	 * Outcome code.
	 *
	 * @since 0.14.0
	 * @return string
	 */
	public function code(): string {
		return $this->code;
	}

	/**
	 * Whether the agent now matches the request.
	 *
	 * @since 0.14.0
	 * @return bool
	 */
	public function ok(): bool {
		return in_array( $this->code, array( self::PROVISIONED, self::UPDATED, self::REPROVISIONED, self::ENSURED ), true );
	}

	/**
	 * Agent id after the call, or empty.
	 *
	 * @since 0.14.0
	 * @return string
	 */
	public function agent_id(): string {
		return $this->agent_id;
	}

	/**
	 * Whether the agent could not be read or provisioned, so nothing was written.
	 *
	 * @since 0.14.0
	 * @return bool
	 */
	public function read_failed(): bool {
		return $this->read_failed || in_array( $this->code, array( self::PROVISION_FAILED, self::PROVISION_FAILED_AFTER_404 ), true );
	}

	/**
	 * Whether grounding was enabled but no KB grounding could be built.
	 *
	 * @since 0.14.0
	 * @return bool
	 */
	public function ungrounded(): bool {
		return $this->ungrounded;
	}

	/**
	 * REST `agent_update` payload.
	 *
	 * @since 0.14.0
	 * @return array{state: string, code: string, message: string}
	 */
	public function agent_update(): array {
		return array(
			'state'   => $this->ok() ? 'ok' : 'error',
			'code'    => $this->code,
			'message' => $this->message(),
		);
	}

	/**
	 * REST `kb_grounding_sync` payload.
	 *
	 * @since 0.14.0
	 * @return array<string,string>
	 */
	public function grounding_sync(): array {
		if ( ! $this->had_agent ) {
			return array(
				'state' => 'ok',
				'code'  => 'no_agent',
			);
		}

		if ( ! $this->ok() ) {
			return array(
				'state'   => 'error',
				'code'    => 'sync_failed',
				'message' => __( 'Failed to sync KB grounding.', 'wpe-ai-chatbot' ),
			);
		}

		if ( $this->ungrounded ) {
			return array(
				'state' => 'ungrounded',
				'code'  => 'grounding_unavailable',
			);
		}

		return array(
			'state' => 'ok',
			'code'  => 'synced',
		);
	}

	/**
	 * User-facing message for the outcome.
	 *
	 * @return string
	 */
	private function message(): string {
		switch ( $this->code ) {
			case self::PROVISIONED:
			case self::ENSURED:
				return __( 'Agent configured successfully.', 'wpe-ai-chatbot' );
			case self::UPDATED:
				return __( 'Agent updated successfully.', 'wpe-ai-chatbot' );
			case self::REPROVISIONED:
				return __( 'Agent re-created and configured successfully.', 'wpe-ai-chatbot' );
			case self::PROMPT_TOO_LONG:
				return AgentSpec::prompt_too_long_message();
			case self::TRANSPORT_ERROR:
				return __( 'Failed to reach the agent service.', 'wpe-ai-chatbot' );
			case self::PROVISION_FAILED_AFTER_404:
				return __( 'Agent not found. Re-provisioning failed.', 'wpe-ai-chatbot' );
			case self::UPDATE_FAILED_AFTER_RECOVERY:
				return __( 'Agent recovered but prompt update failed.', 'wpe-ai-chatbot' );
			case self::LOCKED:
				return __( 'Another agent update is in progress.', 'wpe-ai-chatbot' );
			case self::PROVISION_FAILED:
				return __( 'Could not provision the default agent.', 'wpe-ai-chatbot' );
			default:
				return sprintf(
					/* translators: %d: HTTP status code */
					__( 'Agent update failed (HTTP %d).', 'wpe-ai-chatbot' ),
					(int) substr( $this->code, strlen( 'http_' ) )
				);
		}
	}
}
