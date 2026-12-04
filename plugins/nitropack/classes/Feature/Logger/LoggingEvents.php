<?php

namespace NitroPack\Feature\Logger;

/**
 * Class LoggingEvents
 *
 * This class is responsible for handling logging events within the NitroPack application.
 * It provides methods to log various events and activities for debugging and monitoring purposes.
 *
 * @package NitroPack\Feature\Logger
 */
class LoggingEvents {
	private $logger;
	/** Post IDs whose update was already logged in this request (a post can be saved twice in one request). */
	private $logged_updates = [];
	public function __construct( $logger ) {
		add_action( 'updated_option', [ $this, 'plugin_activated' ], 10, 3 );
		add_action( 'updated_option', [ $this, 'plugin_deactivated' ], 10, 3 );
		add_action( 'switch_theme', [ $this, 'theme_switch' ], 10, 1 );
		add_action( 'init', [ $this, 'plugin_added' ], 10 );
		add_action( 'wp_after_insert_post', [ $this, 'insert_post' ], 10, 3 );
		add_action( 'post_updated', [ $this, 'update_post' ], 10, 3 );
		add_action( 'delete_post', [ $this, 'delete_post' ], 10, 2 );
		add_action( 'wp_verify_nonce_failed', [ $this, 'verify_nonce_failed' ], 10, 4 );

		$this->logger = $logger;
	}
	/**
	 * Who did it: the current user and the visitor IP, as a suffix for the log message,
	 * e.g. " (user: admin, IP: 203.0.113.7)". Without a web request (WP-CLI, cron) there is no IP.
	 *
	 * @return string
	 */
	private function actor() {
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$name = ( $user && $user->exists() ) ? $user->user_login : ( empty( $_SERVER['REMOTE_ADDR'] ) ? 'system' : 'guest' );
		$ip = $this->client_ip();

		return ' (user: ' . $name . ( $ip ? ', IP: ' . $ip : '' ) . ')';
	}

