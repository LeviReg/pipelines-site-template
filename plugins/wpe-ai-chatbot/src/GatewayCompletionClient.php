<?php
/**
 * Contract for sending chat completion requests to the AI gateway.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Interface GatewayCompletionClient
 *
 * Sends a structured completion payload and returns the decoded response body
 * or a typed WP_Error. Implementations handle encoding, transport, and HTTP
 * status mapping so callers only deal with payload construction and content
 * parsing.
 *
 * @since 0.13.0
 */
interface GatewayCompletionClient {

	/**
	 * Sends a chat completions request to the AI gateway.
	 *
	 * @since 0.13.0
	 * @param array<string, mixed> $payload Chat completions request payload.
	 * @return array<string, mixed>|WP_Error Decoded response body on 2xx, or WP_Error.
	 */
	public function complete( array $payload ); // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
}
