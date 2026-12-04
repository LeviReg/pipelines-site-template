<?php
/**
 * Reads a post's element inventory from its HTML.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Parses HTML once with the WordPress HTML API, so only real elements count:
 * opening tags, not markup inside comments, scripts or attribute values. It
 * returns the post's distinct elements for the schema's tags, each with an
 * occurrence count, and every link href for the metadata link lists, which do
 * not depend on the schema.
 *
 * The synthetic `embed` element comes from core/embed blocks, whose URL the
 * block markup holds even though do_blocks() renders it without an iframe.
 *
 * @since 0.4.0
 */
final class ElementExtractor {

	/**
	 * Most hrefs returned for the metadata link lists.
	 *
	 * @var int
	 */
	const MAX_HREFS = 2000;

	/**
	 * Tags whose href is a link a visitor can follow.
	 *
	 * @var string[]
	 */
	const LINK_TAGS = array( 'A', 'AREA' );

	/**
	 * The synthetic element read from embed blocks.
	 *
	 * @var string
	 */
	const EMBED = 'embed';

	/**
	 * Tag => declared attribute => type.
	 *
	 * @var array<string, array<string, string>>
	 */
	private $schema;

	/**
	 * Most distinct elements kept.
	 *
	 * @var int
	 */
	private $max;

	/**
	 * Distinct elements by canonical JSON, in first-seen order.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $elements = array();

	/**
	 * Encoded bytes of the kept elements.
	 *
	 * @var int
	 */
	private $bytes = 0;

	/**
	 * Whether a distinct element was dropped for the cap or byte budget.
	 *
	 * @var bool
	 */
	private $truncated = false;

	/**
	 * Constructor.
	 *
	 * @param array<string, array<string, string>> $schema Effective schema.
	 * @param int                                  $max    Most distinct elements kept.
	 */
	public function __construct( array $schema, int $max ) {
		$this->schema = $schema;
		$this->max    = $max;
	}

	/**
	 * Read a post's elements and link hrefs.
	 *
	 * @param string        $html Rendered HTML, or the stored content when rendering failed.
	 * @param WP_Post       $post The post.
	 * @param UrlNormalizer $urls URL rules for the post.
	 *
	 * @return array{elements: array<int, array<string, mixed>>, truncated: bool, hrefs: string[]}
	 */
	public function extract( string $html, WP_Post $post, UrlNormalizer $urls ): array {
		$this->elements  = array();
		$this->bytes     = 0;
		$this->truncated = false;

		$hrefs = $this->scan( $html, $post, $urls );
		if ( isset( $this->schema[ self::EMBED ] ) ) {
			$this->scan_embeds( parse_blocks( (string) $post->post_content ), $post, $urls );
		}

		$elements = array_values( $this->elements );
		usort(
			$elements,
			static function ( array $a, array $b ): int {
				// By tag and URL for a readable list, then the whole element.
				$order = array(
					strcmp( $a['tag'], $b['tag'] ),
					strcmp( (string) ( $a['href'] ?? $a['src'] ?? '' ), (string) ( $b['href'] ?? $b['src'] ?? '' ) ),
					strcmp( (string) $a['_key'], (string) $b['_key'] ),
				);
				foreach ( $order as $comparison ) {
					if ( 0 !== $comparison ) {
						return $comparison;
					}
				}

				return 0;
			}
		);
		foreach ( $elements as $i => $element ) {
			unset( $elements[ $i ]['_key'] );
		}

		return array(
			'elements'  => $elements,
			'truncated' => $this->truncated,
			'hrefs'     => $hrefs,
		);
	}

