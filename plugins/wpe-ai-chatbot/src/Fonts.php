<?php
/**
 * Font downloader and cache manager for WPE AI Chatbot.
 *
 * Resolves Google Fonts CSS2 stylesheets, downloads woff2 subsets for weights
 * 500 and 600, stores them under the uploads directory, and returns a manifest
 * describing the cached files. Visitors never contact Google's CDN — files are
 * served from the same origin after the admin saves their font choice.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Fonts
 *
 * Self-contained download and caching engine for Google Fonts. No save
 * integration (that lives in Phase 2); this class is a pure storage engine.
 */
class Fonts {

	/**
	 * Google Fonts CSS2 API endpoint.
	 *
	 * @var string
	 */
	const CSS2_ENDPOINT = 'https://fonts.googleapis.com/css2';

	/**
	 * Subdirectory under uploads for cached font files.
	 *
	 * @var string
	 */
	const UPLOAD_SUBDIR = 'wpe-ai-chatbot/fonts';

	/**
	 * Target font weights. The downloader finds the closest available weight
	 * in each font's weight list for each target, then requests those from
	 * the Google Fonts CSS2 API.
	 *
	 * @var int[]
	 */
	const WEIGHTS = array( 500, 600 );

	/**
	 * Timeout in seconds for the CSS2 stylesheet request.
	 *
	 * @var int
	 */
	const CSS_TIMEOUT = 10;

	/**
	 * Timeout in seconds for each woff2 file download.
	 *
	 * @var int
	 */
	const FILE_TIMEOUT = 10;

	/**
	 * Maximum allowed size in bytes for a single woff2 file.
	 *
	 * @var int
	 */
	const MAX_FILE_BYTES = 1048576;

	/**
	 * Maximum number of @font-face blocks accepted from the CSS2 response.
	 *
	 * Guards against unexpectedly large responses.
	 *
	 * @var int
	 */
	const MAX_FILES = 32;

	/**
	 * Inclusive upper bound for the "Latin" codepoint range used when filtering
	 * font-face blocks. U+04FF is the last codepoint in the Cyrillic block,
	 * so U+0000–U+04FF covers Basic Latin, Latin Extended, IPA, Greek, and
	 * Cyrillic — all scripts a chatbot UI is likely to render.
	 *
	 * @var int
	 */
	const LATIN_CODEPOINT_CEILING = 0x04FF;

	/**
	 * Minimum number of codepoints a font-face block must cover within
	 * U+0000–LATIN_CODEPOINT_CEILING to be included in the downloaded set.
	 *
	 * CJK fonts (e.g. Noto Sans JP) produce hundreds of font-face blocks; the
	 * CJK-only blocks contain at most a handful of scattered ASCII codepoints
	 * while the genuine Latin/Cyrillic blocks contain dozens or more. A
	 * threshold of 10 cleanly separates the two groups.
	 *
	 * @var int
	 */
	const MIN_LATIN_CODEPOINTS = 10;

	/**
	 * User-Agent string sent with all HTTP requests.
	 *
	 * Google Fonts serves woff2 only to modern browsers; a Chrome UA is required.
	 *
	 * @var string
	 */
	const REQUEST_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

	/**
	 * Cached font list loaded from googleFonts.json.
	 *
	 * @var array<string,array{category:string,weights:int[]}>|null  Map of family → {category, weights}.
	 */
	private static ?array $font_map = null;

	// -------------------------------------------------------------------------
	// Public API
	// -------------------------------------------------------------------------

	/**
	 * Returns true when $family appears in the picker's allowed font list.
	 *
	 * @since 0.4.0
	 * @param string $family Google Fonts family name, e.g. "Roboto Slab".
	 * @return bool
	 */
	public static function is_allowed_family( string $family ): bool {
		$map = self::load_font_map();
		return isset( $map[ $family ] );
	}

	/**
	 * Returns the CSS generic fallback family for $family.
	 *
	 * @since 0.4.0
	 * @param string $family Google Fonts family name.
	 * @return string "serif" | "monospace" | "sans-serif".
	 */
	public static function category_generic( string $family ): string {
		$map      = self::load_font_map();
		$category = $map[ $family ]['category'] ?? '';
		if ( 'serif' === $category || 'monospace' === $category ) {
			return $category;
		}
		return 'sans-serif';
	}

