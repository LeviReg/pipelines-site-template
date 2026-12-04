<?php
/**
 * Normalizes element URLs the way the gateway compares them.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the URL rules shared with the gateway (its elementurl.go), which
 * normalizes filter values the same way so an exact match hits:
 *
 * - A relative URL resolves against the post's permalink; a protocol-relative
 *   one gets https.
 * - The scheme and host are lowercased (ASCII letters only); user info is
 *   dropped; the port and path are kept as written, not re-encoded.
 * - The fragment is removed, and so is the query string, except for the
 *   parameters WordPress addresses content by (p, page_id, attachment_id,
 *   cat, tag, author), kept as written and sorted by name, so a link on a
 *   plain-permalink site still names its page; has_query records that a
 *   query string was there.
 * - Whitespace is trimmed from both ends, and again from the end once the
 *   query string and fragment are cut.
 * - domain is the lowercased host without its port. A URL is internal when its
 *   host equals the host of home_url() or site_url(), ignoring case and one
 *   leading "www.".
 * - A non-http scheme (mailto:, tel:, javascript:, data:) keeps only the
 *   scheme. A URL over 2048 bytes keeps everything but the URL itself.
 *
 * Plain string operations, never a URL parser's re-encoding, so the stored
 * path has the bytes the post's HTML had.
 *
 * @since 0.4.0
 */
final class UrlNormalizer {

	/**
	 * Longest URL kept, in bytes.
	 *
	 * @var int
	 */
	const MAX_URL_BYTES = 2048;

	/**
	 * Query parameters a plain-permalink WordPress site addresses posts,
	 * pages, attachments, terms and authors by, kept in stored URLs.
	 *
	 * @var string[]
	 */
	const CONTENT_PARAMS = array( 'attachment_id', 'author', 'cat', 'p', 'page_id', 'tag' );

	/**
	 * Whitespace trimmed from a URL.
	 *
	 * @var string
	 */
	const SPACE = " \t\n\r\f";

	/**
	 * The page relative URLs resolve against.
	 *
	 * @var string
	 */
	private $base;

	/**
	 * The site's hosts, lowercased and without a leading "www.".
	 *
	 * @var string[]
	 */
	private $site_hosts;

	/**
	 * Constructor.
	 *
	 * @param string   $base       The post's permalink.
	 * @param string[] $site_hosts Hosts that count as the site (home_url, site_url).
	 */
	public function __construct( string $base, array $site_hosts ) {
		$this->base       = trim( $base, self::SPACE );
		$this->site_hosts = array();
		foreach ( $site_hosts as $host ) {
			$host = self::without_www( self::ascii_lower( trim( (string) $host, self::SPACE ) ) );
			if ( '' !== $host ) {
				$this->site_hosts[] = $host;
			}
		}
	}

	/**
	 * A normalizer for one post.
	 *
	 * @param string $permalink The post's permalink.
	 *
	 * @return self
	 */
	public static function for_permalink( string $permalink ): self {
		return new self(
			$permalink,
			array(
				(string) wp_parse_url( (string) home_url(), PHP_URL_HOST ),
				(string) wp_parse_url( (string) site_url(), PHP_URL_HOST ),
			)
		);
	}

	/**
	 * Normalize a raw attribute value.
	 *
	 * @param string $raw The decoded attribute value.
	 *
	 * @return array{url?: string, domain?: string, scheme?: string, internal?: bool, has_query?: bool}|null
	 *         The parts, or null for an empty value.
	 */
	public function normalize( string $raw ): ?array {
		$value = trim( $raw, self::SPACE );
		if ( '' === $value ) {
			return null;
		}

		if ( 0 === strpos( $value, '//' ) ) {
			$value = 'https:' . $value;
		} elseif ( preg_match( '/^([A-Za-z][A-Za-z0-9+.-]*):/', $value, $match ) ) {
			$scheme = self::ascii_lower( $match[1] );
			if ( ( 'http' !== $scheme && 'https' !== $scheme ) || false === strpos( $value, '://' ) ) {
				return array( 'scheme' => $scheme );
			}
		} else {
			$value = $this->resolve( $value );
		}

		return $this->absolute( $value );
	}

	/**
	 * Normalize an absolute http(s) URL.
	 *
	 * @param string $value Absolute URL.
	 *
	 * @return array{url?: string, domain?: string, scheme: string, internal?: bool, has_query?: bool}
	 */
	private function absolute( string $value ): array {
		$parts  = explode( '://', $value, 2 );
		$scheme = self::ascii_lower( $parts[0] );
		$rest   = $parts[1] ?? '';

		$authority_end = strcspn( $rest, '/?#' );
		$authority     = rtrim( self::ascii_lower( substr( $rest, 0, $authority_end ) ), self::SPACE );
		$at            = strrpos( $authority, '@' );
		if ( false !== $at ) {
			$authority = substr( $authority, $at + 1 );
		}

		list( $path, $query, $has_query ) = self::split_query( substr( $rest, $authority_end ) );
		$host                             = self::host_without_port( $authority );
		if ( '' === $host ) {
			return array( 'scheme' => $scheme );
		}

		$out = array(
			'domain'    => $host,
			'scheme'    => $scheme,
			'internal'  => in_array( self::without_www( $host ), $this->site_hosts, true ),
			'has_query' => $has_query,
		);

		$kept = self::content_params( $query );
		$url  = rtrim( $scheme . '://' . $authority . $path . ( '' === $kept ? '' : '?' . $kept ), self::SPACE );
		if ( strlen( $url ) <= self::MAX_URL_BYTES ) {
			$out['url'] = $url;
		}

		return $out;
	}

