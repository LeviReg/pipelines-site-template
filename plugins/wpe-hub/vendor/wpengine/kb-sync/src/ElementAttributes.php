<?php
/**
 * Builds and checks one element's attributes.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an element's raw attribute values into the stored shape, and holds an
 * element (including one a `wpe/ai/knowledgebase/element` callback returned) to
 * the gateway's limits and the tag's declared schema, so one bad value can
 * never fail the bulk request it travels in.
 *
 * @since 0.4.0
 */
final class ElementAttributes {

	/**
	 * Longest alt text kept, in characters: under the index's 1024-character
	 * limit, so a long alt is cut rather than unindexed and read as missing.
	 *
	 * @var int
	 */
	const MAX_ALT_CHARS = 512;

	/**
	 * Longest keyword value kept, in bytes.
	 *
	 * @var int
	 */
	const MAX_KEYWORD_BYTES = 1024;

	/**
	 * Most values in a list (rel tokens, keyword lists).
	 *
	 * @var int
	 */
	const MAX_VALUES = 16;

	/**
	 * Longest rel token or target, in bytes.
	 *
	 * @var int
	 */
	const MAX_TOKEN_BYTES = 64;

	/**
	 * Longest domain, in bytes.
	 *
	 * @var int
	 */
	const MAX_DOMAIN_BYTES = 253;

	/**
	 * Largest magnitude of a long value, 2^53.
	 *
	 * @var int
	 */
	const MAX_LONG = 9007199254740992;

	/**
	 * The stored group of each extension type.
	 *
	 * @var array<string, string>
	 */
	const GROUPS = array(
		'url'     => 'url',
		'keyword' => 'keyword',
		'enum'    => 'keyword',
		'tokens'  => 'keyword',
		'boolean' => 'boolean',
		'long'    => 'long',
	);

	/**
	 * Build an element from its raw attribute values.
	 *
	 * @param string                $tag        Lowercase tag.
	 * @param array<string, string> $attributes The tag's declared attribute => type.
	 * @param array<string, mixed>  $raw        Declared attribute => raw value (string, true when valueless, null when absent).
	 * @param UrlNormalizer         $urls       URL rules for the post.
	 *
	 * @return array<string, mixed> Element without its count.
	 */
	public static function build( string $tag, array $attributes, array $raw, UrlNormalizer $urls ): array {
		$element = array( 'tag' => $tag );

		foreach ( $attributes as $name => $type ) {
			$value = $raw[ $name ] ?? null;
			if ( isset( ElementSchema::WELL_KNOWN[ $name ] ) ) {
				$element = self::with_well_known( $element, $name, $value, $urls );
			} else {
				$element = self::with_extension( $element, $name, $type, $value, $urls );
			}
		}

		return $element;
	}

	/**
	 * Add a well-known attribute.
	 *
	 * @param array<string, mixed> $element Element so far.
	 * @param string               $name    Attribute.
	 * @param mixed                $value   Raw value.
	 * @param UrlNormalizer        $urls    URL rules.
	 *
	 * @return array<string, mixed> Element.
	 */
	private static function with_well_known( array $element, string $name, $value, UrlNormalizer $urls ): array {
		if ( 'alt' === $name && null !== $value ) {
			// Within both the index's character limit and the gateway's byte limit.
			$element['alt'] = true === $value ? '' : self::cut_bytes( self::cut_chars( self::utf8( (string) $value ), self::MAX_ALT_CHARS ), self::MAX_KEYWORD_BYTES );

			return $element;
		}
		if ( ! is_string( $value ) ) {
			return $element;
		}

		switch ( $name ) {
			case 'href':
			case 'src':
				$parts = $urls->normalize( $value );
				if ( null === $parts || isset( $element['scheme'] ) ) {
					return $element;
				}
				if ( isset( $parts['url'] ) ) {
					$element[ $name ] = $parts['url'];
					unset( $parts['url'] );
				}

				return array_merge( $element, $parts );
			case 'target':
				$target = UrlNormalizer::ascii_lower( trim( $value ) );
				if ( '' !== $target ) {
					$element['target'] = $target;
				}

				return $element;
			default:
				$tokens = self::tokens( $value );
				if ( array() !== $tokens ) {
					$element['rel'] = $tokens;
				}

				return $element;
		}
	}

	/**
	 * Add an extension attribute under its type's group.
	 *
	 * @param array<string, mixed> $element Element so far.
	 * @param string               $name    Attribute.
	 * @param string               $type    Declared type.
	 * @param mixed                $value   Raw value.
	 * @param UrlNormalizer        $urls    URL rules.
	 *
	 * @return array<string, mixed> Element.
	 */
	private static function with_extension( array $element, string $name, string $type, $value, UrlNormalizer $urls ): array {
		$stored = null;

		if ( 'boolean' === $type ) {
			$stored = null !== $value && false !== $value;
		} elseif ( true === $value ) {
			$stored = 'keyword' === $type ? '' : null;
		} elseif ( is_string( $value ) || is_int( $value ) ) {
			$stored = self::extension_value( $type, (string) $value, $urls );
		}

		if ( null !== $stored && array() !== $stored ) {
			$element['ext'][ self::GROUPS[ $type ] ][ $name ] = $stored;
		}

		return $element;
	}