	/**
	 * One pass over the HTML for the schema's tags and the link tags.
	 *
	 * @param string        $html HTML.
	 * @param WP_Post       $post The post.
	 * @param UrlNormalizer $urls URL rules.
	 *
	 * @return string[] Link hrefs, in document order.
	 */
	private function scan( string $html, WP_Post $post, UrlNormalizer $urls ): array {
		if ( '' === $html || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return array();
		}

		$hrefs     = array();
		$processor = new \WP_HTML_Tag_Processor( $html );
		// next_tag() visits opening tags only, skipping comments and raw text.
		while ( $processor->next_tag() ) {
			$tag = strtolower( (string) $processor->get_tag() );
			if ( in_array( strtoupper( $tag ), self::LINK_TAGS, true ) && count( $hrefs ) < self::MAX_HREFS ) {
				$href = $processor->get_attribute( 'href' );
				if ( is_string( $href ) && strlen( $href ) <= UrlNormalizer::MAX_URL_BYTES ) {
					$hrefs[] = $href;
				}
			}
			if ( self::EMBED === $tag || ! isset( $this->schema[ $tag ] ) ) {
				continue;
			}

			$raw = array();
			foreach ( array_keys( $this->schema[ $tag ] ) as $name ) {
				$raw[ $name ] = $processor->get_attribute( $name );
			}
			$this->add( $tag, $raw, $post, $urls );
		}

		return $hrefs;
	}

