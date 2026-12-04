<?php

namespace NitroPack\WordPress\Abilities;

defined( 'ABSPATH' ) || exit;

class Stats extends AbstractGroup {

	/**
	 * Registers the cache statistics ability.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_get_cache_stats();
	}

	/**
	 * Registers nitropack/get-cache-stats, which reports storage, savings, request usage and tracked URLs.
	 *
	 * @return void
	 */
	private function register_get_cache_stats(): void {
		$this->register_ability(
			'nitropack/get-cache-stats',
			[
				'label' => __( 'Get Cache Stats', 'nitropack' ),
				'description' => __( 'Read how much storage NitroPack uses, how many bytes optimization has saved, how many optimization requests the plan has consumed and how many URLs NitroPack tracks. Use it to report on the value NitroPack delivers or to diagnose a slow site. The API does not expose a cache hit counter.', 'nitropack' ),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'disk_usage' => [
							'type' => 'object',
							'properties' => [
								'total_bytes' => [ 'type' => 'integer' ],
								'free_bytes' => [ 'type' => 'integer' ],
								'html_bytes' => [ 'type' => 'integer' ],
								'css_bytes' => [ 'type' => 'integer' ],
								'js_bytes' => [ 'type' => 'integer' ],
								'font_bytes' => [ 'type' => 'integer' ],
								'image_bytes' => [ 'type' => 'integer' ],
							],
						],
						'savings_bytes' => [
							'type' => 'object',
							'description' => 'Bytes saved by optimization, per resource type and in total.',
							'properties' => [
								'html' => [ 'type' => 'integer' ],
								'css' => [ 'type' => 'integer' ],
								'js' => [ 'type' => 'integer' ],
								'image' => [ 'type' => 'integer' ],
								'total' => [ 'type' => 'integer' ],
							],
						],
						'optimization_requests' => [
							'type' => 'object',
							'description' => 'Optimization requests consumed versus the limit of the current plan.',
							'properties' => [
								'used' => [ 'type' => 'integer' ],
								'limit' => [ 'type' => 'integer' ],
							],
						],
						'tracked_urls' => [
							'type' => 'integer',
							'description' => 'Unique URLs NitroPack has logged through optimization requests or tagging.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_get_cache_stats' ],
				'meta' => $this->meta( true, false, true ),
			]
		);
	}

	/**
	 * Collects disk usage, byte savings, optimization request usage and the tracked URL count from the API.
	 *
	 * @return array|\WP_Error
	 */
	public function execute_get_cache_stats() {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		try {
			$disk = $api->getDiskUsage();
			$savings = $api->getSavings();
			$requests = $api->getRequestUsage();
			$urls = $api->getUrlsCount();
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		return [
			'disk_usage' => [
				'total_bytes' => (int) ( $disk['diskUsage'] ?? 0 ),
				'free_bytes' => (int) ( $disk['freeSpace'] ?? 0 ),
				'html_bytes' => (int) ( $disk['diskUsageHtml'] ?? 0 ),
				'css_bytes' => (int) ( $disk['diskUsageCss'] ?? 0 ),
				'js_bytes' => (int) ( $disk['diskUsageJs'] ?? 0 ),
				'font_bytes' => (int) ( $disk['diskUsageFont'] ?? 0 ),
				'image_bytes' => (int) ( $disk['diskUsageImage'] ?? 0 ),
			],
			'savings_bytes' => [
				'html' => (int) ( $savings['html'] ?? 0 ),
				'css' => (int) ( $savings['css'] ?? 0 ),
				'js' => (int) ( $savings['js'] ?? 0 ),
				'image' => (int) ( $savings['image'] ?? 0 ),
				'total' => (int) ( $savings['total'] ?? 0 ),
			],
			'optimization_requests' => [
				'used' => (int) ( $requests['count'] ?? 0 ),
				'limit' => (int) ( $requests['maxCount'] ?? 0 ),
			],
			'tracked_urls' => $urls,
		];
	}
}