	/**
	 * Convert a text extension value.
	 *
	 * @param string        $type  Declared type.
	 * @param string        $value Raw text.
	 * @param UrlNormalizer $urls  URL rules.
	 *
	 * @return string|string[]|int|null Stored value, or null to leave it out.
	 */
	private static function extension_value( string $type, string $value, UrlNormalizer $urls ) {
		switch ( $type ) {
			case 'url':
				$parts = $urls->normalize( $value );

				return $parts['url'] ?? null;
			case 'enum':
				$value = UrlNormalizer::ascii_lower( trim( $value ) );

				return '' === $value ? null : self::cut_bytes( self::utf8( $value ), self::MAX_KEYWORD_BYTES );
			case 'tokens':
				return self::tokens( $value );
			case 'long':
				return self::long( trim( $value ) );
			default:
				return self::cut_bytes( self::utf8( $value ), self::MAX_KEYWORD_BYTES );
		}
	}

	/**
	 * Hold an element to the tag's schema and the gateway's limits, dropping
	 * any field that does not fit. The tag is fixed by the caller.
	 *
	 * @param mixed                 $element    Candidate element.
	 * @param string                $tag        Lowercase tag.
	 * @param array<string, string> $attributes The tag's declared attribute => type.
	 *
	 * @return array<string, mixed> Element.
	 */
	public static function sanitize( $element, string $tag, array $attributes ): array {
		$element = is_array( $element ) ? $element : array();
		$clean   = array( 'tag' => $tag );
		$primary = isset( $attributes['href'] ) || isset( $attributes['src'] );

		foreach ( array( 'href', 'src' ) as $name ) {
			if ( isset( $attributes[ $name ] ) && self::is_text( $element[ $name ] ?? null, UrlNormalizer::MAX_URL_BYTES ) ) {
				$clean[ $name ] = $element[ $name ];
			}
		}
		if ( $primary ) {
			$clean += self::sanitize_derived( $element );
		}
		$clean += self::sanitize_text_fields( $element, $attributes );

		$ext = self::sanitize_ext( is_array( $element['ext'] ?? null ) ? $element['ext'] : array(), $attributes );
		if ( array() !== $ext ) {
			$clean['ext'] = $ext;
		}

		return $clean;
	}

	/**
	 * Keep the declared, well-formed target, rel and alt.
	 *
	 * @param array<string, mixed>  $element    Candidate element.
	 * @param array<string, string> $attributes The tag's declared attribute => type.
	 *
	 * @return array<string, mixed> Fields.
	 */
	private static function sanitize_text_fields( array $element, array $attributes ): array {
		$fields = array();
		if ( isset( $attributes['target'] ) && self::is_text( $element['target'] ?? null, self::MAX_TOKEN_BYTES ) && '' !== $element['target'] ) {
			$fields['target'] = $element['target'];
		}
		if ( isset( $attributes['rel'] ) && is_array( $element['rel'] ?? null ) ) {
			$rel = self::text_list( $element['rel'], self::MAX_TOKEN_BYTES );
			if ( array() !== $rel ) {
				$fields['rel'] = $rel;
			}
		}
		if ( isset( $attributes['alt'] ) && self::is_text( $element['alt'] ?? null, self::MAX_KEYWORD_BYTES ) ) {
			$fields['alt'] = $element['alt'];
		}

		return $fields;
	}

	/**
	 * Keep the well-formed fields derived from a primary URL.
	 *
	 * @param array<string, mixed> $element Candidate element.
	 *
	 * @return array<string, mixed> Derived fields.
	 */
	private static function sanitize_derived( array $element ): array {
		$derived = array();
		if ( self::is_text( $element['domain'] ?? null, self::MAX_DOMAIN_BYTES ) && '' !== $element['domain'] ) {
			$derived['domain'] = $element['domain'];
		}
		if ( is_string( $element['scheme'] ?? null ) && preg_match( '/^[a-z][a-z0-9+.-]{0,31}$/', $element['scheme'] ) ) {
			$derived['scheme'] = $element['scheme'];
		}
		foreach ( array( 'internal', 'has_query' ) as $flag ) {
			if ( is_bool( $element[ $flag ] ?? null ) ) {
				$derived[ $flag ] = $element[ $flag ];
			}
		}

		return $derived;
	}

