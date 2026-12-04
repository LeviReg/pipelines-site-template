<?php
/**
 * Connects a WP Engine-hosted install from its platform credentials.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Imports the platform credentials (PlatformCredentials) as the site's own
 * connection, with no Connect step. The import writes the same options as the
 * interactive connect, so the rest of the library works unchanged. Rules and
 * rationale: the wpe-auth-core README, "Platform-provisioned credentials".
 *
 * @since 1.16.0
 */
class Platform {

	/**
	 * Option holding the client_id imported from the constants; present only
	 * while the stored registration is the platform's.
	 *
	 * @var string
	 */
	const OPTION_IMPORTED = 'wpe_auth_platform_client_id';

	/**
	 * Option holding the client_id an admin disconnected.
	 *
	 * @var string
	 */
	const OPTION_OPT_OUT = 'wpe_auth_platform_opt_out';

	/**
	 * Option asking the next import pass to re-register the platform client.
	 *
	 * @var string
	 */
	const OPTION_RESYNC = 'wpe_auth_platform_resync';

	/**
	 * Transient holding off retries after a failed import.
	 *
	 * @var string
	 */
	const BACKOFF_TRANSIENT = 'wpe_auth_platform_import_backoff';

	/**
	 * Seconds to wait after a failed import, so a broken credential or an
	 * oauth-ext outage costs one request per interval, not one per page load.
	 *
	 * @var int
	 */
	const BACKOFF_SECONDS = 900;

	/**
	 * Option holding the client_id whose last import failed, until one succeeds.
	 *
	 * @var string
	 */
	const OPTION_FAILED = 'wpe_auth_platform_import_failed';

	/**
	 * Option holding the import lock's expiry time.
	 *
	 * @var string
	 */
	const LOCK_OPTION = 'wpe_auth_platform_import_lock';

	/**
	 * Seconds a lock stays held. Covers the HTTP timeouts of discovery, mint,
	 * project lookup and creation, and both register attempts.
	 *
	 * @var int
	 */
	const LOCK_SECONDS = 180;

	/**
	 * Builds the registration component an import mints and registers with.
	 *
	 * @var callable(): Register
	 */
	private $register_factory;

	/**
	 * Whether an import is running in this request.
	 *
	 * @var bool
	 */
	private static $importing = false;

	/**
	 * Constructor.
	 *
	 * @param callable(): Register $register_factory Builds a registration component
	 *                                               from the URLs current when called.
	 */
	public function __construct( callable $register_factory ) {
		$this->register_factory = $register_factory;
	}

	/**
	 * Import on admin and cron requests only, never on front-end page views.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'admin_init', array( $this, 'maybe_import' ) );
		add_action( 'wp_loaded', array( $this, 'maybe_import_on_cron' ) );
	}

	/**
	 * Run the import from a cron request.
	 *
	 * @return void
	 */
	public function maybe_import_on_cron() {
		if ( wp_doing_cron() ) {
			$this->maybe_import();
		}
	}

	/**
	 * Import when there is something to import and no failure of this client
	 * is backing off. Never on admin-ajax, which logged-out visitors can reach.
	 *
	 * @return void
	 */
	public function maybe_import() {
		if ( wp_doing_ajax() ) {
			return;
		}

		$client_id = PlatformCredentials::client_id();

		if ( '' === $client_id || get_transient( self::BACKOFF_TRANSIENT ) === $client_id ) {
			return;
		}

		$credentials = PlatformCredentials::read();

		// needs_import() treats unusable credentials as absent; say why once
		// per backoff so bad provisioning can be diagnosed from the site.
		if ( is_wp_error( $credentials ) ) {
			set_transient( self::BACKOFF_TRANSIENT, $client_id, self::BACKOFF_SECONDS );
			self::log( 'platform credentials are unusable (' . $credentials->get_error_code() . '): ' . $credentials->get_error_message() );

			return;
		}

		if ( ! self::needs_import() ) {
			return;
		}

		$lock = self::acquire_lock();

		if ( '' === $lock ) {
			return;
		}

		try {
			$result = $this->import();
		} finally {
			// Leave a lock another request took over after ours expired. Read
			// the row, not the value add_option() cached for this request.
			wp_cache_delete( self::LOCK_OPTION, 'options' );

			if ( get_option( self::LOCK_OPTION, '' ) === $lock ) {
				delete_option( self::LOCK_OPTION );
			}
		}

		if ( is_wp_error( $result ) ) {
			set_transient( self::BACKOFF_TRANSIENT, $client_id, self::BACKOFF_SECONDS );
			update_option( self::OPTION_FAILED, $client_id, false );
			// A different client the site is connected with takes charge again.
			Core::instance()->align_transports();
		}
	}

