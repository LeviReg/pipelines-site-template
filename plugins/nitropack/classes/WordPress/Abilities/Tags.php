<?php

namespace NitroPack\WordPress\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Cache tags group URLs by content, e.g. "post:42", "author:3", "pageType:home".
 */
class Tags extends AbstractGroup {
	private const TAG_PATTERN = '^[a-zA-Z0-9:]+$';
	private const PAGE_SIZE = 250;
	private const MAX_SCAN_PAGES = 10;

	/**
	 * Registers the abilities that list cache tags and purge by tag.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_get_tags();
		$this->register_purge_cache_by_tag();
	}

	/**
	 * Registers nitropack/get-tags, which lists the tags of a URL or of the whole site.
	 *
	 * @return void
	 */
	private function register_get_tags(): void {
		$this->register_ability(
			'nitropack/get-tags',
			[
				'label' => __( 'Get Cache Tags', 'nitropack' ),
				'description' => __( 'List cache tags. With a url, returns the tags of that URL. Without one, returns the distinct tags found across the site\'s tracked URLs (the NitroPack API has no site-wide tag list, so up to 2500 URLs are scanned and truncated=true is returned if there are more). Tags look like post:<id>, author:<id>, tax:<term_taxonomy_id>, taxpost:<term_taxonomy_id>:<id>, pageType:home and pageType:archive.', 'nitropack' ),
				'input_schema' => [
					'type' => 'object',
					'default' => [],
					'properties' => [
						'url' => [
							'type' => 'string',
							'format' => 'uri',
							'description' => 'Limit the result to the tags of this URL.',
						],
					],
					'additionalProperties' => false,
				],
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'tags' => [
							'type' => 'array',
							'items' => [ 'type' => 'string' ],
						],
						'truncated' => [
							'type' => 'boolean',
							'description' => 'True if the site-wide scan stopped before covering every tracked URL.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_get_tags' ],
				'meta' => $this->meta( true, false, true ),
			]
		);
	}

	/**
	 * Registers nitropack/purge-cache-by-tag, which purges every URL carrying a tag.
	 *
	 * @return void
	 */
	private function register_purge_cache_by_tag(): void {
		$this->register_ability(
			'nitropack/purge-cache-by-tag',
			[
				'label' => __( 'Purge Cache by Tag', 'nitropack' ),
				'description' => __( 'Purge the cache of all URLs carrying a tag, leaving the rest of the site cached. Call nitropack/get-tags first to find valid tags. Wildcards are not supported: tax:<id> clears only the term archive page, so to clear a category and its posts also purge the post:<id> or taxpost:<term_taxonomy_id>:<id> tags of those posts.', 'nitropack' ),
				'input_schema' => $this->tag_schema(),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the purge completed successfully.',
						],
						'tag' => [ 'type' => 'string' ],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_purge_cache_by_tag' ],
				'meta' => $this->meta( false, true, true ),
			]
		);
	}

	/**
	 * Input schema with a required tag.
	 *
	 * @return array
	 */
	private function tag_schema(): array {
		return [
			'type' => 'object',
			'required' => [ 'tag' ],
			'properties' => [
				'tag' => [
					'type' => 'string',
					// The character set is checked in execute_purge_cache_by_tag() instead of with a schema "pattern":
					// a pattern failure gives a generic message, while this can say what to use instead.
					'minLength' => 1,
					'maxLength' => 128,
					'description' => 'Tag name: letters, digits and colons only. Hyphens, underscores and spaces are not allowed; NitroPack stores them as colons (e.g. black-friday becomes black:friday).',
				],
			],
			'additionalProperties' => false,
		];
	}

	/**
	 * Returns the tags of the given URL, or the distinct tags across the site if no URL is given.
	 *
	 * @param array $input Ability input with an optional "url".
	 * @return array{tags: string[], truncated: bool}|\WP_Error
	 */
	public function execute_get_tags( array $input = [] ) {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		try {
			if ( ! empty( $input['url'] ) ) {
				return [
					'tags' => $this->tags_of_url( $api, esc_url_raw( $input['url'] ) ),
					'truncated' => false,
				];
			}

			return $this->scan_site_tags( $api );
		} catch (\Exception $e) {
			return $this->failure( $e );
		}
	}

	/**
	 * Purges the cache of every URL carrying the tag.
	 *
	 * @param array $input Ability input with the "tag" to purge.
	 * @return array{success: bool, tag: string}|\WP_Error
	 */
	public function execute_purge_cache_by_tag( array $input ) {
		$tag = $input['tag'];

		if ( ! preg_match( '/' . self::TAG_PATTERN . '/', $tag ) ) {
			return $this->invalid_input(
				'nitropack_invalid_tag',
				__( 'Tag names may only contain letters, digits and colons. Hyphens, underscores and spaces are stored as colons, so use black:friday instead of black-friday.', 'nitropack' )
			);
		}

		if ( ! nitropack_sdk_purge( null, $tag, sprintf( 'Purge of tag "%s" via Abilities API', $tag ) ) ) {
			return new \WP_Error( 'nitropack_purge_failed', __( 'Failed to purge the cache for this tag.', 'nitropack' ) );
		}

		return [ 'success' => true, 'tag' => $tag ];
	}

	/**
	 * Returns the tags the API reports for a single URL.
	 *
	 * @param \NitroPack\SDK\Api $api API client.
	 * @param string             $url URL whose tags to read.
	 * @return string[]
	 */
	private function tags_of_url( \NitroPack\SDK\Api $api, string $url ): array {
		$tags = $api->getTags( $url, 1, self::PAGE_SIZE );

		// The API may return the list JSON-encoded inside a JSON string.
		if ( is_string( $tags ) ) {
			$tags = json_decode( $tags, true );
		}

		return is_array( $tags ) ? array_values( $tags ) : [];
	}

	/**
	 * Collects the distinct tags of the tracked URLs, scanning at most MAX_SCAN_PAGES pages.
	 *
	 * @param \NitroPack\SDK\Api $api API client.
	 * @return array{tags: string[], truncated: bool}
	 */
	private function scan_site_tags( \NitroPack\SDK\Api $api ): array {
		$tags = [];
		$truncated = false;

		for ( $page = 1; ; $page++ ) {
			$entries = $api->getUrls( $page, self::PAGE_SIZE );

			foreach ( $entries as $entry ) {
				foreach ( (array) ( $entry['tags'] ?? [] ) as $tag ) {
					$tags[ $tag ] = true;
				}
			}

			if ( count( $entries ) < self::PAGE_SIZE ) {
				break;
			}

			if ( $page >= self::MAX_SCAN_PAGES ) {
				$truncated = true;
				break;
			}
		}

		$tags = array_map( 'strval', array_keys( $tags ) );
		sort( $tags );

		return [ 'tags' => $tags, 'truncated' => $truncated ];
	}
}
