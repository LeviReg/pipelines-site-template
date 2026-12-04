<?php
/**
 * Allowed-origins collection for browser session tokens.
 *
 * A WordPress install can be served from more than one hostname — typically a
 * reverse proxy in front of the registered domain. WordPress still emits the
 * registered origin everywhere, so a browser token minted from the canonical
 * site URL alone is rejected by the gateway on any other host. This collector
 * lets a site declare the extra origins it is served under.
 *
 * @package WPE\AI\Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the `allowed_origins` list sent when minting a browser session token.
 *
 * Every entry is normalised to the gateway's canonical `scheme://host[:port]`
 * form so the stored allowlist compares equal to the browser's `Origin` header
 * — as long as the site declares an internationalised domain the way a browser
 * sends it, in punycode, since neither this nor the gateway applies IDNA.
 * Entries that cannot be normalised are dropped, never forwarded: the gateway
 * rejects an entire mint on the first invalid origin, so one typo in a site's
 * filter would otherwise take the chat down site-wide.
 *
 * @since 0.13.0
 */
class BrowserOrigins {

	/**
	 * Filter name a site hooks to declare additional origins it is served under.
	 *
	 * @since 0.13.0
	 * @var string
	 */
	public const FILTER_ADDITIONAL_ORIGINS = 'wpe/ai/chatbot/additional_origins';

	/**
	 * Maximum number of origins a browser session may carry.
	 *
	 * Mirrors `maxBrowserOrigins` in the gateway, which rejects the mint when
	 * the list is longer. Capping here turns an over-long list into a few
	 * dropped entries instead of a total mint failure.
	 *
	 * @since 0.13.0
	 * @var int
	 */
	public const MAX_ORIGINS = 20;

	/**
	 * Collects the origins a browser session token should be valid for.
	 *
	 * The canonical origin always comes first and is never dropped for the cap.
	 *
	 * The site URL may be a full URL rather than a bare origin — WordPress
	 * installed in a subdirectory stores `https://example.com/blog` in the
	 * `siteurl` option — so it is reduced to its origin before use. Declared
	 * origins get no such leniency: a path there means the site declared
	 * something other than an origin, and dropping it is the point.
	 *
	 * @since 0.13.0
	 * @param string $site_url Site URL or origin to derive the canonical origin from.
	 * @return string[] Normalised, deduplicated origins. Empty when the canonical origin is unusable.
	 */
	public static function collect( string $site_url ): array {
		$canonical = self::normalize( self::to_origin( $site_url ), '' );
		if ( null === $canonical ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic logging for a misconfigured site filter; the value logged is site-owner supplied configuration, not visitor data.
				error_log( sprintf( 'wpe-ai-chatbot: site URL "%s" could not be normalised to an origin', $site_url ) );
			}

			return array();
		}

		$origins = array( $canonical );

		/**
		 * Filters the additional origins a browser session token is valid for.
		 *
		 * Use this when one WordPress install is served from more than one
		 * hostname, for example behind a reverse proxy. Return origins in
		 * `scheme://host[:port]` form with no path, query or credentials.
		 *
		 * Entries that are not valid origins are dropped, and the total is
		 * capped at {@see BrowserOrigins::MAX_ORIGINS}. An origin using `http`
		 * is only accepted when the site itself is served over `http`.
		 *
		 * An internationalised domain must be declared in its punycode form
		 * (`https://xn--bcher-kva.example`), which is what the browser sends in
		 * the `Origin` header; a raw Unicode host is dropped.
		 *
		 * @since 0.13.0
		 * @param string[] $origins   Additional origins. Empty by default.
		 * @param string   $canonical Normalised origin derived from the site URL.
		 */
		/**
		 * Unvalidated filter return. The contract above is not a guarantee.
		 *
		 * @var mixed $declared
		 */
		$declared = apply_filters( 'wpe/ai/chatbot/additional_origins', array(), $canonical );

		if ( ! is_array( $declared ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic logging for a misconfigured site filter; the value logged is site-owner supplied configuration, not visitor data.
				error_log( sprintf( 'wpe-ai-chatbot: dropped declared origin "%s" (%s)', self::describe( $declared ), 'filter did not return an array' ) );
			}

			return $origins;
		}

