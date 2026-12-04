<?php
/**
 * "Connect WordPress Account" (Level 2) consent-flow handlers.
 *
 * Any logged-in WP user may bind their own account; unlike Level 1 site
 * registration, this is not gated on `manage_options`.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Consent
 */
class Consent {
	/**
	 * Browser-facing WordPress URL seeded by compose.yaml.
	 *
	 * @var string
	 */
	const LOCAL_DOCKER_SITE_URL = 'http://localhost:8888';

	/**
	 * Internal ai-api URL seeded by compose.yaml.
	 *
	 * @var string
	 */
	const LOCAL_DOCKER_GATEWAY_URL = 'http://ai-api:8082';

	/**
	 * Constant containing the expected browser-facing local WordPress URL.
	 *
	 * @var string
	 */
	const LOCAL_SITE_URL_CONSTANT = 'WPE_AUTH_LOCAL_SITE_URL';

	/**
	 * Constant containing the expected Docker-internal local gateway URL.
	 *
	 * @var string
	 */
	const LOCAL_GATEWAY_URL_CONSTANT = 'WPE_AUTH_LOCAL_GATEWAY_URL';

	/**
	 * Admin-post action name to start the flow.
	 *
	 * @var string
	 */
	const ACTION_START = 'wpe_auth_connect_wordpress_account';

	/**
	 * Admin-post action name for the console-to-wp-admin callback.
	 *
	 * @var string
	 */
	const ACTION_CALLBACK = 'wpe_auth_connect_wordpress_account_callback';

	/**
	 * Admin.php query action for a nonce-less remote trigger from console.
	 *
	 * @var string
	 */
	const TRIGGER_ACTION = 'trigger_wp_connection';

	/**
	 * Query arg on the remote trigger link asking for the connect tab to close
	 * itself once the connection completes (Coworker sets it on its popup).
	 *
	 * @var string
	 */
	private const CLOSE_TAB_ARG = 'wpe_close_tab';

	/**
	 * Ending: redirect back into wp-admin with a success flag (default).
	 *
	 * @var string
	 */
	private const ENDING_ADMIN = 'admin';

	/**
	 * Ending: Coworker's connected page, which says the tab can be closed.
	 *
	 * @var string
	 */
	private const ENDING_CONNECTED = 'connected';

	/**
	 * Ending: Coworker's connected page, which also closes the tab itself.
	 *
	 * @var string
	 */
	private const ENDING_CONNECTED_CLOSE = 'connected_close';

	/**
	 * Nonce action for starting the flow.
	 *
	 * @var string
	 */
	const NONCE_ACTION = 'wpe_auth_connect_wordpress_account_start';

	/**
	 * Nonce field name.
	 *
	 * @var string
	 */
	const NONCE_FIELD = 'wpe_auth_connect_wordpress_account_nonce';

	/**
	 * Transient key prefix for the session-bound state token.
	 *
	 * @var string
	 */
	const STATE_TRANSIENT_PREFIX = 'wpe_auth_cwa_state_';

	/**
	 * State-token transient TTL in seconds (must survive an interactive Okta login/MFA).
	 *
	 * @var int
	 */
	const STATE_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Required typ claim for a consent proof.
	 *
	 * @var string
	 */
	const TYP_CONSENT_PROOF = 'wpe-consent-proof';

	/**
	 * Query arg carrying the signed proof on the callback URL.
	 *
	 * @var string
	 */
	const PROOF_PARAM = 'wpe_auth_proof';

	/**
	 * Post-redirect success query flag for the "Connect WordPress Account" flow.
	 *
	 * @var string
	 */
	const WP_ACCOUNT_CONNECT_SUCCESS_FLAG = 'wpe_auth_cwa_connected';

	/**
	 * Append the post-Level-2 success flag to a redirect URL.
	 *
	 * @param string $url URL to redirect to.
	 *
	 * @return string
	 */
	public static function add_success_flag( string $url ): string {
		return add_query_arg( self::WP_ACCOUNT_CONNECT_SUCCESS_FLAG, '1', $url );
	}

