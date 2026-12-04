<?php
/**
 * Read facade for the AI Gateway catalog (models and knowledge base collections).
 *
 * @package WPE\AI\Agents
 */

declare( strict_types = 1 );

namespace WPE\AI\Agents;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps {@see RestClient} with the gateway's catalog reads. Returns the decoded
 * response array on success or a {@see WP_Error} on failure; callers must check
 * with `is_wp_error()`. Any presentation shaping (e.g. flagging the site's own
 * KB collection) is the caller's concern.
 *
 * @since 0.2.0
 */
class CatalogManager {

	/**
	 * Transport client.
	 *
	 * @var RestClient
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param RestClient|null $client Optional transport client. Defaults to a new instance.
	 */
	public function __construct( ?RestClient $client = null ) {
		$this->client = $client ?? new RestClient();
	}

	/**
	 * List the models available to the caller.
	 *
	 * @return array<string, mixed>|\WP_Error Decoded models envelope on success, WP_Error on failure.
	 */
	public function models() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->client->list_models();
	}

	/**
	 * Discover deployment media storage availability.
	 *
	 * @return array<string, mixed>|\WP_Error Capability response, or gateway error.
	 */
	public function media_storage() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->client->media_storage();
	}

	/**
	 * List the knowledge base collections available to the caller.
	 *
	 * @return array<string, mixed>|\WP_Error Decoded collections envelope on success, WP_Error on failure.
	 */
	public function collections() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->client->list_collections();
	}
}
