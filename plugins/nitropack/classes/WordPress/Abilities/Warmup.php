<?php

namespace NitroPack\WordPress\Abilities;

defined( 'ABSPATH' ) || exit;

class Warmup extends AbstractGroup {
	private const ESTIMATE_POLLS = 8;

	/**
	 * Registers the abilities that read, configure, estimate and run cache warmup.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_get_warmup_stats();
		$this->register_set_cache_warmup();
		$this->register_estimate_warmup();
		$this->register_run_warmup();
	}

	/**
	 * Registers nitropack/estimate-warmup, which counts the URLs a warmup would cover.
	 *
	 * @return void
	 */
	private function register_estimate_warmup(): void {
		$this->register_ability(
			'nitropack/estimate-warmup',
			[
				'label' => __( 'Estimate Cache Warmup', 'nitropack' ),
				'description' => __( 'Estimate how many URLs a cache warmup would cover with the current warmup settings (homepage and sitemap). The estimate is computed asynchronously: if status is pending, call again with the returned estimation_id. The NitroPack API does not report how long a warmup takes.', 'nitropack' ),
				'input_schema' => [
					'type' => 'object',
					'default' => [],
					'properties' => [
						'estimation_id' => [
							'type' => 'string',
							'pattern' => '^[a-fA-F0-9]+$',
							'description' => 'ID of a pending estimation returned by an earlier call. Omit to start a new estimation.',
						],
					],
					'additionalProperties' => false,
				],
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'status' => [
							'type' => 'string',
							'enum' => [ 'ready', 'pending' ],
						],
						'estimation_id' => [ 'type' => 'string' ],
						'url_count' => [
							'type' => 'integer',
							'description' => 'Number of URLs a warmup would cover. Only present when status is ready; 0 means no links were found.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_estimate_warmup' ],
				'meta' => $this->meta( true, false, true ),
			]
		);
	}

