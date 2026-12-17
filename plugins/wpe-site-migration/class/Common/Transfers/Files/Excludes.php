<?php

namespace DeliciousBrains\WPMDB\Common\Transfers\Files;

use DeliciousBrains\WPMDB\Common\Debug;
use DeliciousBrains\WPMDB\Data\Stage;

/**
 * Class Excludes
 *
 * @package WPMDB\Transfers\Excludes
 *
 * @phpstan-import-type StageName from Stage
 */
class Excludes {
	const ALL_STAGES = [
		'.git',
		'*.DS_Store*',
		'node_modules',
	];

	const MEDIA_FILES = [
		'*.sql',
		'*.log',
		'*backup*/',
		'*cache*/',
		'/ao_ccss/',
		'/elementor/css/',
		'/rank-math/',
		'/wpcf7_captcha/',
	];

	const THEME_FILES = [];

	const PLUGIN_FILES = [
		'/bluehost-wordpress-plugin/',
		'/dreamhost-panel-login.php',
		'/sg-cachepress/',
		'/sg-security/',
		'/wordpress-starter/',
		'/wpengine-ssl-helper/',
		'/wp-engine-ssl-helper/',
	];

	const MUPLUGIN_FILES = [
		'/endurance-browser-cache.php',
		'/endurance-page-cache.php',
		'/endurance-php-edge.php',
		'/kinsta*',
		'/loader.php',
		'/mu-plugin.php',
		'/pagely*',
		'/pantheon*',
		'/sso.php',
		'/wpcomsh/',
		'/wpcomsh-loader.php',
		'/wpengine-security-auditor.php',
		'/wpengine-common/',
		'/wpe-wp-sign-on-plugin/',
		'/wpe-wp-sign-on-plugin.php',
		'/wpe-elasticpress-autosuggest-logger/',
		'/wpe-elasticpress-autosuggest-logger.php',
		'/wpe-cache-plugin/',
		'/wpe-cache-plugin.php',
		'/wpe-update-source-selector/',
		'/wpe-update-source-selector.php',
	];

	const OTHER_FILES = [
		'*.sql',
		'*.log',
		'*backup*/',
		'backwpup-*',
		'*cache*/',
		'/litespeed/',
		'wflogs/',
		'updraft/',
	];

	const CORE_FILES = [];

	const ROOT_FILES = [
		// We do not filter root files
	];

	public $excludes;

	public function __construct() {
	}

	/**
	 * Whether a file should be skipped during a transfer based on exclude patterns.
	 *
	 * Patterns are glob-style. A leading '!' marks an include exception that
	 * overrides any matching exclude. Migration manifest files are always
	 * treated as excluded unless an include exception matches.
	 *
	 * When $filePath is under $stagePath, the stage directory is stripped so
	 * patterns match relative to the stage root. A pattern that starts with '/'
	 * then only matches at that root (not in nested directories). If the file
	 * is not under $stagePath, the full path is matched instead.
	 *
	 * @param string $filePath  Absolute path of the file being considered.
	 * @param array  $excludes  Glob-style exclude (and '!'-prefixed include) patterns.
	 * @param string $stagePath Absolute path of the transfer stage root (e.g. wp-content/plugins).
	 *
	 * @return bool True if the file should be excluded from the transfer.
	 */
	public static function shouldExcludeFile( $filePath, $excludes, $stagePath ) {
		$matches = [];

		// Check for manifest files, don't want those suckers,
		// Unless later explicitly included for some reason.
		if ( preg_match( "/(([a-z0-9]+-){5})manifest/", wp_basename( $filePath ) ) ) {
			Debug::log( __FUNCTION__ . ': Exclude manifest path:- ' . $filePath, Debug::DEBUG_CONTEXT_FILE_FILTERING );
			$matches['exclude'][ $filePath ][] = $filePath;
		}

		if ( empty( $excludes ) || ! is_array( $excludes ) ) {
			Debug::log( __FUNCTION__ . ': Excludes empty or not array:-', Debug::DEBUG_CONTEXT_FILE_FILTERING );
			Debug::log( $excludes, Debug::DEBUG_CONTEXT_FILE_FILTERING );

			return count( $matches ) > 0;
		}

		$filePath        = wp_normalize_path( $filePath );
		$stagePath       = ! empty( $stagePath ) ? wp_normalize_path( $stagePath ) : $stagePath;

		$isRelativeToStage = ! empty( $stagePath ) ? ( 0 === strpos( $filePath, $stagePath ) ) : false;
		$pathToMatch       = $isRelativeToStage ? str_replace( $stagePath, '', $filePath ) : $filePath;

		// Root-anchored patterns expect a leading slash after the stage dir is stripped,
		// regardless of whether the stage path had a trailing slash.
		if ( $isRelativeToStage && '' !== $pathToMatch && '/' !== $pathToMatch[0] ) {
			$pathToMatch = '/' . $pathToMatch;
		}

		foreach ( $excludes as $pattern ) {
			$include = false;

			if ( empty( $pattern ) ) {
				continue;
			}

			// If pattern starts with an exclamation mark remove exclamation mark and check if pattern matches current file path
			if ( 0 === strpos( $pattern, '!' ) ) {
				$pattern = ltrim( $pattern, '!' );
				$include = true;
			}

			if ( self::pathMatches( $pathToMatch, $pattern, false, $isRelativeToStage ) ) {
				$type                            = $include ? 'include' : 'exclude';
				$matches[ $type ][ $filePath ][] = $pattern;
			}
		}

		// If the file should be included (based on the '!' character) none of the matched exclusion patterns matter
		if ( ! empty( $matches['include'] ) ) {
			$matches = [];
		}

		return count( $matches ) > 0;
	}

