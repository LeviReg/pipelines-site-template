<?php
/**
 * GET and POST parameters for an opt-in audit row.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a bounded snapshot of the current request's method parameters.
 *
 * Headers, including Authorization and the ability HMAC, are not method
 * parameters and are never included. Any parameter whose name looks like it
 * carries a credential is replaced at every depth, as is any value shaped like
 * a JWT, so the audit table does not become a credential store. A body that
 * cannot be parsed is never stored, only its size.
 */
class RequestSnapshot {

	/**
	 * Largest JSON document stored on one audit row.
	 *
	 * @var int
	 */
	const MAX_BYTES = 8192;

	/**
	 * Replacement for a redacted value.
	 *
	 * @var string
	 */
	const REDACTED = '[redacted]';

	/**
	 * Matched against the lower-cased parameter name. Any name containing one
	 * of these fragments is redacted. This deliberately over-redacts.
	 *
	 * @var string
	 */
	const SECRET_KEY_PATTERN = '/pass|pwd|secret|token|key|auth|cookie|nonce|session|proof|credential|signature|otp|jwt|hmac|bearer|salt|private/';

	/**
	 * Parameter names, with non-alphanumerics removed, that are redacted
	 * because they carry an OAuth or PKCE secret but match no fragment above.
	 *
	 * @var array<int, string>
	 */
	const SECRET_EXACT_KEYS = array(
		'code',
		'codeverifier',
		'state',
		'sig',
	);

	/**
	 * Parameter names that match a fragment above but never carry a credential.
	 *
	 * Kept to WordPress query arguments that ability inputs use constantly, so
	 * the log stays readable. Everything else that matches is redacted.
	 *
	 * @var array<int, string>
	 */
	const SAFE_KEYS = array(
		'author',
		'authors',
		'author_name',
		'author__in',
		'author__not_in',
	);

