<?php

namespace NitroPack\WordPress\Abilities;

use NitroPack\SDK\Api\RemoteConfigFetcher;

defined( 'ABSPATH' ) || exit;

/**
 * Excluded URLs keep whole pages from being optimized and cached by NitroPack.
 *
 * Use these abilities to exclude a page URL. To exclude a resource such as a script or stylesheet, use the exclusion rules instead.
 */
class ExcludedUrls extends AbstractGroup {

	public function register(): void {
		$this->register_get_excluded_urls();
		$this->register_add_excluded_url();
		$this->register_remove_excluded_url();
		$this->register_set_excluded_urls_enabled();
	}

	private function register_get_excluded_urls(): void {
		$this->register_ability(
			'nitropack/get-excluded-urls',
			[
				'label' => __( 'Get Excluded URLs', 'nitropack' ),
				'description' => __( 'Read the page URLs excluded from NitroPack optimization and caching, and whether the feature is enabled.', 'nitropack' ),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'enabled' => [
							'type' => 'boolean',
							'description' => 'Whether URL exclusion is enabled.',
						],
						'urls' => [
							'type' => 'array',
							'description' => 'The excluded URL patterns.',
							'items' => [ 'type' => 'string' ],
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_get_excluded_urls' ],
				'meta' => $this->meta( true, false, true ),
			]
		);
	}

	private function register_add_excluded_url(): void {
		$this->register_ability(
			'nitropack/add-excluded-url',
			[
				'label' => __( 'Exclude a URL', 'nitropack' ),
				'description' => __( 'Exclude a page URL or URL pattern from NitroPack optimization and caching. Use this when asked to exclude a page or URL. Does not change whether URL exclusion is enabled: if the result has enabled=false, the URL is saved but not yet applied, so ask the user whether to enable it and call set-excluded-urls-enabled if they agree. Nothing is changed if the URL is already excluded.', 'nitropack' ),
				'input_schema' => $this->selector_schema(),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the URL is excluded after the operation.',
						],
						'added' => [
							'type' => 'boolean',
							'description' => 'False if the URL was already excluded.',
						],
						'enabled' => [
							'type' => 'boolean',
							'description' => 'Whether URL exclusion is enabled; the URL is only applied while it is.',
						],
						'notice' => [
							'type' => 'string',
							'description' => 'Present when URL exclusion is off; the caller must relay it to the user.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_add_excluded_url' ],
				'meta' => $this->meta( false, false, true ),
			]
		);
	}

