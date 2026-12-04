<?php
/**
 * Main orchestrator for WPE Auth Core.
 *
 * Singleton that owns the crypto, discovery, client, token, register, and
 * connect sub-components. Any plugin can access them via Core::instance().
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Core
 *
 * Central orchestrator for the shared auth core library.
 */
class Core {

	/**
	 * Plaintext keypair storage format version (v2 = 64-byte raw Ed25519 sodium key).
	 *
	 * Independent of the encryption-at-rest envelope version.
	 *
	 * @see Crypto::ENCRYPTED_PREFIX_V2
	 *
	 * @var string
	 */
	const KEYPAIR_PLAINTEXT_VERSION = '2';

	/**
	 * Default environment key when none is configured.
	 *
	 * @var string
	 */
	const DEFAULT_ENVIRONMENT = 'prd';

	/**
	 * RFC 8707 resource indicator sent on every client_credentials exchange.
	 *
	 * @var string
	 */
	const OAUTH_EXT_RESOURCE = 'urn:wpengine:registration';

	/**
	 * RFC 8141 URN scope requested on connect and client_credentials exchanges.
	 *
	 * @since 1.6.0 Renamed from `wpengine:wordpress`.
	 *
	 * @var string
	 */
	const OAUTH_EXT_SCOPE = 'urn:wpengine:wordpress';

	/**
	 * Legacy scope spelling accepted by ai-api for existing site registrations.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	const OAUTH_EXT_SCOPE_LEGACY = 'wpengine:wordpress';

	/**
	 * The site scope in the colon-separated `wpengine:<product>:<resource>`
	 * public scope format. Platform-provisioned clients are registered with it.
	 *
	 * @since 1.16.0
	 *
	 * @var string
	 */
	const OAUTH_EXT_SCOPE_AI = 'wpengine:ai:wordpress';

	/**
	 * What a platform-provisioned client requests: OAUTH_EXT_SCOPE_AI plus the
	 * URN oauth-ext grants those clients as an alias, which ai-api deployments
	 * without OAUTH_EXT_SCOPE_AI still need.
	 *
	 * @since 1.16.0
	 *
	 * @var string
	 */
	const OAUTH_EXT_SCOPE_PLATFORM = self::OAUTH_EXT_SCOPE_AI . ' ' . self::OAUTH_EXT_SCOPE;

	/**
	 * Truncation length for derived user identifiers (32 hex chars = 128 bits).
	 *
	 * @var int
	 */
	const HMAC_TRUNCATION_LENGTH = 32;

	/**
	 * Expected hex length of the 32-byte per-site HMAC secret from ai-api.
	 *
	 * @var int
	 */
	const HMAC_SECRET_HEX_LENGTH = 64;

	/**
	 * Cookie name for the anonymous visitor identifier.
	 *
	 * @var string
	 */
	const ANON_COOKIE_NAME = 'wpe_anon_id';

	/**
	 * Expected length of the anonymous visitor ID (16 random bytes → 32 hex chars).
	 *
	 * @var int
	 */
	const ANON_ID_LENGTH = 32;

	/**
	 * Default anonymous cookie lifetime in seconds (1 day).
	 * Filterable via 'wpe_auth_anon_cookie_expiry'.
	 *
	 * @var int
	 */
	const ANON_COOKIE_EXPIRY_SECONDS = 86400;

	/**
	 * Per-environment endpoint map; per-option URL overrides take precedence.
	 *
	 * @return array<string, array{label: string, oauth_ext_base_url: string, gateway_url: string, catalog_url: string, console_url: string, portal_url: string}>
	 */
	public static function environments() {
		return array(
			'prd' => array(
				'label'              => 'Production',
				'oauth_ext_base_url' => 'https://api.prd.sdp.wpesvc.net/oauth/public',
				'gateway_url'        => 'https://api.ai.wpengine.com',
				'catalog_url'        => 'https://console.ai.wpengine.com/api/v1/registration',
				'console_url'        => 'https://console.ai.wpengine.com',
				'portal_url'         => 'https://my.wpengine.com',
			),
			'stg' => array(
				'label'              => 'Staging',
				'oauth_ext_base_url' => 'https://api.stg.sdp.wpesvc.net/oauth/public',
				'gateway_url'        => 'https://api.stg.bee.wpesvc.net',
				'catalog_url'        => 'https://console.stg.bee.wpesvc.net/api/v1/registration',
				'console_url'        => 'https://console.stg.bee.wpesvc.net',
				'portal_url'         => 'https://my.stg.wpesvc.net',
			),
			'dev' => array(
				'label'              => 'Development',
				'oauth_ext_base_url' => 'https://api.dev.sdp.wpesvc.net/oauth/public',
				'gateway_url'        => 'https://api.dev.bee.wpesvc.net',
				'catalog_url'        => 'https://console.dev.bee.wpesvc.net/api/v1/registration',
				'console_url'        => 'https://console.dev.bee.wpesvc.net',
				'portal_url'         => 'https://my.wpenginedev.com',
			),
		);
	}

	/**
	 * Active environment key. While platform credentials drive the connection
	 * (a WP Engine development install, not opted out) it is dev, where those
	 * clients are registered; otherwise the stored option, then
	 * DEFAULT_ENVIRONMENT. This only chooses where to call: a client registered
	 * elsewhere fails to mint.
	 *
	 * @return string
	 */
	public static function active_environment() {
		if ( Platform::drives_environment() ) {
			return 'dev';
		}

		$stored = (string) get_option( 'wpe_auth_active_environment', '' );

		return isset( self::environments()[ $stored ] ) ? $stored : self::DEFAULT_ENVIRONMENT;
	}

