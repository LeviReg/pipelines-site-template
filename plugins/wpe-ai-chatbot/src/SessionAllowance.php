<?php
/**
 * Session allowance resolver for WPE AI Chatbot browser sessions.
 *
 * Reads per-audience admin allowance from wp_options, intersects with the
 * feature need for each audience, and clamps values to gateway limits.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class SessionAllowance
 *
 * Resolves permissions, max_rpm, and ttl_seconds for session minting.
 */
class SessionAllowance {


	/**
	 * Audience key for logged-in visitors.
	 *
	 * @var string
	 */
	const AUDIENCE_LOGGED_IN = 'logged_in';

	/**
	 * Audience key for anonymous visitors.
	 *
	 * @var string
	 */
	const AUDIENCE_ANONYMOUS = 'anonymous';

	/**
	 * Browser-session scope: session events (write user messages, read replies).
	 * This is the scope the gateway's /v1/sessions/{id}/events endpoints require.
	 *
	 * @var string
	 */
	const SCOPE_SESSION_EVENTS = 'session_events';

	/**
	 * Permission level required for browser sessions.
	 *
	 * @var string
	 */
	const PERM_WRITE = 'write';

	/**
	 * Process-level cache for the anonymous-enabled option.
	 *
	 * @var bool|null
	 */
	private static ?bool $anonymous_cache = null;

	/**
	 * Process-level cache for per-audience configs, keyed by audience string.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $audience_config_cache = array();

	/**
	 * Resets all process-level caches.
	 *
	 * Call in tearDown() for PHP-53 test isolation, and after any write to
	 * the central settings option.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public static function reset_cache(): void {
		self::$anonymous_cache       = null;
		self::$audience_config_cache = array();
	}

	/**
	 * Returns whether anonymous session minting is enabled.
	 *
	 * Reads the central targeting setting; absent settings default to false so
	 * an upgraded site's missing key keeps its pre-upgrade behavior. New
	 * installs get true via Settings::migrate_audience_anonymous_default().
	 *
	 * @since 0.1.0
	 * @return bool
	 */
	public static function anonymous_enabled(): bool {
		if ( null !== self::$anonymous_cache ) {
			return self::$anonymous_cache;
		}

		self::$anonymous_cache = (bool) Settings::get( 'audience_anonymous' );
		return self::$anonymous_cache;
	}

	/**
	 * Returns whether the given audience may mint a session.
	 *
	 * @since 0.1.0
	 * @param  string $audience Audience key (logged_in or anonymous).
	 * @return bool
	 */
	public static function audience_enabled( string $audience ): bool {
		$config      = self::get_audience_config( $audience );
		$permissions = is_array( $config['permissions'] ?? null ) ? $config['permissions'] : array();

		return self::audience_config_enabled( $audience, $config )
			&& self::PERM_WRITE === ( $permissions[ self::SCOPE_SESSION_EVENTS ] ?? null );
	}

	/**
	 * Resolves the effective allowance for an audience.
	 *
	 * Computes feature need intersect admin allowance, keeping only browser
	 * scopes at write level and clamping RPM/TTL to gateway limits.
	 *
	 * @since 0.1.0
	 * @param  string $audience Audience key (logged_in or anonymous).
	 * @return array{permissions: array<string, string>, max_rpm: int, ttl_seconds: int}|WP_Error
	 */
	public static function resolve( string $audience ) {
		return self::resolve_allowance( $audience );
	}

	/**
	 * Resolves the anonymous allowance without the widget's audience gate.
	 *
	 * @since 0.19.0
	 * @return array{permissions: array<string, string>, max_rpm: int, ttl_seconds: int}|WP_Error
	 */
	public static function resolve_headless() {
		return self::resolve_allowance( self::AUDIENCE_ANONYMOUS, true );
	}

