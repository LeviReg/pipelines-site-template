<?php

namespace NitroPack\Feature\Logger;

use \NitroPack\SDK\Filesystem;

class Logger {
	private $nitro;
	public $separator;
	const ERROR = 3;
	const NOTICE = 2;
	const INFO = 1;

	/** Mapping of log levels to their string representations */
	private $level_value;

	/** Prefix added to every message while set, e.g. "[AI]" for whatever an ability call logs. */
	private static $context = '';

	/**
	 * Tags every entry written from now on with a prefix, until it is set back.
	 * Used to mark entries that were caused by an AI agent through the Abilities API.
	 *
	 * @param string $context Prefix such as "[AI]"; an empty string clears it.
	 * @return string The previous prefix, to pass back when done.
	 */
	public static function set_context( string $context ): string {
		$previous = self::$context;
		self::$context = $context;

		return $previous;
	}

	/**
	 * Logger constructor.
	 *
	 * @param int $level The logging level (default: ERROR)
	 */
	public function __construct( $nitro ) {
		$this->nitro = $nitro;
		$this->separator = ';';
		$this->level_value = [ 
			self::ERROR => 'ERROR',
			self::NOTICE => 'NOTICE',
			self::INFO => 'INFO'
		];
	}

	/**
	 * Determines if the current execution environment is CLI (Command Line Interface).
	 *
	 * This function checks various indicators to determine if the script is being run from the command line.
	 * It returns true if any of the following conditions are met:
	 * - The STDIN constant is defined.
	 * - The PHP SAPI name is 'cli'.
	 * - The 'SHELL' key exists in the $_ENV array.
	 * - The $_SERVER array lacks 'REMOTE_ADDR' and 'HTTP_USER_AGENT', and has arguments in 'argv'.
	 * - The 'REQUEST_METHOD' key does not exist in the $_SERVER array.
	 *
	 * @return bool True if the script is running in CLI mode, false otherwise.
	 */
	private function is_cli() {
		if ( defined( 'STDIN' ) ) {
			return true;
		}

		if ( php_sapi_name() === 'cli' ) {
			return true;
		}

		if ( array_key_exists( 'SHELL', $_ENV ) ) {
			return true;
		}

		if ( empty( $_SERVER['REMOTE_ADDR'] ) and ! isset( $_SERVER['HTTP_USER_AGENT'] ) and count( $_SERVER['argv'] ) > 0 ) {
			return true;
		}

		if ( ! array_key_exists( 'REQUEST_METHOD', $_SERVER ) ) {
			return true;
		}

		return false;
	}
	/**
	 * Log a message with the specified level.
	 * The message will be logged only if the current log level meets the minimum log level requirement.
	 * The log level is first fetched from the config.json if the value is not found then it is fetched from the database.
	 * The reason is that when connecting or disconnecting NitroPack, the config.json is empty.
	 *
	 * @param int $level The log level of the message
	 * @param string $message The message to log
	 * @return void
	 */
	private function log( $level, $message ) {
		$siteConfig = $this->nitro->getSiteConfig();
		$configLevel = ! empty( $siteConfig['minimumLogLevel'] ) ? $siteConfig['minimumLogLevel'] : null;

		if ( ! $configLevel ) {
			if ( ! function_exists( 'get_option' ) ) {
				return;
			}

			$configLevel = (int) get_option( 'nitropack-minimumLogLevel', null );
		}

		// Check if the log level is set and if the current log level meets the minimum log level requirement
		if ( $configLevel === null || $level < $configLevel ) {
			return;
		}

		if ( ! $this->init_logs_dir() )
			return;

		$log_file = LogFiles::current_log_file( date( 'Y-m-d' ) );
		$max_size = $this->get_max_log_filesize();

		if ( Filesystem::fileExists( $log_file ) && filesize( $log_file ) > $max_size ) {
			error_log( "NitroPack log file has reached maximum size. Logging stopped." );
			return;
		}

		$prepend = '';
		if ( $this->is_cli() )
			$prepend = '[CLI] ';
		if ( '' !== self::$context )
			$prepend .= self::$context . ' ';
		$level = $this->level_value[ $level ];
		$content = [ 
			'Date' => date( 'Y-m-d H:i:s' ),
			'Level' => $level,
			'Message' => $prepend . $message,
		];

		$this->write_to_log_file( $log_file, $content );
	}
	public function error( $message ) {
		$this->log( self::ERROR, $message );
	}
	public function notice( $message ) {		
		$this->log( self::NOTICE, $message );
	}
	public function info( $message ) {
		$this->log( self::INFO, $message );
	}
	/**
	 * Initialize the logs directory.
	 *
	 * @return bool True if the directory exists or was created successfully, false otherwise
	 */
	private function init_logs_dir() {
		if ( ! $this->data_logs_dir_exists() && ! mkdir( NITROPACK_LOGS_DATA_DIR ) ) {
			error_log( "Failed to create nitroopack logs directory: " . NITROPACK_LOGS_DATA_DIR );
			return false;
		}

		// Deny-all .htaccess, index.html and secret file names (existing sites included) before anything is written.
		LogFiles::secure_dir();
		return true;
	}

	/**
	 * Check if the data logs directory exists.
	 *
	 * @return bool True if the directory exists, false otherwise
	 */
	private function data_logs_dir_exists() {
		return defined( "NITROPACK_LOGS_DATA_DIR" ) && is_dir( NITROPACK_LOGS_DATA_DIR );
	}

	/**
	 * Get the maximum log file size.
	 *
	 * @return int The maximum log file size in bytes
	 */
	private function get_max_log_filesize() {
		return apply_filters( 'nitropack_max_log_filesize', 20 * 1024 * 1024 ); // 20MB
	}

	/**
	 * Rotate the log file by renaming it with a timestamp.
	 *
	 * @param string $log_file The path to the log file
	 * @return bool True if rotation was successful, false otherwise
	 */
	private function rotate_log_file( $log_file ) {
		$rotated_file = $log_file . '.' . date( 'Y-m-d-H-i-s' );
		return rename( $log_file, $rotated_file );
	}

	/**
	 * Write content to the log file.
	 *
	 * @param string $log_file The path to the log file
	 * @param array $content The content to write to the log file
	 * @return void
	 */
	private function write_to_log_file( $log_file, $content ) {
		$file_handle = fopen( $log_file, 'a' );

		if ( $file_handle === false ) {
			error_log( "Failed to open nitropack log file: $log_file" );
			return;
		}

		//chmod($log_file, $this->get_chmod());

		// Lock, then decide about the header: the file is created empty when the day's name is picked, and
		// concurrent requests would otherwise all see it empty and each write the header.
		flock( $file_handle, LOCK_EX );
		$stat = fstat( $file_handle );
		if ( $stat && $stat['size'] === 0 ) {
			fputcsv( $file_handle, array_keys( $content ), $this->separator, '"' , '\\' );
		}

		fputcsv( $file_handle, $content, $this->separator, '"' , '\\' );
		fflush( $file_handle );
		flock( $file_handle, LOCK_UN );
		fclose( $file_handle );
	}
}