<?php

namespace NitroPack\WordPress\Abilities;

defined( 'ABSPATH' ) || exit;

class Cache extends AbstractGroup {

	/**
	 * Registers the cache purge, invalidation and inspection abilities.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_purge_cache();
		$this->register_invalidate_cache();
		$this->register_purge_url();
		$this->register_invalidate_url();
		$this->register_check_url_cache();
		$this->register_get_cached_urls();
	}

	/**
	 * Registers nitropack/purge-cache, which deletes the whole cache.
	 *
	 * @return void
	 */
	private function register_purge_cache(): void {
		$this->register_ability(
			'nitropack/purge-cache',
			[
				'label' => __( 'Purge Cache', 'nitropack' ),
				'description' => __( 'Purge the entire NitroPack cache. All cached pages are deleted immediately and must be rebuilt. Use for changes made outside WordPress hooks.', 'nitropack' ),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the purge completed successfully.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_purge_cache' ],
				'meta' => $this->meta( false, true, true ),
			]
		);
	}

	/**
	 * Registers nitropack/invalidate-cache, which marks the whole cache as stale.
	 *
	 * @return void
	 */
	private function register_invalidate_cache(): void {
		$this->register_ability(
			'nitropack/invalidate-cache',
			[
				'label' => __( 'Invalidate Cache (Mark as Stale)', 'nitropack' ),
				'description' => __( 'Mark the entire NitroPack cache as stale. Pages continue serving the existing cached version until re-requested, then rebuild. Preferred over a full purge in most cases. The stale files stay on disk until rebuilt, so check-url-cache keeps reporting is_cached true afterwards; do not treat that as a failure or escalate to purge-cache.', 'nitropack' ),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the invalidation completed successfully.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_invalidate_cache' ],
				'meta' => $this->meta( false, false, true ),
			]
		);
	}

	/**
	 * Registers nitropack/purge-url, which deletes the cache of a single URL.
	 *
	 * @return void
	 */
	private function register_purge_url(): void {
		$this->register_ability(
			'nitropack/purge-url',
			[
				'label' => __( 'Purge URL Cache', 'nitropack' ),
				'description' => __( 'Purge the NitroPack cache of a single URL. The cached page is deleted and rebuilt on the next request.', 'nitropack' ),
				'input_schema' => $this->single_url_input_schema(),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the purge completed successfully.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_purge_url' ],
				'meta' => $this->meta( false, true, true ),
			]
		);
	}

	/**
	 * Registers nitropack/invalidate-url, which marks the cache of a single URL as stale.
	 *
	 * @return void
	 */
	private function register_invalidate_url(): void {
		$this->register_ability(
			'nitropack/invalidate-url',
			[
				'label' => __( 'Invalidate URL Cache (Mark as Stale)', 'nitropack' ),
				'description' => __( 'Mark the NitroPack cache of a single URL as stale. The page keeps serving its cached version until it is re-requested, then rebuilds.', 'nitropack' ),
				'input_schema' => $this->single_url_input_schema(),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the invalidation completed successfully.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_invalidate_url' ],
				'meta' => $this->meta( false, false, true ),
			]
		);
	}

	/**
	 * Input schema shared by the single-URL purge and invalidate abilities.
	 *
	 * @return array
	 */
	private function single_url_input_schema(): array {
		return [
			'type' => 'object',
			'required' => [ 'url' ],
			'properties' => [
				'url' => [
					'type' => 'string',
					'description' => 'The full URL of a page on this site (e.g. https://example.com/my-page/).',
				],
			],
			'additionalProperties' => false,
		];
	}

	/**
	 * Registers nitropack/check-url-cache, which reports whether a URL has a local cache entry.
	 *
	 * @return void
	 */
	private function register_check_url_cache(): void {
		$this->register_ability(
			'nitropack/check-url-cache',
			[
				'label' => __( 'Check URL Cache Status', 'nitropack' ),
				'description' => __( 'Check whether a specific URL currently has an active NitroPack cache entry on this server. Invalidated (stale) pages stay on disk until rebuilt, so this can still report true right after invalidate-cache or invalidate-url; that does not mean the invalidation failed. Do not escalate to a purge because of it.', 'nitropack' ),
				'input_schema' => [
					'type' => 'object',
					'required' => [ 'url' ],
					'properties' => [
						'url' => [
							'type' => 'string',
							'description' => 'The full URL to check (e.g. https://example.com/my-page/).',
						],
					],
					'additionalProperties' => false,
				],
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'is_cached' => [
							'type' => 'boolean',
							'description' => 'Whether the URL has an active local cache entry.',
						],
						'url' => [
							'type' => 'string',
							'description' => 'The URL that was checked.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_check_url_cache' ],
				'meta' => $this->meta( true, false, true ),
			]
		);
	}

