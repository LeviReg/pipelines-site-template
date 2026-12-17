<?php

namespace DeliciousBrains\WPMDB\Common\Http;

use DeliciousBrains\WPMDB\Common\Error\ErrorLog;
use DeliciousBrains\WPMDB\Common\Filesystem\Filesystem;
use DeliciousBrains\WPMDB\Common\Properties\DynamicProperties;
use DeliciousBrains\WPMDB\Common\Properties\Properties;
use DeliciousBrains\WPMDB\Common\Util\Util;
use Exception;
use WP_Error;

class Http {

	/**
	 * @var Util
	 */
	public $util;

	/**
	 * @var Properties
	 */
	public $props;

	/**
	 * @var DynamicProperties
	 */
	public $dynamic_props;

	/**
	 * @var Filesystem
	 */
	public $filesystem;

	/**
	 * @var Scramble
	 */
	private $scrambler;

	/**
	 * @var ErrorLog
	 */
	private $error_log;

	public function __construct(
		Util $util,
		Filesystem $filesystem,
		Scramble $scrambler,
		Properties $properties,
		ErrorLog $error_log
	) {
		$this->props         = $properties;
		$this->util          = $util;
		$this->filesystem    = $filesystem;
		$this->dynamic_props = DynamicProperties::getInstance();
		$this->scrambler     = $scrambler;
		$this->error_log     = $error_log;
	}

	/**
	 * Ends the current AJAX request.
	 *
	 * @param mixed $return    Value to be returned as response.
	 * @param mixed $extraInfo Additional info to be logged.
	 * @param bool  $raw       If $return should just be echoed out.
	 *
	 * @return void
	 */
	public function end_ajax( $return = false, $extraInfo = false, $raw = false ) {
		if ( is_wp_error( $return ) ) {
			/** @var WP_Error $return */
			$error_msg = $return->get_error_message();
			$extraInfo = empty( $extraInfo ) ? $return->get_error_data() : $extraInfo;

			try {
				$this->error_log->log_error( $error_msg, $extraInfo );
			} catch ( Exception $e ) {
				wp_die( $e->getMessage() );
			}

			$error = [
				'code'    => $return->get_error_code() ? $return->get_error_code() : 'wpmdb-ajax-missing-code',
				'message' => $error_msg,
				'data'    => $extraInfo,
			];
			wp_send_json_error( $error );

			return;
		}

		// Handle legacy `wpmdb_error` format
		$json = Util::validate_json( $return );

		if ( $json ) {
			if ( isset( $json['wpmdb_error'] ) && $json['wpmdb_error'] == '1' ) {
				if ( isset( $json['body'] ) ) {
					wp_send_json_error( $json['body'] );

					return;
				}
				if ( isset( $json['msg'] ) ) {
					wp_send_json_error( $json['msg'] );

					return;
				}

				/* translators: %s is the JSON response. */
				wp_send_json_error( sprintf( __( 'An error occurred - JSON response: %s', 'wp-migrate-db' ), $json ) );

				return;
			}
		}

		$return = apply_filters( 'wpmdb_before_response', $return );
		$output = false === $return ? '' : $return;

		if ( $raw ) {
			echo $output;

			if ( defined( 'DOING_WPMDB_TESTS' ) ) {
				throw new Exception( 'WPMDB TEST DIE' );
			}

			die();
		}

		wp_send_json_success( $output );
	}

	public function check_ajax_referer( $action ) {
		if ( defined( 'DOING_WPMDB_TESTS' ) ) {
			return;
		}

		$result = Util::check_ajax_referer( $action, 'nonce', false );

		if ( false === $result ) {
			/* translators: %s is the AJAX action name. */
			$this->end_ajax(
				new WP_Error(
					'wpmdb_invalid_nonce',
					sprintf( __( 'Invalid nonce for: %s', 'wp-migrate-db' ), $action )
				)
			);
		}

		$cap = Util::get_ajax_cap();

		if ( ! current_user_can( $cap ) ) {
			$return = array(
				'wpmdb_error' => 1,
				/* translators: %s is the AJAX action name. */
				'body'        => sprintf( __( 'Access denied for: %s', 'wp-migrate-db' ), $action ),
			);
			$this->end_ajax( json_encode( $return ) );
		}
	}

	/**
	 * Converts a keyed array to a multipart HTTP request body string.
	 *
	 * @param array<string,string> $data
	 *
	 * @return array<string,string>|string
	 */
	public function array_to_multipart( &$data ) {
		if ( ! $data || ! is_array( $data ) ) {
			return $data;
		}

		$result = '';

		foreach ( $data as $key => &$value ) {
			$result .= '--' . $this->props->multipart_boundary . "\r\n" . sprintf(
					'Content-Disposition: form-data; name="%s"',
					$key
				);

			if ( 'chunk' == $key ) {
				if ( $data['chunk_gzipped'] ) {
					$result .= "; filename=\"chunk.txt.gz\"\r\nContent-Type: application/x-gzip";
				} else {
					$result .= "; filename=\"chunk.txt\"\r\nContent-Type: text/plain;";
				}
			} else {
				$result .= "\r\nContent-Type: text/plain; charset=" . get_option( 'blog_charset' );
			}

			/**
			 * The $value should be assigned to the $result on its own to prevent
			 * creating a temporary string.
			 *
			 * This used to be:
			 *    $result .= "\r\n\r\n" . $value . "\r\n";
			 * but that was using unnecessary memory.
			 */
			$result .= "\r\n\r\n";
			$result .= $value;
			$result .= "\r\n";
		}

		$result .= '--' . $this->props->multipart_boundary . "--\r\n";

		return $result;
	}

	/**
	 * Check for download
	 * if found prepare file for download
	 *
	 * @return void
	 */
	function http_verify_download() {
		if ( empty( $_GET['download'] ) ) {
			return;
		}

		// Verify user has appropriate capability
		$cap = Util::get_ajax_cap();
		if ( ! current_user_can( $cap ) ) {
			wp_die( __( 'You do not have permission to download files.', 'wp-migrate-db' ) );
		}

		// Verify nonce to prevent CSRF
		$nonce = isset( $_GET['nonce'] ) ? $_GET['nonce'] : '';
		if ( ! wp_verify_nonce( $nonce, 'wpmdb-download' ) ) {
			wp_die( __( 'Security check failed. Please refresh the page and try again.', 'wp-migrate-db' ) );
		}

		$this->filesystem->download_file();
	}
}
