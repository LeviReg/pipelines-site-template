<?php
/**
 * URL safety checks for uploading an image from a public URL.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Class UploadImageUrlGuard
 *
 * Decides whether a URL may be fetched. WordPress rejects private and
 * loopback IPv4. This guard adds the IPv4 link-local range and IPv6
 * loopback, link-local, and unique-local addresses, including names that
 * resolve there over A or AAAA.
 */
class UploadImageUrlGuard {

	/**
	 * Accept an http(s) URL WordPress will fetch, and reject local hosts.
	 *
	 * The lookup runs once, then wp_safe_remote_get resolves the name again.
	 * A name that changes between the two can still reach a local address.
	 * Pinning the resolved address would need a second HTTP client.
	 *
	 * @param string $url Candidate URL.
	 * @return string|\WP_Error The URL to fetch, or an error.
	 */
	public function allowed_url( string $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return new \WP_Error( 'invalid_url', __( 'The image URL is not valid.', 'power' ) );
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return new \WP_Error( 'invalid_url', __( 'The image URL must use http or https.', 'power' ) );
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || '' === (string) ( $parts['host'] ?? '' ) ) {
			return new \WP_Error( 'invalid_url', __( 'The image URL is not valid.', 'power' ) );
		}

		$validated = wp_http_validate_url( $url );
		if ( false === $validated ) {
			return new \WP_Error( 'blocked_url', __( 'That image URL is not allowed.', 'power' ) );
		}

		$validated_parts = wp_parse_url( $validated );
		$host            = is_array( $validated_parts ) ? (string) ( $validated_parts['host'] ?? '' ) : '';
		if ( '' === $host || $this->host_is_restricted( $host ) ) {
			return new \WP_Error( 'blocked_url', __( 'That image URL is not allowed.', 'power' ) );
		}