	/**
	 *
	 * Convert glob pattern to regex
	 * https://stackoverflow.com/a/13914119/130596
	 *
	 * @param string $path
	 * @param string $pattern
	 * @param bool   $ignoreCase
	 * @param bool   $isRelativeToStage
	 *
	 * @return bool
	 */
	public static function pathMatches( $path, $pattern, $ignoreCase = false, $isRelativeToStage = false ) {
		$expr = preg_replace_callback( '/[\\\\^$.[\\]|()?*+{}\\-\\/]/', function ( $matches ) {
			switch ( $matches[0] ) {
				case '*':
					return '.*';
				case '?':
					return '.';
				default:
					return '\\' . $matches[0];
			}
		}, $pattern );

		// Add support for matching strings starting with "/"
		if ( $isRelativeToStage && ( 0 === strpos( $pattern, '/' ) ) ) {
			$expr = '^' . $expr;
		}

		$expr = '/' . $expr . '/';
		if ( $ignoreCase ) {
			$expr .= 'i';
		}

		return (bool) preg_match( $expr, $path );
	}

	/**
	 * Get the excludes for each stage
	 *
	 * @param StageName $stage The name of the stage to get excludes for.
	 *
	 * @return array
	 **/
	public static function get_excludes_for_stage( $stage ) {
		$base_excludes = apply_filters( 'wpmdb_all_stages_excludes', self::ALL_STAGES );

		switch ( $stage ) {
			case Stage::MEDIA_FILES:
				$stage_excludes = apply_filters( 'wpmdb_media_files_excludes', self::MEDIA_FILES );
				break;
			case Stage::THEME_FILES:
				$stage_excludes = apply_filters( 'wpmdb_theme_files_excludes', self::THEME_FILES );
				break;
			case Stage::PLUGIN_FILES:
				$stage_excludes = apply_filters( 'wpmdb_plugin_files_excludes', self::PLUGIN_FILES );
				break;
			case Stage::MUPLUGIN_FILES:
				$stage_excludes = apply_filters( 'wpmdb_muplugin_files_excludes', self::MUPLUGIN_FILES );
				break;
			case Stage::OTHER_FILES:
				$stage_excludes = apply_filters( 'wpmdb_other_files_excludes', self::OTHER_FILES );
				break;
			case Stage::CORE_FILES:
				$stage_excludes = apply_filters( 'wpmdb_core_files_excludes', self::CORE_FILES );
				break;
			case Stage::ROOT_FILES:
				$stage_excludes = apply_filters( 'wpmdb_root_files_excludes', self::ROOT_FILES );
				break;
		}
		// Sort base and stage excludes separately so base are always first
		sort( $base_excludes );
		sort( $stage_excludes );
		$complete_excludes = array_merge( $base_excludes, $stage_excludes );

		return $complete_excludes;
	}
}
