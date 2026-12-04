<?php
/**
 * HTTP implementation of the gateway completion client.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class GatewayCompletionHttpClient
 *
 * Posts a chat completions payload to the AI gateway via wpe_auth_api_request()
 * and returns the decoded response body or a typed WP_Error.
 *
 * @since 0.13.0
 */
class GatewayCompletionHttpClient implements GatewayCompletionClient {

	/**
	 * Default HTTP timeout in seconds.
	 *
	 * @var int
	 */
	const DEFAULT_TIMEOUT = 30;

	/**
	 * Gateway base URL (no trailing slash).
	 *
	 * @var string
	 */
	private string $base_url;

	/**
	 * HTTP timeout in seconds.
	 *
	 * @var int
	 */
	private int $timeout;

	/**
	 * Constructor.
	 *
	 * @since 0.13.0
	 * @param string $base_url Gateway base URL (no trailing slash).
	 * @param int    $timeout  HTTP timeout in seconds.
	 */
	public function __construct( string $base_url, int $timeout = self::DEFAULT_TIMEOUT ) {
		$this->base_url = $base_url;
		$this->timeout  = $timeout;
	}

	/**
	 * Sends a chat completions request to the AI gateway.
	 *
	 * @since 0.13.0
	 * @param array<string, mixed> $payload Chat completions request payload.
	 * @return array<string, mixed>|WP_Error Decoded response body on 2xx, or WP_Error.
	 */
	public function complete( array $payload ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$json = wp_json_encode( $payload );

		if ( false === $json ) {
			return new WP_Error(
				'gateway_error',
				__( 'Failed to encode the completion request.', 'wpe-ai-chatbot' ),
				array( 'status' => 502 )
			);
		}

		// Without its own User-Agent the request carries WordPress's default,
		// and the gateway records the usage as a third-party caller.
		$headers = array( 'Content-Type' => 'application/json' );
		if ( function_exists( 'wpe_auth_build_user_agent' ) ) {
			$headers['User-Agent'] = wpe_auth_build_user_agent( 'wpe-ai-chatbot', WPE_AI_CHATBOT_VERSION );
		}

		$response = wpe_auth_api_request(
			$this->base_url . '/v1/chat/completions',
			array(
				'method'  => 'POST',
				'timeout' => $this->timeout,
				'headers' => $headers,
				'body'    => $json,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = isset( $response['status'] ) ? (int) $response['status'] : 0;

		if ( $status < 200 || $status >= 300 ) {
			return GatewayFailure::completion_response_error(
				$status,
				$response['body'] ?? null
			);
		}

		if ( ! is_array( $response['body'] ?? null ) ) {
			return new WP_Error(
				'gateway_error',
				__( 'Gateway returned a non-JSON or empty response.', 'wpe-ai-chatbot' ),
				array( 'status' => $status )
			);
		}

		return $response['body'];
	}
}