	/**
	 * Resolves shared policy with an optional anonymous audience gate override.
	 *
	 * @param string    $audience          Audience key (logged_in or anonymous).
	 * @param bool|null $anonymous_enabled Override for audience_anonymous; null reads the setting.
	 * @return array{permissions: array<string, string>, max_rpm: int, ttl_seconds: int}|WP_Error
	 */
	private static function resolve_allowance( string $audience, ?bool $anonymous_enabled = null ) {
		$defaults = self::get_default_audience_config( $audience );
		$config   = self::get_audience_config( $audience );

		if ( ! self::audience_config_enabled( $audience, $config, $anonymous_enabled ) ) {
			return new WP_Error(
				'audience_disabled',
				__( 'Session minting is not enabled for this audience.', 'wpe-ai-chatbot' ),
				array( 'status' => 403 )
			);
		}

		$required    = array( self::SCOPE_SESSION_EVENTS => self::PERM_WRITE );
		$permissions = self::intersect_permissions(
			$required,
			is_array( $config['permissions'] ?? null ) ? $config['permissions'] : array()
		);

		if ( array() === $permissions ) {
			return new WP_Error(
				'audience_disabled',
				__( 'Session minting is not enabled for this audience.', 'wpe-ai-chatbot' ),
				array( 'status' => 403 )
			);
		}

		$max_rpm         = isset( $config['max_rpm'] ) ? (int) $config['max_rpm'] : 0;
		$ttl             = isset( $config['ttl_seconds'] ) ? (int) $config['ttl_seconds'] : 0;
		$default_max_rpm = isset( $defaults['max_rpm'] ) ? (int) $defaults['max_rpm'] : SessionPolicy::LOGGED_IN_DEFAULT_RPM;
		$default_ttl     = isset( $defaults['ttl_seconds'] ) ? (int) $defaults['ttl_seconds'] : SessionPolicy::LOGGED_IN_DEFAULT_TTL_SECONDS;

		return array(
			'permissions' => $permissions,
			'max_rpm'     => self::clamp_int(
				$max_rpm,
				$default_max_rpm,
				SessionPolicy::MIN_RPM,
				SessionPolicy::MAX_RPM
			),
			'ttl_seconds' => self::clamp_int(
				$ttl,
				$default_ttl,
				SessionPolicy::MIN_TTL_SECONDS,
				SessionPolicy::MAX_TTL_SECONDS
			),
		);
	}

	/**
	 * Default allowance configuration for all audiences.
	 *
	 * @since 0.1.0
	 * @return array<string, array<string, mixed>>
	 */
	public static function default_allowance(): array {
		static $cache = null;

		if ( null === $cache ) {
			$cache = array(
				self::AUDIENCE_LOGGED_IN => array(
					'enabled'     => true,
					'permissions' => array(
						self::SCOPE_SESSION_EVENTS => self::PERM_WRITE,
					),
					'max_rpm'     => SessionPolicy::LOGGED_IN_DEFAULT_RPM,
					'ttl_seconds' => SessionPolicy::LOGGED_IN_DEFAULT_TTL_SECONDS,
				),
				self::AUDIENCE_ANONYMOUS => array(
					// The audience_anonymous option (see anonymous_enabled()) is the
					// actual gate for this audience; this key is cosmetic base state.
					'enabled'     => true,
					'permissions' => array(
						self::SCOPE_SESSION_EVENTS => self::PERM_WRITE,
					),
					'max_rpm'     => SessionPolicy::ANONYMOUS_DEFAULT_RPM,
					'ttl_seconds' => SessionPolicy::ANONYMOUS_DEFAULT_TTL_SECONDS,
				),
			);
		}

		return $cache;
	}

	/**
	 * Returns the effective policy for admin-form localization.
	 *
	 * @since 0.4.0
	 * @return array<string, array<string, mixed>>
	 */
	public static function effective_session_policy(): array {
		$definition = SessionPolicy::definition();
		$policy     = array();

		foreach ( array( self::AUDIENCE_LOGGED_IN, self::AUDIENCE_ANONYMOUS ) as $audience ) {
			$config      = self::get_audience_config( $audience );
			$defaults    = $definition['audiences'][ $audience ];
			$permissions = is_array( $config['permissions'] ?? null ) ? $config['permissions'] : array();

			$policy[ $audience ] = array(
				'max_rpm'     => self::clamp_int(
					(int) ( $config['max_rpm'] ?? 0 ),
					(int) $defaults['max_rpm'],
					(int) $definition['constraints']['rpm']['min'],
					(int) $definition['constraints']['rpm']['max']
				),
				'ttl_seconds' => self::clamp_int(
					(int) ( $config['ttl_seconds'] ?? 0 ),
					(int) $defaults['ttl_seconds'],
					(int) $definition['constraints']['ttl_seconds']['min'],
					(int) $definition['constraints']['ttl_seconds']['max']
				),
				'scopes'      => self::PERM_WRITE === ( $permissions[ self::SCOPE_SESSION_EVENTS ] ?? null )
					? array( self::SCOPE_SESSION_EVENTS )
					: array(),
			);
		}

		return $policy;
	}