	/**
	 * Registers nitropack/get-cached-urls, which lists the URLs NitroPack tracks.
	 *
	 * @return void
	 */
	private function register_get_cached_urls(): void {
		$this->register_ability(
			'nitropack/get-cached-urls',
			[
				'label' => __( 'Get Cached URLs', 'nitropack' ),
				'description' => __( 'List the URLs NitroPack tracks, with their cache variation, last optimization time and status code. Use it to audit the cache or check whether a page was warmed (filter with search). A status code other than 200 explains why a page is not cached. Results are paginated.', 'nitropack' ),
				'input_schema' => [
					'type' => 'object',
					'default' => [],
					'properties' => [
						'search' => [
							'type' => 'string',
							'description' => 'Only return URLs matching this pattern. Wildcards (*) are allowed.',
						],
						'device_type' => [
							'type' => 'string',
							'enum' => [ 'desktop', 'tablet', 'mobile', 'none' ],
							'description' => 'Only return URLs optimized for this device. "none" returns URLs that are only tagged, not optimized.',
						],
						'page' => [
							'type' => 'integer',
							'minimum' => 1,
							'default' => 1,
						],
						'limit' => [
							'type' => 'integer',
							'minimum' => 1,
							'maximum' => 250,
							'default' => 50,
							'description' => 'Results per page.',
						],
					],
					'additionalProperties' => false,
				],
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'urls' => [
							'type' => 'array',
							'items' => [
								'type' => 'object',
								'properties' => [
									'url' => [ 'type' => 'string' ],
									'tags' => [
										'type' => 'array',
										'items' => [ 'type' => 'string' ],
									],
									'device_type' => [ 'type' => 'string' ],
									'last_optimized' => [ 'type' => 'string' ],
									'status_code' => [
										'type' => 'integer',
										'description' => 'Status NitroPack recorded when it last fetched the URL. Only 200 entries are served from cache; others (e.g. 302 redirects) are tracked but not cached. Values above 599 are internal NitroPack codes (2xxx, 3xxx, 5xxx), not HTTP statuses; see status_message.',
									],
									'status_message' => [
										'type' => 'string',
										'description' => 'Human-readable meaning of status_code: the reason a page was skipped for internal codes, or the HTTP status text.',
									],
								],
							],
						],
						'total' => [
							'type' => 'integer',
							'description' => 'Number of URLs matching the filters across all pages.',
						],
						'page' => [ 'type' => 'integer' ],
						'limit' => [ 'type' => 'integer' ],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_get_cached_urls' ],
				'meta' => $this->meta( true, false, true ),
			]
		);
	}

	/**
	 * Purges the entire NitroPack cache.
	 *
	 * @return array{success: bool}
	 */
	public function execute_purge_cache(): array {
		$result = nitropack_sdk_purge( null, null, 'Full purge via Abilities API' );
		return [ 'success' => $result ];
	}

	/**
	 * Marks the entire NitroPack cache as stale so pages rebuild on their next request.
	 *
	 * @return array{success: bool}
	 */
	public function execute_invalidate_cache(): array {
		$result = nitropack_sdk_invalidate( null, null, 'Full invalidation via Abilities API' );
		return [ 'success' => $result ];
	}

	/**
	 * Returns the post title for a post URL, or the URL itself otherwise.
	 *
	 * @param string $url URL on this site.
	 * @return string
	 */
	private function describe_url( string $url ): string {
		$post_id = url_to_postid( $url );
		return $post_id ? get_the_title( $post_id ) : $url;
	}

	/**
	 * Purges the cache of a single URL on this site.
	 *
	 * @param array $input Ability input with the "url" to purge.
	 * @return array{success: bool}|\WP_Error
	 */
	public function execute_purge_url( array $input ) {

		$url = esc_url_raw( $input['url'] );
		if ( ! $this->is_site_url( $url ) ) {
			return $this->invalid_input( 'nitropack_foreign_url', __( 'The URL does not belong to this site.', 'nitropack' ) );
		}

		$result = nitropack_sdk_purge( $url, null, sprintf( "Purge of '%s' via Abilities API", $this->describe_url( $url ) ) );
		return [ 'success' => $result ];
	}

	/**
	 * Marks the cache of a single URL on this site as stale.
	 *
	 * @param array $input Ability input with the "url" to invalidate.
	 * @return array{success: bool}|\WP_Error
	 */
	public function execute_invalidate_url( array $input ) {
		$url = esc_url_raw( $input['url'] );
		if ( ! $this->is_site_url( $url ) ) {
			return $this->invalid_input( 'nitropack_foreign_url', __( 'The URL does not belong to this site.', 'nitropack' ) );
		}

		$result = nitropack_sdk_invalidate( $url, null, sprintf( "Invalidation of '%s' via Abilities API", $this->describe_url( $url ) ) );
		return [ 'success' => $result ];
	}