	/**
	 * Return the raw `siteurl` option, bypassing WP filters and `WP_SITEURL`.
	 *
	 * Prevents multilingual or caching filters from varying the URL across
	 * auth and copy-detection checks.
	 *
	 * @since 1.5.0
	 *
	 * @return string Raw siteurl option value, or empty string if unset.
	 */
	public static function canonical_site_url(): string {
		return (string) get_option( 'siteurl', '' );
	}

	/**
	 * Normalize a URL for equality comparison.
	 *
	 * Lowercases scheme and host per RFC 3986, strips a single trailing slash.
	 * Scheme (http/https) and host prefix (www/apex) are treated as distinct.
	 *
	 * @since 1.5.0
	 *
	 * @param string $url URL to normalize.
	 * @return string Normalized URL, or empty string for empty input.
	 */
	public static function normalize_url( string $url ): string {
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return $url;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path   = isset( $parts['path'] ) ? $parts['path'] : '';

		if ( '' !== $path && '/' === substr( $path, -1 ) ) {
			$path = substr( $path, 0, -1 );
		}

		$query    = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';

		return $scheme . '://' . $host . $port . $path . $query . $fragment;
	}

	/**
	 * Read and decrypt the site HMAC secret from wp_options.
	 *
	 * Unencrypted or undecryptable values are treated as absent.
	 *
	 * @since 1.6.0
	 *
	 * @return string 64-char hex string, or '' if absent, malformed, or undecryptable.
	 */
	public static function get_site_hmac_secret_hex(): string {
		$stored = get_option( 'wpe_auth_site_hmac_secret', '' );

		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}

		$secret_hex = Crypto::decrypt_hmac_secret( $stored );

		if ( self::HMAC_SECRET_HEX_LENGTH !== strlen( $secret_hex ) || ! ctype_xdigit( $secret_hex ) ) {
			return '';
		}

