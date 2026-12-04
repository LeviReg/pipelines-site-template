<?php
/**
 * Checks and value handling shared by the site settings abilities.
 *
 * Core saves settings one key at a time, so a request that would be saved
 * wrongly or is unsafe is refused here before the write.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Site;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\UnknownParamGuard;

/**
 * Class SiteSettingsChecks
 */
final class SiteSettingsChecks {

	/**
	 * Settings refused because changing them from here can take the site offline.
	 *
	 * @var string[]
	 */
	private const REFUSED_KEYS = array( 'url', 'email' );

	/**
	 * Give one setting a single spelling so values compare and read the same.
	 *
	 * English is stored as an empty language or not at all, and smilies that are
	 * off are stored as an empty string, which the settings endpoint reports as null.
	 *
	 * @since 0.26.0
	 *
	 * @param string $key   Setting name.
	 * @param mixed  $value Value as asked for or as WordPress reported it.
	 * @return mixed
	 */
	public static function normalise( string $key, $value ) {
		if ( 'language' === $key && '' === $value ) {
			return 'en_US';
		}

		if ( 'use_smilies' === $key ) {
			return rest_sanitize_boolean( $value );
		}

		return $value;
	}

	/**
	 * Return a settings response as an array, or an error when it is not one.
	 *
	 * A rest_pre_dispatch filter can return any data, so the response is not
	 * always an array.
	 *
	 * @since 0.26.0
	 *
	 * @param mixed  $response WordPress's response to the settings read.
	 * @param string $message  Message for the error when the response is not an array.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function settings_from( $response, string $message ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! is_array( $response ) ) {
			return new \WP_Error( 'settings_unreadable', $message, array( 'status' => 500 ) );
		}

		return $response;
	}

	/**
	 * Refuse an empty request, url and email, unknown keys, null values and UTC offsets.
	 *
	 * @since 0.26.0
	 *
	 * @param array<string, mixed> $settings Requested settings.
	 * @return \WP_Error|null
	 */
	public static function refuse_unsupported( array $settings ): ?\WP_Error {
		if ( array() === $settings ) {
			return new \WP_Error(
				'settings_empty',
				__( 'No settings were given. Nothing was saved.', 'power' ),
				array( 'status' => 400 )
			);
		}

		$keys    = array_map( 'strval', array_keys( $settings ) );
		$refused = array_values( array_intersect( $keys, self::REFUSED_KEYS ) );
		if ( array() !== $refused ) {
			return self::refusal(
				'settings_refused',
				/* translators: %s: comma-separated setting names */
				__( '%s cannot be changed here: a wrong WordPress Address takes the site offline, and a new admin email needs confirming by mail. Change it in wp-admin under Settings > General. Nothing was saved.', 'power' ),
				$refused
			);
		}

		$unknown = array_values( array_diff( $keys, UpdateSiteSettings::KEYS ) );
		if ( array() !== $unknown ) {
			return self::refusal(
				UnknownParamGuard::ERROR_CODE,
				/* translators: %s: comma-separated setting names */
				__( 'This ability does not accept %s. Nothing was saved.', 'power' ),
				$unknown
			);
		}

		$null = array();
		foreach ( $settings as $key => $value ) {
			if ( null === $value ) {
				$null[] = (string) $key;
			}
		}
		if ( array() !== $null ) {
			return self::refusal(
				'settings_null',
				/* translators: %s: comma-separated setting names */
				__( '%s was null. A setting cannot be cleared with null; send a value. Nothing was saved.', 'power' ),
				$null
			);
		}

		if ( isset( $settings['timezone'] ) && 1 === preg_match( '/^UTC[+-]/i', trim( (string) $settings['timezone'] ) ) ) {
			return self::refusal(
				'settings_invalid_timezone',
				/* translators: %s: setting name */
				__( '%s must be a timezone name such as Europe/Warsaw; UTC offsets such as UTC+2 are not supported. Nothing was saved.', 'power' ),
				array( 'timezone' )
			);
		}

		return null;
	}

	/**
	 * Refuse keys this site does not report, such as the privacy page below 7.2.
	 *
	 * @since 0.26.0
	 *
	 * @param array<string, mixed> $settings Requested settings.
	 * @param array<string, mixed> $before   Settings the site reports.
	 * @return \WP_Error|null
	 */
	public static function refuse_unavailable( array $settings, array $before ): ?\WP_Error {
		$missing = array();
		foreach ( array_keys( $settings ) as $key ) {
			if ( ! array_key_exists( $key, $before ) ) {
				$missing[] = (string) $key;
			}
		}
		if ( array() === $missing ) {
			return null;
		}

		return self::refusal(
			UnknownParamGuard::ERROR_CODE,
			/* translators: %s: comma-separated setting names */
			__( '%s is not available on this site. Nothing was saved.', 'power' ),
			$missing
		);
	}

