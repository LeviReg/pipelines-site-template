<?php
/**
 * Finds or creates the chatbot's gateway agent.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class AgentProvisioner
 *
 * Adopts this site's agent by metadata or creates it, and owns the
 * provisioning backoff. Does not store the agent id; AgentSync does.
 */
final class AgentProvisioner {

	const DEFAULT_AGENT_NAME           = 'wpe-chatbot';
	const CREATED_BY                   = 'wpe-ai-chatbot';
	const METADATA_PROVISIONED_BY_KEY  = 'wpe_plugin_provisioned_by';
	const METADATA_PROVISIONED_BY_AUTO = 'auto';
	const METADATA_CLIENT_KEY          = 'wpe_plugin_client_id';

	/**
	 * Transient holding the last provisioning failure code; while set, new
	 * provisioning attempts back off.
	 *
	 * @var string
	 */
	const TRANSIENT_PROVISION_ERROR = 'wpe_ai_chatbot_provision_error';

	/**
	 * Provisioning backoff in seconds.
	 *
	 * @var int
	 */
	const TRANSIENT_TTL = 300;

	/**
	 * Upper bound on list pages scanned during metadata recovery.
	 *
	 * @var int
	 */
	const MAX_LIST_PAGES = 3;

	/**
	 * HTTP status returned by the gateway when a duplicate agent exists.
	 *
	 * @var int
	 */
	const HTTP_STATUS_CONFLICT = 409;

	/**
	 * Agent CRUD boundary.
	 *
	 * @var AgentsClient
	 */
	private AgentsClient $client;

	/**
	 * Constructor.
	 *
	 * @since 0.14.0
	 * @param AgentsClient $client Agent CRUD boundary.
	 */
	public function __construct( AgentsClient $client ) {
		$this->client = $client;
	}

	/**
	 * Whether a recent provisioning failure is still backing off.
	 *
	 * @since 0.14.0
	 * @return bool
	 */
	public static function in_backoff(): bool {
		return false !== get_transient( self::TRANSIENT_PROVISION_ERROR );
	}

	/**
	 * Adopts this site's agent by metadata, or creates it.
	 *
	 * A transport or list failure backs off rather than risk a duplicate;
	 * only a clean "not found" may create.
	 *
	 * @since 0.14.0
	 * @param AgentSpec $spec           Desired agent, used on create.
	 * @param bool      $ignore_backoff Whether to bypass the backoff.
	 * @return array{id: string, created: bool}|WP_Error
	 */
	public function provision( AgentSpec $spec, bool $ignore_backoff = false ) {
		if ( ! $ignore_backoff && self::in_backoff() ) {
			return new WP_Error( 'provision_backoff', __( 'Agent provisioning is backing off after a recent failure.', 'wpe-ai-chatbot' ) );
		}

		$client_id = function_exists( 'wpe_auth_get_client_id' )
			? wpe_auth_get_client_id()
			: sanitize_text_field( (string) get_option( 'wpe_auth_client_id', '' ) );
		if ( '' === $client_id ) {
			return $this->fail( __( 'Site is not registered.', 'wpe-ai-chatbot' ), 'missing_client_id' );
		}

		$found = $this->find_by_metadata( $client_id, self::MAX_LIST_PAGES );
		if ( ! is_wp_error( $found ) ) {
			return self::adopt( $found, false );
		}
		if ( 'agent_not_found' !== $found->get_error_code() ) {
			return $this->fail( $found->get_error_message(), self::failure_code( $found, $found->get_error_code() ) );
		}

		if ( $spec->exceeds_prompt_limit() ) {
			return $this->fail( AgentSpec::prompt_too_long_message(), 'prompt_too_long' );
		}

		return $this->create( $spec, $client_id );
	}

	/**
	 * Creates the agent, recovering it by metadata when a concurrent request
	 * created it first.
	 *
	 * @param AgentSpec $spec      Desired agent.
	 * @param string    $client_id This site's client id.
	 * @return array{id: string, created: bool}|WP_Error
	 */
	private function create( AgentSpec $spec, string $client_id ) {
		$fields = array(
			'name'          => self::DEFAULT_AGENT_NAME . '-' . $client_id,
			'profile'       => 'chatbot-v1',
			'model'         => $spec->model(),
			'system_prompt' => $spec->system_prompt(),
			'max_tokens'    => AgentSpec::MAX_TOKENS,
			'metadata'      => array(
				self::METADATA_PROVISIONED_BY_KEY => self::METADATA_PROVISIONED_BY_AUTO,
				self::METADATA_CLIENT_KEY         => $client_id,
			),
		);
		if ( $spec->has_grounding() ) {
			$fields['grounding'] = $spec->grounding();
		}

		$created = $this->client->create( $fields, self::CREATED_BY );
		if ( ! is_wp_error( $created ) ) {
			$id = $created['id'] ?? null;
			if ( ! is_string( $id ) || '' === $id ) {
				return $this->fail( __( 'Invalid agent create response.', 'wpe-ai-chatbot' ), 'invalid_response' );
			}
			return self::adopt( $id, true );
		}

		$status = 'wpe_agents_http_error' === $created->get_error_code() ? GatewayFailure::gateway_error_status( $created ) : 0;
		if ( self::HTTP_STATUS_CONFLICT === $status ) {
			$recovered = $this->find_by_metadata( $client_id, 1 );
			if ( is_wp_error( $recovered ) ) {
				return $this->fail( $recovered->get_error_message(), $recovered->get_error_code() );
			}
			return self::adopt( $recovered, false );
		}

		return $this->fail( $created->get_error_message(), self::failure_code( $created, 0 !== $status ? 'http_' . $status : $created->get_error_code() ) );
	}