		return self::include_declared_origins(
			$origins,
			$declared,
			(string) wp_parse_url( $canonical, PHP_URL_SCHEME )
		);
	}

	/**
	 * Adds declared origins that normalise and still fit under the cap.
	 *
	 * A repeat of an origin already collected costs no slot, so the cap is only
	 * consulted for one that would actually be added. A dropped entry is then
	 * reported for the reason it was dropped.
	 *
	 * @since 0.13.0
	 * @param string[] $origins          Origins already accepted. The canonical origin is first.
	 * @param array    $declared         Filter return, already known to be an array.
	 * @param string   $canonical_scheme Scheme of the canonical origin.
	 * @return string[]
	 */
	private static function include_declared_origins( array $origins, array $declared, string $canonical_scheme ): array {
		foreach ( $declared as $candidate ) {
			$origin = self::normalize( $candidate, $canonical_scheme );

			if ( is_string( $origin ) && in_array( $origin, $origins, true ) ) {
				continue;
			}

			if ( ! is_string( $origin ) || count( $origins ) >= self::MAX_ORIGINS ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					$reason = is_string( $origin )
						? 'more than ' . self::MAX_ORIGINS . ' origins declared'
						: 'not a valid origin';
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic logging for a misconfigured site filter; the value logged is site-owner supplied configuration, not visitor data.
					error_log( sprintf( 'wpe-ai-chatbot: dropped declared origin "%s" (%s)', self::describe( $candidate ), $reason ) );
				}
				continue;
			}

			$origins[] = $origin;
		}

		return $origins;
	}

	/**
	 * Normalises one candidate to the gateway's canonical origin form.
	 *
	 * Applies the same rules as the gateway's `NormalizeOrigin`: the candidate
	 * must be a bare origin ({@see BrowserOrigins::is_bare_origin()}) carrying
	 * an allowed scheme ({@see BrowserOrigins::allowed_scheme()}), and its host
	 * is lowercased, checked against {@see BrowserOrigins::is_usable_host()},
	 * and paired with its port only when that port is not the scheme's default.
	 *
	 * @since 0.13.0
	 * @since 0.19.0 Public normalization primitive for headless enrollment.
	 * @param mixed  $candidate        Candidate origin; anything but a string is rejected.
	 * @param string $canonical_scheme Scheme of the site's own origin, or '' when normalising that origin itself.
	 * @return string|null Normalised origin, or null when the candidate is not a usable origin.
	 */
	public static function normalize( $candidate, string $canonical_scheme ): ?string {
		if ( ! is_string( $candidate ) ) {
			return null;
		}

		$trimmed = trim( $candidate );
		if ( '' === $trimmed ) {
			return null;
		}

		// Checked before parsing, because the parser rewrites an interior
		// control character to an underscore rather than failing on it, which
		// would turn a typo into a plausible-looking host nothing ever matches.
		if ( 1 === preg_match( '/[\x00-\x1f\x7f]/', $trimmed ) ) {
			return null;
		}

		$parts = wp_parse_url( $trimmed );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return null;
		}

		if ( ! self::is_bare_origin( $parts, $trimmed ) ) {
			return null;
		}

		$scheme = self::allowed_scheme( $parts, $canonical_scheme );
		if ( null === $scheme ) {
			return null;
		}

		$host = strtolower( (string) $parts['host'] );
		if ( ! self::is_usable_host( $host ) ) {
			return null;
		}

		$origin = $scheme . '://' . $host;

		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( $port > 0 && ! self::is_default_port( $scheme, $port ) ) {
			$origin .= ':' . $port;
		}

		return $origin;
	}

	/**
	 * Reports whether a host is one the gateway will accept.
	 *
	 * PHP's parser is far more permissive about hosts than Go's `net/url`, which
	 * the gateway uses: a space, a percent sign, a backslash or any of `|{}^`
	 * all survive `wp_parse_url()` and all make `url.Parse` fail. That matters
	 * because the gateway validates the whole allow-list and rejects the mint on
	 * the first unusable entry, taking the site's own origin down with it — so a
	 * host this side lets through can cost the site every hostname at once,
	 * while a host dropped here costs only the entry that was wrong. Anything
	 * outside the letter-digit-hyphen form a browser can actually send in an
	 * `Origin` header is therefore refused.
	 *
	 * Underscores and a trailing dot are kept: neither is a legal hostname under
	 * RFC 1123, both are legal DNS labels, and Go accepts them. Raw Unicode is
	 * not, which is the one case this refuses that the gateway would allow —
	 * browsers send punycode, so a Unicode entry could never match anyway.
	 *
	 * @since 0.13.0
	 * @param string $host Lowercased host from wp_parse_url(), bracketed when it is an IPv6 literal.
	 * @return bool True when the host is usable as part of an origin.
	 */
	private static function is_usable_host( string $host ): bool {
		if ( '' === $host || strlen( $host ) > 253 ) {
			return false;
		}

		// wp_parse_url() keeps the brackets around an IPv6 literal, and the
		// gateway expects them kept, so the literal is matched as written.
		if ( '[' === $host[0] ) {
			return 1 === preg_match( '/^\[[0-9a-f:.]+\]$/', $host );
		}

		return 1 === preg_match( '/^[a-z0-9_-]+(\.[a-z0-9_-]+)*\.?$/', $host );
	}

	/**
	 * Reduces a URL to `scheme://host[:port]`, discarding everything after it.
	 *
	 * Only used on the site's own URL, which is trusted configuration rather
	 * than a declared value, and which WordPress stores with a path whenever
	 * the install lives in a subdirectory. Anything that does not parse into a
	 * scheme and a host is returned unchanged, so the caller still sees — and
	 * logs — the original value when it turns out to be unusable.
	 *
	 * @since 0.13.0
	 * @param string $url Site URL.
	 * @return string Bare origin, or the input unchanged when it has no scheme and host.
	 */
	private static function to_origin( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return $url;
		}

		$origin = $parts['scheme'] . '://' . $parts['host'];

		return isset( $parts['port'] ) ? $origin . ':' . (int) $parts['port'] : $origin;
	}

	/**
	 * Reports whether parsed URL parts describe a bare origin rather than a URL.
	 *
	 * An origin carries a scheme, a host and optionally a port — nothing else.
	 * Credentials, a query or a fragment mean the caller passed a URL. A lone
	 * trailing slash is tolerated, since it is a common way to write an origin.
	 *
	 * The query and fragment markers are looked for in the raw candidate rather
	 * than in the parsed parts. PHP 8.0 reports an empty `?` or `#` tail as a
	 * `query` or `fragment` key holding '', while PHP 7.4 omits the key
	 * altogether; reading the raw string keeps the verdict the same on every
	 * supported PHP version.
	 *
	 * @since 0.13.0
	 * @param array<string,mixed> $parts Parsed URL parts from wp_parse_url().
	 * @param string              $raw   The trimmed candidate the parts came from.
	 * @return bool True when the parts carry nothing beyond scheme, host and port.
	 */
	private static function is_bare_origin( array $parts, string $raw ): bool {
		if ( false !== strpos( $raw, '?' ) || false !== strpos( $raw, '#' ) ) {
			return false;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}

		return ! isset( $parts['path'] ) || '' === $parts['path'] || '/' === $parts['path'];
	}

	/**
	 * Returns the lowercased scheme when policy permits it, or null when it does not.
	 *
	 * Only http and https are origins the gateway understands. An http origin is
	 * additionally refused for an https site: honouring it would let a declared
	 * origin downgrade the connection, and the production gateway refuses http
	 * origins anyway.
	 *
	 * @since 0.13.0
	 * @param array<string,mixed> $parts            Parsed URL parts from wp_parse_url().
	 * @param string              $canonical_scheme Scheme of the site's own origin, or '' when normalising that origin itself.
	 * @return string|null Lowercased scheme, or null when it is not allowed.
	 */
	private static function allowed_scheme( array $parts, string $canonical_scheme ): ?string {
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );

		if ( 'https' === $scheme ) {
			return $scheme;
		}

		if ( 'http' === $scheme && 'https' !== $canonical_scheme ) {
			return $scheme;
		}

		return null;
	}

	/**
	 * Reports whether a port is the default for its scheme.
	 *
	 * @since 0.13.0
	 * @param string $scheme Lowercased scheme.
	 * @param int    $port   Port number.
	 * @return bool
	 */
	private static function is_default_port( string $scheme, int $port ): bool {
		return ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port );
	}

	/**
	 * Renders a rejected candidate for a log line without leaking its structure.
	 *
	 * @since 0.13.0
	 * @param mixed $candidate Rejected candidate.
	 * @return string
	 */
	private static function describe( $candidate ): string {
		return is_string( $candidate ) ? $candidate : '(' . gettype( $candidate ) . ')';
	}
}