	/**
	 * Add an element for each core/embed block, nested blocks included.
	 *
	 * @param array<int|string, mixed> $blocks Parsed blocks; nested blocks are site data, so checked.
	 * @param WP_Post                  $post   The post.
	 * @param UrlNormalizer            $urls   URL rules.
	 *
	 * @return void
	 */
	private function scan_embeds( array $blocks, WP_Post $post, UrlNormalizer $urls ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( 'core/embed' === ( $block['blockName'] ?? null ) ) {
				$this->add( self::EMBED, $this->embed_attributes( $attrs ), $post, $urls );
			}
			if ( is_array( $block['innerBlocks'] ?? null ) ) {
				$this->scan_embeds( $block['innerBlocks'], $post, $urls );
			}
		}
	}

	/**
	 * A core/embed block's raw attribute values for the schema's embed
	 * attributes: src from its url, provider from its providerNameSlug,
	 * media_id from the url, and any other declared name from the block
	 * attribute of that name.
	 *
	 * @param array<string, mixed> $attrs Block attributes.
	 *
	 * @return array<string, string|null> Declared attribute => raw value.
	 */
	private function embed_attributes( array $attrs ): array {
		$aliases = array(
			'src'      => 'url',
			'provider' => 'providerNameSlug',
		);
		$raw     = array();
		foreach ( array_keys( $this->schema[ self::EMBED ] ) as $name ) {
			$value        = $attrs[ $aliases[ $name ] ?? $name ] ?? null;
			$raw[ $name ] = is_scalar( $value ) ? (string) $value : null;
		}
		if ( array_key_exists( 'media_id', $raw ) ) {
			$raw['media_id'] = self::media_id( is_string( $attrs['url'] ?? null ) ? $attrs['url'] : '' );
		}

		return $raw;
	}

	/**
	 * The video ID in a YouTube or Vimeo URL, which the stored URL loses with
	 * its query string (watch?v=…).
	 *
	 * @param string $url Embed URL.
	 *
	 * @return string|null Video ID, or null for another provider or no ID.
	 */
	private static function media_id( string $url ): ?string {
		$patterns = array(
			// youtube.com/watch?v=ID, also m., music. and youtube-nocookie.com.
			'#^(?:https?:)?//(?:[a-z]+\.)?youtube(?:-nocookie)?\.com/watch\?(?:[^\#]*&)?v=([A-Za-z0-9_-]{11})(?:[&\#]|$)#i',
			// youtube.com/embed|shorts|live|v/ID and youtu.be/ID.
			'#^(?:https?:)?//(?:[a-z]+\.)?youtube(?:-nocookie)?\.com/(?:embed|shorts|live|v)/([A-Za-z0-9_-]{11})(?:[/?\#]|$)#i',
			'#^(?:https?:)?//youtu\.be/([A-Za-z0-9_-]{11})(?:[/?\#]|$)#i',
			// vimeo.com/123 and player.vimeo.com/video/123.
			'#^(?:https?:)?//(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d{1,12})(?:[/?\#]|$)#i',
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, trim( $url ), $match ) ) {
				return $match[1];
			}
		}

		return null;
	}

	/**
	 * Build, filter and count one occurrence of an element.
	 *
	 * @param string               $tag  Lowercase tag.
	 * @param array<string, mixed> $raw  Declared attribute => raw value.
	 * @param WP_Post              $post The post.
	 * @param UrlNormalizer        $urls URL rules.
	 *
	 * @return void
	 */
	private function add( string $tag, array $raw, WP_Post $post, UrlNormalizer $urls ): void {
		$attributes = $this->schema[ $tag ];
		$element    = ElementAttributes::build( $tag, $attributes, $raw, $urls );

		/**
		 * Filters one element before it is indexed.
		 *
		 * Return null to leave the element out. The result is held to the
		 * tag's declared attributes and types; anything else is dropped. Only
		 * the schema is fingerprinted, so a change to this logic needs a
		 * manual reindex.
		 *
		 * @since 0.4.0
		 *
		 * @param array<string, mixed>|null $element The element, without its count.
		 * @param string                    $tag     Lowercase tag.
		 * @param array<string, mixed>      $raw     Declared attribute => raw value (string, true when valueless, null when absent).
		 * @param WP_Post                   $post    The post.
		 */
		$filtered = self::filter_result( apply_filters( 'wpe/ai/knowledgebase/element', $element, $tag, $raw, $post ), $element );
		if ( null !== $filtered ) {
			$this->tally( ElementAttributes::sanitize( $filtered, $tag, $attributes ) );
		}
	}

	/**
	 * Read a `wpe/ai/knowledgebase/element` callback's result, which may be
	 * anything: null drops the element, an array replaces it, and anything
	 * else is reported and the element kept.
	 *
	 * @param mixed                $result  The filter's result; untyped because callbacks are site code.
	 * @param array<string, mixed> $element The element before the filter.
	 *
	 * @return array<mixed, mixed>|null Element, or null to drop it.
	 */
	private static function filter_result( $result, array $element ): ?array {
		if ( null === $result || is_array( $result ) ) {
			return $result;
		}

		_doing_it_wrong( 'wpe/ai/knowledgebase/element', esc_html__( 'The filter must return an element array or null.', 'wpe-kb-sync' ), '0.4.0' );

		return $element;
	}

	/**
	 * Count an element: a repeat adds to its count; a new one is kept while
	 * the cap and byte budget allow.
	 *
	 * @param array<string, mixed> $element Element.
	 *
	 * @return void
	 */
	private function tally( array $element ): void {
		$key = (string) wp_json_encode( self::canonical( $element ) );
		if ( isset( $this->elements[ $key ] ) ) {
			++$this->elements[ $key ]['count'];

			return;
		}

		// The encoded element plus room for its count.
		$size = strlen( $key ) + strlen( ',"count":1000000' );
		if ( count( $this->elements ) >= $this->max || $this->bytes + $size > ElementSchema::BYTE_BUDGET ) {
			$this->truncated = true;

			return;
		}

		$this->bytes           += $size;
		$element['count']       = 1;
		$element['_key']        = $key;
		$this->elements[ $key ] = $element;
	}

	/**
	 * The element with object keys sorted, so equal elements encode the same.
	 *
	 * @param array<string, mixed> $element Element.
	 *
	 * @return array<string, mixed>
	 */
	private static function canonical( array $element ): array {
		ksort( $element, SORT_STRING );
		if ( isset( $element['ext'] ) && is_array( $element['ext'] ) ) {
			ksort( $element['ext'], SORT_STRING );
			foreach ( $element['ext'] as $group => $values ) {
				ksort( $values, SORT_STRING );
				$element['ext'][ $group ] = $values;
			}
		}

		return $element;
	}
}