	/**
	 * Refuse a homepage setup that would break the front of the site.
	 *
	 * Only changes are checked, so a stale stored page never blocks an unrelated
	 * write. A changed page ID must be a published page. When the request changes
	 * a page or switches the homepage to static, the state it would leave must not
	 * use one page for both and a static homepage needs a homepage; the stored
	 * homepage is checked only when switching to static.
	 *
	 * @since 0.26.0
	 *
	 * @param array<string, mixed> $settings Requested settings.
	 * @param array<string, mixed> $before   Settings the site reports.
	 * @return \WP_Error|null
	 */
	public static function refuse_bad_pages( array $settings, array $before ): ?\WP_Error {
		foreach ( array( 'page_on_front', 'page_for_posts' ) as $key ) {
			if ( self::changes( $key, $settings, $before ) && 0 !== (int) $settings[ $key ] && ! self::is_page( (int) $settings[ $key ], array( 'publish' ) ) ) {
				return self::invalid_page( $key );
			}
		}

		$mode         = (string) ( $settings['show_on_front'] ?? $before['show_on_front'] ?? 'posts' );
		$front        = (int) ( $settings['page_on_front'] ?? $before['page_on_front'] ?? 0 );
		$posts        = (int) ( $settings['page_for_posts'] ?? $before['page_for_posts'] ?? 0 );
		$mode_changes = array_key_exists( 'show_on_front', $settings ) && (string) ( $before['show_on_front'] ?? 'posts' ) !== $mode;
		$page_changes = self::changes( 'page_on_front', $settings, $before ) || self::changes( 'page_for_posts', $settings, $before );

		if ( ! $page_changes && ( ! $mode_changes || 'page' !== $mode ) ) {
			return null;
		}

		if ( 0 !== $front && $front === $posts ) {
			return self::refusal(
				'settings_invalid_page',
				/* translators: %s: setting name */
				__( '%s is the same page as the homepage. Nothing was saved.', 'power' ),
				array( 'page_for_posts' )
			);
		}

		if ( 'page' !== $mode ) {
			return null;
		}

		if ( 0 === $front ) {
			return self::refusal(
				'settings_invalid_page',
				/* translators: %s: setting name */
				__( '%s is needed to show a static homepage. Nothing was saved.', 'power' ),
				array( 'page_on_front' )
			);
		}

		if ( $mode_changes && ! self::changes( 'page_on_front', $settings, $before ) && ! self::is_page( $front, array( 'publish' ) ) ) {
			return self::invalid_page( 'page_on_front' );
		}

		return null;
	}

	/**
	 * Whether the request sets an integer setting to a value other than the stored one.
	 *
	 * @param string               $key      Setting name.
	 * @param array<string, mixed> $settings Requested settings.
	 * @param array<string, mixed> $before   Settings the site reports.
	 * @return bool
	 */
	private static function changes( string $key, array $settings, array $before ): bool {
		return array_key_exists( $key, $settings ) && (int) ( $before[ $key ] ?? 0 ) !== (int) $settings[ $key ];
	}

	/**
	 * Refuse a privacy policy page that is not a published or draft page.
	 *
	 * @since 0.26.0
	 *
	 * @param array<string, mixed> $settings Requested settings.
	 * @param array<string, mixed> $before   Settings the site reports.
	 * @return \WP_Error|null
	 */
	public static function refuse_bad_privacy_page( array $settings, array $before ): ?\WP_Error {
		// Core silently skips a change to this setting without manage_privacy_options,
		// which multisite grants only to network administrators.
		$changes = self::changes( 'page_for_privacy_policy', $settings, $before );
		if ( $changes && ! current_user_can( 'manage_privacy_options' ) ) {
			return self::refusal(
				'settings_refused',
				/* translators: %s: setting name */
				__( '%s can only be changed by a user who manages privacy settings, which on a multisite network means a network administrator. Nothing was saved.', 'power' ),
				array( 'page_for_privacy_policy' )
			);
		}

		$privacy = (int) ( $settings['page_for_privacy_policy'] ?? 0 );
		// Settings > Privacy accepts a draft, and the installer creates the page as one.
		if ( ! $changes || 0 === $privacy || self::is_page( $privacy, array( 'publish', 'draft' ) ) ) {
			return null;
		}

		return self::refusal(
			'settings_invalid_page',
			/* translators: %s: setting name */
			__( '%s is not a published or draft page. Nothing was saved.', 'power' ),
			array( 'page_for_privacy_policy' )
		);
	}

	/**
	 * Refuse a default category that is not an existing category.
	 *
	 * @since 0.26.0
	 *
	 * @param array<string, mixed> $settings Requested settings.
	 * @param array<string, mixed> $before   Settings the site reports.
	 * @return \WP_Error|null
	 */
	public static function refuse_bad_category( array $settings, array $before ): ?\WP_Error {
		if ( ! self::changes( 'default_category', $settings, $before ) ) {
			return null;
		}

		$id = (int) $settings['default_category'];
		if ( $id >= 1 && is_array( term_exists( $id, 'category' ) ) ) {
			return null;
		}

		return self::refusal(
			'settings_invalid_category',
			/* translators: %s: setting name */
			__( '%s is not an existing category. Nothing was saved.', 'power' ),
			array( 'default_category' )
		);
	}

	/**
	 * Whether a post ID is a page in one of the given statuses.
	 *
	 * @param int      $id       Post ID.
	 * @param string[] $statuses Accepted post statuses.
	 * @return bool
	 */
	private static function is_page( int $id, array $statuses ): bool {
		$post = get_post( $id );

		return $post instanceof \WP_Post && 'page' === $post->post_type && in_array( $post->post_status, $statuses, true );
	}

	/**
	 * Build the refusal for a page setting that is not a published page.
	 *
	 * @param string $key Setting the refusal names.
	 * @return \WP_Error
	 */
	private static function invalid_page( string $key ): \WP_Error {
		return self::refusal(
			'settings_invalid_page',
			/* translators: %s: setting name */
			__( '%s is not a published page. Nothing was saved.', 'power' ),
			array( $key )
		);
	}

	/**
	 * Build a 400 refusal that names every offending key.
	 *
	 * @param string   $code     Error code.
	 * @param string   $template Message with one %s for the key list.
	 * @param string[] $fields   Offending keys.
	 * @return \WP_Error
	 */
	private static function refusal( string $code, string $template, array $fields ): \WP_Error {
		return new \WP_Error(
			$code,
			sprintf( $template, implode( ', ', $fields ) ),
			array(
				'status' => 400,
				'fields' => $fields,
			)
		);
	}
}
