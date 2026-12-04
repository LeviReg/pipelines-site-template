<?php
/**
 * Reads the platform credentials WP Engine's provisioning writes into wp-config.php.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and decodes WPE_OAUTH_EXT_CLIENT_ID and WPE_OAUTH_EXT_PRIVATE_KEY.
 *
 * Behind the rollout gate (enabled()) the constants read as absent, so nothing
 * here acts on them outside WP Engine development installs. See the
 * wpe-auth-core README, "Platform-provisioned credentials".
 *
 * @since 1.16.0
 */
class PlatformCredentials {

	/**
	 * Constant WP Engine's provisioning sets to true on development installs.
	 *
	 * @var string
	 */
	const DEVELOPMENT_CONSTANT = 'WPE_DEVELOPMENT_ENVIRONMENT';

	/**
	 * Constant holding the oauth-ext client_id.
	 *
	 * @var string
	 */
	const CLIENT_ID_CONSTANT = 'WPE_OAUTH_EXT_CLIENT_ID';

	/**
	 * Constant holding base64 of the Ed25519 private JWK.
	 *
	 * @var string
	 */
	const PRIVATE_KEY_CONSTANT = 'WPE_OAUTH_EXT_PRIVATE_KEY';

	/**
	 * Whether this install may act on the platform constants. Requires a real
	 * boolean true, so a stray truthy string cannot open the gate.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return defined( self::DEVELOPMENT_CONSTANT ) && true === constant( self::DEVELOPMENT_CONSTANT );
	}

	/**
	 * The client_id constant, or '' when it is undefined or the gate is closed.
	 *
	 * @return string
	 */
	public static function client_id(): string {
		if ( ! self::enabled() || ! defined( self::CLIENT_ID_CONSTANT ) ) {
			return '';
		}

		return trim( (string) constant( self::CLIENT_ID_CONSTANT ) );
	}

	/**
	 * Read and decode the constants.
	 *
	 * @return array{client_id: string, key_id: string, private_key: string, public_key: string}|WP_Error|null
	 *         Null when absent (or the gate is closed); WP_Error when present but unusable.
	 */
	public static function read() {
		// Decoding derives a keypair, and Core::active_environment() asks on
		// every URL lookup, so keep the result for the request.
		static $cache = array();

		$client_id = self::client_id();

		if ( '' === $client_id || ! defined( self::PRIVATE_KEY_CONSTANT ) ) {
			return null;
		}

		$encoded = (string) constant( self::PRIVATE_KEY_CONSTANT );
		$key     = hash( 'sha256', $client_id . "\n" . $encoded );

		if ( ! array_key_exists( $key, $cache ) ) {
			$cache[ $key ] = self::decode_private_jwk( $client_id, $encoded );
		}

		return $cache[ $key ];
	}

	/**
	 * Decode a base64 Ed25519 private JWK into the sodium keypair Crypto signs
	 * with. oauth-ext knows these keys by the JWK's own kid, so it is required.
	 *
	 * @param string $client_id   Client the key belongs to.
	 * @param string $encoded_jwk Base64 (standard or URL-safe) of the JWK JSON.
	 *
	 * @return array{client_id: string, key_id: string, private_key: string, public_key: string}|WP_Error
	 */
	public static function decode_private_jwk( string $client_id, string $encoded_jwk ) {
		$json = self::base64_decode_any( $encoded_jwk );
		$jwk  = false === $json ? null : json_decode( $json, true );

		if ( ! is_array( $jwk ) ) {
			return new WP_Error( 'wpe_auth_platform_key_unreadable', __( 'The platform private key is not a base64-encoded JSON Web Key.', 'wpe-auth-core' ) );
		}

		if ( 'OKP' !== ( $jwk['kty'] ?? '' ) || 'Ed25519' !== ( $jwk['crv'] ?? '' ) ) {
			return new WP_Error( 'wpe_auth_platform_key_type', __( 'The platform private key is not an Ed25519 key.', 'wpe-auth-core' ) );
		}

		$kid  = isset( $jwk['kid'] ) && is_string( $jwk['kid'] ) ? $jwk['kid'] : '';
		$seed = isset( $jwk['d'] ) && is_string( $jwk['d'] ) ? self::base64_decode_any( $jwk['d'] ) : false;

		if ( '' === $kid || false === $seed || SODIUM_CRYPTO_SIGN_SEEDBYTES !== strlen( $seed ) ) {
			return new WP_Error( 'wpe_auth_platform_key_incomplete', __( 'The platform private key is missing its kid or private part.', 'wpe-auth-core' ) );
		}

		$keypair = sodium_crypto_sign_seed_keypair( $seed );
		$public  = sodium_crypto_sign_publickey( $keypair );

		if ( isset( $jwk['x'] ) && is_string( $jwk['x'] ) ) {
			$stated = self::base64_decode_any( $jwk['x'] );

			if ( false === $stated || ! hash_equals( $public, $stated ) ) {
				return new WP_Error( 'wpe_auth_platform_key_mismatch', __( 'The platform private key does not match its public key.', 'wpe-auth-core' ) );
			}
		}

		return array(
			'client_id'   => $client_id,
			'key_id'      => $kid,
			'private_key' => sodium_crypto_sign_secretkey( $keypair ),
			'public_key'  => $public,
		);
	}

	/**
	 * Decode standard or URL-safe base64, padded or not.
	 *
	 * @param string $value Encoded value.
	 *
	 * @return string|false Decoded bytes, or false when not base64.
	 */
	private static function base64_decode_any( string $value ) {
		$url_safe = rtrim( strtr( trim( $value ), '+/', '-_' ), '=' );

		try {
			// Ignore whitespace, as base64_decode() does, so a line-wrapped key decodes.
			return sodium_base642bin( $url_safe, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING, " \t\r\n" );
		} catch ( \SodiumException $e ) {
			return false;
		}
	}
}
