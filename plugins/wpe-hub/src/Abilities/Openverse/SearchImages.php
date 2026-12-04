<?php
/**
 * Openverse image search ability for WP Agent.
 *
 * Allows the AI to search for openly-licensed images from the Openverse API.
 * No WordPress version gate — this ability registers on all supported versions.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Openverse;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;

defined( 'ABSPATH' ) || exit;

/**
 * Class Openverse
 *
 * Provides an ability that searches the Openverse API for openly-licensed images.
 */
class SearchImages extends AbstractAbility {
	/**
	 * {@inheritDoc}
	 */
	public function is_enabled(): bool {
		return Enable::openverse();
	}

	/**
	 * {@inheritDoc}
	 */
	public function category(): string {
		return 'external-apis';
	}

	/**
	 * {@inheritDoc}
	 */
	public function audience(): Audience {
		return Audience::site();
	}


	/**
	 * Openverse API base URL.
	 *
	 * @var string
	 */
	const API_BASE_URL = 'https://api.openverse.org/v1/';

	/**
	 * Default number of image results to request.
	 *
	 * @var int
	 */
	const DEFAULT_PAGE_SIZE = 10;

	/**
	 * Minimum number of image results per request.
	 *
	 * @var int
	 */
	const MIN_PAGE_SIZE = 1;

	/**
	 * Maximum number of image results per request.
	 *
	 * @var int
	 */
	const MAX_PAGE_SIZE = 20;

	/**
	 * Register the Openverse image search ability.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'search-openverse-images',
			array(
				'label'               => __( 'Search Openverse images', 'power' ),
				'description'         => __( 'Search for openly-licensed images from Openverse, a catalog of CC-licensed and public-domain media. Returns up to page_size matches (max 20) from the first page of results, each with its URL, thumbnail, dimensions, license, and attribution; the response total_count reports how many images matched overall. Use this to find images you can legally reuse, e.g. for a post.', 'power' ),
				'category'            => 'external-apis',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'query' ),
					'properties' => array(
						'query'        => array(
							'type'        => 'string',
							'description' => __( 'Search term for images (e.g. "nature", "business", "technology"). Required.', 'power' ),
						),
						'license'      => array(
							'type'        => 'string',
							'description' => __( 'License type filter: cc0, pdm, by, by-sa, by-nc, by-nd, by-nc-sa, by-nc-nd. Default: no filter (any license).', 'power' ),
						),
						'license_type' => array(
							'type'        => 'string',
							'description' => __( 'License category: all, commercial, modification. Default: all.', 'power' ),
						),
						'creator'      => array(
							'type'        => 'string',
							'description' => __( 'Filter by creator or author name. Default: no filter.', 'power' ),
						),
						'source'       => array(
							'type'        => 'string',
							'description' => __( 'Filter by source (e.g. flickr, wikimedia). Default: all sources.', 'power' ),
						),
						'size'         => array(
							'type'        => 'string',
							'description' => __( 'Image size: small, medium, large. Default: no size filter.', 'power' ),
						),
						'aspect_ratio' => array(
							'type'        => 'string',
							'description' => __( 'Aspect ratio: square, wide, tall. Default: no filter.', 'power' ),
						),
						'category'     => array(
							'type'        => 'string',
							'description' => __( 'Image category: photograph, illustration, digitized_artwork. Default: no filter.', 'power' ),
						),
						'page_size'    => array(
							'type'        => 'integer',
							'description' => __( 'Number of image results to return (1–20). Default 10. Values outside this range are clamped.', 'power' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'     => array( 'type' => 'boolean' ),
						'query'       => array( 'type' => 'string' ),
						'total_count' => array( 'type' => 'integer' ),
						'page_count'  => array( 'type' => 'integer' ),
						'page_size'   => array( 'type' => 'integer' ),
						'images'      => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'message'     => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'search_images' ),
				'permission_callback' => static function () {
					return current_user_can( 'upload_files' );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Execute the Openverse image search.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $context Input parameters from the model (array or object).
	 * @return array|\WP_Error Search results, or WP_Error on failure.
	 */
	public function search_images( $context ) {
		$context = is_array( $context ) ? $context : (array) $context;
		$query   = isset( $context['query'] ) ? (string) $context['query'] : '';

		if ( '' === $query ) {
			return new \WP_Error( 'missing_query', __( 'Search query is required.', 'power' ) );
		}

		$params   = $this->build_search_params( $query, $context );
		$response = $this->fetch_api_response( $params );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$results = isset( $response['results'] ) && is_array( $response['results'] ) ? $response['results'] : array();
		$images  = $this->parse_results( $results );

		return array(
			'success'     => true,
			'query'       => $query,
			'total_count' => $response['result_count'] ?? 0,
			'page_count'  => $response['page_count'] ?? 0,
			'page_size'   => $response['page_size'] ?? 0,
			'images'      => $images,
			'message'     => sprintf(
				/* translators: 1: number of images found, 2: search query */
				__( 'Found %1$d images for "%2$s".', 'power' ),
				count( $images ),
				$query
			),
		);
	}