	/**
	 * Snapshot the current request.
	 *
	 * Callers take a snapshot only after the request has been verified, so an
	 * unauthenticated caller cannot write its parameters to the audit table.
	 * Pass the raw body when it has already been read. php://input can only
	 * be read once, and ability verification reads it before the audit hook.
	 *
	 * @param string|null $raw_body Body bytes already read, or null to read them now.
	 * @return array<string, mixed>
	 */
	public static function capture( ?string $raw_body = null ): array {
		if ( null === $raw_body ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- php://input is not a filesystem path.
			$read     = file_get_contents( 'php://input' );
			$raw_body = is_string( $read ) ? $read : '';
		}

		$method = '';
		if ( isset( $_SERVER['REQUEST_METHOD'] ) ) {
			$method = strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) );
		}

		$query = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only audit copy taken after the caller verified the request (gateway JWT and HMAC, or the signed consent proof); values are redacted and never drive behaviour.
		if ( ! empty( $_GET ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same read-only, redacted audit copy of a verified request.
			$query = self::redact( self::decode_query( wp_unslash( $_GET ) ) );
		}

		return array(
			'method' => $method,
			'query'  => $query,
			'body'   => self::body( $raw_body ),
		);
	}

	/**
	 * JSON for the audit column, or a short stand-in when the parameters are too large.
	 *
	 * @param array<string, mixed> $snapshot Snapshot from {@see RequestSnapshot::capture()}.
	 * @return string
	 */
	public static function encode( array $snapshot ): string {
		$json = wp_json_encode( $snapshot );
		if ( ! is_string( $json ) ) {
			return '';
		}

		if ( strlen( $json ) <= self::MAX_BYTES ) {
			return $json;
		}

		$brief   = array(
			'method'    => isset( $snapshot['method'] ) ? (string) $snapshot['method'] : '',
			'truncated' => true,
			'bytes'     => strlen( $json ),
		);
		$encoded = wp_json_encode( $brief );

		return is_string( $encoded ) ? $encoded : '';
	}

	/**
	 * Replace secret values at every depth.
	 *
	 * @param mixed $value Query, body, or a nested value.
	 * @return mixed
	 */
	public static function redact( $value ) {
		if ( is_string( $value ) ) {
			return self::looks_like_jwt( $value ) ? self::REDACTED : $value;
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		$clean = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && self::is_secret_key( $key ) ) {
				$clean[ $key ] = self::REDACTED;
				continue;
			}
			$clean[ $key ] = self::redact( $item );
		}

		return $clean;
	}

	/**
	 * Decode a GET/DELETE ability `input` query value to typed JSON.
	 *
	 * Ai-gateway sends base64url-encoded JSON for query runs so hosting stacks
	 * cannot strip double-quote characters from the wire value. Literal JSON is
	 * still accepted for backwards compatibility during rollout.
	 *
	 * @param string $raw     Raw `input` query value.
	 * @param mixed  $decoded Decoded JSON value on success (may be null).
	 *
	 * @return bool True when $raw is valid JSON (literal or base64url-encoded).
	 */
	public static function decode_query_input( string $raw, &$decoded ): bool {
		if ( '' === trim( $raw ) ) {
			return false;
		}

		$literal = json_decode( $raw, true );
		if ( JSON_ERROR_NONE === json_last_error() ) {
			$decoded = $literal;
			return true;
		}

		$decoded_b64 = self::base64url_decode( $raw );
		if ( false === $decoded_b64 ) {
			return false;
		}

		$from_b64 = json_decode( $decoded_b64, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return false;
		}

		$decoded = $from_b64;
		return true;
	}

	/**
	 * Decode URL-safe base64 without padding (RFC 4648 section 5).
	 *
	 * @param string $data Base64url-encoded string.
	 *
	 * @return string|false Decoded bytes, or false on invalid input.
	 */
	private static function base64url_decode( string $data ) {
		$padded = strtr( $data, '-_', '+/' );
		$mod4   = strlen( $padded ) % 4;

		if ( 0 !== $mod4 ) {
			$padded .= str_repeat( '=', 4 - $mod4 );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Base64url decoding for ability input transport, not obfuscation.
		return base64_decode( $padded, true );
	}

	/**
	 * Decode the ability `input` query parameter so its fields can be redacted.
	 *
	 * @param array<mixed> $query Query parameters.
	 * @return array<mixed>
	 */
	private static function decode_query( array $query ): array {
		if ( ! isset( $query['input'] ) || ! is_string( $query['input'] ) ) {
			return $query;
		}

		$decoded = null;
		if ( self::decode_query_input( $query['input'], $decoded ) ) {
			$query['input'] = $decoded;
		}

		return $query;
	}

	/**
	 * Redacted body parameters, a size placeholder, or null when there is no body.
	 *
	 * @param string $raw_body Raw body bytes.
	 * @return mixed
	 */
	private static function body( string $raw_body ) {
		if ( '' === $raw_body ) {
			return null;
		}

		$decoded = json_decode( $raw_body, true );
		if ( JSON_ERROR_NONE === json_last_error() && ( is_array( $decoded ) || is_int( $decoded ) || is_float( $decoded ) || is_bool( $decoded ) ) ) {
			return self::redact( $decoded );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only audit copy taken after the caller verified the request; values are redacted and never drive behaviour.
		if ( ! empty( $_POST ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Same read-only, redacted audit copy of a verified request.
			return self::redact( wp_unslash( $_POST ) );
		}

		if ( self::is_form_encoded() ) {
			$form = array();
			parse_str( $raw_body, $form );
			if ( array() !== $form ) {
				return self::redact( $form );
			}
		}

		return sprintf( '[unparsed body, %d bytes]', strlen( $raw_body ) );
	}

	/**
	 * Whether the request declares a URL-encoded form body.
	 *
	 * PHP fills $_POST only for POST, so PUT, PATCH, and DELETE form bodies
	 * are parsed here instead.
	 *
	 * @return bool
	 */
	private static function is_form_encoded(): bool {
		if ( ! isset( $_SERVER['CONTENT_TYPE'] ) ) {
			return false;
		}

		$content_type = strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER['CONTENT_TYPE'] ) ) );

		return 0 === strpos( $content_type, 'application/x-www-form-urlencoded' );
	}

	/**
	 * Whether a parameter name carries a credential.
	 *
	 * @param string $key Parameter name.
	 * @return bool
	 */
	private static function is_secret_key( string $key ): bool {
		$lower = strtolower( $key );
		if ( in_array( $lower, self::SAFE_KEYS, true ) ) {
			return false;
		}

		if ( 1 === preg_match( self::SECRET_KEY_PATTERN, $lower ) ) {
			return true;
		}

		$normalized = (string) preg_replace( '/[^a-z0-9]/', '', $lower );

		return in_array( $normalized, self::SECRET_EXACT_KEYS, true );
	}

	/**
	 * Whether a string value is a compact JWS, whatever parameter carries it.
	 *
	 * @param string $value Parameter value.
	 * @return bool
	 */
	private static function looks_like_jwt( string $value ): bool {
		return 1 === preg_match( '/^eyJ[A-Za-z0-9_-]*\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*$/', $value );
	}
}
