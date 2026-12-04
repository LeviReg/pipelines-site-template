<?php
/**
 * Session identity recovery for WPE AI Chatbot.
 *
 * Registers and handles the admin-ajax action that mints fresh WP REST and
 * chatbot session nonces when a visitor's identity needs re-verifying —
 * the same self-registering-hooks pattern Settings and Admin use for their
 * own routes/actions.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class SessionRecovery
 *
 * Mints fresh nonces for the session-recovery admin-ajax action.
 */
class SessionRecovery {

	/**
	 * Constructor. Registers the admin-ajax recovery action.
	 *
	 * @since 0.7.0
	 */
	public function __construct() {
		add_action( 'wp_ajax_' . Session::AJAX_ACTION_RECOVER, array( $this, 'handle_recover_nonces' ) );
		add_action( 'wp_ajax_nopriv_' . Session::AJAX_ACTION_RECOVER, array( $this, 'handle_recover_nonces' ) );
	}

	/**
	 * AJAX handler: mints fresh WP REST and chatbot session nonces for recovery.
	 *
	 * Deliberately admin-ajax, not a REST route: WP core's rest_cookie_check_errors()
	 * unconditionally requires a currently-valid wp_rest nonce on any cookie-authenticated
	 * REST request, resetting current_user to 0 (or 403ing) before a route's own
	 * permission_callback ever runs — which makes REST structurally unable to recover a
	 * logged-in visitor's identity once that nonce is already dead. admin-ajax has no such
	 * gate.
	 *
	 * @since 0.7.0
	 * @return void
	 */
	public function handle_recover_nonces(): void {
		nocache_headers();

		// Derived once and reused for both the rate-limit key and the response so
		// a derivation failure (e.g. missing HMAC secret) can't silently surface as
		// an empty identity_id — it must 401 instead.
		$identity_id = VisitorIdentity::derive_id_for( is_user_logged_in() );
		if ( is_wp_error( $identity_id ) ) {
			wp_send_json_error( array( 'message' => $identity_id->get_error_message() ), 401 );
		}

		// Best-effort per-visitor throttle; anonymous callers without a stable cookie
		// may get a fresh id per request (same trade-off as SessionMinter::enforce_mint_rate_limit()).
		$rate_limit = RateLimiter::enforce_rate_limit(
			Session::TRANSIENT_RECOVER_RATE_PREFIX . hash( 'sha256', $identity_id ),
			Session::RECOVER_RATE_LIMIT_MAX,
			Session::RECOVER_RATE_LIMIT_WINDOW_SECONDS,
			__( 'Too many session requests. Please try again later.', 'wpe-ai-chatbot' )
		);
		if ( is_wp_error( $rate_limit ) ) {
			wp_send_json_error( array( 'message' => $rate_limit->get_error_message() ), 429 );
		}

		wp_send_json_success(
			array(
				'chatbot_nonce' => wp_create_nonce( Session::NONCE_ACTION ),
				'wp_rest_nonce' => wp_create_nonce( 'wp_rest' ),
				'identity_id'   => $identity_id,
			)
		);
	}
}