	/**
	 * Build the Openverse API query parameters from search context.
	 *
	 * @param string $query   The search query string.
	 * @param array  $context Full input context from the model.
	 * @return array Query parameters ready for add_query_arg().
	 */
	private function build_search_params( string $query, array $context ): array {
		$params = array( 'q' => sanitize_text_field( $query ) );

		foreach ( array( 'license', 'license_type', 'creator', 'source', 'size', 'aspect_ratio', 'category' ) as $key ) {
			if ( ! empty( $context[ $key ] ) ) {
				$params[ $key ] = sanitize_text_field( (string) $context[ $key ] );
			}
		}

		$page_size           = isset( $context['page_size'] ) ? (int) $context['page_size'] : self::DEFAULT_PAGE_SIZE;
		$params['page_size'] = max( self::MIN_PAGE_SIZE, min( self::MAX_PAGE_SIZE, $page_size ) );

		return $params;
	}

	/**
	 * Make the HTTP request to the Openverse API and return the decoded body.
	 *
	 * @param array $params Query parameters.
	 * @return array|\WP_Error Decoded response body on success, or WP_Error.
	 */
	private function fetch_api_response( array $params ) {
		$response = wp_remote_get(
			add_query_arg( $params, self::API_BASE_URL . 'images/' ),
			array(
				'timeout' => 15,
				'headers' => array(
					'User-Agent' => 'wpe-ai-hub/' . POWER_HUB_VERSION . ' WordPress/' . get_bloginfo( 'version' ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->transport_error( $response );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( 200 !== $code ) {
			return new \WP_Error(
				'api_error',
				sprintf(
					/* translators: %d: HTTP response code */
					__( 'Openverse API returned error code: %d.', 'power' ),
					$code
				),
				array(
					'response_code' => $code,
					'response_body' => $body,
				)
			);
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'invalid_response', __( 'Invalid JSON response from Openverse API.', 'power' ) );
		}

		return $data;
	}

	/**
	 * Classify verified transport timeouts, preserving other transport failures.
	 *
	 * @param \WP_Error $error WordPress HTTP failure.
	 * @return \WP_Error Ability failure.
	 */
	private function transport_error( \WP_Error $error ): \WP_Error {
		$detail  = $error->get_error_message();
		$is_http = 'http_request_failed' === $error->get_error_code();

		// WP_HTTP discards the Requests exception type. These are the exact
		// Requests transport signatures, not a guess based on elapsed time.
		// 424, not 504: the WP Engine edge swaps a 504 body for plain-text
		// "error code: 504", so the model never saw this message (BEES-1223).
		if ( $is_http && ( 1 === preg_match( '/^cURL error 28:/', $detail ) || 'fsocket timed out' === $detail ) ) {
			return new \WP_Error(
				'openverse_timeout',
				__( 'Openverse did not respond in time, so no images were returned. Openverse is an external service that may be slow or down right now, so an immediate retry is unlikely to succeed. Image search is unavailable for now; it may work again later.', 'power' ),
				array( 'status' => 424 )
			);
		}

		return new \WP_Error(
			'api_request_failed',
			__( 'Failed to connect to the Openverse API.', 'power' ),
			array( 'error' => $detail )
		);
	}

	/**
	 * Convert raw Openverse result entries into a normalised image array.
	 *
	 * @param array $results Raw results array from the API response.
	 * @return array<int, array<string, mixed>> Normalised image entries.
	 */
	private function parse_results( array $results ): array {
		// Drop any non-array entries up front: a malformed API response whose
		// results[] holds scalars would otherwise hit parse_single_result()'s
		// array type hint and throw a TypeError under strict_types.
		$entries = array_filter( $results, 'is_array' );

		return array_values( array_map( array( $this, 'parse_single_result' ), $entries ) );
	}

	/**
	 * Normalise a single Openverse API result entry.
	 *
	 * Uses array_merge with a defaults map to avoid per-field null coalescing
	 * (which inflates cyclomatic complexity). Fields not present in the API
	 * response fall back to their defaults.
	 *
	 * @param array $result A single result entry from the Openverse API.
	 * @return array<string, mixed> Normalised image entry.
	 */
	private function parse_single_result( array $result ): array {
		$defaults = array(
			'id'              => '',
			'creator_url'     => '',
			'license'         => '',
			'license_version' => '',
			'license_url'     => '',
			'attribution'     => '',
			'url'             => '',
			'thumbnail'       => '',
			'width'           => 0,
			'height'          => 0,
			'filesize'        => 0,
			'filetype'        => '',
			'source'          => '',
			'tags'            => array(),
		);

		$data               = array_merge( $defaults, array_intersect_key( $result, $defaults ) );
		$data['title']      = isset( $result['title'] ) ? $result['title'] : __( 'Untitled', 'power' );
		$data['creator']    = isset( $result['creator'] ) ? $result['creator'] : __( 'Unknown', 'power' );
		$data['source_url'] = isset( $result['detail_url'] ) ? $result['detail_url'] : '';

		return $data;
	}
}
