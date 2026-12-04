<?php
/**
 * Maps WordPress posts to Knowledge Base document payloads.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Post;

/**
 * Builds the document shape consumed by `POST /v1/kb/collections/{id}/documents`.
 *
 * @since 0.1.0
 */
class DocumentBuilder {

	/**
	 * MySQL "zero" datetime, treated as "unset".
	 *
	 * @var string
	 */
	const ZERO_DATE = '0000-00-00 00:00:00';

	/**
	 * Maximum number of outbound links captured per document (per direction).
	 *
	 * @var int
	 */
	const MAX_LINKS = 200;

	/**
	 * Extractor version — bump when content extraction logic changes so
	 * HealthInspector triggers a reindex on already-indexed sites.
	 *
	 * 6 added `metadata.wordpress_post_id`; 7 added the element inventory.
	 *
	 * @var string
	 */
	const EXTRACTOR_VERSION = '7';

	/**
	 * First extractor version whose documents all carry
	 * `metadata.wordpress_post_id`.
	 *
	 * @since 0.4.0
	 *
	 * @var int
	 */
	const POST_IDENTITY_SINCE = 6;

	/**
	 * Memoised site language tag — request-constant, resolved once per builder.
	 *
	 * @var string|null
	 */
	private $language = null;

	/**
	 * Build the deterministic, slash-free document ID for a post.
	 *
	 * Stable across syncs so re-indexing upserts rather than duplicates, and
	 * recomputable at delete time from the post type and ID alone.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return string Document ID (e.g. "post_42").
	 */
	public static function document_id( WP_Post $post ): string {
		return $post->post_type . '_' . $post->ID;
	}

	/**
	 * Build the full document payload for a post.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return array<string, mixed> Document payload.
	 */
	public function build( WP_Post $post ): array {
		$acf_fields = $this->get_acf_fields( (int) $post->ID );
		$title      = $this->plain_text_title( $post );
		// Rendered once: the text becomes content and the links are read from the
		// same HTML, so dynamic blocks and shortcodes count for both. When
		// rendering fails, links come from the stored content, where stripping
		// an enclosing shortcode would also drop the links inside it.
		$rendered  = $this->render_html( $post );
		$text_html = $rendered ?? strip_shortcodes( (string) preg_replace( '/<!--.*?-->/s', '', (string) $post->post_content ) );
		$uri       = (string) get_permalink( $post );
		$urls      = UrlNormalizer::for_permalink( $uri );
		$extracted = ( new ElementExtractor( ElementSchema::current(), ElementSchema::max_elements() ) )
			->extract( $rendered ?? (string) $post->post_content, $post, $urls );

		$document = array(
			'id'                 => self::document_id( $post ),
			'title'              => $title,
			'content'            => $this->build_content( $post, $acf_fields, $title, $text_html ),
			'type'               => (string) $post->post_type,
			'uri'                => $uri,
			'language'           => $this->language(),
			'metadata'           => $this->build_metadata( $post, $acf_fields, $this->collect_links( $extracted['hrefs'], $urls ) ),
			// Always sent, even empty, so a post that lost its last element is
			// updated and an unchanged one is skipped.
			'elements'           => $extracted['elements'],
			'elements_truncated' => $extracted['truncated'],
		);

		$created = $this->to_iso8601( (string) $post->post_date_gmt );
		if ( '' !== $created ) {
			$document['created_at'] = $created;
		}

		$modified = $this->to_iso8601( (string) $post->post_modified_gmt );
		if ( '' !== $modified ) {
			$document['modified_at'] = $modified;
		}

		/**
		 * Filters the Knowledge Base document built for a post.
		 *
		 * Lets consumers enrich or redact the payload (e.g. add custom fields)
		 * before it is sent to the gateway.
		 *
		 * @since 0.1.0
		 * @since 0.4.0 Renamed from `wpe/knowledgebase/document`, which still runs, deprecated.
		 *
		 * @param array<string, mixed> $document The document payload.
		 * @param WP_Post              $post     The source post.
		 */
		$document = apply_filters_deprecated( 'wpe/knowledgebase/document', array( $document, $post ), LegacyHooks::RENAMED_IN, 'wpe/ai/knowledgebase/document' );
		$document = (array) apply_filters( 'wpe/ai/knowledgebase/document', $document, $post );
		// The post identity is not the filter's to change: a callback that
		// rebuilds or retypes `metadata` still indexes, with the ID written back.
		$metadata = $document['metadata'] ?? array();
		if ( is_object( $metadata ) ) {
			// A JSON round trip turns the array into an object; keep its values.
			$metadata = get_object_vars( $metadata );
		}
		if ( ! is_array( $metadata ) ) {
			// The post still indexes, but without the site's metadata (its tags,
			// categories, links and custom fields), so say so.
			_doing_it_wrong( 'wpe/ai/knowledgebase/document', esc_html__( 'The filter must leave the document metadata an array; the post was indexed without it.', 'wpe-kb-sync' ), '0.4.0' );
			$metadata = array();
		}
		$document['metadata']                      = $metadata;
		$document['metadata']['wordpress_post_id'] = (string) $post->ID;

		return $document;
	}

