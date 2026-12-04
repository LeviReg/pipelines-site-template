<?php
/**
 * Keyset-driven, bounded content and metadata reads.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * One candidate field or value fragment at a time; never prime a post batch.
 *
 * @since 0.21.0
 */
final class ContentSearchQuery {
	/**
	 * Default occurrences per page.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const DEFAULT_LIMIT = 100;

	/**
	 * Maximum occurrences per page.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_LIMIT = 200;

	/**
	 * Maximum literal query length in characters.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_QUERY_LENGTH = 200;

	/**
	 * Maximum scan work units per request.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const SCAN_STEPS = 1024;

	/**
	 * Maximum eligible posts visited per request, including a resumed post.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_SCAN_POSTS = 200;

	/**
	 * Maximum characters per plain-text slice.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const CHUNK_CHARS = 8192;

	/**
	 * Metadata size threshold for large-value streaming.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_STRUCTURED_BYTES = 1048576;

	/**
	 * Post IDs per bounded candidate window.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const POST_ID_WINDOW = 256;

	/**
	 * Preview characters before the first match.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const SNIPPET_BEFORE = 60;

	/**
	 * Minimum preview length in characters.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const SNIPPET_LENGTH = 180;

	/**
	 * Supported post statuses.
	 *
	 * @since 0.21.0
	 * @var string[]
	 */
	const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * Searchable field categories.
	 *
	 * @since 0.21.0
	 * @var string[]
	 */
	const FIELDS = array( 'content', 'excerpt', 'meta' );

	/**
	 * ACF companion lookups are shared by duplicate rows on this search request.
	 *
	 * @var array<string, bool>
	 */
	private $acf_companions = array();

	/**
	 * Resume authenticated progress or capture the initial post ID upper bound.
	 *
	 * @since 0.21.0
	 *
	 * @param array|null $cursor Validated continuation state.
	 * @return array|\WP_Error Initial progress or database error.
	 */
	public function initial_position( ?array $cursor ) {
		if ( null !== $cursor ) {
			return $cursor;
		}
		$high = $this->highwater();
		if ( is_wp_error( $high ) ) {
			return $high;
		}
		return array(
			'high'      => $high,
			'post'      => 0,
			'stage'     => 3,
			'offset'    => 0,
			'meta'      => 0,
			'leaf'      => 0,
			'structure' => null,
			'totals'    => array(
				'matched_posts'  => 0,
				'matched_fields' => 0,
				'occurrences'    => 0,
				'last_post'      => 0,
				'last_field'     => null,
			),
		);
	}

	/**
	 * Count one accepted occurrence in the ordered post and string-leaf walk.
	 *
	 * @since 0.21.0
	 *
	 * @param array $totals Cumulative counts and the previous matching identity.
	 * @param array $occurrence Matching occurrence.
	 * @return array|\WP_Error Updated counts or integer overflow.
	 */
	public static function count_match( array $totals, array $occurrence ) {
		if ( PHP_INT_MAX === $totals['occurrences'] ) {
			return new \WP_Error( 'content_search_totals_overflow', __( 'Search totals exceed the supported integer range.', 'power' ) );
		}
		$field = hash( 'sha256', $occurrence['post_id'] . ':' . ( $occurrence['meta_id'] ?? 0 ) . ':' . $occurrence['field_path'] );
		if ( $totals['last_post'] !== $occurrence['post_id'] ) {
			++$totals['matched_posts'];
		}
		if ( $totals['last_field'] !== $field ) {
			++$totals['matched_fields'];
		}
		++$totals['occurrences'];
		$totals['last_post']  = $occurrence['post_id'];
		$totals['last_field'] = $field;
		return $totals;
	}

	/**
	 * Capture the initial upper bound for the post ID walk.
	 *
	 * @since 0.21.0
	 *
	 * @return int|\WP_Error Current upper ID bound.
	 */
	public function highwater() {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(ID) FROM %i', $wpdb->posts ) );
		if ( '' !== $wpdb->last_error ) {
			return $this->db_error();
		}
		return (int) $value;
	}

