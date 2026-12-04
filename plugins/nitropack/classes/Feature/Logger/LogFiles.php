<?php

namespace NitroPack\Feature\Logger;

use \NitroPack\SDK\Filesystem;

/**
 * Names and protection of the files in NITROPACK_LOGS_DATA_DIR.
 *
 * The logs live in wp-content/uploads, which the web server can serve directly:
 * - Apache: the .htaccess in the directory denies all requests.
 * - Nginx and others ignore .htaccess, so every file name carries a random suffix and its URL can't be guessed.
 *   The suffix is generated once, when the day's file is created, and is unrelated to any other file's suffix.
 *   Today's file is found again by its date, so nothing depends on wp-config keys or the database.
 * Admins download the files through an authenticated AJAX endpoint (see Settings\Logger::nitropack_download_log_ajax()).
 */
class LogFiles {
	const HTACCESS = "# Deny all requests to NitroPack logs. They are downloaded through wp-admin.\n"
		. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
		. "<IfModule !mod_authz_core.c>\n\tOrder Allow,Deny\n\tDeny from all\n</IfModule>\n";

	/**
	 * Whether secure_dir() already ran in this request.
	 * @var bool
	 */
	private static $secured = false;

	/** Length of the random part of new file names. Change it here only, the lookup pattern follows. */
	const SUFFIX_LENGTH = 8;

	/**
	 * Regex source of the random part of a file name, as used for finding and displaying files.
	 * Accepts the current length and up to 16, so files from earlier versions are still found and listed.
	 */
	const SUFFIX_PATTERN = '[A-Za-z0-9]{' . self::SUFFIX_LENGTH . ',16}';

	/**
	 * Log file paths by date, so each log call in a request doesn't scan the directory again.
	 * @var array<string,string>
	 */
	private static $files = [];

	/**
	 * Random, unguessable part of a file name using native php functions.
	 * @return string SUFFIX_LENGTH lowercase hex characters.
	 */
	public static function random_suffix() {
		// Round the byte count up so an odd SUFFIX_LENGTH still gets an integer, then trim to the exact length.
		return substr( bin2hex( random_bytes( intdiv( self::SUFFIX_LENGTH + 1, 2 ) ) ), 0, self::SUFFIX_LENGTH );
	}

	/**
	 * @return string The logs directory with a trailing slash.
	 */
	private static function dir() {
		return nitropack_trailingslashit( NITROPACK_LOGS_DATA_DIR );
	}

	/**
	 * Finds the existing log file of a date, whatever its random suffix is.
	 * If there is more than one, the first by name wins.
	 * @param string $date Y-m-d
	 * @return string|null Full path, or null when there is none.
	 */
	public static function find_log_file( $date ) {
		if ( ! defined( 'NITROPACK_LOGS_DATA_DIR' ) || ! is_dir( NITROPACK_LOGS_DATA_DIR ) ) {
			return null;
		}
		$matches = [];
		$pattern = '/^' . preg_quote( $date, '/' ) . '_nitropack_log_' . self::SUFFIX_PATTERN . '\.csv$/';
		foreach ( (array) scandir( self::dir() ) as $file ) {
			if ( preg_match( $pattern, $file ) ) {
				$matches[] = $file;
			}
		}
		if ( ! $matches ) {
			return null;
		}
		sort( $matches );
		return self::dir() . $matches[0];
	}

	/**
	 * Path of the log file of a date. Created (empty, with a new random name) when the date has none yet.
	 * Creation is serialized with a lock, so concurrent requests end up with one file per day.
	 * @param string $date Y-m-d
	 * @return string
	 */
	public static function current_log_file( $date ) {
		if ( isset( self::$files[ $date ] ) && is_file( self::$files[ $date ] ) ) {
			return self::$files[ $date ];
		}

		$path = self::find_log_file( $date );
		if ( ! $path ) {
			$lock = @fopen( self::dir() . '.lock', 'c' );
			if ( $lock ) {
				flock( $lock, LOCK_EX );
			}
			// Another request may have created it while we waited for the lock.
			$path = self::find_log_file( $date );
			if ( ! $path ) {
				$path = self::dir() . $date . '_nitropack_log_' . self::random_suffix() . '.csv';
				@touch( $path );
			}
			if ( $lock ) {
				flock( $lock, LOCK_UN );
				fclose( $lock );
			}
		}

		self::$files[ $date ] = $path;
		return $path;
	}

