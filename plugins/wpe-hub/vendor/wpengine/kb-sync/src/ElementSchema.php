<?php
/**
 * The element tags and attributes a site indexes.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the effective element schema: the defaults below, changed by the
 * `wpe/ai/knowledgebase/elements` filter, validated and capped. Its fingerprint
 * joins the extractor version in {@see ElementSchema::signature()}, so a
 * change to the schema or the limits asks the site to reindex.
 *
 * Attribute types are a closed set. `url`, `keyword`, `enum` and `tokens`
 * values are text (`url` is normalized, `enum` lowercased, `tokens` split into
 * a lowercase sorted list); `boolean` is whether the attribute is present;
 * `long` is a whole number. Well-known names have fixed types, and the derived
 * names describe a tag's href or src, so neither may be redeclared.
 *
 * @since 0.4.0
 */
final class ElementSchema {

	/**
	 * The attribute types a schema may declare.
	 *
	 * @var string[]
	 */
	const TYPES = array( 'url', 'keyword', 'enum', 'tokens', 'boolean', 'long' );

	/**
	 * Well-known attributes and their fixed types.
	 *
	 * @var array<string, string>
	 */
	const WELL_KNOWN = array(
		'href'   => 'url',
		'src'    => 'url',
		'target' => 'enum',
		'rel'    => 'tokens',
		'alt'    => 'keyword',
	);

	/**
	 * Names derived from a tag's primary URL, or used by the element itself,
	 * which a schema may not declare.
	 *
	 * @var string[]
	 */
	const RESERVED = array( 'tag', 'count', 'ext', 'domain', 'scheme', 'internal', 'has_query' );

	/**
	 * The default schema. `embed` is synthetic: it comes from core/embed
	 * blocks (url, provider, and the video ID for YouTube and Vimeo, since the
	 * stored URL drops the query string that holds it), not from an HTML tag.
	 *
	 * @var array<string, array<string, string>>
	 */
	const DEFAULTS = array(
		'a'      => array(
			'href'   => 'url',
			'rel'    => 'tokens',
			'target' => 'enum',
		),
		'audio'  => array( 'src' => 'url' ),
		'embed'  => array(
			'media_id' => 'keyword',
			'provider' => 'keyword',
			'src'      => 'url',
		),
		'iframe' => array( 'src' => 'url' ),
		'img'    => array(
			'alt' => 'keyword',
			'src' => 'url',
		),
		'video'  => array( 'src' => 'url' ),
	);

	/**
	 * Most tags a schema may hold.
	 *
	 * @var int
	 */
	const MAX_TAGS = 16;

	/**
	 * Most extension (name, type) pairs a schema may hold across its tags.
	 *
	 * @var int
	 */
	const MAX_EXTENSIONS = 32;

	/**
	 * Most extension attributes one tag may hold: the gateway rejects an
	 * element with more, and with it the whole document.
	 *
	 * @var int
	 */
	const MAX_EXTENSIONS_PER_TAG = 16;

	/**
	 * Default and largest number of distinct elements kept per post.
	 *
	 * @var int
	 */
	const DEFAULT_MAX_ELEMENTS = 500;

	/**
	 * Largest per-post element cap the filter may set; the gateway's limit.
	 *
	 * @var int
	 */
	const MAX_ELEMENTS = 1000;

	/**
	 * Encoded bytes of elements kept per post; half the gateway's 256 KiB.
	 *
	 * @var int
	 */
	const BYTE_BUDGET = 131072;

	/**
	 * Tag names a schema may use.
	 *
	 * @var string
	 */
	const TAG_PATTERN = '/^[a-z][a-z0-9-]{0,31}$/';

	/**
	 * Attribute names a schema may use.
	 *
	 * @var string
	 */
	const NAME_PATTERN = '/^[a-z][a-z0-9_-]{0,63}$/';

	/**
	 * Hex characters of the schema fingerprint in the signature.
	 *
	 * @var int
	 */
	const FINGERPRINT_LENGTH = 12;

	/**
	 * Memoised effective schema, once init has run.
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private static $schema = null;

	/**
	 * Memoised signature, kept only once the schema itself is memoised.
	 *
	 * @var string|null
	 */
	private static $signature = null;

	/**
	 * The effective schema, sorted by tag and attribute.
	 *
	 * Filters are only applied once `init` has started, and the result is
	 * memoised only once `init` has finished, so a callback registered on
	 * `init` is always seen; before that the defaults are returned and
	 * nothing is memoised.
	 *
	 * @return array<string, array<string, string>> Tag => attribute => type.
	 */
	public static function current(): array {
		if ( null !== self::$schema ) {
			return self::$schema;
		}

		if ( ! did_action( 'init' ) ) {
			return self::validate( self::DEFAULTS );
		}

		/**
		 * Filters the element tags and attributes the knowledge base indexes.
		 *
		 * Keys are lowercase tag names; values map attribute names to a type:
		 * url, keyword, enum, tokens, boolean or long. Register the callback
		 * on `init`. Changing the schema asks the site to reindex.
		 *
		 * @since 0.4.0
		 *
		 * @param array<string, array<string, string>> $schema The default schema.
		 */
		$schema = self::validate( self::filter_result( apply_filters( 'wpe/ai/knowledgebase/elements', self::DEFAULTS ) ) );

		// A read while init runs may come before a later init callback adds
		// its filter, so only a read after init is kept.
		if ( ! doing_action( 'init' ) ) {
			self::$schema = $schema;
		}

		return $schema;
	}

