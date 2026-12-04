<?php
/**
 * Session resume ownership verification for WPE AI Chatbot.
 *
 * Validates a session id offered for resume (POST /session/token) before a
 * fresh token is minted for it: bounds and sanitizes the id, then confirms
 * the session belongs to the requesting visitor's agent and identity.
 * Injected into Session via constructor so this concern is independently
 * testable.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Class SessionOwnership
 *
 * Verifies that a session offered for resume belongs to the requesting visitor.
 */
class SessionOwnership {

	/**
	 * Shared gateway session client used for all /v1/sessions transport.
	 *
	 * @var \WPE\AI\Agents\SessionManager
	 */
	private \WPE\AI\Agents\SessionManager $sessions;

	/**
	 * Constructor.
	 *
	 * @since 0.7.0
	 * @param \WPE\AI\Agents\SessionManager $sessions Gateway session client.
	 */
	public function __construct( \WPE\AI\Agents\SessionManager $sessions ) {
		$this->sessions = $sessions;
	}

	/**
	 * Extracts and sanitizes the optional `session_id` field from a
	 * /session/token request body.
	 *
	 * Bounded by length and charset before the value is ever used: a resume
	 * lookup can hold a PHP worker for the gateway session timeout, so an
	 * unbounded id would be cheap request amplification.
	 *
	 * @since 0.7.0
	 * @param WP_REST_Request $request Incoming request.
	 * @return string|WP_Error Sanitized session id, empty string when absent, or WP_Error when malformed.
	 */
	public function sanitize_requested_session_id( WP_REST_Request $request ) {
		$body = $request->get_json_params();

		// @phpstan-ignore function.alreadyNarrowedType (WP stub types get_json_params() as array; it returns null for invalid JSON at runtime)
		if ( ! is_array( $body ) || ! isset( $body['session_id'] ) ) {
			return '';
		}

		if ( ! is_string( $body['session_id'] ) || strlen( $body['session_id'] ) > Session::MAX_SESSION_ID_LENGTH ) {
			return $this->session_not_found_error();
		}

		$session_id = sanitize_text_field( wp_unslash( $body['session_id'] ) );
		if ( '' === $session_id || ! preg_match( Session::SESSION_ID_PATTERN, $session_id ) ) {
			return $this->session_not_found_error();
		}

		return $session_id;
	}

	/**
	 * Builds the single masked failure returned for every unresumable session.
	 *
	 * Callers must return this byte-identical value for all of "no such
	 * session", "wrong agent", and "not yours", so the response cannot be used
	 * to probe which one it was.
	 *
	 * @since 0.7.0
	 * @return WP_Error
	 */
	public function session_not_found_error(): WP_Error {
		return new WP_Error(
			'session_not_found',
			__( 'Could not resume the chat session.', 'wpe-ai-chatbot' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Verifies that a session exists, belongs to the configured agent, and was
	 * created by the current request's derived visitor, before it is reused.
	 *
	 * Uses the site's own service credentials via SessionManager — the gateway
	 * already scopes that lookup to this site's project (masked as 404 on
	 * mismatch), so this only needs to check agent and visitor identity on top.
	 *
	 * @since 0.7.0
	 * @param string               $session_id Requested session id.
	 * @param array<string, mixed> $ctx        Resolved mint context from SessionMinter::prepare_mint().
	 * @return true|WP_Error True when ownership is verified, WP_Error (404 `session_not_found`,
	 *                       or 502 `session_resume_unavailable` when the gateway itself failed) otherwise.
	 */
	public function verify_session_ownership( string $session_id, array $ctx ) {
		$session = $this->sessions->get( $session_id );

		if ( is_wp_error( $session ) ) {
			return $this->resume_lookup_error( $session );
		}

		return $this->owns_session( $session, $ctx ) ? true : $this->session_not_found_error();
	}

	/**
	 * Check the configured agent and derived owner of an already fetched session.
	 *
	 * @since 0.19.0
	 * @param array<string,mixed> $session Session returned by the gateway.
	 * @param array<string,mixed> $ctx     Resolved mint context.
	 * @return bool Whether both the agent and owner match.
	 */
	public function owns_session( array $session, array $ctx ): bool {
		$agent_id = ( isset( $session['agent']['id'] ) && is_string( $session['agent']['id'] ) ) ? $session['agent']['id'] : '';
		$owner_id = ( isset( $session['owner_id'] ) && is_string( $session['owner_id'] ) ) ? $session['owner_id'] : '';

		return '' !== $agent_id && $agent_id === $ctx['agent_id'] && '' !== $owner_id && $owner_id === $ctx['user'];
	}

	/**
	 * Translates a failed resume lookup into the error the browser should see.
	 *
	 * Only a definitive 403/404 is masked as `session_not_found`. Anything else
	 * — 5xx, timeout, transport failure — must stay distinguishable: the widget
	 * discards the visitor's stored transcript on `session_not_found`, so
	 * collapsing a gateway blip into it would destroy a recoverable
	 * conversation. Any other code takes the widget's retryable path.
	 *
	 * @since 0.7.0
	 * @param WP_Error $error Error returned by the session lookup.
	 * @return WP_Error
	 */
	private function resume_lookup_error( WP_Error $error ): WP_Error {
		$status = GatewayFailure::gateway_error_status( $error );
		$detail = GatewayFailure::gateway_error_detail( $error );
		GatewayFailure::log_gateway_failure( 'session_resume', $status, '' !== $detail ? $detail : $error->get_error_message() );

		if ( 403 === $status || 404 === $status ) {
			return $this->session_not_found_error();
		}

		return new WP_Error(
			'session_resume_unavailable',
			__( 'Could not reach the chat service. Please try again.', 'wpe-ai-chatbot' ),
			0 === $status
				? array( 'status' => 502 )
				: array(
					'status'          => 502,
					'upstream_status' => $status,
					'detail'          => $detail,
				)
		);
	}
}