	/**
	 * Build the plain-text content body for indexing.
	 *
	 * @param WP_Post              $post       The post object.
	 * @param array<string, mixed> $acf_fields Pre-fetched ACF fields.
	 * @param string               $title      Entity-decoded post title.
	 * @param string               $html       Rendered post content, or its fallback.
	 *
	 * @return string Normalised plain-text content.
	 */
	private function build_content( WP_Post $post, array $acf_fields, string $title, string $html ): string {
		$text = $this->normalise_whitespace( wp_strip_all_tags( $html ) );

		if ( '' === $text ) {
			$text = $this->normalise_whitespace( wp_strip_all_tags( (string) $post->post_excerpt ) );
		}

		if ( '' === $text ) {
			$text = $title;
		}

		$acf_body = $this->build_acf_body( (int) $post->ID, $acf_fields );
		if ( '' !== $acf_body ) {
			$text .= "\n\n" . $acf_body;
		}

		return $text;
	}

	/**
	 * Render post content through the WordPress pipeline and return its HTML.
	 *
	 * Sets up global post context so dynamic blocks and shortcodes that rely on
	 * loop state resolve the correct post, and catches rendering errors so a
	 * broken shortcode cannot abort a full-site reindex batch. The caller is
	 * responsible for switching to an anonymous user before invoking this method.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return string|null Rendered HTML, or null on render failure.
	 */
	private function render_html( WP_Post $post ): ?string {
		$globals = $this->snapshot_globals();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- required for shortcode/block context.
		$GLOBALS['post'] = $post;
		setup_postdata( $post );

		try {
			return do_shortcode( do_blocks( (string) $post->post_content ) );
		} catch ( \Throwable $e ) {
			Debug::log(
				'document_builder.render_failed',
				array(
					'post_id' => $post->ID,
					'error'   => $e->getMessage(),
				)
			);

			return null;
		} finally {
			$this->restore_globals( $globals );
		}
	}

	/**
	 * Snapshot global post-loop variables so they can be restored after render.
	 *
	 * Core's wp_reset_postdata() no-ops when $wp_query->post is null, which
	 * is the case on every save/REST/cron path this code runs in.
	 *
	 * @return array<string, mixed> Keyed global values (null = key was absent).
	 */
	private function snapshot_globals(): array {
		$keys = array( 'post', 'authordata', 'id', 'page', 'pages', 'multipage', 'more', 'numpages' );
		$snap = array();

		foreach ( $keys as $key ) {
			$snap[ $key ] = array_key_exists( $key, $GLOBALS ) ? $GLOBALS[ $key ] : null;
		}

		return $snap;
	}