	/**
	 * Ensures the given family is cached under uploads. Idempotent.
	 *
	 * Returns an existing manifest immediately when the family is already cached.
	 * On success, prunes all other cached family directories.
	 *
	 * @since 0.4.0
	 * @param string $family Google Fonts family name.
	 * @return array<int,array{weight:int,unicodeRange:string,url:string}>|WP_Error
	 */
	public static function ensure_cached( string $family ) {
		if ( ! self::is_allowed_family( $family ) ) {
			return new WP_Error(
				'font_not_allowed',
				__( 'The requested font family is not in the allowed list.', 'wpe-ai-chatbot' ),
				array( 'family' => $family )
			);
		}

		$slug     = self::slug_for_family( $family );
		$manifest = self::get_manifest( $family );
		if ( ! empty( $manifest ) ) {
			self::prune_except( $family );
			return $manifest;
		}

		$weights = self::compute_request_weights( $family );
		$css     = self::resolve_css( $family, $weights );
		if ( is_wp_error( $css ) ) {
			return $css;
		}

		$faces = self::parse_font_faces( $css, $weights );
		if ( is_wp_error( $faces ) ) {
			return $faces;
		}

		$result = self::write_manifest( $slug, $faces, $family );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::prune_except( $family );
		return $result;
	}

	/**
	 * Returns the manifest for an already-cached family, or [] if not cached.
	 *
	 * @since 0.4.0
	 * @param string $family Google Fonts family name.
	 * @return array<int,array{weight:int,unicodeRange:string,url:string}>
	 */
	public static function get_manifest( string $family ): array {
		$dir_info = self::upload_dir_info();
		if ( is_wp_error( $dir_info ) ) {
			return array();
		}

		$slug          = self::slug_for_family( $family );
		$manifest_path = $dir_info['base_path'] . '/' . $slug . '/manifest.json';

		if ( ! file_exists( $manifest_path ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local filesystem read, not remote.
		$raw = file_get_contents( $manifest_path );
		if ( false === $raw ) {
			return array();
		}

		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Deletes the entire font cache, including the base directory itself.
	 *
	 * Unlike prune_except(), this also removes the base directory (and its
	 * index.html hardening file) rather than just the family subdirectories,
	 * since callers use this to fully clear plugin state (e.g. uninstall).
	 *
	 * @since 0.4.0
	 * @return void
	 */
	public static function purge_all(): void {
		$dir_info = self::upload_dir_info();
		if ( is_wp_error( $dir_info ) ) {
			return;
		}

		global $wp_filesystem;
		if ( ! isset( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			// Unlike init_filesystem(), check the return value: WP_Filesystem()
			// still populates $wp_filesystem even when connect() fails (e.g. an
			// unreachable FTP host on non-direct FS_METHOD hosts), so isset()
			// alone can't tell a broken filesystem from a working one. Uninstall
			// must degrade gracefully here, not fatal on a filesystem method call.
			if ( ! WP_Filesystem() ) {
				return;
			}
		}

		if ( $wp_filesystem->is_dir( $dir_info['base_path'] ) ) {
			$wp_filesystem->rmdir( $dir_info['base_path'], true );
		}
	}

	/**
	 * Deletes all cached family directories except $keep_family.
	 *
	 * @since 0.4.0
	 * @param string $keep_family Family to preserve. Pass '' to delete all.
	 * @return void
	 */
	public static function prune_except( string $keep_family ): void {
		$dir_info = self::upload_dir_info();
		if ( is_wp_error( $dir_info ) ) {
			return;
		}

		$base      = $dir_info['base_path'];
		$keep_slug = '' !== $keep_family ? self::slug_for_family( $keep_family ) : '';

		if ( ! is_dir( $base ) ) {
			return;
		}

		$entries = scandir( $base );
		if ( false === $entries ) {
			return;
		}

		self::init_filesystem();
		global $wp_filesystem;

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || 'index.html' === $entry ) {
				continue;
			}
			if ( $entry === $keep_slug ) {
				continue;
			}
			$full = $base . '/' . $entry;
			if ( is_dir( $full ) && isset( $wp_filesystem ) ) {
				$wp_filesystem->rmdir( $full, true );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Converts a family name to a filesystem-safe slug.
	 *
	 * @param string $family Google Fonts family name.
	 * @return string
	 */
	private static function slug_for_family( string $family ): string {
		$slug = strtolower( $family );
		$slug = (string) preg_replace( '/[^a-z0-9]+/', '-', $slug );
		return trim( $slug, '-' );
	}

	/**
	 * Loads and caches the googleFonts.json map (family → {category, weights}).
	 *
	 * @return array<string,array{category:string,weights:int[]}>
	 */
	private static function load_font_map(): array {
		if ( null !== self::$font_map ) {
			return self::$font_map;
		}

		$json_path = WPE_AI_CHATBOT_PLUGIN_DIR . 'shared/googleFonts.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local filesystem read.
		$raw = file_get_contents( $json_path );
		if ( false === $raw ) {
			self::$font_map = array();
			return self::$font_map;
		}

		$list = json_decode( $raw, true );
		if ( ! is_array( $list ) ) {
			self::$font_map = array();
			return self::$font_map;
		}

		$map = array();
		foreach ( $list as $entry ) {
			if ( ! isset( $entry['family'], $entry['category'] ) ) {
				continue;
			}
			$weights = array();
			if ( is_array( $entry['weights'] ?? null ) ) {
				foreach ( $entry['weights'] as $w ) {
					if ( is_int( $w ) ) {
						$weights[] = $w;
					}
				}
			}
			$map[ (string) $entry['family'] ] = array(
				'category' => (string) $entry['category'],
				'weights'  => $weights,
			);
		}

		self::$font_map = $map;
		return self::$font_map;
	}

	/**
	 * Returns upload directory info (base path + base URL) for the font cache.
	 *
	 * @return array{base_path:string,base_url:string}|WP_Error
	 */
	private static function upload_dir_info() {
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error(
				'font_upload_dir_error',
				__( 'Could not determine the uploads directory.', 'wpe-ai-chatbot' ),
				array( 'detail' => $upload['error'] )
			);
		}
		return array(
			'base_path' => rtrim( $upload['basedir'], '/\\' ) . '/' . self::UPLOAD_SUBDIR,
			'base_url'  => rtrim( $upload['baseurl'], '/' ) . '/' . self::UPLOAD_SUBDIR,
		);
	}

	/**
	 * Initializes WP_Filesystem if not already set up.
	 *
	 * @return void
	 */
	private static function init_filesystem(): void {
		global $wp_filesystem;
		if ( ! isset( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
	}

	/**
	 * Returns the weight in $available closest to $target.
	 *
	 * On a tie (equal distance), the lower weight wins — matching browser
	 * font-matching behaviour (CSS Fonts Level 4, §10.5).
	 *
	 * @param int[] $available Non-empty sorted list of available weights.
	 * @param int   $target    Desired weight.
	 * @return int
	 */
	private static function closest_weight( array $available, int $target ): int {
		$closest  = $available[0];
		$min_diff = abs( $available[0] - $target );
		foreach ( $available as $w ) {
			$diff = abs( $w - $target );
			if ( $diff < $min_diff || ( $diff === $min_diff && $w < $closest ) ) {
				$min_diff = $diff;
				$closest  = $w;
			}
		}
		return $closest;
	}

	/**
	 * Returns the actual weights to request from Google Fonts for $family.
	 *
	 * For each target weight in WEIGHTS, finds the closest non-italic weight
	 * the font supports. Deduplicates (a single-weight font yields one entry).
	 * Falls back to WEIGHTS when the font has no weight data.
	 *
	 * @param string $family Google Fonts family name.
	 * @return int[]
	 */
	private static function compute_request_weights( string $family ): array {
		$map       = self::load_font_map();
		$available = $map[ $family ]['weights'] ?? array();

		if ( empty( $available ) ) {
			return self::WEIGHTS;
		}

		$computed = array();
		foreach ( self::WEIGHTS as $target ) {
			$computed[] = self::closest_weight( $available, $target );
		}

		$unique = array_values( array_unique( $computed ) );
		sort( $unique );
		return $unique;
	}

	/**
	 * Fetches the Google Fonts CSS2 stylesheet for the given family.
	 *
	 * @param string $family  Google Fonts family name.
	 * @param int[]  $weights Exact weight values to request (e.g. [400] or [500, 600]).
	 * @return string|WP_Error CSS body on success, WP_Error on failure.
	 */
	private static function resolve_css( string $family, array $weights ) {
		// Build the URL manually: add_query_arg would encode the colon/semicolons
		// inside ':wght@...', which the CSS2 API does not accept. rawurlencode
		// the family name only (RFC 3986), then append the axis spec literally.
		$url      = self::CSS2_ENDPOINT . '?family=' . rawurlencode( $family ) . ':wght@' . implode( ';', $weights );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => self::CSS_TIMEOUT,
				'user-agent' => self::REQUEST_UA,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'font_css_request_failed',
				__( 'Failed to fetch the font stylesheet.', 'wpe-ai-chatbot' ),
				array( 'family' => $family )
			);
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return new WP_Error(
				'font_css_bad_status',
				__( 'Font stylesheet returned an unexpected status.', 'wpe-ai-chatbot' ),
				array( 'status' => $status )
			);
		}

		$body = wp_remote_retrieve_body( $response );
		if ( '' === $body ) {
			return new WP_Error(
				'font_css_empty',
				__( 'Font stylesheet response was empty.', 'wpe-ai-chatbot' ),
				array( 'family' => $family )
			);
		}

		return $body;
	}

	/**
	 * Parses @font-face blocks from a Google Fonts CSS2 response.
	 *
	 * Only returns blocks for weights in $allowed_weights whose src URL is on
	 * fonts.gstatic.com and ends in .woff2.
	 *
	 * @param string $css             Raw CSS body.
	 * @param int[]  $allowed_weights Weight values to accept (e.g. [400] or [500, 600]).
	 * @return array<int,array{weight:int,unicodeRange:string,srcUrl:string}>|WP_Error
	 */
	private static function parse_font_faces( string $css, array $allowed_weights ) {
		$matches = array();
		preg_match_all( '/@font-face\s*\{([^}]+)\}/s', $css, $matches );

		if ( empty( $matches[1] ) ) {
			return new WP_Error(
				'font_css_no_faces',
				__( 'No @font-face blocks found in stylesheet.', 'wpe-ai-chatbot' )
			);
		}

		$allowed_weights = array_flip( $allowed_weights );
		$faces           = array();

		foreach ( $matches[1] as $block ) {
			$face = self::parse_single_face( $block, $allowed_weights );
			if ( null !== $face ) {
				$faces[] = $face;
			}
		}

		if ( count( $faces ) > self::MAX_FILES ) {
			return new WP_Error(
				'font_too_many_faces',
				__( 'Font stylesheet contains too many @font-face blocks.', 'wpe-ai-chatbot' ),
				array( 'count' => count( $faces ) )
			);
		}

		if ( empty( $faces ) ) {
			return new WP_Error(
				'font_no_valid_faces',
				__( 'No valid woff2 @font-face blocks found for the requested weights.', 'wpe-ai-chatbot' )
			);
		}

		return $faces;
	}

	/**
	 * Counts codepoints covered by a CSS unicode-range descriptor that fall
	 * within U+0000–LATIN_CODEPOINT_CEILING (inclusive).
	 *
	 * Handles individual codepoints (U+0041), explicit ranges (U+0041-005A),
	 * and wildcard tokens (U+00??). Returns 0 for malformed tokens.
	 *
	 * @since 0.4.0
	 * @param string $unicode_range Raw unicode-range CSS value, e.g. "U+0000-00FF, U+0131".
	 * @return int
	 */
	private static function count_latin_codepoints( string $unicode_range ): int {
		$tokens = preg_split( '/\s*,\s*/', $unicode_range );
		if ( false === $tokens ) {
			return 0;
		}
		$total = 0;
		foreach ( $tokens as $token ) {
			$token = trim( $token );
			if ( ! preg_match( '/^U\+([0-9A-F?]+)(?:-([0-9A-F]+))?$/i', $token, $m ) ) {
				continue;
			}
			$start = (int) hexdec( str_replace( '?', '0', $m[1] ) );
			$end   = isset( $m[2] )
				? (int) hexdec( $m[2] )
				: (int) hexdec( str_replace( '?', 'F', $m[1] ) );
			if ( $start > self::LATIN_CODEPOINT_CEILING ) {
				continue;
			}
			$total += min( $end, self::LATIN_CODEPOINT_CEILING ) - $start + 1;
		}
		return $total;
	}

	/**
	 * Parses a single @font-face block body. Returns null to skip the block.
	 *
	 * @param string         $block           CSS block body (between braces).
	 * @param array<int,int> $allowed_weights Flipped map of allowed weight values.
	 * @return array{weight:int,unicodeRange:string,srcUrl:string}|null
	 */
	private static function parse_single_face( string $block, array $allowed_weights ): ?array {
		if ( ! preg_match( '/font-weight\s*:\s*(\d+)/i', $block, $m ) ) {
			return null;
		}
		$weight = (int) $m[1];
		if ( ! isset( $allowed_weights[ $weight ] ) ) {
			return null;
		}

		if ( ! preg_match( '/unicode-range\s*:\s*([^;]+);/i', $block, $m ) ) {
			return null;
		}
		$unicode_range = trim( $m[1] );

		if ( self::count_latin_codepoints( $unicode_range ) < self::MIN_LATIN_CODEPOINTS ) {
			return null;
		}

		if ( ! preg_match( '/src\s*:[^;]*url\((https?:\/\/fonts\.gstatic\.com[^\)]+\.woff2(?:\?[^\)]*)?)\)/i', $block, $m ) ) {
			return null;
		}
		$src_url = trim( $m[1], '\'" ' );
		if ( 0 !== strpos( $src_url, 'https://fonts.gstatic.com' ) ) {
			return null;
		}

		return array(
			'weight'       => $weight,
			'unicodeRange' => $unicode_range,
			'srcUrl'       => $src_url,
		);
	}

	/**
	 * Downloads a single woff2 file and returns its binary content.
	 *
	 * Validates HTTP status, WOFF2 magic bytes, and file size.
	 *
	 * @param string $url Source URL on fonts.gstatic.com.
	 * @return string|WP_Error Raw file bytes on success, WP_Error on failure.
	 */
	private static function download_file( string $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => self::FILE_TIMEOUT,
				'user-agent'          => self::REQUEST_UA,
				'limit_response_size' => self::MAX_FILE_BYTES,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'font_file_request_failed',
				__( 'Failed to download font file.', 'wpe-ai-chatbot' )
			);
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return new WP_Error(
				'font_file_bad_status',
				__( 'Font file download returned an unexpected status.', 'wpe-ai-chatbot' ),
				array( 'status' => $status )
			);
		}

		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_FILE_BYTES ) {
			return new WP_Error(
				'font_file_too_large',
				__( 'Font file exceeds the maximum allowed size.', 'wpe-ai-chatbot' )
			);
		}

		// WOFF2 magic bytes: 'wOF2' = 0x774F4632.
		if ( strlen( $body ) < 4 || substr( $body, 0, 4 ) !== 'wOF2' ) {
			return new WP_Error(
				'font_file_invalid_magic',
				__( 'Downloaded file does not appear to be a valid WOFF2 font.', 'wpe-ai-chatbot' )
			);
		}

		return $body;
	}

	/**
	 * Extracts a stable, filesystem-safe subset label from a gstatic URL.
	 *
	 * Uses the filename portion of the URL (without extension) as the label.
	 *
	 * @param string $url fonts.gstatic.com URL.
	 * @return string
	 */
	private static function subset_label_from_url( string $url ): string {
		$base = (string) wp_basename( $url );
		// Strip query string if any, then extension.
		$base = strtok( $base, '?' );
		if ( false === $base ) {
			return 'subset';
		}
		$no_ext = (string) preg_replace( '/\.woff2$/i', '', $base );
		// Ensure safe characters only.
		$safe = (string) preg_replace( '/[^a-zA-Z0-9_-]/', '_', $no_ext );
		return '' !== $safe ? $safe : 'subset';
	}

	/**
	 * Downloads all font faces, writes them to disk, and returns the manifest.
	 *
	 * Creates the target directory, writes an index.html hardening file, then
	 * downloads each woff2 and writes it. Returns a manifest array on success.
	 *
	 * @param string                                                         $slug   Family slug.
	 * @param array<int,array{weight:int,unicodeRange:string,srcUrl:string}> $faces  Parsed font faces.
	 * @param string                                                         $family Original family name.
	 * @return array<int,array{weight:int,unicodeRange:string,url:string}>|WP_Error
	 */
	private static function write_manifest( string $slug, array $faces, string $family ) {
		$dir_info = self::upload_dir_info();
		if ( is_wp_error( $dir_info ) ) {
			return $dir_info;
		}

		self::init_filesystem();
		global $wp_filesystem;
		if ( ! isset( $wp_filesystem ) ) {
			return new WP_Error(
				'font_filesystem_unavailable',
				__( 'WP_Filesystem could not be initialised.', 'wpe-ai-chatbot' )
			);
		}

		$family_dir = $dir_info['base_path'] . '/' . $slug;
		$setup      = self::prepare_font_dir( $dir_info['base_path'], $family_dir );
		if ( is_wp_error( $setup ) ) {
			return $setup;
		}

		$manifest   = array();
		$family_url = $dir_info['base_url'] . '/' . $slug;

		foreach ( $faces as $face ) {
			$label    = self::subset_label_from_url( $face['srcUrl'] );
			$filename = $face['weight'] . '-' . $label . '.woff2';
			$filepath = $family_dir . '/' . $filename;

			$bytes = self::download_file( $face['srcUrl'] );
			if ( is_wp_error( $bytes ) ) {
				return $bytes;
			}

			if ( ! $wp_filesystem->put_contents( $filepath, $bytes, FS_CHMOD_FILE ) ) {
				return new WP_Error(
					'font_write_failed',
					__( 'Failed to write font file.', 'wpe-ai-chatbot' ),
					array(
						'file'   => $filename,
						'family' => $family,
					)
				);
			}

			$manifest[] = array(
				'weight'       => $face['weight'],
				'unicodeRange' => $face['unicodeRange'],
				'url'          => $family_url . '/' . $filename,
			);
		}

		$manifest_json = (string) wp_json_encode( $manifest );
		if ( ! $wp_filesystem->put_contents( $family_dir . '/manifest.json', $manifest_json, FS_CHMOD_FILE ) ) {
			return new WP_Error(
				'font_write_failed',
				__( 'Failed to write font manifest.', 'wpe-ai-chatbot' ),
				array( 'family' => $family )
			);
		}

		return $manifest;
	}

	/**
	 * Ensures the base fonts dir and family dir exist with hardening files.
	 *
	 * @param string $base_dir  Shared fonts base directory.
	 * @param string $family_dir Family-specific subdirectory.
	 * @return true|WP_Error
	 */
	private static function prepare_font_dir( string $base_dir, string $family_dir ) {
		global $wp_filesystem;

		if ( ! $wp_filesystem->is_dir( $base_dir ) ) {
			if ( ! wp_mkdir_p( $base_dir ) ) {
				return new WP_Error(
					'font_write_failed',
					__( 'Failed to create the fonts base directory.', 'wpe-ai-chatbot' )
				);
			}
			$wp_filesystem->put_contents( $base_dir . '/index.html', '', FS_CHMOD_FILE );
		}

		if ( ! $wp_filesystem->is_dir( $family_dir ) ) {
			if ( ! wp_mkdir_p( $family_dir ) ) {
				return new WP_Error(
					'font_write_failed',
					__( 'Failed to create the font family directory.', 'wpe-ai-chatbot' )
				);
			}
			$wp_filesystem->put_contents( $family_dir . '/index.html', '', FS_CHMOD_FILE );
		}

		return true;
	}
}