	/**
	 * Per-user meta key caching whether this WP user has connected their account.
	 *
	 * Best-effort UI cache only; ai-api's `wp_user_connections` table is
	 * authoritative (server-side revokes do not update this meta).
	 *
	 * @var string
	 */
	const WP_ACCOUNT_CONNECTED_META_KEY = 'wpe_auth_cwa_connected';

	/**
	 * Core singleton (for client(), gateway_url(), console_url()).
	 *
	 * @var Core
	 */
	private $core;

	/**
	 * Per-account JWKS fetch/cache shared with the execution verifier.
	 *
	 * @var GatewayJwks
	 */
	private $jwks;

	/**
	 * Verification primitives.
	 *
	 * @var GatewayVerify
	 */
	private $verify;

	/**
	 * Constructor.
	 *
	 * @param Core          $core   Core singleton.
	 * @param GatewayJwks   $jwks   JWKS fetch/cache.
	 * @param GatewayVerify $verify Verification primitives.
	 */
	public function __construct( Core $core, GatewayJwks $jwks, GatewayVerify $verify ) {
		$this->core   = $core;
		$this->jwks   = $jwks;
		$this->verify = $verify;
	}

	/**
	 * Register admin-post hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'admin_post_' . self::ACTION_START, array( $this, 'handle_start' ) );
		add_action( 'admin_post_' . self::ACTION_CALLBACK, array( $this, 'handle_callback' ) );
		add_action( 'admin_init', array( $this, 'maybe_handle_remote_trigger' ), 1 );

		// First-connect offer hooks (maybe_flag_first_connect_offer, render_first_connect_offer)
		// remain unwired until the console-side prompt flow ships.
	}

	/**
	 * Build the nonced admin-post URL that starts the consent flow.
	 *
	 * @return string
	 */
	public static function start_url(): string {
		$url = admin_url( 'admin-post.php?action=' . self::ACTION_START );

		return wp_nonce_url( $url, self::NONCE_ACTION, self::NONCE_FIELD );
	}

	/**
	 * Build the nonce-less admin.php URL for console-initiated Level 2 consent.
	 *
	 * @return string
	 */
	public static function remote_trigger_url(): string {
		/**
		 * Filter the admin page slug used for auth connect flows.
		 *
		 * @param string $slug Default: Connect::DEFAULT_PAGE_SLUG.
		 */
		$slug = apply_filters( 'wpe_auth_core_connect_page', Connect::DEFAULT_PAGE_SLUG );

		return admin_url( 'admin.php?page=' . rawurlencode( $slug ) . '&action=' . self::TRIGGER_ACTION );
	}

	/**
	 * Whether local user meta marks a WP user as connected (best-effort UI cache).
	 *
	 * @param int $wp_user_id WP user id. Defaults to the current user.
	 *
	 * @return bool
	 */
	public static function is_wp_account_connected( int $wp_user_id = 0 ): bool {
		if ( 0 === $wp_user_id ) {
			$wp_user_id = get_current_user_id();
		}

		return '1' === get_user_meta( $wp_user_id, self::WP_ACCOUNT_CONNECTED_META_KEY, true );
	}

	/**
	 * Render the "Connect WordPress Account" button when the site is connected.
	 *
	 * @return void
	 */
	public function render_start_link() {
		if ( '' === (string) get_option( 'wpe_auth_client_id', '' ) ) {
			return;
		}

		printf(
			'<a href="%1$s" class="button button-secondary">%2$s</a>',
			esc_url( self::start_url() ),
			esc_html__( 'Connect WordPress Account', 'wpe-auth-core' )
		);
	}

