<?php
/**
 * Redirects that stay inside this site's wp-admin.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Redirects to wp-admin URLs on sites whose home URL is on another host.
 *
 * WordPress core's wp_safe_redirect() only trusts the home_url() host. A site that points
 * home at a front end hosted elsewhere (home ≠ siteurl) serves wp-admin from
 * a host wp_safe_redirect() rejects, so every redirect to its own admin falls
 * back to bare /wp-admin/ and the connect flow never reaches the picker.
 * Core redirects to admin URLs it built itself with wp_redirect(); this does
 * the same, after checking the target is inside admin_url().
 *
 * @since 1.15.0
 */
class AdminRedirect {

	/**
	 * Redirect to a URL inside admin_url(), or to admin_url() itself when the
	 * target is anywhere else.
	 *
	 * Does not exit; callers exit after it, as with wp_safe_redirect().
	 *
	 * @since 1.15.0
	 *
	 * @param string $url Target URL.
	 * @return void
	 */
	public static function to( string $url ): void {
		$target = wp_sanitize_redirect( $url );
		if ( ! self::is_admin_url( $target ) ) {
			$target = admin_url();
		}

		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Target is checked to be inside admin_url() above, after the sanitizing wp_redirect() applies. wp_safe_redirect() would reject it whenever home_url() is on another host.
		wp_redirect( $target );
	}

	/**
	 * Whether $url is inside this site's admin_url().
	 *
	 * Checks the URL as wp_redirect() will send it: wp_sanitize_redirect()
	 * deletes characters such as `$` and `|`, which could otherwise hide a `..`
	 * segment from the checks. Then checks scheme, userinfo, host
	 * (case-insensitive), port, and path prefix, plus percent-encoded and
	 * backslash-normalised traversal segments that a browser would resolve after
	 * a Location redirect.
	 *
	 * @since 1.15.0
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	public static function is_admin_url( string $url ): bool {
		$parsed = wp_parse_url( wp_sanitize_redirect( $url ) );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) || empty( $parsed['path'] ) ) {
			return false;
		}

		$admin        = admin_url();
		$admin_scheme = (string) wp_parse_url( $admin, PHP_URL_SCHEME );

		// Blocks javascript:, data:, and http: on https sites.
		if ( ( $parsed['scheme'] ?? '' ) !== $admin_scheme ) {
			return false;
		}

		// user:pass@host can make a browser treat the real host as credentials.
		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}

		if ( 0 !== strcasecmp( (string) wp_parse_url( $admin, PHP_URL_HOST ), $parsed['host'] ) ) {
			return false;
		}

		$default_port = 'https' === $admin_scheme ? 443 : 80;
		$admin_port   = (int) ( wp_parse_url( $admin, PHP_URL_PORT ) ?? $default_port );
		$url_port     = (int) ( $parsed['port'] ?? $default_port );
		if ( $url_port !== $admin_port ) {
			return false;
		}

		$admin_path   = (string) wp_parse_url( $admin, PHP_URL_PATH );
		$decoded_path = str_replace( '\\', '/', rawurldecode( $parsed['path'] ) );

		return 0 === stripos( $decoded_path, $admin_path )
			&& false === strpos( $decoded_path, '/../' )
			&& '/..' !== substr( $decoded_path, -3 );
	}
}