		return $validated;
	}

	/**
	 * Reject a redirect whose final URL would not have been fetched directly.
	 *
	 * WordPress follows redirects inside wp_safe_remote_get and rejects
	 * private and loopback IPv4 on each hop. Link-local IPv4 and local IPv6
	 * are not in that set, so a hop that lands there is checked again here.
	 * When the transport does not report a final URL, the original check stands.
	 *
	 * @param mixed  $response HTTP response.
	 * @param string $url      URL that was requested.
	 * @return true|\WP_Error True when the final URL is acceptable.
	 */
	public function redirect_target( $response, string $url ) {
		$final = $this->final_response_url( $response );
		if ( '' === $final || $final === $url ) {
			return true;
		}

		$allowed = $this->allowed_url( $final );
		if ( is_wp_error( $allowed ) ) {
			return new \WP_Error( 'blocked_url', __( 'That image URL is not allowed.', 'power' ) );
		}

		return true;
	}

	/**
	 * Whether any address for a host is local.
	 *
	 * @param string $host Hostname or IP literal.
	 * @return bool
	 */
	protected function host_is_restricted( string $host ): bool {
		foreach ( $this->host_addresses( $host ) as $ip ) {
			if ( $this->is_restricted_address( $ip ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Addresses to test for a host.
	 *
	 * An IP literal is returned as itself. A hostname is resolved to its A
	 * and AAAA records. An unresolvable name returns nothing, and the later
	 * fetch fails on its own.
	 *
	 * @param string $host Hostname or IP literal.
	 * @return string[]
	 */
	protected function host_addresses( string $host ): array {
		$host = trim( $host, '[]' );
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}

		return array_merge( $this->ipv4_lookups( $host ), $this->ipv6_lookups( $host ) );
	}

	/**
	 * Whether an address is loopback, link-local, unique-local, or an IPv4
	 * address WordPress treats as non-public, including IPv4-mapped IPv6.
	 *
	 * @param string $ip Address from the host or from DNS.
	 * @return bool
	 */
	private function is_restricted_address( string $ip ): bool {
		$packed = inet_pton( $this->without_zone( $ip ) );
		if ( ! is_string( $packed ) ) {
			return false;
		}
		if ( 4 === strlen( $packed ) ) {
			return $this->ipv4_is_nonpublic( $packed );
		}

		$mapped = $this->mapped_ipv4( $packed );
		if ( is_string( $mapped ) ) {
			return $this->ipv4_is_nonpublic( $mapped );
		}

		return $this->ipv6_is_local( $packed );
	}

	/**
	 * A records for a hostname.
	 *
	 * @param string $host Hostname.
	 * @return string[]
	 */
	private function ipv4_lookups( string $host ): array {
		$records = gethostbynamel( $host );

		return is_array( $records ) ? $records : array();
	}

	/**
	 * AAAA records for a hostname.
	 *
	 * @param string $host Hostname.
	 * @return string[]
	 */
	private function ipv6_lookups( string $host ): array {
		if ( ! defined( 'DNS_AAAA' ) || ! function_exists( 'dns_get_record' ) ) {
			return array();
		}

		$records = dns_get_record( $host, DNS_AAAA );
		if ( ! is_array( $records ) ) {
			return array();
		}

		$addresses = array();
		foreach ( $records as $record ) {
			if ( ! isset( $record['ipv6'] ) || ! is_string( $record['ipv6'] ) || '' === $record['ipv6'] ) {
				continue;
			}
			$addresses[] = $record['ipv6'];
		}

		return $addresses;
	}

	/**
	 * Drop an IPv6 zone identifier.
	 *
	 * @param string $ip Address, possibly with a zone.
	 * @return string
	 */
	private function without_zone( string $ip ): string {
		$zone = strpos( $ip, '%' );
		if ( false === $zone ) {
			return $ip;
		}

		return substr( $ip, 0, $zone );
	}

	/**
	 * IPv4 embedded in an IPv4-mapped IPv6 address, or null.
	 *
	 * @param string $packed 16-byte address.
	 * @return string|null Four-byte IPv4 address.
	 */
	private function mapped_ipv4( string $packed ): ?string {
		if ( 16 !== strlen( $packed ) ) {
			return null;
		}
		if ( "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" !== substr( $packed, 0, 12 ) ) {
			return null;
		}

		return substr( $packed, 12, 4 );
	}

	/**
	 * Whether a 4-byte IPv4 address is unspecified, private, loopback, or link-local.
	 *
	 * Bounds are numeric so the blocklist is not a connection target.
	 *
	 * @param string $packed Four-byte address in network order.
	 * @return bool
	 */
	private function ipv4_is_nonpublic( string $packed ): bool {
		$unpacked = unpack( 'N', $packed );
		if ( ! is_array( $unpacked ) || ! isset( $unpacked[1] ) ) {
			return false;
		}

		$ip     = (int) sprintf( '%u', $unpacked[1] );
		$ranges = array(
			array( 0x00000000, 0x00FFFFFF ),
			array( 0x0A000000, 0x0AFFFFFF ),
			array( 0x7F000000, 0x7FFFFFFF ),
			array( 0xA9FE0000, 0xA9FEFFFF ),
			array( 0xAC100000, 0xAC1FFFFF ),
			array( 0xC0A80000, 0xC0A8FFFF ),
		);
		foreach ( $ranges as $range ) {
			if ( $ip >= $range[0] && $ip <= $range[1] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a 16-byte IPv6 address is unspecified, loopback, link-local, or unique-local.
	 *
	 * @param string $packed 16-byte address.
	 * @return bool
	 */
	private function ipv6_is_local( string $packed ): bool {
		if ( 16 !== strlen( $packed ) ) {
			return false;
		}

		$unpacked = unpack( 'C16', $packed );
		if ( ! is_array( $unpacked ) ) {
			return false;
		}
		$bytes = array_values( $unpacked );
		$head  = true;
		for ( $i = 0; $i < 15; $i++ ) {
			if ( 0 !== $bytes[ $i ] ) {
				$head = false;
				break;
			}
		}
		if ( $head && ( 0 === $bytes[15] || 1 === $bytes[15] ) ) {
			return true;
		}
		if ( 0xFE === $bytes[0] && 0x80 === ( $bytes[1] & 0xC0 ) ) {
			return true;
		}

		return 0xFC === ( $bytes[0] & 0xFE );
	}

	/**
	 * Final URL reported by the HTTP transport, or an empty string.
	 *
	 * @param mixed $response HTTP response.
	 * @return string
	 */
	private function final_response_url( $response ): string {
		if ( ! is_array( $response ) || ! isset( $response['http_response'] ) || ! is_object( $response['http_response'] ) ) {
			return '';
		}
		if ( ! method_exists( $response['http_response'], 'get_response_object' ) ) {
			return '';
		}

		$raw = $response['http_response']->get_response_object();
		if ( is_object( $raw ) && isset( $raw->url ) && is_string( $raw->url ) ) {
			return $raw->url;
		}

		return '';
	}
}