	/**
	 * Name for a new logs archive. Every "Download all" gets a new one, see delete_archives().
	 * @return string e.g. nitropack_logs_1a2b3c4d.zip
	 */
	public static function new_archive_filename() {
		return 'nitropack_logs_' . self::random_suffix() . '.zip';
	}

	/**
	 * Deletes earlier archives, so there is only ever one.
	 * @return void
	 */
	public static function delete_archives() {
		if ( ! defined( 'NITROPACK_LOGS_DATA_DIR' ) || ! is_dir( NITROPACK_LOGS_DATA_DIR ) ) {
			return;
		}
		foreach ( (array) scandir( self::dir() ) as $file ) {
			if ( preg_match( '/^nitropack_logs_' . self::SUFFIX_PATTERN . '\.zip$/', $file ) ) {
				Filesystem::deleteFile( self::dir() . $file );
			}
		}
	}

	/**
	 * File name without the random suffix, shown in the admin and used for downloads.
	 * @param string $filename
	 * @return string
	 */
	public static function display_name( $filename ) {
		return preg_replace( '/_' . self::SUFFIX_PATTERN . '\.(csv|zip)$/', '.$1', $filename );
	}

	/**
	 * Full path of a file in the logs directory, or null when $filename isn't a log or archive there.
	 * Only bare file names are accepted, so a request can't reach files outside the directory.
	 * @param string $filename
	 * @return string|null
	 */
	public static function get_path( $filename ) {
		if ( ! is_string( $filename ) || $filename !== basename( $filename ) || ! preg_match( '/^[A-Za-z0-9_.-]+\.(csv|zip)$/', $filename ) ) {
			return null;
		}
		$path = nitropack_trailingslashit( NITROPACK_LOGS_DATA_DIR ) . $filename;
		return is_file( $path ) ? $path : null;
	}

	/**
	 * Make sure the logs directory has the deny-all .htaccess and an empty index.html, and move files written
	 * before the secret suffix existed to suffixed names. Runs at most once per request.
	 * @return void
	 */
	public static function secure_dir() {
		if ( self::$secured || ! defined( 'NITROPACK_LOGS_DATA_DIR' ) || ! is_dir( NITROPACK_LOGS_DATA_DIR ) ) {
			return;
		}
		self::$secured = true;
		$dir = nitropack_trailingslashit( NITROPACK_LOGS_DATA_DIR );

		$htaccess = $dir . '.htaccess';
		if ( ! Filesystem::fileExists( $htaccess ) || Filesystem::fileGetContents( $htaccess ) !== self::HTACCESS ) {
			Filesystem::filePutContents( $htaccess, self::HTACCESS );
		}
		if ( ! Filesystem::fileExists( $dir . 'index.html' ) ) {
			Filesystem::filePutContents( $dir . 'index.html', '' );
		}

		foreach ( (array) scandir( $dir ) as $file ) {
			if ( preg_match( '/^(\d{4}-\d{2}-\d{2})_nitropack_log\.csv$/', $file, $match ) ) {
				// Written before names had a random suffix. Keep the entries, under a suffixed name.
				$date = $match[1];
				if ( self::find_log_file( $date ) ) {
					$date .= '-legacy';
				}
				rename( $dir . $file, $dir . $date . '_nitropack_log_' . self::random_suffix() . '.csv' );
			} elseif ( $file === 'nitropack_logs.zip' ) {
				// Regenerated on the next "Download all".
				Filesystem::deleteFile( $dir . $file );
			}
		}
	}
}