		return $secret_hex;
	}

	/**
	 * Derive an opaque, per-site user identifier via truncated HMAC-SHA256.
	 *
	 * @since 1.5.0
	 *
	 * @param string $raw_id Raw identifier to derive from.
	 * @return string|WP_Error 32-char hex string, or WP_Error if the input is invalid or the secret is absent.
	 */
	public static function derive_user_id( string $raw_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		if ( '' === $raw_id ) {
			return new WP_Error(
				'raw_id_empty',
				__( 'Raw identifier must be a non-empty string.', 'wpe-auth-core' )
			);
		}

		$secret_hex = self::get_site_hmac_secret_hex();

		if ( '' === $secret_hex ) {
			return new WP_Error(
				'hmac_secret_missing',
				__( 'Site HMAC secret is not configured or is malformed. Re-register the site to provision one.', 'wpe-auth-core' )
			);
		}

		$secret = hex2bin( $secret_hex );

		// Guard for PHPStan (hex2bin returns string|false even on validated hex).
		if ( false === $secret ) {
			return new WP_Error(
				'hmac_secret_missing',
				__( 'Site HMAC secret is not configured or is malformed. Re-register the site to provision one.', 'wpe-auth-core' )
			);
		}

		return substr( hash_hmac( 'sha256', $raw_id, $secret ), 0, self::HMAC_TRUNCATION_LENGTH );
	}

	/**
	 * Memoized IP-fallback result for the current request.
	 *
	 * @var string|null
	 */
	private static $anon_id_cache = null;

	/**
	 * Return an opaque visitor identifier for logged-out users (rate-limit key only).
	 *
	 * Uses a cookie-backed random ID, falling back to a request-memoized HMAC
	 * of the client IP when no cookie is available.
	 *
	 * @since 1.5.0
	 *
	 * @return string|WP_Error 32-char hex identifier, or WP_Error if unavailable.
	 */
	public static function get_anonymous_user_id() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.

		if ( isset( $_COOKIE[ self::ANON_COOKIE_NAME ] ) ) {
			$cookie_value = sanitize_text_field( wp_unslash( $_COOKIE[ self::ANON_COOKIE_NAME ] ) );

			if ( self::is_valid_anon_id( $cookie_value ) ) {
				return $cookie_value;
			}
		}

		if ( ! headers_sent() ) {
			$minted = self::mint_anonymous_cookie();

			if ( ! is_wp_error( $minted ) ) {
				return $minted;
			}
		}

		if ( null !== self::$anon_id_cache ) {
			return self::$anon_id_cache;
		}

		$ip = self::get_client_ip();

		if ( '' === $ip ) {
			return new WP_Error(
				'no_visitor_identity',
				__( 'Cannot determine visitor identity: no cookie and no client IP.', 'wpe-auth-core' )
			);
		}

		$result = self::derive_user_id( $ip );

		if ( ! is_wp_error( $result ) ) {
			self::$anon_id_cache = $result;
		}

		return $result;
	}

	/**
	 * Mint a new anonymous cookie and return the generated ID.
	 *
	 * Extracted so the cookie-creation path can be tested via reflection.
	 *
	 * @since 1.5.0
	 *
	 * @return string|WP_Error 32-char hex identifier, or WP_Error on failure.
	 */
	protected static function mint_anonymous_cookie() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error union.
		try {
			$id = bin2hex( random_bytes( (int) ( self::ANON_ID_LENGTH / 2 ) ) );
		} catch ( \Exception $e ) {
			return new WP_Error(
				'entropy_exhausted',
				__( 'Could not generate anonymous visitor ID: insufficient entropy.', 'wpe-auth-core' )
			);
		}

		$domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';

		/**
		 * Filters the anonymous visitor cookie lifetime.
		 *
		 * @since 1.5.0
		 *
		 * @param int $expiry Cookie lifetime in seconds. Default ANON_COOKIE_EXPIRY_SECONDS.
		 */
		$expiry = max( 1, (int) apply_filters( 'wpe_auth_anon_cookie_expiry', self::ANON_COOKIE_EXPIRY_SECONDS ) );

		$sent = setcookie(
			self::ANON_COOKIE_NAME,
			$id,
			array(
				'expires'  => time() + $expiry,
				'path'     => '/',
				'domain'   => $domain,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		if ( ! $sent ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for cookie delivery failure.
				error_log( 'wpe-auth-core: setcookie() returned false for ' . self::ANON_COOKIE_NAME . '; browser will not receive the cookie.' );
			}

			return new WP_Error(
				'cookie_send_failed',
				__( 'Could not send anonymous visitor cookie.', 'wpe-auth-core' )
			);
		}

		$_COOKIE[ self::ANON_COOKIE_NAME ] = $id;

		return $id;
	}

	/**
	 * Return the client IP from `REMOTE_ADDR` only (ignores spoofable forwarding headers).
	 *
	 * @return string Sanitized IP address, or empty string if unavailable.
	 */
	private static function get_client_ip(): string {
		if ( ! isset( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}

		$ip = trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) );

		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Validates that a value is a well-formed anonymous visitor ID (32 lowercase hex chars).
	 *
	 * @param mixed $value Value to validate.
	 *
	 * @return bool True if valid.
	 */
	private static function is_valid_anon_id( $value ): bool {
		return is_string( $value ) && self::ANON_ID_LENGTH === strlen( $value ) && 1 === preg_match( '/^[0-9a-f]+$/', $value );
	}

	/**
	 * Singleton instance.
	 *
	 * @var Core|null
	 */
	private static $instance = null;

	/**
	 * Crypto component for keypair generation and JWT signing.
	 *
	 * @var Crypto
	 */
	private $crypto;

	/**
	 * Discovery client for oauth-ext authorization server metadata.
	 *
	 * @var Discovery
	 */
	private $discovery;

	/**
	 * HTTP client for auth service API calls.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Token management and caching component.
	 *
	 * @var Token
	 */
	private $token;

	/**
	 * Registration flow handler.
	 *
	 * @var Register
	 */
	private $register;

	/**
	 * Pending-connect transient wrapper.
	 *
	 * @var PendingConnect
	 */
	private $pending_connect;

	/**
	 * Project picker component.
	 *
	 * @var ProjectPicker
	 */
	private $project_picker;

	/**
	 * Gateway JWKS fetch/cache.
	 *
	 * @var GatewayJwks
	 */
	private $gateway_jwks;

	/**
	 * Gateway-signed-JWT verification primitives.
	 *
	 * @var GatewayVerify
	 */
	private $gateway_verify;

	/**
	 * Single-use jti tracking for gateway run tokens.
	 *
	 * @var JtiStore
	 */
	private $jti_store;

	/**
	 * REST authentication provider for gateway run tokens.
	 *
	 * @var GatewayVerifier
	 */
	private $gateway_verifier;

	/**
	 * "Connect WordPress Account" consent-flow handler.
	 *
	 * @var Consent
	 */
	private $consent;

	/**
	 * Audit log writer for consent and ability-execution events.
	 *
	 * @var AuditLog
	 */
	private $audit_log;

	/**
	 * Audit of ability runs made by signed-in WordPress users.
	 *
	 * @var CookieAbilityAudit
	 */
	private $cookie_ability_audit;

	/**
	 * Outbound site heartbeat and ability synchronization.
	 *
	 * @var Heartbeat
	 */
	private $heartbeat;

	/**
	 * Platform-provisioned credential import.
	 *
	 * @var Platform
	 */
	private $platform;

	/**
	 * Returns the singleton instance.
	 *
	 * @return Core
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor. Initializes sub-components and registers hooks.
	 *
	 * Private to enforce the singleton pattern.
	 */
	private function __construct() {
		$this->crypto          = new Crypto();
		$this->discovery       = new Discovery( self::oauth_ext_base_url() );
		$this->client          = new Client( self::catalog_url() );
		$this->register        = new Register( $this->crypto, $this->client, $this->discovery );
		$this->platform        = new Platform(
			static function (): Register {
				return new Register( new Crypto(), new Client( self::catalog_url() ), new Discovery( self::oauth_ext_base_url() ) );
			}
		);
		$this->token           = new Token( $this->crypto, $this->client, $this->discovery );
		$this->heartbeat       = new Heartbeat( $this->client, $this->token );
		$this->pending_connect = new PendingConnect();
		$this->project_picker  = new ProjectPicker();
		$this->project_picker->init_hooks();
		( new ConnectionMilestones() )->init_hooks();

		$this->gateway_jwks   = new GatewayJwks( $this->client );
		$this->gateway_verify = new GatewayVerify();
		$this->jti_store      = new JtiStore();

		$this->gateway_verifier = new GatewayVerifier(
			new RestRouteMatcher(),
			$this->gateway_jwks,
			$this->gateway_verify,
			$this->jti_store
		);

		$this->consent   = new Consent( $this, $this->gateway_jwks, $this->gateway_verify );
		$this->audit_log = new AuditLog();

		// Signed-in browser runs bypass GatewayVerifier, so audit them separately.
		$this->cookie_ability_audit = new CookieAbilityAudit( $this->gateway_verifier );

		$this->init_hooks();
	}

	/**
	 * Resolve the active oauth-ext authorization server URL.
	 *
	 * @return string
	 */
	public static function oauth_ext_base_url() {
		$override = (string) get_option( 'wpe_auth_oauth_ext_base_url', '' );

		if ( '' !== $override ) {
			$validated = UrlValidator::validate( $override, 'oauth-ext' );

			if ( ! is_wp_error( $validated ) ) {
				return $override;
			}

			self::log_url_validation_failure( 'wpe_auth_oauth_ext_base_url', $validated );
		}

		$env = self::environments()[ self::active_environment() ];

		return $env['oauth_ext_base_url'];
	}

	/**
	 * Resolve the active registration site catalog URL.
	 *
	 * @return string
	 */
	public static function catalog_url() {
		$override = (string) get_option( 'wpe_auth_service_url', '' );

		if ( '' !== $override ) {
			$validated = UrlValidator::validate( $override, 'catalog' );

			if ( ! is_wp_error( $validated ) ) {
				return $override;
			}

			self::log_url_validation_failure( 'wpe_auth_service_url', $validated );
		}

		$env = self::environments()[ self::active_environment() ];

		return $env['catalog_url'];
	}

	/**
	 * Resolve the active AI gateway URL.
	 *
	 * @return string
	 */
	public static function gateway_url() {
		$override = (string) get_option( 'wpe_ai_gateway_url', '' );

		if ( '' !== $override ) {
			$validated = UrlValidator::validate( $override, 'gateway' );

			if ( ! is_wp_error( $validated ) ) {
				return $override;
			}

			self::log_url_validation_failure( 'wpe_ai_gateway_url', $validated );
		}

		$env = self::environments()[ self::active_environment() ];

		return $env['gateway_url'];
	}

	/**
	 * Resolve the active user-facing console URL.
	 *
	 * @return string
	 */
	public static function console_url() {
		$override = (string) get_option( 'wpe_auth_console_url', '' );

		if ( '' !== $override ) {
			$validated = UrlValidator::validate( $override, 'console' );

			if ( ! is_wp_error( $validated ) ) {
				return $override;
			}

			self::log_url_validation_failure( 'wpe_auth_console_url', $validated );
		}

		$env = self::environments()[ self::active_environment() ];

		return $env['console_url'];
	}

	/**
	 * Resolve the active user-facing Portal origin.
	 *
	 * @return string
	 */
	public static function portal_url() {
		$env = self::environments()[ self::active_environment() ];

		return $env['portal_url'];
	}

	/**
	 * Resolve the Portal path for this site's AI surface.
	 *
	 * Falls back to `/ai/overview` off WP Engine hosting because `/ai` 404s.
	 *
	 * @param string|null $install_name Install slug, null to read `PWP_NAME`, or '' for `/ai/overview`.
	 * @return string
	 */
	public static function portal_ai_url( ?string $install_name = null ) {
		$base = rtrim( self::portal_url(), '/' );

		if ( null === $install_name ) {
			$install_name = ( defined( 'PWP_NAME' ) && is_string( PWP_NAME ) && '' !== PWP_NAME )
				? PWP_NAME
				: '';
		}

		if ( '' !== $install_name ) {
			return $base . '/installs/' . rawurlencode( $install_name ) . '/ai';
		}

		return $base . '/ai/overview';
	}

	/**
	 * Log a URL validation failure.
	 *
	 * @param string   $option_name The wp_options key that failed validation.
	 * @param WP_Error $error       The validation error.
	 *
	 * @return void
	 */
	private static function log_url_validation_failure( string $option_name, WP_Error $error ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant validation failures.
			error_log(
				sprintf(
					'[wpe-auth-core] URL validation failed for %s: %s (code: %s)',
					$option_name,
					$error->get_error_message(),
					$error->get_error_code()
				)
			);
		}
	}

	/**
	 * Register all core hooks.
	 *
	 * @return void
	 */
	private function init_hooks() {
		$this->register->init_hooks();
		Connect::instance()->init_hooks();
		$this->gateway_verifier->init_hooks();
		$this->consent->init_hooks();
		$this->audit_log->init_hooks();
		$this->cookie_ability_audit->init_hooks();
		$this->heartbeat->init_hooks();
		$this->platform->init_hooks();
		( new SaltHealthCheck() )->init_hooks();

		$this->maybe_migrate_keypair_format();
		$this->maybe_migrate_private_key();
		$this->maybe_migrate_hmac_secret();
		$this->maybe_drop_deprecated_options();
		$this->maybe_fix_autoload_options();
	}

	/**
	 * Disable autoload on security-sensitive options.
	 *
	 * Uses direct `$wpdb->update()` because `update_option()` skips the write
	 * when the option value is unchanged.
	 *
	 * @return void
	 */
	private function maybe_fix_autoload_options() {
		static $ran = false;

		if ( $ran || '1' === get_option( 'wpe_auth_autoload_migrated', '' ) ) {
			return;
		}

		$ran = true;

		global $wpdb;

		$sensitive = array(
			'wpe_auth_private_key',
			'wpe_auth_client_id',
			'wpe_auth_key_id',
			'wpe_auth_account_id',
			'wpe_auth_site_hmac_secret',
		);

		$all_ok = true;
		foreach ( $sensitive as $option_name ) {
			if ( ! $this->disable_option_autoload( $wpdb, $option_name ) ) {
				$all_ok = false;
			}
		}

		if ( $all_ok ) {
			// Autoload the migration flag so subsequent checks hit alloptions.
			update_option( 'wpe_auth_autoload_migrated', '1', true );
		}
	}

	/**
	 * Flip the autoload column to 'off' for one option row.
	 *
	 * @param \wpdb  $wpdb        WordPress database instance.
	 * @param string $option_name Option to check.
	 * @return bool True if already off or updated, false on DB error.
	 */
	private function disable_option_autoload( $wpdb, string $option_name ): bool {
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$option_name
			)
		);

		// Autoloaded values across WP versions (pre-6.6 'yes'; 6.6+ 'on'/'auto*').
		$autoloaded = array( 'yes', 'on', 'auto-on', 'auto' );
		if ( null === $row || ! in_array( $row->autoload, $autoloaded, true ) ) {
			return true;
		}

		$updated = $wpdb->update(
			$wpdb->options,
			array( 'autoload' => 'off' ),
			array( 'option_name' => $option_name )
		);

		if ( false === $updated ) {
			return false;
		}

		wp_cache_delete( $option_name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		return true;
	}

	/**
	 * Delete superseded wp_options rows on upgrade.
	 *
	 * @return void
	 */
	private function maybe_drop_deprecated_options() {
		foreach ( array( 'wpe_auth_oauth_ext_resource', 'wpe_auth_oauth_ext_scope', 'wpe_auth_token_expires_at' ) as $deprecated ) {
			if ( false !== get_option( $deprecated, false ) ) {
				delete_option( $deprecated );
			}
		}
	}

	/**
	 * Clear credentials when the stored keypair format version mismatches.
	 *
	 * @return void
	 */
	private function maybe_migrate_keypair_format() {
		if ( self::KEYPAIR_PLAINTEXT_VERSION === (string) get_option( 'wpe_auth_keypair_format_version', '' ) ) {
			return;
		}

		if ( ! empty( get_option( 'wpe_auth_private_key', '' ) ) ) {
			self::clear_registration();
		}

		update_option( 'wpe_auth_keypair_format_version', self::KEYPAIR_PLAINTEXT_VERSION, false );
	}

	/**
	 * Encrypt unencrypted private keys, or clear credentials if legacy CBC or encryption fails.
	 *
	 * @return void
	 */
	private function maybe_migrate_private_key() {
		$stored = get_option( 'wpe_auth_private_key', '' );

		if ( empty( $stored ) ) {
			return;
		}

		if ( 0 === strpos( $stored, Crypto::ENCRYPTED_PREFIX_V2 ) ) {
			return;
		}

		// Legacy CBC v1 has no decrypt path; clear to force re-registration.
		if ( 0 === strpos( $stored, Crypto::ENCRYPTED_PREFIX ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Legacy CBC-encrypted private key found; clearing credentials to force re-registration with GCM encryption.' );
			self::clear_registration();
			return;
		}

		$encrypted = Crypto::encrypt_private_key( $stored );

		if ( is_wp_error( $encrypted ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Could not encrypt plaintext private key during migration (' . $encrypted->get_error_code() . '). Clearing credentials to force re-registration.' );
			self::clear_registration();
		} else {
			update_option( 'wpe_auth_private_key', $encrypted, false );
		}
	}

	/**
	 * Encrypt an unencrypted site HMAC secret, or delete it if corrupt.
	 *
	 * @return void
	 */
	private function maybe_migrate_hmac_secret() {
		$stored = get_option( 'wpe_auth_site_hmac_secret', '' );

		if ( ! is_string( $stored ) || '' === $stored || 0 === strpos( $stored, Crypto::ENCRYPTED_HMAC_SECRET_PREFIX ) ) {
			return;
		}

		if ( self::HMAC_SECRET_HEX_LENGTH !== strlen( $stored ) || ! ctype_xdigit( $stored ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Corrupt wpe_auth_site_hmac_secret found during migration; clearing to force re-registration.' );
			delete_option( 'wpe_auth_site_hmac_secret' );
			return;
		}

		$encrypted = Crypto::encrypt_hmac_secret( strtolower( $stored ) );

		if ( is_wp_error( $encrypted ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Could not encrypt plaintext site_hmac_secret during migration (' . $encrypted->get_error_code() . ').' );
			return;
		}

		update_option( 'wpe_auth_site_hmac_secret', $encrypted, false );
	}

	/**
	 * Idempotent activation routine for schema setup and keypair generation.
	 *
	 * @return void
	 */
	public static function activate() {
		// Always run table setup; it is independent of keypair state.
		( new JtiStore() )->activate();
		( new AuditLog() )->activate();

		if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
			return;
		}

		$existing_private_key = get_option( 'wpe_auth_private_key' );

		if ( ! empty( $existing_private_key ) ) {
			return;
		}

		$crypto  = new Crypto();
		$keypair = $crypto->generate_keypair();

		if ( is_wp_error( $keypair ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for activation failures.
			error_log( 'wpe-auth-core: Keypair generation failed during plugin activation: ' . $keypair->get_error_message() );
			return;
		}

		$encrypted = Crypto::encrypt_private_key( $keypair['private_key'] );

		if ( is_wp_error( $encrypted ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for activation failures.
			error_log( 'wpe-auth-core: Could not encrypt keypair during plugin activation (' . $encrypted->get_error_code() . ').' );
			return;
		}

		update_option( 'wpe_auth_private_key', $encrypted, false );
		update_option( 'wpe_auth_public_key', $keypair['public_key'], false );
		update_option( 'wpe_auth_algorithm', $keypair['algorithm'], false );
		update_option( 'wpe_auth_keypair_format_version', self::KEYPAIR_PLAINTEXT_VERSION, false );
		RegisteredFlag::store_unset();
	}

	/**
	 * Disconnect at an admin's request: revoke the registration with WP Engine,
	 * then forget it locally. When WP Engine cannot be reached nothing local is
	 * cleared, so the site is not stranded and the admin can retry.
	 *
	 * @since 1.16.0
	 *
	 * @return true|WP_Error True once disconnected; WP_Error with the site still connected.
	 */
	public static function disconnect() {
		$deregistered = self::deregister_catalog( (string) get_option( 'wpe_auth_client_id', '' ) );

		if ( is_wp_error( $deregistered ) ) {
			return $deregistered;
		}

		self::forget_connection();

		return true;
	}

	/**
	 * Clear the local registration as an admin's choice, without calling WP
	 * Engine. When the site was connected with the platform credentials, they
	 * do not reconnect it afterwards; disconnecting another client leaves the
	 * platform credentials free to connect the site.
	 *
	 * @since 1.16.0
	 *
	 * @param bool $opt_out_of_platform Opt out of the platform credentials whichever
	 *                                  client was connected, as choosing another
	 *                                  environment does.
	 *
	 * @return void
	 */
	public static function forget_connection( bool $opt_out_of_platform = false ) {
		if ( $opt_out_of_platform || Platform::holds_platform_client() ) {
			Platform::record_opt_out();
		}

		self::clear_registration();
	}

	/**
	 * Revoke the site's registration catalog row and oauth-ext client.
	 *
	 * Call before clear_registration() and only clear credentials on true;
	 * revokes the catalog row before archiving the oauth-ext client so transient
	 * catalog failures remain retryable.
	 *
	 * @since 1.8.0 Returns true|WP_Error and revokes catalog before oauth-ext client.
	 *
	 * @param string $client_id The oauth-ext client_id to deregister.
	 *
	 * @return true|WP_Error True once revoked or unrecoverable; WP_Error if retryable.
	 */
	public static function deregister_catalog( string $client_id ) {
		if ( '' === $client_id ) {
			return new WP_Error(
				'deregister_missing_client_id',
				__( 'No site registration to deregister.', 'wpe-auth-core' )
			);
		}

		$instance = self::instance();

		// Snapshot before get_token(), which may clear options on site-copy detection.
		$rat_encrypted           = (string) get_option( 'wpe_auth_registration_access_token', '' );
		$registration_client_uri = (string) get_option( 'wpe_auth_registration_client_uri', '' );

		$token = $instance->token()->get_token();

		if ( is_wp_error( $token ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: could not obtain token for catalog deregister: ' . $token->get_error_code() );

			if ( ! self::is_terminal_token_error( $token ) ) {
				// Transient failure: keep the credential intact so a retry can still reach the catalog.
				return $token;
			}

			// Terminal failure: credential is unusable, so revoke client best-effort and unblock local disconnect.
			self::revoke_oauth_ext_client_if_credentials_present( $instance, $rat_encrypted, $registration_client_uri );

			return true;
		}

		$catalog_result = self::deregister_catalog_row( $instance, $token, $client_id );

		if ( is_wp_error( $catalog_result ) ) {
			return $catalog_result;
		}

		self::revoke_oauth_ext_client_if_credentials_present( $instance, $rat_encrypted, $registration_client_uri );

		return true;
	}

	/**
	 * Whether a get_token() error means no retry can ever succeed.
	 *
	 * Defaults to false (transient) when unsure: destroying a working credential
	 * strands the registration, whereas a failed retry is recoverable.
	 *
	 * @since 1.8.0
	 *
	 * @param WP_Error $error Error returned by get_token().
	 *
	 * @return bool True when the failure is unrecoverable.
	 */
	private static function is_terminal_token_error( WP_Error $error ): bool {
		$code = $error->get_error_code();

		if ( 'auth_service_error' === $code ) {
			return self::is_terminal_auth_status( $error );
		}

		return in_array(
			$code,
			array(
				'wpe_auth_site_copied',
				'wpe_auth_not_registered',
				'wpe_auth_missing_credentials',
				'wpe_auth_token_missing_site_scope',
				'sodium_unavailable',
				'jwt_signing_failed',
			),
			true
		);
	}

	/**
	 * Whether an oauth-ext non-2xx status permanently rejects the credential.
	 *
	 * Treats missing status codes as transient to avoid destroying a working credential.
	 *
	 * @since 1.8.0
	 *
	 * @param WP_Error $error Error carrying an `auth_service_error` code.
	 *
	 * @return bool True when the status means a retry is pointless.
	 */
	private static function is_terminal_auth_status( WP_Error $error ): bool {
		$data = $error->get_error_data();

		if ( ! is_array( $data ) || ! isset( $data['status_code'] ) ) {
			return false;
		}

		$status = (int) $data['status_code'];

		// 408 and 429 are retryable 4xx responses.
		if ( 408 === $status || 429 === $status ) {
			return false;
		}

		return $status >= 400 && $status < 500;
	}

	/**
	 * Revoke the oauth-ext client registration when RAT/URI credentials are stored.
	 *
	 * @param Core   $instance                Auth core instance.
	 * @param string $rat_encrypted           Encrypted registration access token.
	 * @param string $registration_client_uri RFC 7592 client management URI.
	 *
	 * @return void
	 */
	private static function revoke_oauth_ext_client_if_credentials_present(
		Core $instance,
		string $rat_encrypted,
		string $registration_client_uri
	): void {
		if ( '' === $rat_encrypted || '' === $registration_client_uri ) {
			return;
		}

		$rat = Crypto::decrypt_private_key( $rat_encrypted );

		if ( '' === $rat ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: could not decrypt registration_access_token for oauth-ext revoke' );
			return;
		}

		$revoke_result = $instance->client()->revoke_oauth_ext_client( $registration_client_uri, $rat );

		if ( ! is_wp_error( $revoke_result ) ) {
			return;
		}

		$revoke_data   = $revoke_result->get_error_data();
		$revoke_status = is_array( $revoke_data ) && isset( $revoke_data['status_code'] )
			? ' HTTP ' . (int) $revoke_data['status_code']
			: '';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
		error_log( 'wpe-auth-core: oauth-ext client revoke failed: ' . $revoke_result->get_error_code() . $revoke_status );
	}

	/**
	 * Notify the registration catalog to flip the row to revoked.
	 *
	 * @param Core   $instance  Auth core instance.
	 * @param string $token     Site access token.
	 * @param string $client_id OAuth client ID.
	 *
	 * @return true|WP_Error True on success, the underlying WP_Error on failure.
	 */
	private static function deregister_catalog_row( Core $instance, string $token, string $client_id ) {
		$catalog_result = $instance->client()->deregister_site_catalog( $token, $client_id );

		if ( is_wp_error( $catalog_result ) ) {
			$catalog_data   = $catalog_result->get_error_data();
			$catalog_status = is_array( $catalog_data ) && isset( $catalog_data['status_code'] )
				? ' HTTP ' . (int) $catalog_data['status_code']
				: '';
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: catalog deregister failed: ' . $catalog_result->get_error_code() . $catalog_status );

			return $catalog_result;
		}

		return true;
	}

	/**
	 * Clear all registration credentials, tokens, and related state.
	 *
	 * @return void
	 */
	public static function clear_registration() {
		$options = array(
			// Gateway keys site_id per account; a stale value 404s after reconnecting to a new account.
			'wpe_auth_site_id',
			'wpe_auth_key_id',
			'wpe_auth_private_key',
			'wpe_auth_public_key',
			'wpe_auth_algorithm',
			'wpe_auth_registered_site_url',
			'wpe_auth_registration_access_token',
			'wpe_auth_registration_client_uri',
			'wpe_auth_account_id',
			'wpe_auth_known_scopes',
			// Per-client scope pin must not survive into a new registration.
			Token::CLIENT_SCOPE_OPTION,
			'wpe_auth_token_expires_at',
			'wpe_auth_project_id',
			'wpe_auth_project_name',
			'wpe_auth_site_hmac_secret',
			Heartbeat::OPTION_LAST_ATTEMPT,
			Heartbeat::OPTION_LAST_SUCCESS,
			Heartbeat::OPTION_LOCK,
			Heartbeat::OPTION_DIRTY,
			Heartbeat::OPTION_HASH,
			Heartbeat::OPTION_LAST_SYNC,
			Heartbeat::OPTION_REVOCATION_REASON,
			// The stored registration is gone, so it is no longer the platform's.
			// The opt-out is deliberately kept: it records an admin's choice.
			Platform::OPTION_IMPORTED,
			Platform::OPTION_RESYNC,
		);

		foreach ( $options as $option ) {
			delete_option( $option );
		}

		// Keep flag and client ID rows empty rather than deleting (avoids stale notoptions cache; see RegisteredFlag).
		RegisteredFlag::store_unset();

		delete_transient( Token::TRANSIENT_KEY );

		// Deliberately not in $options: first_connected_at must survive disconnects.
		ConnectionMilestones::record( false );

		self::clear_level2_local_cache();

		self::$anon_id_cache = null;

		$crypto  = new Crypto();
		$keypair = $crypto->generate_keypair();

		if ( is_wp_error( $keypair ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Failed to generate replacement keypair after clearing registration: ' . $keypair->get_error_message() );
		} else {
			$encrypted = Crypto::encrypt_private_key( $keypair['private_key'] );

			if ( is_wp_error( $encrypted ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
				error_log( 'wpe-auth-core: Could not encrypt newly generated private key after clearing registration (' . $encrypted->get_error_code() . '). Re-registration will be required once encryption is available.' );
			} else {
				update_option( 'wpe_auth_private_key', $encrypted, false );
				update_option( 'wpe_auth_public_key', $keypair['public_key'], false );
				update_option( 'wpe_auth_algorithm', $keypair['algorithm'], false );
				update_option( 'wpe_auth_keypair_format_version', self::KEYPAIR_PLAINTEXT_VERSION, false );
			}
		}
	}

	/**
	 * Clear per-user Level 2 ("Connect WordPress Account") UI cache.
	 *
	 * @return void
	 */
	public static function clear_level2_local_cache(): void {
		delete_metadata( 'user', 0, Consent::WP_ACCOUNT_CONNECTED_META_KEY, '', true );
	}

	/**
	 * Check whether any other plugin sharing the vendor-lib is active.
	 *
	 * Used by uninstall handlers to avoid clearing shared auth data
	 * while a sibling plugin still needs it.
	 *
	 * @param string $caller Plugin basename of the caller (e.g. 'wpe-auth/wpe-auth.php').
	 * @return bool True if at least one sibling is active.
	 */
	public static function has_active_sibling( string $caller ): bool {
		/**
		 * Filters the list of plugins that share wpe-auth-core.
		 *
		 * @param array<int, string> $family Plugin basenames (e.g. 'wpe-auth/wpe-auth.php').
		 */
		$family = (array) apply_filters( 'wpe_auth_core_family_plugins', array() );
		$active = (array) get_option( 'active_plugins', array() );

		// Include network-activated siblings so uninstalling a per-site plugin does not wipe shared auth.
		if ( is_multisite() ) {
			$sitewide = (array) get_site_option( 'active_sitewide_plugins', array() );
			$active   = array_merge( $active, array_keys( $sitewide ) );
		}

		foreach ( $family as $plugin ) {
			if ( $plugin !== $caller && in_array( $plugin, $active, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Clear all plugin data including service configuration.
	 *
	 * @return void
	 */
	public static function clear_all() {
		self::clear_registration();

		self::flush_discovery_cache();

		( new JtiStore() )->uninstall();
		( new AuditLog() )->uninstall();

		$uninstall_options = array(
			'wpe_auth_private_key',
			'wpe_auth_public_key',
			'wpe_auth_algorithm',
			'wpe_auth_service_url',
			'wpe_auth_service_public_url',
			'wpe_auth_active_environment',
			'wpe_auth_oauth_ext_base_url',
			'wpe_auth_console_url',
			'wpe_ai_gateway_url',
			'wpe_auth_dismissed_scopes',
			'wpe_auth_keypair_format_version',
			'wpe_auth_auto_installed_plugins',
			'wpe_auth_install_failures',
			'wpe_auth_auto_install_enabled',
			'wpe_auth_pending_installs',
			'wpe_auth_autoload_migrated',
			'wpe_auth_lifecycle_buffer',
			'wpe_auth_copy_detected',
			// clear_registration() keeps these rows empty; uninstall removes them.
			'wpe_auth_registered',
			'wpe_auth_client_id',
			ConnectionMilestones::OPTION,
			// Uninstalling is a clean slate: a reinstall on a WP Engine-hosted
			// install connects itself again, even after an earlier disconnect.
			Platform::OPTION_OPT_OUT,
			Platform::OPTION_IMPORTED,
			Platform::OPTION_RESYNC,
			Platform::OPTION_FAILED,
			Platform::LOCK_OPTION,
		);

		foreach ( $uninstall_options as $option ) {
			delete_option( $option );
		}

		delete_transient( Platform::BACKOFF_TRANSIENT );

		LifecycleBuffer::clear_install_dedupes();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk-delete of per-user transients during uninstall; no WP API equivalent for wildcard transient deletion.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_wpe_auth_admin_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_wpe_auth_admin_' ) . '%'
			)
		);
	}

	/**
	 * Drop the cached oauth-ext discovery document.
	 *
	 * @return void
	 */
	public static function flush_discovery_cache() {
		$baseurl = self::oauth_ext_base_url();

		if ( '' === $baseurl ) {
			return;
		}

		delete_transient( Discovery::TRANSIENT_PREFIX . md5( rtrim( $baseurl, '/' ) ) );
	}

	/**
	 * Returns the Crypto sub-component.
	 *
	 * @return Crypto
	 */
	public function crypto() {
		return $this->crypto;
	}

	/**
	 * Returns the Discovery sub-component.
	 *
	 * @return Discovery
	 */
	public function discovery() {
		return $this->discovery;
	}

	/**
	 * Returns the HTTP Client sub-component.
	 *
	 * @return Client
	 */
	public function client() {
		return $this->client;
	}

	/**
	 * Returns the Token sub-component.
	 *
	 * @return Token
	 */
	public function token() {
		return $this->token;
	}

	/**
	 * Pending-connect transient wrapper accessor.
	 *
	 * @return PendingConnect
	 */
	public function pending_connect(): PendingConnect {
		return $this->pending_connect;
	}

	/**
	 * Project picker component accessor.
	 *
	 * @return ProjectPicker
	 */
	public function project_picker(): ProjectPicker {
		return $this->project_picker;
	}

	/**
	 * Returns the Register sub-component.
	 *
	 * @return Register
	 */
	public function register() {
		return $this->register;
	}

	/**
	 * Gateway JWKS fetch/cache accessor.
	 *
	 * @return GatewayJwks
	 */
	public function gateway_jwks(): GatewayJwks {
		return $this->gateway_jwks;
	}

	/**
	 * Single-use jti tracking accessor.
	 *
	 * @return JtiStore
	 */
	public function jti_store(): JtiStore {
		return $this->jti_store;
	}

	/**
	 * "Connect WordPress Account" consent-flow handler accessor.
	 *
	 * @return Consent
	 */
	public function consent(): Consent {
		return $this->consent;
	}

	/**
	 * Audit log writer accessor.
	 *
	 * @return AuditLog
	 */
	public function audit_log(): AuditLog {
		return $this->audit_log;
	}

	/**
	 * Outbound heartbeat accessor.
	 *
	 * @since 1.8.0
	 *
	 * @return Heartbeat
	 */
	public function heartbeat(): Heartbeat {
		return $this->heartbeat;
	}

	/**
	 * Returns the platform-provisioned credential import.
	 *
	 * @since 1.16.0
	 *
	 * @return Platform
	 */
	public function platform(): Platform {
		return $this->platform;
	}

	/**
	 * Re-point the shared discovery and catalog client at the environment
	 * active_environment() names now. They are built once per request, and a
	 * platform import can change the answer mid-request.
	 *
	 * @since 1.16.0
	 *
	 * @return void
	 */
	public function align_transports() {
		$this->discovery->rebase( self::oauth_ext_base_url() );
		$this->client->rebase( self::catalog_url() );
	}
}