	private function register_remove_excluded_url(): void {
		$this->register_ability(
			'nitropack/remove-excluded-url',
			[
				'label' => __( 'Remove an Excluded URL', 'nitropack' ),
				'description' => __( 'Stop excluding a page URL or URL pattern from NitroPack optimization and caching. Other excluded URLs are left untouched. Succeeds with removed=0 if the URL was not excluded.', 'nitropack' ),
				'input_schema' => $this->selector_schema(),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the URL is no longer excluded after the operation.',
						],
						'removed' => [
							'type' => 'integer',
							'description' => 'Number of URLs removed; 0 if the URL was not excluded.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_remove_excluded_url' ],
				'meta' => $this->meta( false, true, true ),
			]
		);
	}

	private function register_set_excluded_urls_enabled(): void {
		$this->register_ability(
			'nitropack/set-excluded-urls-enabled',
			[
				'label' => __( 'Enable or Disable URL Exclusion', 'nitropack' ),
				'description' => __( 'Turn the NitroPack excluded URLs feature on or off. Excluded page URLs only apply while it is on. Enabling it changes site behavior, so confirm with the user first.', 'nitropack' ),
				'input_schema' => [
					'type' => 'object',
					'required' => [ 'enabled' ],
					'properties' => [
						'enabled' => [
							'type' => 'boolean',
							'description' => 'True to enable URL exclusion, false to disable it.',
						],
					],
					'additionalProperties' => false,
				],
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [ 'type' => 'boolean' ],
						'enabled' => [
							'type' => 'boolean',
							'description' => 'The URL exclusion state after the operation.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_set_excluded_urls_enabled' ],
				'meta' => $this->meta( false, false, true ),
			]
		);
	}

	private function selector_schema(): array {
		return [
			'type' => 'object',
			'required' => [ 'url' ],
			'properties' => [
				'url' => [
					'type' => 'string',
					'minLength' => 1,
					'description' => 'Page URL or pattern, e.g. https://example.com/contact/ or */contact.',
				],
			],
			'additionalProperties' => false,
		];
	}

	public function execute_get_excluded_urls() {
		$config = $this->fetch_config();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		return [
			'enabled' => $config['enabled'],
			'urls' => $config['urls'],
		];
	}

	public function execute_add_excluded_url( array $input ) {
		$url = $this->parse_url_input( $input );
		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$config = $this->fetch_config();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		$added = ! in_array( $url, $config['urls'], true );

		try {
			if ( $added ) {
				$api->addExcludedUrl( $url );
			}
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		nitropack_fetch_config();

		$result = [ 'success' => true, 'added' => $added, 'enabled' => $config['enabled'] ];
		if ( ! $config['enabled'] ) {
			$result['notice'] = __( 'URL exclusion is OFF, so this URL is saved but not excluded yet. Ask the user: "URL exclusion is not enabled and your URL won\'t be excluded, do you want to enable it?" If they agree, call nitropack/set-excluded-urls-enabled with enabled=true.', 'nitropack' );
		}

		return $result;
	}

	public function execute_set_excluded_urls_enabled( array $input ) {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$enabled = (bool) $input['enabled'];

		try {
			$enabled ? $api->enableExcludedUrls() : $api->disableExcludedUrls();
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		nitropack_fetch_config();

		return [ 'success' => true, 'enabled' => $enabled ];
	}

	public function execute_remove_excluded_url( array $input ) {
		$url = $this->parse_url_input( $input );
		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$config = $this->fetch_config();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		$found = in_array( $url, $config['urls'], true );

		if ( $found ) {
			try {
				$api->removeExcludedUrl( $url );
			} catch (\Exception $e) {
				return $this->failure( $e );
			}

			nitropack_fetch_config();
		}

		return [ 'success' => true, 'removed' => $found ? 1 : 0 ];
	}

	/**
	 * @return string|\WP_Error
	 */
	private function parse_url_input( array $input ) {
		$url = trim( sanitize_text_field( $input['url'] ?? '' ), " \n\r\t\v\x00" );
		if ( '' === $url ) {
			return $this->invalid_input( 'nitropack_invalid_url', __( 'The URL must not be empty.', 'nitropack' ) );
		}

		// Only full URLs are checked; patterns such as "*/checkout" have no host.
		if ( preg_match( '#^https?://#i', $url ) && ! $this->is_site_url( $url ) ) {
			return $this->invalid_input( 'nitropack_foreign_url', __( 'The URL does not belong to this site.', 'nitropack' ) );
		}

		return $url;
	}

	/**
	 * Reads the live excluded URLs from the NitroPack API rather than the local config copy, which may be stale.
	 *
	 * @return array{enabled: bool, urls: string[]}|\WP_Error
	 */
	private function fetch_config() {
		$site_config = nitropack_get_site_config();
		if ( empty( $site_config['siteId'] ) || empty( $site_config['siteSecret'] ) ) {
			return new \WP_Error( 'nitropack_not_connected', __( 'NitroPack is not connected.', 'nitropack' ) );
		}

		try {
			$fetcher = new RemoteConfigFetcher( $site_config['siteId'], $site_config['siteSecret'] );
			$config = json_decode( $fetcher->get(), true );
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		if ( ! is_array( $config ) || ! isset( $config['DisabledURLs'] ) ) {
			return new \WP_Error( 'nitropack_invalid_config', __( 'The excluded URLs are missing from the NitroPack configuration.', 'nitropack' ) );
		}

		return [
			'enabled' => ! empty( $config['DisabledURLs']['Status'] ),
			'urls' => array_values( (array) ( $config['DisabledURLs']['URLs'] ?? [] ) ),
		];
	}
}