	/**
	 * Fetch exactly one candidate post identity by primary key.
	 *
	 * @since 0.21.0
	 *
	 * @param int      $after Last consumed post ID.
	 * @param int      $high Captured upper bound.
	 * @param string[] $types Allowed post types.
	 * @param string[] $statuses Allowed post statuses.
	 * @return array<string, mixed>|null|\WP_Error Next candidate or exhausted ID window.
	 */
	public function next_post( int $after, int $high, array $types, array $statuses ) {
		global $wpdb;
		if ( $after >= $high ) {
			return null;
		}
		$end = $after + min( self::POST_ID_WINDOW, $high - $after );
		// Registered post-type slugs and the allowed statuses cannot contain commas.
		$row = $this->row(
			$wpdb->get_row(
				$wpdb->prepare(
					'SELECT ID AS id, post_type AS type, post_status AS status
					FROM %i FORCE INDEX (PRIMARY) WHERE ID > %d AND ID <= %d
					AND FIND_IN_SET(post_type, %s) > 0 AND FIND_IN_SET(post_status, %s) > 0
					ORDER BY ID ASC LIMIT 1',
					$wpdb->posts,
					$after,
					$end,
					implode( ',', $types ),
					implode( ',', $statuses )
				),
				ARRAY_A
			)
		);
		if ( null !== $row ) {
			return $row;
		}
		$window = $this->row(
			$wpdb->get_row(
				$wpdb->prepare(
					'SELECT MIN(CASE WHEN FIND_IN_SET(post_type, %s) > 0
						AND FIND_IN_SET(post_status, %s) > 0 THEN ID END) AS id,
						MAX(ID) AS scanned_id
					FROM (
						SELECT ID, post_type, post_status FROM %i FORCE INDEX (PRIMARY)
						WHERE ID > %d AND ID <= %d ORDER BY ID ASC LIMIT 256
					) AS candidate_window',
					implode( ',', $types ),
					implode( ',', $statuses ),
					$wpdb->posts,
					$after,
					$high
				),
				ARRAY_A
			)
		);
		if ( is_wp_error( $window ) || null === $window ) {
			return $window;
		}
		if ( null === $window['scanned_id'] ) {
			return null;
		}
		return null !== $window['id'] ? array( 'id' => (int) $window['id'] ) : array( 'after' => (int) $window['scanned_id'] );
	}

	/**
	 * Fetch one bounded core-text slice.
	 *
	 * @since 0.21.0
	 *
	 * @param int $id Post ID.
	 * @param int $stage Zero for content, one for excerpt.
	 * @param int $offset One-based character position.
	 * @return string|\WP_Error Next bounded slice.
	 */
	public function core_chunk( int $id, int $stage, int $offset ) {
		global $wpdb;
		$column = 0 === $stage ? 'post_content' : 'post_excerpt';
		$value  = $this->value( $wpdb->get_var( $wpdb->prepare( 'SELECT SUBSTRING(%i, %d, %d) FROM %i WHERE ID = %d', $column, $offset, self::CHUNK_CHARS, $wpdb->posts, $id ) ) );
		return $this->text( $value );
	}

	/**
	 * Fetch one metadata identity in backing-row order.
	 *
	 * @since 0.21.0
	 *
	 * @param int $post_id Post ID.
	 * @param int $after Last consumed meta row ID.
	 * @return array<string, mixed>|null|\WP_Error Next row identity and size.
	 */
	public function next_meta( int $post_id, int $after ) {
		global $wpdb;
		return $this->row(
			$wpdb->get_row(
				$wpdb->prepare(
					'SELECT meta_id, meta_key, LENGTH(meta_value) AS value_bytes
					FROM %i WHERE post_id = %d AND meta_id > %d ORDER BY meta_id ASC LIMIT 1',
					$wpdb->postmeta,
					$post_id,
					$after
				),
				ARRAY_A
			)
		);
	}

	/**
	 * Fetch one bounded metadata value slice.
	 *
	 * @since 0.21.0
	 *
	 * @param int $meta_id Backing row.
	 * @param int $offset One-based character offset.
	 * @param int $length Maximum characters.
	 * @return string|\WP_Error Bounded slice of stored value.
	 */
	public function meta_chunk( int $meta_id, int $offset, int $length ) {
		global $wpdb;
		$value = $this->value( $wpdb->get_var( $wpdb->prepare( 'SELECT SUBSTRING(meta_value, %d, %d) FROM %i WHERE meta_id = %d', $offset, $length, $wpdb->postmeta, $meta_id ) ) );
		return $this->text( $value );
	}

	/**
	 * Read bounded raw bytes so PHP serialization lengths remain exact for UTF-8.
	 *
	 * @since 0.21.0
	 *
	 * @param int $meta_id Metadata row.
	 * @param int $offset Zero-based byte offset.
	 * @param int $length Maximum bytes.
	 * @return string|\WP_Error Raw bounded bytes.
	 */
	public function meta_bytes( int $meta_id, int $offset, int $length ) {
		global $wpdb;
		$value = $this->value( $wpdb->get_var( $wpdb->prepare( 'SELECT SUBSTRING(CAST(meta_value AS BINARY), %d, %d) FROM %i WHERE meta_id = %d', $offset + 1, $length, $wpdb->postmeta, $meta_id ) ) );
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Reject invalid stored UTF-8 instead of silently skipping matches.
	 *
	 * @param mixed $value Database result.
	 * @return string|\WP_Error Valid text or explicit failure.
	 */
	private function text( $value ) {
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) && null !== $value ) {
			return new \WP_Error( 'content_search_decode_failed', __( 'Search field could not be read as text.', 'power' ) );
		}
		$text = (string) $value;
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return new \WP_Error( 'content_search_decode_failed', __( 'A search field contains invalid UTF-8.', 'power' ) );
		}
		return $text;
	}

	/**
	 * Detect an ACF bookkeeping companion without loading post metadata.
	 *
	 * @since 0.21.0
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key Metadata key.
	 * @return bool|\WP_Error Whether the ACF companion points at a field.
	 */
	public function is_acf_row( int $post_id, string $key ) {
		global $wpdb;
		$lookup = $post_id . ':' . $key;
		if ( array_key_exists( $lookup, $this->acf_companions ) ) {
			return $this->acf_companions[ $lookup ];
		}
		$value = $this->value(
			$wpdb->get_var(
				$wpdb->prepare(
					'SELECT SUBSTRING(meta_value, 1, 32) FROM %i
					WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1',
					$wpdb->postmeta,
					$post_id,
					'_' . $key
				)
			)
		);
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		$this->acf_companions[ $lookup ] = is_string( $value ) && 0 === strpos( $value, 'field_' );
		return $this->acf_companions[ $lookup ];
	}

	/**
	 * Read the current flexible-content layout for a physical row.
	 *
	 * @since 0.21.0
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key Backing ACF layout key.
	 * @return string|\WP_Error Layout name.
	 */
	public function acf_layout( int $post_id, string $key ) {
		global $wpdb;
		$value = $this->value(
			$wpdb->get_var(
				$wpdb->prepare(
					'SELECT SUBSTRING(meta_value, 1, 255) FROM %i
					WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1',
					$wpdb->postmeta,
					$post_id,
					$key
				)
			)
		);
		return is_wp_error( $value ) ? $value : (string) $value;
	}

	/**
	 * Resolve an unencoded scalar value as one writable string leaf.
	 *
	 * @since 0.21.0
	 *
	 * @param string $raw Stored value.
	 * @param string $path Logical REST path.
	 * @param array  $schema REST schema.
	 * @param int    $target Zero-based leaf position.
	 * @return array{path: string, value: string}|null One text leaf.
	 */
	public function leaf_at( string $raw, string $path, array $schema, int $target ) {
		$fields = new ContentSearchFields();
		if ( 0 !== $target || ! $fields->editable( $schema ) || ! $fields->string_leaf( $schema ) ) {
			return null;
		}
		return array(
			'path'  => $path,
			'value' => $raw,
		);
	}

	/**
	 * Preview the first literal occurrence, preserving the stored text.
	 *
	 * @since 0.21.0
	 *
	 * @param string $value Bounded text.
	 * @param string $needle Literal UTF-8 query.
	 * @param bool   $case_sensitive Whether letter case must match.
	 * @return string|null Preview or null.
	 */
	public function snippet( string $value, string $needle, bool $case_sensitive = false ): ?string {
		$match = $this->occurrence( $value, $needle, $case_sensitive );
		return null === $match ? null : $match['snippet'];
	}

	/**
	 * Locate one literal occurrence at or after a Unicode character offset.
	 *
	 * @since 0.21.0
	 *
	 * @param string $value Bounded text.
	 * @param string $needle Literal UTF-8 query.
	 * @param bool   $case_sensitive Whether letter case must match.
	 * @param int    $offset Zero-based character search position.
	 * @return array{match_offset: int, snippet: string}|null Match or exhausted text.
	 */
	public function occurrence( string $value, string $needle, bool $case_sensitive, int $offset = 0 ): ?array {
		$at = $case_sensitive ? mb_strpos( $value, $needle, $offset, 'UTF-8' ) : mb_stripos( $value, $needle, $offset, 'UTF-8' );
		if ( false === $at ) {
			return null;
		}
		$start  = max( 0, $at - self::SNIPPET_BEFORE );
		$length = max( self::SNIPPET_LENGTH, $at - $start + mb_strlen( $needle, 'UTF-8' ) );
		return array(
			'match_offset' => $at,
			'snippet'      => ( $start > 0 ? '…' : '' ) . mb_substr( $value, $start, $length, 'UTF-8' ) .
				( $start + $length < mb_strlen( $value, 'UTF-8' ) ? '…' : '' ),
		);
	}

	/**
	 * Classify a large metadata value using bounded serialization markers.
	 *
	 * @since 0.21.0
	 *
	 * @param int $meta_id Metadata row.
	 * @param int $size Stored byte length.
	 * @return bool|\WP_Error Whether structural traversal is required.
	 */
	public function structured_meta( int $meta_id, int $size ) {
		$prefix = $this->meta_bytes( $meta_id, 0, ContentSearchSerialized::HEADER_BYTES );
		if ( is_wp_error( $prefix ) ) {
			return $prefix;
		}
		$suffix = $this->meta_bytes( $meta_id, $size - 2, 2 );
		if ( is_wp_error( $suffix ) ) {
			return $suffix;
		}
		return ( preg_match( '/^a:\d+:\{/', $prefix ) && '}' === substr( $suffix, -1 ) ) ||
			( preg_match( '/^[OC]:\d+:/', $prefix ) && '}' === substr( $suffix, -1 ) ) ||
			( preg_match( '/^s:\d+:"/', $prefix ) && '";' === $suffix ) ||
			( preg_match( '/^(?:[ibd]:[\d.EINF+-]+|E:\d+:")/', $prefix ) && ';' === substr( $suffix, -1 ) );
	}

	/**
	 * Preserve database errors after reading one row.
	 *
	 * @param mixed $row Database result.
	 * @return array<string, mixed>|null|\WP_Error First row.
	 */
	private function row( $row ) {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			return $this->db_error();
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Preserve database errors after reading one scalar.
	 *
	 * @param mixed $value Database result.
	 * @return string|null|\WP_Error Scalar.
	 */
	private function value( $value ) {
		global $wpdb;
		return '' !== $wpdb->last_error ? $this->db_error() : $value;
	}

	/**
	 * Convert a failed database read to an explicit search failure.
	 *
	 * @return \WP_Error Database error without leaking details.
	 */
	private function db_error(): \WP_Error {
		return new \WP_Error( 'content_search_query_failed', __( 'Content search database query failed.', 'power' ) );
	}
}
