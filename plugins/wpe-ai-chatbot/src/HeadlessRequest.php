<?php
/**
 * Raw request validation for headless minting.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Validates the headless body contract before consuming the visitor budget.
 *
 * @since 0.19.0
 */
final class HeadlessRequest {

	/**
	 * Maximum raw body bytes, including ignored fields.
	 *
	 * @since 0.19.0
	 * @var int
	 */
	public const MAX_BODY_BYTES = 4096;

	/**
	 * Resolve the operation using WordPress's case-insensitive route matching.
	 *
	 * The core $ anchor also accepts a terminal newline; every guard must agree.
	 *
	 * @since 0.19.0
	 * @param WP_REST_Request $request Incoming request.
	 * @return string|null Matched operation, or null for unrelated routes.
	 */
	public static function operation( WP_REST_Request $request ): ?string {
		if ( 1 !== preg_match( '@^/' . HeadlessSession::REST_NAMESPACE . '/session/(start|token)$@i', untrailingslashit( $request->get_route() ), $matches ) ) {
			return null;
		}
		return strtolower( $matches[1] );
	}

	/**
	 * Decode only the bounded raw JSON object; never query or form parameters.
	 *
	 * @since 0.19.0
	 * @param WP_REST_Request $request Incoming request.
	 * @return array{visitor_id:string,session_id?:string}|WP_Error
	 */
	public static function body( WP_REST_Request $request ) {
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > self::MAX_BODY_BYTES ) {
			return HeadlessErrors::make( 'request_too_large', 413 );
		}
		$media_type = strtolower( trim( explode( ';', (string) $request->get_header( 'Content-Type' ) )[0] ) );
		if ( 'application/json' !== $media_type ) {
			return HeadlessErrors::make( 'unsupported_media_type', 415 );
		}
		$body = json_decode( $raw );
		if ( ! $body instanceof \stdClass || JSON_ERROR_NONE !== json_last_error() ) {
			return HeadlessErrors::make( 'invalid_request', 400 );
		}
		if ( ! isset( $body->visitor_id ) || ! is_string( $body->visitor_id ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $body->visitor_id ) ) {
			return HeadlessErrors::make( 'invalid_request', 400 );
		}
		$result = array( 'visitor_id' => $body->visitor_id );
		if ( 'token' === self::operation( $request ) && property_exists( $body, 'session_id' ) ) {
			if ( ! is_string( $body->session_id ) || strlen( $body->session_id ) > Session::MAX_SESSION_ID_LENGTH || 1 !== preg_match( '/\A[A-Za-z0-9_-]+\z/', $body->session_id ) ) {
				return HeadlessErrors::make( 'invalid_request', 400 );
			}
			$result['session_id'] = $body->session_id;
		}
		return $result;
	}
}