	/**
	 * Keep declared extension values of the declared type.
	 *
	 * @param array<mixed, mixed>   $ext        Candidate ext groups.
	 * @param array<string, string> $attributes The tag's declared attribute => type.
	 *
	 * @return array<string, array<string, mixed>> Ext groups.
	 */
	private static function sanitize_ext( array $ext, array $attributes ): array {
		$clean = array();

		foreach ( $attributes as $name => $type ) {
			if ( isset( ElementSchema::WELL_KNOWN[ $name ] ) ) {
				continue;
			}
			$group = self::GROUPS[ $type ];
			$value = is_array( $ext[ $group ] ?? null ) ? ( $ext[ $group ][ $name ] ?? null ) : null;
			$value = self::sanitize_ext_value( $group, $value );
			if ( null !== $value ) {
				$clean[ $group ][ $name ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * Keep one extension value when it has its group's type.
	 *
	 * @param string $group Stored group.
	 * @param mixed  $value Candidate value.
	 *
	 * @return string|string[]|bool|int|null Value, or null to drop it.
	 */
	private static function sanitize_ext_value( string $group, $value ) {
		switch ( $group ) {
			case 'boolean':
				return is_bool( $value ) ? $value : null;
			case 'long':
				return is_int( $value ) && abs( $value ) <= self::MAX_LONG ? $value : null;
			case 'url':
				return self::is_text( $value, UrlNormalizer::MAX_URL_BYTES ) ? $value : null;
			default:
				if ( is_array( $value ) ) {
					$list = self::text_list( $value, self::MAX_KEYWORD_BYTES );

					return array() === $list ? null : $list;
				}

				return self::is_text( $value, self::MAX_KEYWORD_BYTES ) ? $value : null;
		}
	}

	/**
	 * Split a token list: lowercase, unique, sorted, bounded.
	 *
	 * @param string $value Space-separated tokens.
	 *
	 * @return string[] Tokens.
	 */
	private static function tokens( string $value ): array {
		$tokens = preg_split( '/[ \t\n\r\f]+/', UrlNormalizer::ascii_lower( self::utf8( $value ) ), -1, PREG_SPLIT_NO_EMPTY );
		$tokens = array_values( array_unique( false === $tokens ? array() : $tokens ) );
		sort( $tokens, SORT_STRING );

		return self::text_list( $tokens, self::MAX_TOKEN_BYTES );
	}

	/**
	 * Keep the nonempty strings of a list, up to the list bounds.
	 *
	 * @param array<mixed, mixed> $values    Candidate values.
	 * @param int                 $max_bytes Longest value kept.
	 *
	 * @return string[] Values.
	 */
	private static function text_list( array $values, int $max_bytes ): array {
		$kept = array();
		foreach ( $values as $value ) {
			if ( count( $kept ) < self::MAX_VALUES && self::is_text( $value, $max_bytes ) && '' !== $value ) {
				$kept[] = $value;
			}
		}

		return $kept;
	}

	/**
	 * Whether a value is valid UTF-8 text of at most max_bytes.
	 *
	 * @param mixed $value     Candidate.
	 * @param int   $max_bytes Longest allowed.
	 *
	 * @return bool
	 */
	private static function is_text( $value, int $max_bytes ): bool {
		return is_string( $value ) && strlen( $value ) <= $max_bytes && 1 === preg_match( '//u', $value );
	}

	/**
	 * A whole number within ±2^53 from its decimal text, or null.
	 *
	 * @param string $value Decimal text.
	 *
	 * @return int|null
	 */
	private static function long( string $value ): ?int {
		if ( ! preg_match( '/^-?\d{1,16}$/', $value ) ) {
			return null;
		}

		$number = (int) $value;

		return abs( $number ) <= self::MAX_LONG ? $number : null;
	}

	/**
	 * Drop invalid UTF-8, so the document always encodes.
	 *
	 * @param string $value Text.
	 *
	 * @return string Valid UTF-8.
	 */
	private static function utf8( string $value ): string {
		return 1 === preg_match( '//u', $value ) ? $value : (string) wp_check_invalid_utf8( $value, true );
	}

	/**
	 * Cut text to at most max characters.
	 *
	 * @param string $value Valid UTF-8.
	 * @param int    $max   Characters.
	 *
	 * @return string
	 */
	private static function cut_chars( string $value, int $max ): string {
		return preg_match( '/^.{0,' . $max . '}/us', $value, $match ) ? $match[0] : '';
	}

	/**
	 * Cut text to at most max bytes, at a character boundary.
	 *
	 * @param string $value Valid UTF-8.
	 * @param int    $max   Bytes.
	 *
	 * @return string
	 */
	private static function cut_bytes( string $value, int $max ): string {
		if ( strlen( $value ) <= $max ) {
			return $value;
		}

		$cut = substr( $value, 0, $max );
		while ( '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
			$cut = substr( $cut, 0, -1 );
		}

		return $cut;
	}
}