	/**
	 * Registers nitropack/run-warmup, which starts a warmup run.
	 *
	 * @return void
	 */
	private function register_run_warmup(): void {
		$this->register_ability(
			'nitropack/run-warmup',
			[
				'label' => __( 'Run Cache Warmup', 'nitropack' ),
				'description' => __( 'Start a cache warmup run now, without changing whether warmup is enabled. Useful after a full purge or a migration. Warmup must already be enabled (see nitropack/set-cache-warmup). Without urls, the configured homepage or sitemap is warmed; with urls, only those pages of this site.', 'nitropack' ),
				'input_schema' => [
					'type' => 'object',
					'default' => [],
					'properties' => [
						'urls' => [
							'type' => 'array',
							'maxItems' => 500,
							'items' => [
								'type' => 'string',
								'format' => 'uri',
							],
							'description' => 'Specific URLs of this site to warm up.',
						],
					],
					'additionalProperties' => false,
				],
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the warmup run was started.',
						],
						'url_count' => [
							'type' => 'integer',
							'description' => 'Number of explicitly requested URLs; 0 when the default list is warmed.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_run_warmup' ],
				'meta' => $this->meta( false, false, false ),
			]
		);
	}

	/**
	 * Registers nitropack/get-warmup-stats, which reports warmup state and progress.
	 *
	 * @return void
	 */
	private function register_get_warmup_stats(): void {
		$this->register_ability(
			'nitropack/get-warmup-stats',
			[
				'label' => __( 'Get Cache Warmup Stats', 'nitropack' ),
				'description' => __( 'Read the current cache warmup progress and statistics, including whether warmup is enabled and how many pages have been warmed.', 'nitropack' ),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'enabled' => [
							'type' => 'boolean',
							'description' => 'Whether cache warmup is currently enabled.',
						],
						'stats' => [
							'type' => 'object',
							'description' => 'Raw warmup statistics from the NitroPack API.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_get_warmup_stats' ],
				'meta' => $this->meta( true, false, true ),
			]
		);
	}

	/**
	 * Registers nitropack/set-cache-warmup, which turns cache warmup on or off.
	 *
	 * @return void
	 */
	private function register_set_cache_warmup(): void {
		$this->register_ability(
			'nitropack/set-cache-warmup',
			[
				'label' => __( 'Enable or Disable Cache Warmup', 'nitropack' ),
				'description' => __( 'Enable or disable NitroPack cache warmup. This ability is called with the HTTP DELETE method for every call, including enabling, because disabling is destructive and the Abilities API ties the method to that annotation; POST is rejected with 405. When enabling, the warmup sitemap is set to sitemap_url, or detected automatically (SEO plugin or WordPress sitemap) if omitted; if nothing is detected the current sitemap is kept. You can optionally trigger a warmup run immediately. To only change the sitemap of an enabled warmup, call it with enabled=true, sitemap_url and run_warmup=false. Disabling also resets warmup history on the NitroPack server, which cannot be restored; confirm with the user first.', 'nitropack' ),
				'input_schema' => [
					'type' => 'object',
					'required' => [ 'enabled' ],
					'properties' => [
						'enabled' => [
							'type' => 'boolean',
							'description' => 'Set to true to enable warmup, false to disable it.',
						],
						'run_warmup' => [
							'type' => 'boolean',
							'default' => true,
							'description' => 'When enabling, set to true to start a warmup run immediately. Defaults to true.',
						],
						'sitemap_url' => [
							'type' => 'string',
							'format' => 'uri',
							'description' => 'When enabling, full URL of a sitemap on this site to warm up from. Omit to detect it automatically.',
						],
					],
					'additionalProperties' => false,
				],
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the operation completed successfully.',
						],
						'enabled' => [
							'type' => 'boolean',
							'description' => 'Warmup status after the operation.',
						],
						'sitemap' => [
							'type' => [ 'string', 'null' ],
							'description' => 'Sitemap configured for warmup after the operation; null if there is none, in which case only the homepage is crawled.',
						],
						'ran_warmup' => [
							'type' => 'boolean',
							'description' => 'Whether a warmup run was started as part of this operation.',
						],
						'error' => [
							'type' => 'string',
							'description' => 'Error message if the operation failed.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_set_cache_warmup' ],
				'meta' => $this->meta( false, true, true ),
			]
		);
	}

	/**
	 * Starts or resumes a warmup estimate and polls briefly until the URL count is ready.
	 *
	 * @param array $input Ability input with an optional "estimation_id" to resume.
	 * @return array|\WP_Error
	 */
	public function execute_estimate_warmup( array $input = [] ) {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		try {
			$id = (string) ( $input['estimation_id'] ?? $api->estimateWarmup() );
			if ( '' === $id ) {
				return new \WP_Error( 'nitropack_estimate_failed', __( 'Warmup estimation could not be started.', 'nitropack' ) );
			}

			for ( $attempt = 0; $attempt < self::ESTIMATE_POLLS; $attempt++ ) {
				if ( $attempt > 0 ) {
					sleep( 1 );
				}

				// The API returns -1 while it is still counting.
				$count = $api->estimateWarmup( $id );
				if ( $count >= 0 ) {
					return [ 'status' => 'ready', 'estimation_id' => $id, 'url_count' => $count ];
				}
			}
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		return [ 'status' => 'pending', 'estimation_id' => $id ];
	}

	/**
	 * Starts a warmup run for the given site URLs, or for the configured list if none are given.
	 *
	 * @param array $input Ability input with optional "urls" of this site.
	 * @return array{success: bool, url_count: int}|\WP_Error
	 */
	public function execute_run_warmup( array $input = [] ) {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$urls = array_map( 'esc_url_raw', $input['urls'] ?? [] );
		foreach ( $urls as $url ) {
			if ( ! $this->is_site_url( $url ) ) {
				return $this->invalid_input(
					'nitropack_foreign_url',
					/* translators: %s: URL */
					sprintf( __( 'The URL does not belong to this site: %s', 'nitropack' ), $url )
				);
			}
		}

		try {
			if ( ! $this->is_enabled( $api->getWarmupStats() ) ) {
				return new \WP_Error( 'nitropack_warmup_disabled', __( 'Cache warmup is disabled. Enable it with nitropack/set-cache-warmup first.', 'nitropack' ), [ 'status' => 409 ] );
			}

			$api->runWarmup( $urls ?: null );
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		return [ 'success' => true, 'url_count' => count( $urls ) ];
	}

	/**
	 * Returns whether warmup is enabled and the raw warmup statistics.
	 *
	 * A failure is an error, not {enabled: false}: an agent must not mistake "the API is down" for "warmup is off"
	 * and go on to enable it.
	 *
	 * @return array{enabled: bool, stats: object|array}|\WP_Error
	 */
	public function execute_get_warmup_stats() {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		try {
			$stats = $api->getWarmupStats();
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		return [
			'enabled' => $this->is_enabled( $stats ),
			// The schema says "object": an empty PHP array would be encoded as [].
			'stats' => empty( $stats ) ? new \stdClass() : $stats,
		];
	}

	/**
	 * Enables warmup, optionally starting a run, or disables it and resets its history.
	 *
	 * @param array $input Ability input with the boolean "enabled", optional "run_warmup" and "sitemap_url".
	 * @return array|\WP_Error
	 */
	public function execute_set_cache_warmup( array $input ) {
		$enabled = ! empty( $input['enabled'] );
		$runWarmup = ! isset( $input['run_warmup'] ) || ! empty( $input['run_warmup'] );
		$sitemapUrl = isset( $input['sitemap_url'] ) ? esc_url_raw( $input['sitemap_url'] ) : null;

		if ( null !== $sitemapUrl && ! $this->is_site_url( $sitemapUrl ) ) {
			return $this->invalid_input( 'nitropack_foreign_url', __( 'The sitemap URL does not belong to this site.', 'nitropack' ) );
		}

		$nitro = get_nitropack_sdk();

		if ( null === $nitro ) {
			return [
				'success' => false,
				'enabled' => false,
				'ran_warmup' => false,
				'error' => 'NitroPack is not connected.',
			];
		}

		try {
			$sitemap = null;

			if ( $enabled ) {
				$nitro->getApi()->enableWarmup();
				$nitro->getApi()->setWarmupHomepage( get_home_url() );
				$sitemap = $this->configure_sitemap( $nitro->getApi(), $sitemapUrl );

				if ( $runWarmup ) {
					$nitro->getApi()->runWarmup();
				}
			} else {
				$nitro->getApi()->disableWarmup();
				$nitro->getApi()->resetWarmup();
				delete_option( 'nitropack-warmup-sitemap' );
				$runWarmup = false;
			}

			return [
				'success' => true,
				'enabled' => $enabled,
				'sitemap' => $sitemap,
				'ran_warmup' => $enabled && $runWarmup,
			];
		} catch (\Exception $e) {
			$currentEnabled = false;

			try {
				$currentEnabled = $this->is_enabled( $nitro->getApi()->getWarmupStats() );
			} catch (\Exception $innerException) {
				$currentEnabled = false;
			}

			return [
				'success' => false,
				'enabled' => $currentEnabled,
				'ran_warmup' => false,
				'error' => $e->getMessage(),
			];
		}
	}

	/**
	 * Sets the warmup sitemap to the given URL, or to the one detected the same way as the settings page.
	 *
	 * @param \NitroPack\SDK\Api $api        API client.
	 * @param string|null        $sitemapUrl Sitemap requested by the caller, or null to detect it.
	 * @return string|null The sitemap configured after the call, or null if there is none.
	 */
	private function configure_sitemap( \NitroPack\SDK\Api $api, ?string $sitemapUrl ): ?string {
		if ( null !== $sitemapUrl ) {
			// The settings tooltip describes a detected sitemap, which no longer applies.
			delete_option( 'nitropack-warmup-sitemap' );
		} else {
			$sitemap = new \NitroPack\WordPress\Sitemap();
			$sitemapUrl = $sitemap->evaluate_warmup_sitemap( $sitemap->active_sitemap_plugins() ? $sitemap->get_site_maps() : null ) ?: null;
		}

		// Nothing detected: keep whatever sitemap is already configured.
		if ( null === $sitemapUrl ) {
			return $api->getWarmupStats()['sitemap'] ?? null;
		}

		$api->setWarmupSitemap( $sitemapUrl );

		return $sitemapUrl;
	}

	/**
	 * Whether the warmup stats returned by the API report warmup as enabled.
	 *
	 * @param mixed $stats Warmup stats from the API.
	 * @return bool
	 */
	private function is_enabled( $stats ): bool {
		return ! empty( $stats['status'] ) && 1 === (int) $stats['status'];
	}
}