	/**
	 * The visitor IP. Same order as the SDK: forwarded-for header, Cloudflare header, then the connection address.
	 * The forwarded headers can be spoofed, so this is for information only.
	 *
	 * @return string Empty when unknown.
	 */
	private function client_ip() {
		foreach ( [ 'HTTP_X_FORWARDED_FOR', 'HTTP_CF_CONNECTING_IP', 'REMOTE_ADDR' ] as $key ) {
			if ( empty( $_SERVER[ $key ] ) ) {
				continue;
			}
			// X-Forwarded-For may be a list: the first entry is the original client.
			$candidate = trim( explode( ',', (string) $_SERVER[ $key ] )[0], " \t\n\r\0\x0B" );
			if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				return $candidate;
			}
		}
		return '';
	}

	/**
	 * Handle the event when a plugin is activated.
	 *
	 * @param string $option_name Option name.
	 * @param mixed $old_value Old value.
	 * @param mixed $value New value.
	 *
	 * @return void
	 */
	public function plugin_activated( $option_name, $old_value, $value ) {
		if ( 'active_plugins' === $option_name ) {
			$diff = array_diff( $value, $old_value );
			if ( ! empty( $diff ) ) {
				$this->logger->notice( 'Plugin activated: ' . implode( ',', $diff ) . $this->actor() );
			}
		}
	}

	/**
	 * Handle the event when a plugin is deactivated.
	 *
	 * @param string $option_name Option name.
	 * @param mixed $old_value Old value.
	 * @param mixed $value New value.
	 *
	 * @return void
	 */
	public function plugin_deactivated( $option_name, $old_value, $value ) {
		if ( 'active_plugins' === $option_name ) {
			$diff = array_diff( $old_value, $value );
			if ( ! empty( $diff ) ) {
				$this->logger->notice( 'Plugin deactivated: ' . implode( ',', $diff ) . $this->actor() );
			}
		}
	}
	/**
	 * Handle the event when a plugin is activated.
	 *
	 * @param string $option_name Option name.
	 * @param mixed $old_value Old value.
	 * @param mixed $value New value.
	 *
	 * @return void
	 */
	public function theme_switch( $new_name ) {
		$this->logger->notice( 'Theme switched to: ' . $new_name . $this->actor() );
	}
	/** 
	 * Handle the event when a plugin is added.
	 *
	 * @return void
	 */
	public function plugin_added() {
		$plugin = isset( $_REQUEST['slug'] ) ? $_REQUEST['slug'] : '';
		$action = isset( $_REQUEST['action'] ) ? $_REQUEST['action'] : '';
		if ( $plugin && 'install-plugin' === $action ) {
			$this->logger->notice( 'Plugin added: ' . $plugin . $this->actor() );
		}
	}

	/**
	 * Handle the event when an optimized post is inserted.
	 *
	 * @param int      $post_ID Post ID.
	 * @param \WP_Post $post Post object.
	 * @param bool     $update Whether this is an existing post being updated or not.
	 * @param \WP_Post $post_before Post object.
	 *
	 * @return void
	 */
	public function insert_post( $post_ID, $post, $update ) {
		$not_allowed_statuses = array( 'auto-draft', 'draft' );
		if ( is_null( $post ) || ! $this->is_post_marked_for_optimization( $post ) || in_array( $post->post_status, $not_allowed_statuses ) ) {
			return;
		}

		if ( ! $update ) {
			$this->logger->notice( 'Post inserted: ' . $post_ID . $this->actor() );
		}
	}

	/**
	 * Handle the event when an optimized post is updated
	 *
	 * @param int      $post_ID Post ID.
	 * @param \WP_Post $post Post object.
	 * @param \WP_Post $post_before Post object.
	 *
	 * @return void
	 */
	public function update_post( $post_ID, $post, $post_before ) {
		$not_allowed_statuses = array( 'auto-draft', 'draft' );
		if ( is_null( $post ) || ! $this->is_post_marked_for_optimization( $post ) || in_array( $post->post_status, $not_allowed_statuses ) ) {
			return;
		}
		// The block editor saves a post with a REST request and then a second request for the meta boxes
		// ("meta-box-loader"), which runs wp_update_post() again. That is one edit for the user, so log it once.
		if ( isset( $_REQUEST['meta-box-loader'] ) || isset( $this->logged_updates[ $post_ID ] ) ) {
			return;
		}
		if ( $post != $post_before ) {
			$this->logged_updates[ $post_ID ] = true;
			$this->logger->notice( 'Post updated: ' . $post_ID . $this->actor() );
		}
	}

	/**
	 * Handle the event when an optimized post is deleted.
	 *
	 * @param int $post_ID Post ID.
	 *
	 * @return void
	 */
	public function delete_post( $post_ID, $post ) {
		if ( ! is_numeric( $post_ID ) || ! $this->is_post_marked_for_optimization( $post ) )
			return;

		$this->logger->notice( 'Post deleted: ' . $post_ID . $this->actor() );
	}

	/**
	 * Checks if a post is marked for optimization.
	 *
	 * @param \WP_Post $post The post object to check.
	 * @return bool True if the post is marked for optimization, false otherwise.
	 */
	private function is_post_marked_for_optimization( $post ) {
		$CPTOptimization = \NitroPack\WordPress\Settings\CPTOptimization::getInstance();
		$get_optimized_CPTs = $CPTOptimization->nitropack_get_optimized_CPTs();
		if ( empty( $get_optimized_CPTs ) ) {
			return false;
		}

		return in_array( $post->post_type, $get_optimized_CPTs );
	}
	/**
	 * Handle the event when NITROPACK NONCE verification fails.
	 *
	 * @param string $nonce The nonce that failed verification.
	 * @param string $action The action associated with the nonce.
	 * @param WP_User|null $user The user who failed verification.
	 * @param string $token The token associated with the nonce.
	 *
	 * @return void
	 */
	public function verify_nonce_failed( $nonce, $action, $user, $token ) {

		if ( $nonce !== NITROPACK_NONCE )
			return;

		$this->logger->notice( 'Nonce verification failed: ' . $nonce . ', Action: ' . $action . ', User: ' . ( $user ? $user->ID : 'N/A' ) . ', Token: ' . $token . $this->actor() );
	}
}