	/**
	 * The most distinct elements kept per post.
	 *
	 * @return int Between 1 and {@see ElementSchema::MAX_ELEMENTS}.
	 */
	public static function max_elements(): int {
		/**
		 * Filters how many distinct elements are kept per post.
		 *
		 * Clamped to 1–1000. Changing it asks the site to reindex.
		 *
		 * @since 0.4.0
		 *
		 * @param int $max Default 500.
		 */
		return self::clamp_max( apply_filters( 'wpe/ai/knowledgebase/max_elements', self::DEFAULT_MAX_ELEMENTS ) );
	}

	/**
	 * Read a `wpe/ai/knowledgebase/elements` callback's result: an array, or the
	 * defaults with a report.
	 *
	 * @param mixed $result The filter's result; untyped because callbacks are site code.
	 *
	 * @return array<mixed, mixed> Candidate schema.
	 */
	private static function filter_result( $result ): array {
		if ( is_array( $result ) ) {
			return $result;
		}

		_doing_it_wrong( 'wpe/ai/knowledgebase/elements', esc_html__( 'The filter must return an array of tag => attribute => type.', 'wpe-kb-sync' ), '0.4.0' );

		return self::DEFAULTS;
	}

	/**
	 * Clamp a `wpe/ai/knowledgebase/max_elements` result to 1–MAX_ELEMENTS.
	 *
	 * @param mixed $max The filter's result; untyped because callbacks are site code.
	 *
	 * @return int Cap.
	 */
	private static function clamp_max( $max ): int {
		return max( 1, min( self::MAX_ELEMENTS, is_numeric( $max ) ? (int) $max : self::DEFAULT_MAX_ELEMENTS ) );
	}

	/**
	 * The extractor signature: the extractor version plus a fingerprint of the
	 * effective schema and limits, e.g. "6+3f1a9c0b2d4e".
	 *
	 * @return string Signature.
	 */
	public static function signature(): string {
		if ( null !== self::$signature ) {
			return self::$signature;
		}

		$fingerprint = (string) wp_json_encode( array( self::current(), self::max_elements(), self::BYTE_BUDGET ) );
		$signature   = DocumentBuilder::EXTRACTOR_VERSION . '+' . substr( hash( 'sha256', $fingerprint ), 0, self::FINGERPRINT_LENGTH );

		// Kept on the same terms as the schema: only once init has finished.
		if ( null !== self::$schema ) {
			self::$signature = $signature;
		}

		return $signature;
	}

	/**
	 * The extractor version part of a signature.
	 *
	 * @param string $signature A signature, or a bare version from before signatures.
	 *
	 * @return string Version.
	 */
	public static function version_of( string $signature ): string {
		return explode( '+', $signature, 2 )[0];
	}

	/**
	 * Forget the memoised schema, so the next call re-applies the filter.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$schema    = null;
		self::$signature = null;
	}

	/**
	 * Keep a schema's well-formed declarations, within the caps, sorted.
	 *
	 * @param array<mixed, mixed> $schema Candidate schema.
	 *
	 * @return array<string, array<string, string>> Valid schema.
	 */
	private static function validate( array $schema ): array {
		$valid      = array();
		$extensions = 0;

		ksort( $schema, SORT_STRING );
		foreach ( $schema as $tag => $attributes ) {
			if ( count( $valid ) >= self::MAX_TAGS ) {
				self::doing_it_wrong( 'At most 16 element tags are indexed; the rest are ignored.' );
				break;
			}
			if ( ! is_string( $tag ) || ! preg_match( self::TAG_PATTERN, $tag ) || ! is_array( $attributes ) ) {
				self::doing_it_wrong( 'Element tags must be lowercase tag names mapped to an array of attributes.' );
				continue;
			}
			$valid[ $tag ] = self::validate_attributes( $attributes, $extensions );
		}

		return $valid;
	}

	/**
	 * Keep one tag's well-formed attribute declarations.
	 *
	 * @param array<mixed, mixed> $attributes Candidate attribute => type map.
	 * @param int                 $extensions Extension pairs kept so far, across tags.
	 *
	 * @return array<string, string> Valid attributes, sorted.
	 */
	private static function validate_attributes( array $attributes, int &$extensions ): array {
		$valid = array();
		$own   = 0;

		ksort( $attributes, SORT_STRING );
		foreach ( $attributes as $name => $type ) {
			if ( ! is_string( $name ) || ! preg_match( self::NAME_PATTERN, $name ) || ! in_array( $type, self::TYPES, true ) ) {
				self::doing_it_wrong( 'Element attributes must be lowercase names mapped to url, keyword, enum, tokens, boolean or long.' );
				continue;
			}
			if ( in_array( $name, self::RESERVED, true ) ) {
				self::doing_it_wrong( 'Element attribute names tag, count, ext, domain, scheme, internal and has_query are reserved.' );
				continue;
			}
			if ( isset( self::WELL_KNOWN[ $name ] ) ) {
				if ( self::WELL_KNOWN[ $name ] !== $type ) {
					self::doing_it_wrong( 'Well-known element attributes href, src, target, rel and alt keep their types.' );
					continue;
				}
			} elseif ( $own >= self::MAX_EXTENSIONS_PER_TAG ) {
				self::doing_it_wrong( 'At most 16 custom attributes are indexed per element tag; the rest are ignored.' );
				continue;
			} elseif ( $extensions >= self::MAX_EXTENSIONS ) {
				self::doing_it_wrong( 'At most 32 custom element attributes are indexed; the rest are ignored.' );
				continue;
			} else {
				++$extensions;
				++$own;
			}
			$valid[ $name ] = $type;
		}

		return $valid;
	}

	/**
	 * Report a schema problem to developers.
	 *
	 * @param string $message Untranslated developer message.
	 *
	 * @return void
	 */
	private static function doing_it_wrong( string $message ): void {
		_doing_it_wrong( 'wpe/ai/knowledgebase/elements', esc_html( $message ), '0.4.0' );
	}
}