	/**
	 * Handle the nonced admin-post start of the consent flow.
	 *
	 * @return void
	 */
	public function handle_start() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'You must be logged in to connect as yourself.', 'wpe-auth-core' ), '', array( 'response' => 401 ) );
		}

		$nonce = isset( $_GET[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::NONCE_FIELD ] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_die( esc_html__( 'Security check failed.', 'wpe-auth-core' ), '', array( 'response' => 400 ) );
		}

		$this->redirect_to_consent_flow( self::ENDING_ADMIN );
	}

	/**
	 * Handle the nonce-less remote trigger from console.
	 *
	 * Cross-origin callers cannot mint a WP nonce; CSRF on initiation only
	 * redirects toward console and cannot complete a binding without Okta
	 * confirmation and a signed, session-bound proof.
	 *
	 * @return void
	 */
	public function maybe_handle_remote_trigger() {
		if ( ! is_user_logged_in() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Intentional nonce-less remote trigger; see method docblock.
		$action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : '';

		if ( self::TRIGGER_ACTION !== $action ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Page slug match only; no state mutated from other query args.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		/**
		 * Filter the admin page slug used for auth connect flows.
		 *
		 * @param string $slug Default: Connect::DEFAULT_PAGE_SLUG.
		 */
		$expected_page = apply_filters( 'wpe_auth_core_connect_page', Connect::DEFAULT_PAGE_SLUG );

		if ( $expected_page !== $page ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the end page; same nonce-less trigger as above.
		$close_tab = isset( $_GET[ self::CLOSE_TAB_ARG ] ) && '1' === sanitize_text_field( wp_unslash( $_GET[ self::CLOSE_TAB_ARG ] ) );

		$this->redirect_to_consent_flow( $close_tab ? self::ENDING_CONNECTED_CLOSE : self::ENDING_CONNECTED );
	}

	/**
	 * Initiate Level 2 and redirect to the consent page.
	 *
	 * Skips consent for cached-connected users only on the wp-admin ending;
	 * remote triggers run after ai-api found no active grant.
	 *
	 * @param string $ending One of the ENDING_* constants.
	 *
	 * @return void
	 */
	private function redirect_to_consent_flow( string $ending ) {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'You must be logged in to connect as yourself.', 'wpe-auth-core' ), '', array( 'response' => 401 ) );
		}

		if ( self::ENDING_ADMIN === $ending && self::is_wp_account_connected() ) {
			AdminRedirect::to( $this->post_connect_redirect_url() );
			exit;
		}

		if ( ! $this->site_transport_allows_user_binding() ) {
			$this->redirect_with_error(
				__( 'Connect WordPress Account requires HTTPS. Enable SSL for this site before connecting your WordPress account.', 'wpe-auth-core' )
			);
		}

		$redirect = $this->initiate( $ending );

		if ( is_wp_error( $redirect ) ) {
			$this->die_for_initiate_error( $redirect );
		}

		$this->redirect_to_external_host( $redirect );
	}

	/**
	 * Whether site transport allows Level 2 binding (HTTPS, or exact local Docker URLs).
	 *
	 * @return bool
	 */
	private function site_transport_allows_user_binding(): bool {
		$site_url = Core::canonical_site_url();
		$site     = wp_parse_url( $site_url );

		if ( false === $site || ! isset( $site['scheme'] ) ) {
			return false;
		}

		if ( 'https' === strtolower( (string) $site['scheme'] ) ) {
			return true;
		}

		if ( 'local' !== wp_get_environment_type() ) {
			return false;
		}

		$gateway_url = (string) get_option( 'wpe_ai_gateway_url', '' );
		if ( '' === $gateway_url ) {
			return false;
		}

		$expected_site_url    = $this->local_url_constant( self::LOCAL_SITE_URL_CONSTANT, self::LOCAL_DOCKER_SITE_URL );
		$expected_gateway_url = $this->local_url_constant( self::LOCAL_GATEWAY_URL_CONSTANT, self::LOCAL_DOCKER_GATEWAY_URL );

		return $expected_site_url === $this->normalized_transport_url( $site_url )
			&& $expected_gateway_url === $this->normalized_transport_url( $gateway_url );
	}

	/**
	 * Read and normalize an expected local URL constant.
	 *
	 * @param string $constant_name Constant name.
	 * @param string $default_url   Default URL for backwards compatibility.
	 *
	 * @return string
	 */
	private function local_url_constant( string $constant_name, string $default_url ): string {
		$url = defined( $constant_name ) ? (string) constant( $constant_name ) : $default_url;

		return $this->normalized_transport_url( $url );
	}

	/**
	 * Normalize a URL for transport-policy comparison.
	 *
	 * @param string $url Absolute site or gateway URL.
	 *
	 * @return string
	 */
	private function normalized_transport_url( string $url ): string {
		return rtrim( strtolower( $url ), '/' );
	}

	/**
	 * Store an admin error and return to the WP Engine AI Overview/dashboard.
	 *
	 * @param string $message Safe user-facing error message.
	 *
	 * @return void
	 */
	private function redirect_with_error( string $message ) {
		set_transient( 'wpe_auth_admin_error_' . get_current_user_id(), $message, 60 );
		// Untitled error: drop any title an earlier error left behind.
		delete_transient( Connect::ERROR_TITLE_TRANSIENT_PREFIX . get_current_user_id() );
		AdminRedirect::to( $this->post_connect_redirect_url() );
		exit;
	}

	/**
	 * Transient key prefix for the post-Level-1 optional Level 2 offer notice.
	 *
	 * @var string
	 */
	const OFFER_TRANSIENT_PREFIX = 'wpe_auth_cwa_offer_';

	/**
	 * TTL in seconds for the first-connect offer notice.
	 *
	 * @var int
	 */
	const OFFER_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Flag the current user to see an optional Level 2 prompt on the next admin load.
	 *
	 * Offered rather than auto-redirected because not all admins use remote/MCP execution.
	 *
	 * @return void
	 */
	public function maybe_flag_first_connect_offer() {
		if ( ! is_user_logged_in() ) {
			return;
		}

		set_transient( self::OFFER_TRANSIENT_PREFIX . get_current_user_id(), true, self::OFFER_TTL );
	}

	/**
	 * Render and consume the dismissible first-connect offer notice, if pending.
	 *
	 * @return void
	 */
	public function render_first_connect_offer() {
		$user_id       = get_current_user_id();
		$transient_key = self::OFFER_TRANSIENT_PREFIX . $user_id;

		if ( false === get_transient( $transient_key ) ) {
			return;
		}

		delete_transient( $transient_key );

		printf(
			'<div class="notice notice-info is-dismissible"><p>%1$s <a href="%2$s" class="button button-primary">%3$s</a></p></div>',
			esc_html__( 'In order to use MCP or remotely manage this site via WP Engine AI, you need to connect your WordPress user to console.', 'wpe-auth-core' ),
			esc_url( self::start_url() ),
			esc_html__( 'Connect Now', 'wpe-auth-core' )
		);
	}

	/**
	 * Record a consent initiation, store its state transient, and build the redirect URL.
	 *
	 * @param string $ending One of the ENDING_* constants, kept for the callback.
	 *
	 * @return string|WP_Error Redirect URL on success, WP_Error on failure.
	 */
	private function initiate( string $ending ) {
		$client_id = (string) get_option( 'wpe_auth_client_id', '' );

		if ( '' === $client_id ) {
			return new WP_Error( 'wpe_auth_cwa_not_connected', __( 'This site is not connected. Connect the site first.', 'wpe-auth-core' ), array( 'status' => 400 ) );
		}

		$token = wpe_auth_get_token();

		if ( is_wp_error( $token ) ) {
			return new WP_Error(
				'wpe_auth_cwa_token_unavailable',
				__( 'Could not start the connect-wp-account flow. Please try again.', 'wpe-auth-core' ),
				array( 'status' => 502 )
			);
		}

		$current_user = wp_get_current_user();
		$state_token  = $this->generate_state_token();

		if ( is_wp_error( $state_token ) ) {
			return $state_token;
		}

		$initiation = $this->core->client()->record_consent_initiation(
			Core::gateway_url(),
			$token,
			array(
				'state_token'   => $state_token,
				'wp_user_login' => $current_user->user_login,
				'wp_user_role'  => (string) ( $current_user->roles[0] ?? '' ),
			)
		);

		if ( is_wp_error( $initiation ) ) {
			return new WP_Error( 'wpe_auth_cwa_initiation_failed', __( 'Could not start the connect-wp-account flow. Please try again.', 'wpe-auth-core' ), array( 'status' => 502 ) );
		}

		$state = array(
			'wp_user_id'    => get_current_user_id(),
			'session_token' => wp_get_session_token(),
			'created_at'    => time(),
			'ending'        => $ending,
		);

		set_transient( self::STATE_TRANSIENT_PREFIX . $state_token, $state, self::STATE_TTL );

		// Pass raw client_id; add_query_arg() encodes it internally.
		$consent_url = add_query_arg(
			array( 'client_id' => $client_id ),
			self::consent_page_url()
		);

		// Send state in the URL fragment so it stays out of Referer headers and server/proxy logs.
		return $consent_url . '#state=' . rawurlencode( $state_token );
	}

	/**
	 * Resolve the consent confirmation page URL.
	 *
	 * Uses Portal in deployed environments; falls back to console when
	 * `wpe_auth_console_url` is overridden (local compose has no Portal).
	 *
	 * @return string
	 */
	private static function consent_page_url(): string {
		if ( '' !== (string) get_option( 'wpe_auth_console_url', '' ) ) {
			return trailingslashit( Core::console_url() ) . 'connect-wordpress';
		}

		return trailingslashit( Core::portal_url() ) . 'coworker/connect-wordpress';
	}

	/**
	 * Verify the console callback's consent proof and complete the user binding.
	 *
	 * @return void
	 */
	public function handle_callback() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- External callback authenticated by signed consent proof and single-use session-bound state token.
		$proof = isset( $_GET[ self::PROOF_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PROOF_PARAM ] ) ) : '';

		if ( '' === $proof ) {
			wp_die( esc_html__( 'Missing consent proof.', 'wpe-auth-core' ), '', array( 'response' => 400 ) );
		}

		$verified = $this->verify_proof( $proof );

		if ( is_wp_error( $verified ) ) {
			$code = $verified->get_error_code();

			// Skip audit logging for transient JWKS-fetch failures; only log token rejections.
			if ( ! in_array( $code, self::RETRYABLE_VERIFY_ERROR_CODES, true ) ) {
				$this->log_consent_attempt( false, '', '', $code );
			}

			$this->die_for_verify_error( $verified );
		}

		list( $wpe_user_subject, $state_token ) = $verified;

		$transient_key = self::STATE_TRANSIENT_PREFIX . $state_token;
		$pending       = get_transient( $transient_key );

		if ( ! is_array( $pending ) || ! isset( $pending['wp_user_id'], $pending['session_token'] ) ) {
			$this->log_consent_attempt( false, $wpe_user_subject, '', 'state_token_not_found' );
			wp_die( esc_html__( 'This connection request has expired or was already used. Please start again.', 'wpe-auth-core' ), '', array( 'response' => 400 ) );
		}

		// Consume immediately to prevent replay of a leaked callback URL.
		delete_transient( $transient_key );

		$current_user_id = get_current_user_id();

		if ( 0 === $current_user_id ) {
			wp_die( esc_html__( 'You must be logged in to complete this connection.', 'wpe-auth-core' ), '', array( 'response' => 401 ) );
		}

		if ( (int) $pending['wp_user_id'] !== $current_user_id ) {
			// Different WP user than initiator: reject and audit as confused deputy.
			$this->log_consent_attempt( false, $wpe_user_subject, (string) $current_user_id, 'confused_deputy_different_user' );
			wp_die( esc_html__( 'The logged-in user changed during this request. Please start the connection again.', 'wpe-auth-core' ), '', array( 'response' => 403 ) );
		}

		if ( wp_get_session_token() !== $pending['session_token'] ) {
			// Same user whose session rotated during the Okta round-trip; reject without audit.
			wp_die( esc_html__( 'Your session changed during this request. Please start the connection again.', 'wpe-auth-core' ), '', array( 'response' => 400 ) );
		}

		$this->complete_connection( $wpe_user_subject, $current_user_id, $state_token, $this->ending_from_state( $pending ) );
	}

	/**
	 * Verify the consent proof's signature, typ, client_id, and expiry, and
	 * return [wpe_user_subject, state_token] on success.
	 *
	 * @param string $proof Compact JWT consent proof.
	 *
	 * @return array{0: string, 1: string}|WP_Error
	 */
	private function verify_proof( string $proof ) {
		$parsed = $this->verify->parse( $proof );

		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$kid        = isset( $parsed['header']['kid'] ) && is_string( $parsed['header']['kid'] ) ? $parsed['header']['kid'] : '';
		$account_id = AccountId::get();
		$jwk        = $this->jwks->get_key( $account_id, $kid );

		if ( is_wp_error( $jwk ) ) {
			return $jwk;
		}

		$sig_result = $this->verify->verify_signature( $parsed['signing_input'], $parsed['signature'], $jwk );

		if ( is_wp_error( $sig_result ) ) {
			return $sig_result;
		}

		$claims    = $parsed['claims'];
		$client_id = (string) get_option( 'wpe_auth_client_id', '' );

		$claim_result = $this->verify->validate_claims( $claims, self::TYP_CONSENT_PROOF, $client_id );

		if ( is_wp_error( $claim_result ) ) {
			return $claim_result;
		}

		if ( ! isset( $claims['wpe_user_subject'], $claims['state_token'] ) || ! is_string( $claims['wpe_user_subject'] ) || ! is_string( $claims['state_token'] ) ) {
			return new WP_Error( 'wpe_auth_consent_proof_incomplete', __( 'Consent proof is missing required claims.', 'wpe-auth-core' ) );
		}

		return array( $claims['wpe_user_subject'], $claims['state_token'] );
	}

	/**
	 * Verify error codes caused by transient JWKS-fetch faults rather than a rejected proof.
	 *
	 * @var string[]
	 */
	const RETRYABLE_VERIFY_ERROR_CODES = array(
		'http_request_failed',
		'auth_service_error',
		'json_decode_failed',
		'wpe_auth_gateway_jwks_bad_response',
	);

	/**
	 * Verify error codes caused by server clock skew rather than an invalid proof.
	 *
	 * @var string[]
	 */
	const CLOCK_SKEW_VERIFY_ERROR_CODES = array( 'wpe_auth_gateway_token_expired', 'wpe_auth_gateway_token_not_yet_valid' );

	/**
	 * Terminate with a status and message matching a verify_proof() failure category.
	 *
	 * @param WP_Error $error Error returned by verify_proof().
	 *
	 * @return void
	 */
	private function die_for_verify_error( WP_Error $error ) {
		$code = $error->get_error_code();

		if ( in_array( $code, self::RETRYABLE_VERIFY_ERROR_CODES, true ) ) {
			wp_die(
				esc_html__( 'Could not reach WP Engine to verify this connection. Please try again in a moment.', 'wpe-auth-core' ),
				'',
				array( 'response' => 503 )
			);
		}

		if ( in_array( $code, self::CLOCK_SKEW_VERIFY_ERROR_CODES, true ) ) {
			wp_die(
				esc_html__( 'This connection request could not be verified because this site\'s clock appears to be out of sync. Please check the server clock and try again.', 'wpe-auth-core' ),
				'',
				array( 'response' => 400 )
			);
		}

		$this->log_consent_flow_error( 'verify_proof', $error );

		wp_die(
			esc_html__( 'This connection request could not be verified. Please start again.', 'wpe-auth-core' ),
			'',
			array( 'response' => 403 )
		);
	}

	/**
	 * Terminate on initiation failure, logging upstream detail while showing safe user text.
	 *
	 * @param WP_Error $error Error returned by initiate().
	 *
	 * @return void
	 */
	private function die_for_initiate_error( WP_Error $error ) {
		$safe_user_messages = array(
			'wpe_auth_cwa_not_connected',
			'wpe_auth_cwa_initiation_failed',
			'wpe_auth_cwa_entropy_unavailable',
		);

		if ( in_array( $error->get_error_code(), $safe_user_messages, true ) ) {
			wp_die(
				esc_html( $error->get_error_message() ),
				'',
				array( 'response' => (int) ( $error->get_error_data()['status'] ?? 502 ) )
			);
		}

		$this->log_consent_flow_error( 'handle_start', $error );

		wp_die(
			esc_html__( 'Could not start the connect-wp-account flow. Please try again.', 'wpe-auth-core' ),
			'',
			array( 'response' => (int) ( $error->get_error_data()['status'] ?? 502 ) )
		);
	}

	/**
	 * Log a consent-flow WP_Error server-side without surfacing upstream text.
	 *
	 * @param string   $context Short label for the call site.
	 * @param WP_Error $error   Error to log.
	 *
	 * @return void
	 */
	private function log_consent_flow_error( string $context, WP_Error $error ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional server-side logging; user sees a generic message.
		error_log(
			sprintf(
				'wpe-auth-core consent (%1$s): %2$s — %3$s',
				$context,
				$error->get_error_code(),
				$error->get_error_message()
			)
		);
	}

	/**
	 * POST the binding to ai-api and render a result.
	 *
	 * @param string $wpe_user_subject Verified Okta subject.
	 * @param int    $wp_user_id       Currently logged-in WP user id.
	 * @param string $state_token      State token echoed back for pending-intent correlation.
	 * @param string $ending           One of the ENDING_* constants.
	 *
	 * @return void
	 */
	private function complete_connection( string $wpe_user_subject, int $wp_user_id, string $state_token, string $ending ) {
		$token = wpe_auth_get_token();

		if ( is_wp_error( $token ) ) {
			$this->log_consent_attempt( false, $wpe_user_subject, (string) $wp_user_id, 'token_unavailable' );
			$this->log_consent_flow_error( 'complete_connection/token', $token );
			wp_die( esc_html__( 'Could not complete the connection. Please try again.', 'wpe-auth-core' ), '', array( 'response' => 502 ) );
		}

		$user = get_userdata( $wp_user_id );

		$body = array(
			'wpe_user_subject'      => $wpe_user_subject,
			'wp_user_id'            => (string) $wp_user_id,
			'wp_user_login'         => false !== $user ? $user->user_login : '',
			'wp_user_role'          => false !== $user ? (string) ( $user->roles[0] ?? '' ) : '',
			'wp_user_registered_at' => false !== $user ? gmdate( 'c', (int) strtotime( $user->user_registered . ' UTC' ) ) : gmdate( 'c' ),
			'state_token'           => $state_token,
		);

		$result = $this->core->client()->record_wp_user_connection( Core::gateway_url(), $token, $body );

		if ( is_wp_error( $result ) ) {
			$this->log_consent_attempt( false, $wpe_user_subject, (string) $wp_user_id, 'gateway_rejected' );
			wp_die( esc_html__( 'Could not complete the connection. Please try again.', 'wpe-auth-core' ), '', array( 'response' => 502 ) );
		}

		update_user_meta( $wp_user_id, self::WP_ACCOUNT_CONNECTED_META_KEY, '1' );

		// Force a heartbeat on the next load so the gateway reflects the new connection immediately.
		$this->core->heartbeat()->mark_due();

		$this->log_consent_attempt( true, $wpe_user_subject, (string) $wp_user_id, '' );

		$this->maybe_redirect_to_connected_page( $ending );

		AdminRedirect::to( self::add_success_flag( $this->post_connect_redirect_url() ) );
		exit;
	}

	/**
	 * Read the callback ending from a pending state record, defaulting to wp-admin.
	 *
	 * @param array<string, mixed> $pending State transient value.
	 *
	 * @return string One of the ENDING_* constants.
	 */
	private function ending_from_state( array $pending ): string {
		$ending = $pending['ending'] ?? '';

		return in_array( $ending, array( self::ENDING_CONNECTED, self::ENDING_CONNECTED_CLOSE ), true ) ? $ending : self::ENDING_ADMIN;
	}

	/**
	 * Redirect to Coworker's connected page for remote endings; returns for wp-admin.
	 *
	 * @param string $ending One of the ENDING_* constants.
	 *
	 * @return void
	 */
	private function maybe_redirect_to_connected_page( string $ending ): void {
		if ( self::ENDING_CONNECTED === $ending ) {
			$this->redirect_to_external_host( add_query_arg( 'connected', '1', self::consent_page_url() ) );
		}

		if ( self::ENDING_CONNECTED_CLOSE === $ending ) {
			$this->redirect_to_external_host( add_query_arg( 'close', '1', add_query_arg( 'connected', '1', self::consent_page_url() ) ) );
		}
	}

	/**
	 * Redirect to a trusted external Portal/console URL.
	 *
	 * Uses wp_redirect() because wp_safe_redirect() rejects external hosts not
	 * in `allowed_redirect_hosts`.
	 *
	 * @param string $url Built from Core::portal_url() or Core::console_url(), never user input.
	 *
	 * @return void
	 */
	private function redirect_to_external_host( string $url ): void {
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Trusted, env-resolved Portal/console origin; cross-host by design.
		wp_redirect( $url );
		exit;
	}

	/**
	 * Resolve the wp-admin destination after a successful bind (Hub settings if active, else dashboard).
	 *
	 * @return string
	 */
	private function post_connect_redirect_url(): string {
		if ( defined( 'POWER_HUB_PLUGIN_DIR' ) || defined( 'WPE_HUB_PLUGIN_DIR' ) ) {
			/**
			 * Filter the admin page slug used for auth connect flows.
			 *
			 * @param string $slug Default: Connect::DEFAULT_PAGE_SLUG.
			 */
			$slug = apply_filters( 'wpe_auth_core_connect_page', Connect::DEFAULT_PAGE_SLUG );

			return admin_url( 'admin.php?page=' . $slug );
		}

		return admin_url();
	}

	/**
	 * Emit the audit-logging action for a consent bind attempt.
	 *
	 * @param bool   $success          Whether the binding succeeded.
	 * @param string $wpe_user_subject Okta subject involved, if known.
	 * @param string $wp_user_id       WP user id involved, if known.
	 * @param string $reason           Failure reason code, empty on success.
	 *
	 * @return void
	 */
	private function log_consent_attempt( bool $success, string $wpe_user_subject, string $wp_user_id, string $reason ) {
		$context = array(
			'success'          => $success,
			'wpe_user_subject' => $wpe_user_subject,
			'wp_user_id'       => $wp_user_id,
			'reason'           => $reason,
			'time'             => time(),
		);

		/**
		 * Filters whether a successful consent bind captures redacted GET/POST parameters on the audit row.
		 *
		 * @param bool $capture False by default.
		 */
		if ( $success && apply_filters( 'wpe_auth_audit_capture_request', false ) ) {
			$context['request'] = RequestSnapshot::capture();
		}

		/**
		 * Fires on every "Connect WordPress Account" consent bind attempt.
		 *
		 * @param array{success: bool, wpe_user_subject: string, wp_user_id: string, reason: string, time: int, request?: array<string, mixed>} $context Attempt details.
		 */
		do_action( 'wpe_auth_gateway_consent_attempt', $context );
	}

	/**
	 * Generate a random, URL-safe state token.
	 *
	 * @return string|WP_Error Hex token, or WP_Error if `random_bytes()` fails.
	 */
	private function generate_state_token() {
		try {
			return bin2hex( random_bytes( 32 ) );
		} catch ( \Exception $e ) {
			return new WP_Error(
				'wpe_auth_cwa_entropy_unavailable',
				__( 'Could not generate a secure token. Please try again.', 'wpe-auth-core' ),
				array( 'status' => 500 )
			);
		}
	}
}