	/**
	 * Restore global post-loop variables from a snapshot.
	 *
	 * @param array<string, mixed> $snapshot Snapshot from snapshot_globals().
	 *
	 * @return void
	 */
	private function restore_globals( array $snapshot ): void {
		foreach ( $snapshot as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- restoring previous state.
				$GLOBALS[ $key ] = $value;
			}
		}
	}

	/**
	 * Return the post title as plain text with HTML entities decoded.
	 *
	 * WordPress filters (e.g. wptexturize via get_the_title) can emit numeric
	 * entities; decode them once so indexed titles and citation labels show
	 * the expected Unicode characters.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return string Decoded title.
	 */
	private function plain_text_title( WP_Post $post ): string {
		return $this->decode_entities( (string) get_the_title( $post ) );
	}

	/**
	 * Decode HTML entities to Unicode, as WordPress stores titles and term
	 * names escaped (e.g. "Food &amp; Drink").
	 *
	 * @param string $text Text that may hold HTML entities.
	 *
	 * @return string Decoded text.
	 */
	private function decode_entities( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Collapse runs of whitespace while preserving paragraph breaks.
	 *
	 * @param string $text The raw text.
	 *
	 * @return string Normalised text.
	 */
	private function normalise_whitespace( string $text ): string {
		$text = (string) preg_replace( '/[ \t]+/', ' ', $text );
		$text = (string) preg_replace( '/\n{3,}/', "\n\n", $text );

		return trim( $text );
	}

	/**
	 * Build the filterable metadata map.
	 *
	 * Values are scalar strings, except taxonomy terms, which are lists of term
	 * names so a filter on one term matches a post with several, and
	 * `internal_links` / `external_links`, which are lists of URLs (the edges of
	 * the site's knowledge graph).
	 *
	 * @param WP_Post                                       $post       The post object.
	 * @param array<string, mixed>                          $acf_fields Pre-fetched ACF fields.
	 * @param array{internal: string[], external: string[]} $links      The post's links.
	 *
	 * @return array<string, string|string[]> Metadata key/value pairs.
	 */
	private function build_metadata( WP_Post $post, array $acf_fields, array $links ): array {
		$metadata = array();

		foreach ( $this->collect_terms( $post ) as $taxonomy => $names ) {
			$metadata[ $taxonomy ] = $names;
		}

		foreach ( $this->collect_acf_metadata( $acf_fields ) as $key => $value ) {
			$metadata[ $key ] = $value;
		}

		// Built-in fields are written last so a taxonomy or ACF field whose key is
		// "wordpress_post_id", "status", "author", or "*_links" cannot shadow these.
		$metadata['wordpress_post_id'] = (string) $post->ID;
		$metadata['status']            = (string) $post->post_status;
		$metadata['author']            = (string) get_the_author_meta( 'display_name', (int) $post->post_author );

		// Always sent, even empty: a partial update cannot remove a stored key,
		// so omitting the lists when a post loses its last link would force a
		// full index and re-embed unchanged content.
		$metadata['internal_links'] = $links['internal'];
		$metadata['external_links'] = $links['external'];

		return $metadata;
	}

	/**
	 * Reduce link hrefs to unique, normalized http(s) URLs, split by whether
	 * they point at this site (internal) or elsewhere (external). Internal
	 * links are the edges of a site knowledge graph; in-page anchors are not.
	 *
	 * @param string[]      $hrefs Decoded link hrefs, in document order.
	 * @param UrlNormalizer $urls  URL rules for the post.
	 *
	 * @return array{internal: string[], external: string[]} Deduplicated, capped.
	 */
	private function collect_links( array $hrefs, UrlNormalizer $urls ): array {
		$links = array(
			'internal' => array(),
			'external' => array(),
		);
		foreach ( $hrefs as $href ) {
			$parts = 0 === strpos( ltrim( $href ), '#' ) ? null : $urls->normalize( $href );
			if ( ! isset( $parts['url'] ) ) {
				continue;
			}

			$direction = empty( $parts['internal'] ) ? 'external' : 'internal';
			if ( count( $links[ $direction ] ) < self::MAX_LINKS ) {
				$links[ $direction ][ $parts['url'] ] = true;
			}

			// Stop only once both directions have hit their independent caps.
			if ( count( $links['internal'] ) >= self::MAX_LINKS && count( $links['external'] ) >= self::MAX_LINKS ) {
				break;
			}
		}

		return array(
			'internal' => array_keys( $links['internal'] ),
			'external' => array_keys( $links['external'] ),
		);
	}

	/**
	 * Collect decoded term names per public taxonomy for the post.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return array<string, string[]> Taxonomy slug => term names.
	 */
	private function collect_terms( WP_Post $post ): array {
		$out        = array();
		$taxonomies = get_object_taxonomies( $post->post_type, 'names' );

		foreach ( $taxonomies as $taxonomy ) {
			$terms = get_the_terms( $post, $taxonomy );

			if ( ! is_array( $terms ) || empty( $terms ) ) {
				continue;
			}

			$names = array();
			foreach ( $terms as $term ) {
				$names[] = $this->decode_entities( (string) $term->name );
			}

			$out[ sanitize_key( $taxonomy ) ] = $names;
		}

		return $out;
	}

	/**
	 * Fetch ACF field values for a post, or an empty array when ACF is inactive.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array<string, mixed> Raw ACF fields.
	 */
	private function get_acf_fields( int $post_id ): array {
		if ( ! function_exists( 'get_fields' ) ) {
			return array();
		}

		$fields = get_fields( $post_id );

		return is_array( $fields ) ? $fields : array();
	}

	/**
	 * Extract scalar ACF values as metadata entries.
	 *
	 * @param array<string, mixed> $fields Raw ACF fields.
	 *
	 * @return array<string, string> Prefixed key => scalar string value.
	 */
	private function collect_acf_metadata( array $fields ): array {
		$out = array();
		foreach ( $fields as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$out[ 'acf_' . sanitize_key( (string) $key ) ] = (string) $value;
			}
		}

		return $out;
	}

	/**
	 * Build a plain-text body fragment from allowlisted ACF fields.
	 *
	 * By default every scalar ACF value is included. The
	 * `wpe/ai/knowledgebase/acf_body_fields` filter lets sites narrow
	 * the set to avoid polluting retrieval with layout/config values.
	 *
	 * @since 0.3.0
	 *
	 * @param int                  $post_id The post ID.
	 * @param array<string, mixed> $fields  Pre-fetched ACF fields.
	 *
	 * @return string Normalised text, or empty string.
	 */
	private function build_acf_body( int $post_id, array $fields ): string {
		$scalar = array();
		foreach ( $fields as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$clean = wp_strip_all_tags( strip_shortcodes( (string) $value ) );
			if ( '' !== trim( $clean ) ) {
				$scalar[ $key ] = $clean;
			}
		}

		if ( empty( $scalar ) ) {
			return '';
		}

		/**
		 * Filters which ACF field keys are appended to the document body for search.
		 *
		 * Return an array of field keys to include. Keys not present in the
		 * post's scalar ACF data are silently ignored.
		 *
		 * @since 0.3.0
		 * @since 0.4.0 Renamed from `wpe/knowledgebase/acf_body_fields`, which still runs, deprecated.
		 *
		 * @param string[] $keys    Field keys to include. Default: all scalar field keys.
		 * @param int      $post_id The post ID.
		 */
		$allowed = apply_filters_deprecated( 'wpe/knowledgebase/acf_body_fields', array( array_keys( $scalar ), $post_id ), LegacyHooks::RENAMED_IN, 'wpe/ai/knowledgebase/acf_body_fields' );
		$allowed = (array) apply_filters( 'wpe/ai/knowledgebase/acf_body_fields', $allowed, $post_id );

		$parts = array();
		foreach ( $allowed as $key ) {
			if ( isset( $scalar[ $key ] ) ) {
				$parts[] = $scalar[ $key ];
			}
		}

		if ( empty( $parts ) ) {
			return '';
		}

		return $this->normalise_whitespace( implode( "\n\n", $parts ) );
	}

	/**
	 * Convert a GMT MySQL datetime to an RFC 3339 / ISO 8601 string.
	 *
	 * @param string $mysql_gmt MySQL datetime in GMT (Y-m-d H:i:s).
	 *
	 * @return string ISO 8601 timestamp, or empty string when unset/invalid.
	 */
	private function to_iso8601( string $mysql_gmt ): string {
		if ( '' === $mysql_gmt || self::ZERO_DATE === $mysql_gmt ) {
			return '';
		}

		$timestamp = strtotime( $mysql_gmt . ' UTC' );

		if ( false === $timestamp ) {
			return '';
		}

		return gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}

	/**
	 * Resolve the site language tag for the document.
	 *
	 * @return string Lowercased language tag (e.g. "en-us"), or empty string.
	 */
	private function language(): string {
		if ( null === $this->language ) {
			$this->language = strtolower( (string) get_bloginfo( 'language' ) );
		}

		return $this->language;
	}
}