	/**
	 * Reads merged audience config from central settings.
	 *
	 * The central settings option is authoritative for both session policy and
	 * audience enablement. An absent policy falls back to product defaults.
	 *
	 * Performs runtime validation/clamping as defense-in-depth against DB
	 * corruption or direct DB edits that bypass write-side sanitization.
	 *
	 * @since 0.1.0
	 * @param  string $audience Audience key.
	 * @return array<string, mixed>
	 */
	private static function get_audience_config( string $audience ): array {
		if ( isset( self::$audience_config_cache[ $audience ] ) ) {
			return self::$audience_config_cache[ $audience ];
		}

		$settings        = Settings::get_settings();
		$session_policy  = is_array( $settings['session_policy'] ) ? $settings['session_policy'] : array();
		$audience_policy = is_array( $session_policy[ $audience ] ?? null ) ? $session_policy[ $audience ] : array();
		$base            = self::get_default_audience_config( $audience );
		$enabled_key     = self::AUDIENCE_ANONYMOUS === $audience ? 'audience_anonymous' : 'audience_logged_in';

		$config            = empty( $audience_policy ) ? $base : self::merge_policy_config( $base, $audience_policy );
		$config['enabled'] = (bool) $settings[ $enabled_key ];

		self::$audience_config_cache[ $audience ] = $config;
		return $config;
	}

	/**
	 * Converts a central session policy audience into resolver configuration.
	 *
	 * @param array<string, mixed> $base            Default resolver configuration.
	 * @param array<string, mixed> $audience_policy Stored central policy.
	 * @return array<string, mixed>
	 */
	private static function merge_policy_config( array $base, array $audience_policy ): array {
		$constraints = SessionPolicy::constraints();
		$permissions = array();
		$scopes      = is_array( $audience_policy['scopes'] ?? null ) ? $audience_policy['scopes'] : array();

		foreach ( $scopes as $scope ) {
			if ( self::SCOPE_SESSION_EVENTS === $scope ) {
				$permissions[ self::SCOPE_SESSION_EVENTS ] = self::PERM_WRITE;
			}
		}

		$max_rpm = is_numeric( $audience_policy['max_rpm'] ?? null )
			? (int) $audience_policy['max_rpm']
			: (int) $base['max_rpm'];
		$ttl     = is_numeric( $audience_policy['ttl_seconds'] ?? null )
			? (int) $audience_policy['ttl_seconds']
			: (int) $base['ttl_seconds'];

		$base['permissions'] = $permissions;
		$base['max_rpm']     = max( $constraints['rpm']['min'], min( $constraints['rpm']['max'], $max_rpm ) );
		$base['ttl_seconds'] = max( $constraints['ttl_seconds']['min'], min( $constraints['ttl_seconds']['max'], $ttl ) );

		return $base;
	}

	/**
	 * Returns the default config for one audience.
	 *
	 * @since 0.1.0
	 * @param  string $audience Audience key.
	 * @return array<string, mixed>
	 */
	private static function get_default_audience_config( string $audience ): array {
		$defaults = self::default_allowance();

		return is_array( $defaults[ $audience ] ?? null ) ? $defaults[ $audience ] : array();
	}

	/**
	 * Returns whether an audience config permits session minting.
	 *
	 * @since 0.1.0
	 * @param  string               $audience          Audience key.
	 * @param  array<string, mixed> $config            Audience config.
	 * @param  bool|null            $anonymous_enabled Override for audience_anonymous; null reads the setting.
	 * @return bool
	 */
	private static function audience_config_enabled( string $audience, array $config, ?bool $anonymous_enabled = null ): bool {
		if ( self::AUDIENCE_ANONYMOUS === $audience ) {
			// A non-null override replaces audience_anonymous; headless minting passes true.
			// The 'enabled' key inside the anonymous session_policy has no effect.
			return null === $anonymous_enabled ? self::anonymous_enabled() : $anonymous_enabled;
		}

		return (bool) ( $config['enabled'] ?? true );
	}

	/**
	 * Intersects required permissions with admin allowance.
	 *
	 * @since 0.1.0
	 * @param  array<string, string> $required Required scopes.
	 * @param  array<string, string> $admin    Admin-configured scopes.
	 * @return array<string, string>
	 */
	private static function intersect_permissions( array $required, array $admin ): array {
		$write_scopes = array_filter( $admin, fn( $level ) => self::PERM_WRITE === $level );
		return array_intersect_key( $required, $write_scopes );
	}

	/**
	 * Clamps positive integers to gateway limits.
	 *
	 * @since 0.1.0
	 * @param  int $requested Requested value.
	 * @param  int $fallback  Fallback value for unset or zero.
	 * @param  int $min       Minimum allowed value.
	 * @param  int $max       Maximum allowed value.
	 * @return int
	 */
	private static function clamp_int( int $requested, int $fallback, int $min, int $max ): int {
		if ( $requested <= 0 ) {
			return $fallback;
		}

		return max( $min, min( $max, $requested ) );
	}
}