	/**
	 * Failure code for the provision notice: an account AI refusal keeps its
	 * cause, as `entitlement_required-<cause>`, so the notice can say why AI is
	 * off and who fixes it. Anything else uses the given code.
	 *
	 * @param WP_Error $error    Agents client error.
	 * @param string   $fallback Code for any other failure.
	 * @return string
	 */
	private static function failure_code( WP_Error $error, string $fallback ): string {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || 'entitlement_required' !== ( $data['error_type'] ?? '' ) ) {
			return $fallback;
		}

		$cause = isset( $data['error_code'] ) && is_string( $data['error_code'] ) ? sanitize_key( $data['error_code'] ) : '';

		return '' !== $cause ? ProvisionNotice::ACCESS_DENIED_CODE . '-' . $cause : ProvisionNotice::ACCESS_DENIED_CODE;
	}

	/**
	 * Clears prior failure state for a found or created agent.
	 *
	 * @param string $id      Agent id.
	 * @param bool   $created Whether this request created it.
	 * @return array{id: string, created: bool}
	 */
	private static function adopt( string $id, bool $created ): array {
		delete_transient( self::TRANSIENT_PROVISION_ERROR );

		return array(
			'id'      => $id,
			'created' => $created,
		);
	}

	/**
	 * Finds this site's agent across paginated, client-scoped list results.
	 *
	 * @param string $client_id This site's client id.
	 * @param int    $max_pages Maximum list pages to scan.
	 * @return string|WP_Error Agent id, or `agent_not_found` / `agent_scan_incomplete` / a list error.
	 */
	private function find_by_metadata( string $client_id, int $max_pages ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$cursor = '';

		for ( $pages = 0; $pages < $max_pages; $pages++ ) {
			$page = $this->client->list( '' === $cursor ? array() : array( 'next_page' => $cursor ), array( self::METADATA_CLIENT_KEY => $client_id ) );
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			if ( ! isset( $page['data'] ) || ! is_array( $page['data'] ) ) {
				return new WP_Error( 'agent_list_invalid', __( 'Invalid agent list response.', 'wpe-ai-chatbot' ) );
			}

			$match = self::match_agent( $page['data'], $client_id );
			if ( '' !== $match ) {
				return $match;
			}

			$cursor = isset( $page['next_page'] ) && is_string( $page['next_page'] ) ? $page['next_page'] : '';
			if ( '' === $cursor ) {
				return new WP_Error( 'agent_not_found', __( 'Default agent not found.', 'wpe-ai-chatbot' ) );
			}
		}

		return new WP_Error( 'agent_scan_incomplete', __( 'Agent scan did not complete.', 'wpe-ai-chatbot' ) );
	}

	/**
	 * Returns the id of this site's agent within a list page.
	 *
	 * Matches created_by, provisioning origin and client id so a sibling
	 * site's agent in the same gateway project is never adopted. Ignores the
	 * name, so a manually renamed agent is still recovered.
	 *
	 * @param array<int,mixed> $agents    List page entries.
	 * @param string           $client_id This site's client id.
	 * @return string Agent id, or empty string.
	 */
	private static function match_agent( array $agents, string $client_id ): string {
		foreach ( $agents as $agent ) {
			$metadata = is_array( $agent ) ? ( $agent['metadata'] ?? null ) : null;
			if ( ! is_array( $metadata ) ) {
				continue;
			}

			$is_ours = ( $metadata['created_by'] ?? '' ) === self::CREATED_BY
				&& ( $metadata[ self::METADATA_PROVISIONED_BY_KEY ] ?? '' ) === self::METADATA_PROVISIONED_BY_AUTO
				&& ( $metadata[ self::METADATA_CLIENT_KEY ] ?? '' ) === $client_id;

			$id = $agent['id'] ?? '';
			if ( $is_ours && is_string( $id ) && '' !== $id ) {
				return $id;
			}
		}

		return '';
	}

	/**
	 * Records a provisioning failure, starting the backoff.
	 *
	 * @param string $message Failure message (logged only).
	 * @param string $code    Non-sensitive failure code stored in the transient.
	 * @return WP_Error
	 */
	private function fail( string $message, string $code ): WP_Error {
		$code = sanitize_key( $code );
		$code = '' === $code ? 'provision_failed' : $code;

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic logging for agent provisioning.
			error_log( sprintf( 'WPE AI Chatbot: Agent provisioning failed (%s): %s', $code, $message ) );
		}
		set_transient( self::TRANSIENT_PROVISION_ERROR, $code, self::TRANSIENT_TTL );

		return new WP_Error( 'provision_failed', $message );
	}
}
