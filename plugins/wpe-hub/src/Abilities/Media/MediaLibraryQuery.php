<?php
/**
 * Bounded lookup of images already stored in the media library.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Reads one page of image attachments.
 *
 * The page size is requested plus one row, so the caller can tell that more
 * matches exist without counting the whole library. Recent images are read
 * separately per status so type_status_date can supply date/ID ordering.
 * Substring searches can use that index to restrict attachment statuses,
 * but still scan matching ranges and may sort when private images are included.
 *
 * @since 0.21.0
 */
final class MediaLibraryQuery {

	/**
	 * Post meta key that records the URL an attachment was sideloaded from.
	 *
	 * @var string
	 */
	public const SOURCE_URL_META = '_wpe_power_source_url';

	/**
	 * Find image attachments, newest first.
	 *
	 * An empty query lists recent images. A query matches title, caption,
	 * filename, and alt text as a literal substring.
	 *
	 * @since 0.21.0
	 *
	 * @param string $query  Literal search text, or '' for the newest images.
	 * @param int    $limit  Page size. One extra row is read to detect another page.
	 * @param int    $offset Number of matching images to skip.
	 * @return array{rows: array<int, array<string, mixed>>, has_more: bool}|\WP_Error
	 */
	public function search( string $query, int $limit, int $offset ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'esc_like' ) ) {
			return $this->db_error();
		}

		$private = current_user_can( 'read_private_posts' );
		$fetch   = $limit + 1;
		$rows    = '' === $query
			? $this->recent( $private, $fetch, $offset )
			: $this->matching( '%' . $wpdb->esc_like( $query ) . '%', $private, $fetch, $offset );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$has_more = count( $rows ) > $limit;
		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		return array(
			'rows'     => $rows,
			'has_more' => $has_more,
		);
	}

	/**
	 * Newest images, with no text filter.
	 *
	 * @param bool $include_private Whether private attachments are visible.
	 * @param int  $fetch           Rows to read, including the extra row.
	 * @param int  $offset          Rows to skip.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function recent( bool $include_private, int $fetch, int $offset ) {
		if ( ! $include_private ) {
			return $this->recent_status( "p.post_status = 'inherit'", $fetch, $offset );
		}

		$inherit = $this->recent_status( "p.post_status = 'inherit'", $offset + $fetch, 0 );
		if ( is_wp_error( $inherit ) ) {
			return $inherit;
		}
		$private = $this->recent_status( "p.post_status = 'private'", $offset + $fetch, 0 );
		if ( is_wp_error( $private ) ) {
			return $private;
		}

		$rows = array_merge( $inherit, $private );
		usort(
			$rows,
			static function ( array $left, array $right ): int {
				$date_order = strcmp( $right['date'], $left['date'] );
				return 0 !== $date_order ? $date_order : (int) $right['id'] <=> (int) $left['id'];
			}
		);

		return array_slice( $rows, $offset, $fetch );
	}

	/**
	 * Recent images for one fixed status, allowing index-provided ordering.
	 *
	 * @param string $status_sql Fixed equality predicate for inherit or private.
	 * @param int    $fetch      Rows to read.
	 * @param int    $offset     Rows to skip within this status.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function recent_status( string $status_sql, int $fetch, int $offset ) {
		global $wpdb;

		return $this->select_page(
			$status_sql,
			'',
			array(
				$wpdb->postmeta,
				$wpdb->postmeta,
				$wpdb->posts,
				$fetch,
				$offset,
			)
		);
	}

	/**
	 * Images whose title, caption, filename, or alt text contains the pattern.
	 *
	 * @param string $pattern         LIKE pattern already escaped with esc_like and wrapped in wildcards.
	 * @param bool   $include_private Whether private attachments are visible.
	 * @param int    $fetch           Rows to read, including the extra row.
	 * @param int    $offset          Rows to skip.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function matching( string $pattern, bool $include_private, int $fetch, int $offset ) {
		global $wpdb;

		$filter = 'AND (
			p.post_title LIKE %s
			OR p.post_excerpt LIKE %s
			OR EXISTS (
				SELECT 1 FROM %i m
				WHERE m.post_id = p.ID
				AND m.meta_key IN (\'_wp_attached_file\', \'_wp_attachment_image_alt\')
				AND m.meta_value LIKE %s
			)
		)';

		return $this->select_page(
			$this->status_sql( $include_private ),
			$filter,
			array(
				$wpdb->postmeta,
				$wpdb->postmeta,
				$wpdb->posts,
				$pattern,
				$pattern,
				$wpdb->postmeta,
				$pattern,
				$fetch,
				$offset,
			)
		);
	}

	/**
	 * One page of image attachments for a fixed status predicate.
	 *
	 * @param string            $status_sql Fixed status predicate from status_sql().
	 * @param string            $filter     Extra WHERE text, or '' for the recent list.
	 * @param array<int, mixed> $args       Values for the placeholders in the statement.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function select_page( string $status_sql, string $filter, array $args ) {
		$sql = 'SELECT p.ID AS id, p.post_date AS date, p.post_title AS title, p.post_excerpt AS caption, p.post_mime_type AS mime,
			(SELECT meta_value FROM %i WHERE post_id = p.ID AND meta_key = \'_wp_attached_file\' ORDER BY meta_id DESC LIMIT 1) AS filename,
			(SELECT meta_value FROM %i WHERE post_id = p.ID AND meta_key = \'_wp_attachment_image_alt\' ORDER BY meta_id DESC LIMIT 1) AS alt
			FROM %i p
			WHERE p.post_type = \'attachment\'
			AND ' . $status_sql . '
			AND p.post_mime_type LIKE \'image/%%\'
			' . $filter . '
			ORDER BY p.post_date DESC, p.ID DESC
			LIMIT %d OFFSET %d';

		return $this->read( $sql, $args );
	}

	/**
	 * Run one prepared read.
	 *
	 * @param string            $sql  Statement whose only interpolated text is a fixed status predicate.
	 * @param array<int, mixed> $args Placeholder values.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function read( string $sql, array $args ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is assembled from status_sql(), which returns one of two fixed literals.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		return $this->rows( $rows );
	}

	/**
	 * Image attachment already stored for this exact source URL, if any.
	 *
	 * @since 0.21.0
	 *
	 * @param string $url Public URL passed to upload-image-from-url.
	 * @return array{id: int, mime: string}|null|\WP_Error The attachment, null when none exists, or a query error.
	 */
	public function by_source_url( string $url ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup by source URL before a sideload.
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.ID AS id, p.post_mime_type AS mime
				FROM %i p
				INNER JOIN %i m ON m.post_id = p.ID
				WHERE p.post_type = \'attachment\'
				AND p.post_status = \'inherit\'
				AND p.post_mime_type LIKE \'image/%%\'
				AND m.meta_key = %s
				AND CAST(m.meta_value AS BINARY) = CAST(%s AS BINARY)
				ORDER BY p.ID ASC
				LIMIT 1',
				$wpdb->posts,
				$wpdb->postmeta,
				self::SOURCE_URL_META,
				$url
			),
			ARRAY_A
		);
		$found = $this->rows( $rows );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		if ( array() === $found ) {
			return null;
		}

		$id   = isset( $found[0]['id'] ) ? (int) $found[0]['id'] : 0;
		$mime = isset( $found[0]['mime'] ) && is_string( $found[0]['mime'] ) ? $found[0]['mime'] : '';
		if ( $id < 1 || 0 !== strpos( $mime, 'image/' ) ) {
			return null;
		}

		return array(
			'id'   => $id,
			'mime' => $mime,
		);
	}

	/**
	 * Status predicate that can use type_status_date.
	 *
	 * The return value is one of two fixed literals. It is not user input.
	 *
	 * @param bool $include_private Whether private attachments are visible.
	 * @return string
	 */
	private function status_sql( bool $include_private ): string {
		if ( $include_private ) {
			return "p.post_status IN ('inherit', 'private')";
		}

		return "p.post_status = 'inherit'";
	}

	/**
	 * Keep a successful row list and surface a database failure.
	 *
	 * @param mixed $rows Result of get_results().
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function rows( $rows ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return $this->db_error();
		}

		return $rows;
	}

	/**
	 * Failure that does not include the database message.
	 *
	 * @return \WP_Error
	 */
	private function db_error(): \WP_Error {
		return new \WP_Error(
			'media_search_query_failed',
			__( 'The media library search failed.', 'power' ),
			array( 'status' => 500 )
		);
	}
}