	/**
	 * Checks whether the given URL has a cache entry on this server.
	 *
	 * @param array $input Ability input with the "url" to check.
	 * @return array{is_cached: bool, url: string}|\WP_Error
	 */
	public function execute_check_url_cache( array $input ) {
		$url = esc_url_raw( $input['url'] );
		if ( ! $this->is_site_url( $url ) ) {
			return $this->invalid_input( 'nitropack_foreign_url', __( 'The URL does not belong to this site.', 'nitropack' ) );
		}

		$siteConfig = nitropack_get_site_config();

		if ( ! $siteConfig || empty( $siteConfig['siteId'] ) || empty( $siteConfig['siteSecret'] ) ) {
			return [ 'is_cached' => false, 'url' => $url ];
		}

		$nitro = get_nitropack_sdk( $siteConfig['siteId'], $siteConfig['siteSecret'], $url );
		if ( null === $nitro ) {
			return [ 'is_cached' => false, 'url' => $url ];
		}

		try {
			$isCached = $nitro->hasLocalCache( false );
		} catch (\Exception $e) {
			$isCached = false;
		}

		return [ 'is_cached' => $isCached, 'url' => $url ];
	}

	/**
	 * Returns one page of tracked URLs with their tags, device, optimization time and status code.
	 *
	 * @param array $input Ability input with optional "search", "device_type", "page" and "limit".
	 * @return array|\WP_Error
	 */
	public function execute_get_cached_urls( array $input = [] ) {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$search = isset( $input['search'] ) ? sanitize_text_field( $input['search'] ) : null;
		$device = $input['device_type'] ?? null;
		$page = $input['page'] ?? 1;
		$limit = $input['limit'] ?? 50;

		try {
			$entries = $api->getUrls( $page, $limit, $search, $device );
			$total = $api->getUrlsCount( $search, $device );
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		$urls = array_map(
			function ( $entry ) {
				$statusCode = (int) ( $entry['statusCode'] ?? 0 );

				return [
					'url' => (string) ( $entry['url'] ?? '' ),
					'tags' => array_map( 'strval', (array) ( $entry['tags'] ?? [] ) ),
					'device_type' => (string) ( $entry['deviceType'] ?? '' ),
					'last_optimized' => (string) ( $entry['lastOptimizedDate'] ?? '' ),
					'status_code' => $statusCode,
					'status_message' => $this->status_message( $statusCode ),
				];
			},
			$entries
		);

		return [ 'urls' => $urls, 'total' => $total, 'page' => $page, 'limit' => $limit ];
	}

	/**
	 * Explains a status code: NitroPack's internal codes by reason, anything else by its HTTP status text.
	 *
	 * @param int $code Status code recorded by NitroPack.
	 * @return string
	 */
	private function status_message( int $code ): string {
		$internal = [
			2000 => __( 'Optimization skipped because an X-Nitro-Disabled header was detected.', 'nitropack' ),
			2001 => __( 'Optimization skipped because an X-Nitro-Cache:Hit header was detected.', 'nitropack' ),
			2002 => __( 'Optimization skipped because the response was empty.', 'nitropack' ),
			2003 => __( 'Optimization skipped because an "Old Browser" screen was detected.', 'nitropack' ),
			2004 => __( 'Optimization skipped because the page was detected as an AMP document.', 'nitropack' ),
			2005 => __( 'Optimization skipped because the page is already optimized by NitroPack.', 'nitropack' ),
			2006 => __( 'Optimization skipped because a third-party caching system was detected.', 'nitropack' ),
			3001 => __( 'Optimization skipped because a redirect via the Location header was detected.', 'nitropack' ),
			5000 => __( 'Unknown error.', 'nitropack' ),
			5001 => __( 'Connecting to the server timed out.', 'nitropack' ),
			5002 => __( 'Reading the response timed out.', 'nitropack' ),
			5003 => __( 'Optimization skipped because the service is disabled for this site.', 'nitropack' ),
			5004 => __( 'The URL does not match the rules for enabled or disabled optimized URLs.', 'nitropack' ),
			5005 => __( 'Generating critical CSS can fail if there is invalid CSS on the page.', 'nitropack' ),
			5006 => __( 'Cloudflare Rocket Loader was detected. It conflicts with NitroPack and should be disabled.', 'nitropack' ),
			5007 => __( 'Optimization skipped because an X-Nitro-Expires header pointing to a moment in the past was detected.', 'nitropack' ),
			5008 => __( 'Imunify360 was detected. NitroPack IPs must be allowlisted to avoid this error.', 'nitropack' ),
			5009 => __( 'The page is not HTML.', 'nitropack' ),
			5010 => __( 'Optimization skipped because removing unused CSS did not succeed. Purge this URL\'s cache to try again.', 'nitropack' ),
			5011 => __( 'The page source is too big.', 'nitropack' ),
			5012 => __( 'The page TTL is too low (under 5 minutes).', 'nitropack' ),
		];

		if ( isset( $internal[ $code ] ) ) {
			return $internal[ $code ];
		}

		return $code >= 100 && $code <= 599 ? get_status_header_desc( $code ) : '';
	}
}