	/**
	 * Resolve a relative reference against the permalink (RFC 3986 §5.2).
	 *
	 * @param string $reference Relative reference.
	 *
	 * @return string Absolute URL, or the reference when there is no base.
	 */
	private function resolve( string $reference ): string {
		$base = $this->base;
		if ( ! preg_match( '#^[A-Za-z][A-Za-z0-9+.-]*://[^/?\#]*#', $base, $origin ) ) {
			return $reference;
		}

		$origin    = $origin[0];
		$base_rest = substr( $base, strlen( $origin ) );
		$base_path = substr( $base_rest, 0, strcspn( $base_rest, '?#' ) );

		if ( '#' === $reference[0] ) {
			return $origin . substr( $base_rest, 0, strcspn( $base_rest, '#' ) ) . $reference;
		}
		if ( '?' === $reference[0] ) {
			return $origin . $base_path . $reference;
		}

		$cut        = strcspn( $reference, '?#' );
		$path       = substr( $reference, 0, $cut );
		$suffix     = substr( $reference, $cut );
		$slash      = strrpos( $base_path, '/' );
		$directory  = false === $slash ? '' : substr( $base_path, 0, $slash );
		$path       = ( '' !== $path && '/' === $path[0] ) ? $path : $directory . '/' . $path;
		$normalized = self::remove_dot_segments( $path );

		return $origin . $normalized . $suffix;
	}

	/**
	 * Remove "." and ".." segments from a path (RFC 3986 §5.2.4).
	 *
	 * @param string $path Absolute path.
	 *
	 * @return string Path without dot segments.
	 */
	private static function remove_dot_segments( string $path ): string {
		$output = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '..' === $segment ) {
				if ( count( $output ) > 1 ) {
					array_pop( $output );
				}
			} elseif ( '.' !== $segment ) {
				$output[] = $segment;
			}
		}

		$last = substr( $path, (int) strrpos( $path, '/' ) + 1 );
		if ( '.' === $last || '..' === $last ) {
			$output[] = '';
		}

		$joined = implode( '/', $output );

		return '/' === ( $joined[0] ?? '' ) ? $joined : '/' . $joined;
	}

	/**
	 * Cut the fragment from what follows a URL's authority and split the rest
	 * into path and query.
	 *
	 * @param string $rest Path, query and fragment.
	 *
	 * @return array{string, string, bool} The path, the query, and whether a query string came before any fragment.
	 */
	private static function split_query( string $rest ): array {
		$hash = strpos( $rest, '#' );
		if ( false !== $hash ) {
			$rest = substr( $rest, 0, $hash );
		}

		$mark = strpos( $rest, '?' );
		if ( false === $mark ) {
			return array( $rest, '', false );
		}

		return array( substr( $rest, 0, $mark ), substr( $rest, $mark + 1 ), true );
	}

	/**
	 * Keep the query parameters WordPress addresses content by, as written and
	 * stably sorted by name, so a plain-permalink link (?page_id=330) still
	 * names its page. Everything else, such as tracking parameters, is dropped.
	 *
	 * @param string $query Query string without its "?".
	 *
	 * @return string Kept parameters joined with "&", or ''.
	 */
	private static function content_params( string $query ): string {
		if ( '' === $query ) {
			return '';
		}

		$kept = array();
		foreach ( explode( '&', $query ) as $position => $param ) {
			$name = explode( '=', $param, 2 )[0];
			if ( in_array( $name, self::CONTENT_PARAMS, true ) ) {
				$kept[] = array( $name, $position, $param );
			}
		}

		// Sorted by name, then position: a stable sort, as PHP 7.4's usort is not.
		usort(
			$kept,
			static function ( array $a, array $b ): int {
				$by_name = strcmp( $a[0], $b[0] );

				return 0 !== $by_name ? $by_name : $a[1] <=> $b[1];
			}
		);

		return implode( '&', array_column( $kept, 2 ) );
	}

	/**
	 * Drop a trailing :port, leaving a bracketed IPv6 literal whole.
	 *
	 * @param string $authority Host and optional port.
	 *
	 * @return string Host.
	 */
	private static function host_without_port( string $authority ): string {
		$colon = strrpos( $authority, ':' );
		if ( false === $colon || ']' === substr( $authority, -1 ) ) {
			return $authority;
		}

		return substr( $authority, 0, $colon );
	}

	/**
	 * Drop one leading "www.".
	 *
	 * @param string $host Lowercased host.
	 *
	 * @return string Host.
	 */
	private static function without_www( string $host ): string {
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Lowercase A-Z only, whatever the locale, as the gateway does.
	 *
	 * @param string $value Text.
	 *
	 * @return string Lowercased text.
	 */
	public static function ascii_lower( string $value ): string {
		return strtr( $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
	}
}