	/**
	 * Take the import lock so concurrent requests (admin pages, admin-ajax,
	 * cron) rarely import in parallel. It is best effort: add_option() checks
	 * then upserts, so two requests in the same instant can both take it, and
	 * a duplicate import is harmless (the registration upsert and default
	 * project creation are idempotent). A lock past its expiry is abandoned.
	 *
	 * @return string The lock value this request holds, or '' when it holds none.
	 */
	private static function acquire_lock(): string {
		$value = ( time() + self::LOCK_SECONDS ) . ':' . bin2hex( random_bytes( 8 ) );

		// A stale notoptions entry would make add_option() skip its existence check.
		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && isset( $notoptions[ self::LOCK_OPTION ] ) ) {
			unset( $notoptions[ self::LOCK_OPTION ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}

		$taken = add_option( self::LOCK_OPTION, $value, '', false );

		if ( ! $taken && (int) get_option( self::LOCK_OPTION, '' ) <= time() ) {
			delete_option( self::LOCK_OPTION );
			$taken = add_option( self::LOCK_OPTION, $value, '', false );
		}

		return $taken ? $value : '';
	}

	/**
	 * Whether to import now: the credentials are usable, not opted out, and
	 * the stored registration is missing, another client's, has no project,
	 * or is waiting to re-register after a URL or salt change.
	 *
	 * @return bool
	 */
	public static function needs_import(): bool {
		$credentials = PlatformCredentials::read();

		if ( ! is_array( $credentials ) || self::opted_out( $credentials['client_id'] ) ) {
			return false;
		}

		if ( ! RegisteredFlag::is_set() || (string) get_option( 'wpe_auth_client_id', '' ) !== $credentials['client_id'] ) {
			return true;
		}

		// The client was committed but the import stopped before marking it
		// (registration commits before storing the HMAC secret, which can fail).
		if ( (string) get_option( self::OPTION_IMPORTED, '' ) !== $credentials['client_id'] ) {
			return true;
		}

		if ( '' === (string) get_option( 'wpe_auth_project_id', '' ) ) {
			return true;
		}

		return (bool) get_option( self::OPTION_RESYNC, false );
	}

	/**
	 * Whether the stored registration is the platform's client.
	 *
	 * @return bool
	 */
	public static function is_managed(): bool {
		$client_id = PlatformCredentials::client_id();

		return '' !== $client_id
			&& RegisteredFlag::is_set()
			&& (string) get_option( 'wpe_auth_client_id', '' ) === $client_id
			&& (string) get_option( self::OPTION_IMPORTED, '' ) === $client_id;
	}

	/**
	 * Whether the stored registration is the platform client, imported fully
	 * or not. Decides whether a disconnect or revocation is about that client.
	 *
	 * @return bool
	 */
	public static function holds_platform_client(): bool {
		$client_id = PlatformCredentials::client_id();

		return '' !== $client_id
			&& RegisteredFlag::is_set()
			&& (string) get_option( 'wpe_auth_client_id', '' ) === $client_id;
	}

	/**
	 * Whether the platform credentials decide which environment this site
	 * talks to: usable and not opted out. From a failed import of this client
	 * until one succeeds, a different client the site is connected with keeps
	 * its stored environment outside the import itself, so broken platform
	 * credentials cannot take a working connection down with them. Before the
	 * first attempt the platform environment applies, since an import is due.
	 *
	 * @return bool
	 */
	public static function drives_environment(): bool {
		$credentials = PlatformCredentials::read();

		if ( ! is_array( $credentials ) || self::opted_out( $credentials['client_id'] ) ) {
			return false;
		}

		if ( self::$importing ) {
			return true;
		}

		$other_connection = RegisteredFlag::is_set() && (string) get_option( 'wpe_auth_client_id', '' ) !== $credentials['client_id'];

		return ! ( $other_connection && (string) get_option( self::OPTION_FAILED, '' ) === $credentials['client_id'] );
	}

	/**
	 * Remember that an admin disconnected the platform client, so the import
	 * does not reconnect the site behind their back. Call before clearing the
	 * registration. Uninstalling (Core::clear_all()) forgets it.
	 *
	 * @return void
	 */
	public static function record_opt_out() {
		$client_id = PlatformCredentials::client_id();

		if ( '' !== $client_id ) {
			update_option( self::OPTION_OPT_OUT, $client_id, false );
		}

		delete_option( self::OPTION_IMPORTED );
		delete_option( self::OPTION_RESYNC );
	}

	/**
	 * Forget the opt-out so the next import pass reconnects the site.
	 *
	 * @return void
	 */
	public static function clear_opt_out() {
		delete_option( self::OPTION_OPT_OUT );
		delete_transient( self::BACKOFF_TRANSIENT );
	}

	/**
	 * Whether an admin disconnected this client.
	 *
	 * @param string $client_id Client the constants name.
	 *
	 * @return bool
	 */
	public static function opted_out( string $client_id ): bool {
		return '' !== $client_id && (string) get_option( self::OPTION_OPT_OUT, '' ) === $client_id;
	}

	/**
	 * Ask the next import pass to re-register the platform client.
	 *
	 * @return void
	 */
	public static function request_resync() {
		update_option( self::OPTION_RESYNC, true, false );
	}

	/**
	 * Mint with the platform credentials, register with a project, and commit
	 * the credentials as the site's own. The platform credentials choose the
	 * environment for the length of the call, even while another client's
	 * stored environment applies to the rest of the site.
	 *
	 * @return true|WP_Error
	 */
	public function import() {
		self::$importing = true;
		// Registration callbacks use Core's shared components.
		Core::instance()->align_transports();

		try {
			return $this->import_credentials( ( $this->register_factory )() );
		} finally {
			self::$importing = false;
			Core::instance()->align_transports();
		}
	}

	/**
	 * The import itself; see import().
	 *
	 * @param Register $register Registration component built for this import.
	 *
	 * @return true|WP_Error
	 */
	private function import_credentials( Register $register ) {
		$credentials = PlatformCredentials::read();

		if ( null === $credentials ) {
			return new WP_Error( 'wpe_auth_platform_no_credentials', __( 'No platform credentials are defined in wp-config.php.', 'wpe-auth-core' ) );
		}

		if ( is_wp_error( $credentials ) ) {
			return self::step_failed( 'decode', $credentials );
		}

		$token = $register->mint_for_credentials(
			$credentials['client_id'],
			$credentials['key_id'],
			$credentials['private_key'],
			Core::OAUTH_EXT_SCOPE_PLATFORM
		);

		if ( is_wp_error( $token ) ) {
			return self::step_failed( 'mint', $token );
		}

		$same_client = RegisteredFlag::is_set() && (string) get_option( 'wpe_auth_client_id', '' ) === $credentials['client_id'];
		$project     = PlatformProject::for_import( $token, $same_client );

		if ( is_wp_error( $project ) ) {
			return self::step_failed( 'project', $project );
		}

		// The copy is never signed with (Token uses the constants), but
		// Core::activate() treats an empty stored key as a fresh install and
		// unsets the registration, so it must exist.
		$encrypted = Crypto::encrypt_private_key( $credentials['private_key'] );

		if ( is_wp_error( $encrypted ) ) {
			return self::step_failed( 'encrypt', $encrypted );
		}

		// The cached token is not tied to a client, and registration callbacks
		// (wpe_auth_after_registration) may call the gateway: make them mint for
		// the new client rather than reuse the replaced one's token.
		delete_transient( Token::TRANSIENT_KEY );

		$result = $this->register_replacing( $register, $credentials, $encrypted, $token, $project, $same_client );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// A replaced client's DCR management credentials would otherwise outlive
		// it (promote_pending_to_options() skips empty values). Kept until now so
		// a failed import leaves that client revocable.
		if ( ! $same_client ) {
			delete_option( 'wpe_auth_registration_access_token' );
			delete_option( 'wpe_auth_registration_client_uri' );
		}

		update_option( self::OPTION_IMPORTED, $credentials['client_id'], false );
		// complete_registration() pins the interactive connect's scope.
		update_option( Token::CLIENT_SCOPE_OPTION, Core::OAUTH_EXT_SCOPE_PLATFORM, false );
		delete_option( self::OPTION_RESYNC );
		delete_option( self::OPTION_FAILED );
		delete_transient( self::BACKOFF_TRANSIENT );

		return true;
	}

	/**
	 * Register, falling back to the default project when the gateway rejects
	 * the one sent. A replaced client's account and scopes are cleared first so
	 * registration callbacks relearn them for the new client, and restored if
	 * the import fails while the replaced client is still the stored one.
	 *
	 * @param Register                                                                          $register    Registration component built for this import.
	 * @param array{client_id: string, key_id: string, private_key: string, public_key: string} $credentials Decoded credentials.
	 * @param string                                                                            $encrypted   Encrypted private key copy.
	 * @param string                                                                            $token       Access token for the client.
	 * @param array{id: string, name: string}                                                   $project     Project to send; '' keeps the current binding.
	 * @param bool                                                                              $same_client Whether the stored registration is this client.
	 *
	 * @return true|WP_Error The failure has already been logged.
	 */
	private function register_replacing( Register $register, array $credentials, string $encrypted, string $token, array $project, bool $same_client ) {
		$replaced = array();

		if ( ! $same_client ) {
			foreach ( array( 'wpe_auth_account_id', 'wpe_auth_known_scopes' ) as $option ) {
				$replaced[ $option ] = get_option( $option, null );
				delete_option( $option );
			}
		}

		$result = $this->register_with( $register, $credentials, $encrypted, $token, $project, $same_client );
		$step   = 'register';

		// A project carried over from another environment or account is not
		// this account's: bind the default instead.
		if ( is_wp_error( $result ) && '' !== $project['id'] && PlatformProject::is_rejected( $result ) ) {
			$project = PlatformProject::default_project( $token );
			$step    = is_wp_error( $project ) ? 'project' : 'register';
			$result  = is_wp_error( $project ) ? $project : $this->register_with( $register, $credentials, $encrypted, $token, $project, $same_client );
		}

		if ( ! is_wp_error( $result ) ) {
			return true;
		}

		// Unless registration got as far as storing the platform client.
		if ( (string) get_option( 'wpe_auth_client_id', '' ) !== $credentials['client_id'] ) {
			foreach ( array_filter( $replaced, static fn( $value ) => null !== $value ) as $option => $value ) {
				update_option( $option, $value, false );
			}
		}

		return self::step_failed( $step, $result );
	}

	/**
	 * Register the platform client with the catalog and commit its credentials.
	 *
	 * @param Register                                                                          $register    Registration component built for this import.
	 * @param array{client_id: string, key_id: string, private_key: string, public_key: string} $credentials Decoded credentials.
	 * @param string                                                                            $encrypted   Encrypted private key copy.
	 * @param string                                                                            $token       Access token for the client.
	 * @param array{id: string, name: string}                                                   $project     Project to send; '' keeps the current binding.
	 * @param bool                                                                              $same_client Whether the stored registration is this client.
	 *
	 * @return true|WP_Error
	 */
	private function register_with( Register $register, array $credentials, string $encrypted, string $token, array $project, bool $same_client ) {
		return $register->complete_registration(
			array(
				'client_id'                           => $credentials['client_id'],
				'client_name'                         => self::display_name(),
				'key_id'                              => $credentials['key_id'],
				'encrypted_private_key'               => $encrypted,
				'public_key_b64'                      => sodium_bin2base64( $credentials['public_key'], SODIUM_BASE64_VARIANT_ORIGINAL ),
				'algorithm'                           => Crypto::ALGORITHM,
				'encrypted_registration_access_token' => '',
				'registration_client_uri'             => '',
				'project_names'                       => array( $project['id'] => $project['name'] ),
			),
			$token,
			$project['id'],
			! $same_client
		);
	}

	/**
	 * Log which step failed, why, and where it was talking to.
	 *
	 * @param string   $step  decode, mint, project, encrypt or register.
	 * @param WP_Error $error The failure.
	 *
	 * @return WP_Error The same error.
	 */
	private static function step_failed( string $step, WP_Error $error ): WP_Error {
		self::log(
			sprintf(
				'platform credential import failed at %s (%s: %s; environment=%s, oauth_ext=%s, catalog=%s)',
				$step,
				$error->get_error_code(),
				$error->get_error_message(),
				Core::active_environment(),
				Core::oauth_ext_base_url(),
				Core::catalog_url()
			)
		);

		return $error;
	}

	/**
	 * Write one failure line to the PHP error log. Never pass key material or tokens.
	 *
	 * @param string $message Message without the prefix.
	 *
	 * @return void
	 */
	private static function log( string $message ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Failures only: the one record of why a hosted site did not connect itself.
		error_log( 'wpe-auth-core: ' . $message );
	}

	/**
	 * Name the catalog shows for the site.
	 *
	 * @return string
	 */
	private static function display_name(): string {
		$name = trim( (string) get_option( 'blogname', '' ) );

		return '' !== $name ? $name : Core::canonical_site_url();
	}
}
