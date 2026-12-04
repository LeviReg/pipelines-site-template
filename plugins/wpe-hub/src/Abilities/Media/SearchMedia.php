<?php
/**
 * Find an image that is already in the media library.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Media;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;

defined( 'ABSPATH' ) || exit;

/**
 * Class SearchMedia
 *
 * Returns an attachment ID the caller can pass as featured_media. Listing
 * posts, content search, and At a Glance skip attachments, so this is the
 * lookup that keeps an existing image from being uploaded again.
 */
class SearchMedia extends AbstractAbility {

	/**
	 * Registered ability identifier.
	 *
	 * @since 0.21.0
	 * @var string
	 */
	const ABILITY_ID = 'wp-engine-ai/search-media';

	/**
	 * Default number of images in one page.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const DEFAULT_LIMIT = 10;

	/**
	 * Maximum images in one page.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_LIMIT = 20;

	/**
	 * Maximum number of images the caller may skip.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_OFFSET = 200;

	/**
	 * Maximum length of the literal query, in characters.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_QUERY_LENGTH = 200;

	/**
	 * Maximum characters returned for one text field.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_FIELD_CHARS = 300;

	/**
	 * {@inheritDoc}
	 */
	public function is_enabled(): bool {
		return Enable::media();
	}

	/**
	 * {@inheritDoc}
	 */
	public function category(): string {
		return 'wordpress-content';
	}

	/**
	 * {@inheritDoc}
	 */
	public function audience(): Audience {
		return Audience::site();
	}

	/**
	 * Register the search-media ability.
	 *
	 * @since 0.21.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'search-media',
			array(
				'label'               => __( 'Search media library', 'power' ),
				'description'         => __( 'Find an image already in the media library and return attachment_id. list-<type>, search-content, and get-at-a-glance skip attachments, so call this before upload-image-from-url when the image may already be on the site. Matches title, filename, alt text, and caption. Images only. Pass attachment_id as featured_media on create-<type> or update-<type>. Omit query to list the most recent images. limit is 1 to 20 (default 10) and offset is 0 to 200. has_more means this page is not the end; narrow query instead of walking the library. Empty items means nothing matched.', 'power' ),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'query'  => array(
							'type'        => 'string',
							'maxLength'   => self::MAX_QUERY_LENGTH,
							'description' => __( 'Literal text matched against title, filename, alt text, and caption. Omit it to list the most recent images.', 'power' ),
						),
						'limit'  => array(
							'type'        => 'integer',
							'default'     => self::DEFAULT_LIMIT,
							'minimum'     => 1,
							'maximum'     => self::MAX_LIMIT,
							'description' => __( 'Images to return (1–20). Default 10.', 'power' ),
						),
						'offset' => array(
							'type'        => 'integer',
							'default'     => 0,
							'minimum'     => 0,
							'maximum'     => self::MAX_OFFSET,
							'description' => __( 'Images to skip (0–200). Default 0. Prefer a narrower query over a large offset.', 'power' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'required'   => array( 'items', 'has_more' ),
					'properties' => array(
						'items'    => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'required'   => array( 'attachment_id', 'title', 'alt', 'caption', 'filename', 'url', 'mime' ),
								'properties' => array(
									'attachment_id' => array(
										'type'        => 'integer',
										'description' => __( 'Use this as featured_media on create-<type> or update-<type>.', 'power' ),
									),
									'title'         => array( 'type' => 'string' ),
									'alt'           => array( 'type' => 'string' ),
									'caption'       => array( 'type' => 'string' ),
									'filename'      => array( 'type' => 'string' ),
									'url'           => array( 'type' => 'string' ),
									'mime'          => array( 'type' => 'string' ),
								),
							),
						),
						'has_more' => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( $this, 'search' ),
				'permission_callback' => static function () {
					return current_user_can( 'upload_files' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Search the media library and return attachment IDs.
	 *
	 * @since 0.21.0
	 *
	 * @param mixed $context Ability input, array or object. Null lists recent images.
	 * @return array{items: array<int, array<string, int|string>>, has_more: bool}|\WP_Error
	 */
	public function search( $context ) {
		$denied = $this->authorize();
		if ( is_wp_error( $denied ) ) {
			return $denied;
		}

		$input = $this->input( $context );
		if ( is_wp_error( $input ) ) {
			return $input;
		}

		$found = ( new MediaLibraryQuery() )->search( $input['query'], $input['limit'], $input['offset'] );
		if ( is_wp_error( $found ) ) {
			return $found;
		}

		return $this->present( $found['rows'], $found['has_more'] );
	}

	/**
	 * Re-check upload_files inside the callback.
	 *
	 * The permission callback is also used while listing abilities, when there
	 * is no input yet. The execute path checks again before any query.
	 *
	 * @return true|\WP_Error True when the caller may read the media library.
	 */
	private function authorize() {
		if ( current_user_can( 'upload_files' ) ) {
			return true;
		}

		return new \WP_Error(
			'forbidden',
			__( 'You do not have permission to browse the media library.', 'power' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Validate the optional query and the page bounds.
	 *
	 * @param mixed $context Raw ability input.
	 * @return array{query: string, limit: int, offset: int}|\WP_Error
	 */
	private function input( $context ) {
		if ( null === $context ) {
			$context = array();
		} elseif ( is_object( $context ) ) {
			$context = get_object_vars( $context );
		}
		if ( ! is_array( $context ) ) {
			return new \WP_Error(
				'invalid_input',
				__( 'Expected a search input object.', 'power' ),
				array( 'status' => 400 )
			);
		}

		$unknown = $this->unknown( $context );
		if ( is_wp_error( $unknown ) ) {
			return $unknown;
		}

		$query = $this->query_text( $context );
		if ( is_wp_error( $query ) ) {
			return $query;
		}

		$limit = $this->limit( $context );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}

		$offset = $this->offset( $context );
		if ( is_wp_error( $offset ) ) {
			return $offset;
		}

		return array(
			'query'  => $query,
			'limit'  => $limit,
			'offset' => $offset,
		);
	}

	/**
	 * Reject a field this ability does not read.
	 *
	 * @param array<int|string, mixed> $input Raw input. Keys are untrusted.
	 * @return true|\WP_Error True when every field is supported.
	 */
	private function unknown( array $input ) {
		$unknown = array_values( array_diff( array_keys( $input ), array( 'query', 'limit', 'offset' ) ) );
		if ( array() === $unknown ) {
			return true;
		}

		$names = array();
		foreach ( array_slice( $unknown, 0, 5 ) as $key ) {
			$key     = is_string( $key ) ? $key : '';
			$names[] = strlen( $key ) > 40 ? substr( $key, 0, 40 ) : $key;
		}

		return new \WP_Error(
			'invalid_input',
			sprintf(
				/* translators: %s: comma-separated field names */
				__( 'Remove unsupported fields: %s.', 'power' ),
				implode( ', ', $names )
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Read the optional literal query.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return string|\WP_Error Trimmed query, or '' when the field is omitted.
	 */
	private function query_text( array $input ) {
		if ( ! array_key_exists( 'query', $input ) ) {
			return '';
		}

		$query = $input['query'];
		if ( ! is_string( $query ) || ! wp_is_valid_utf8( $query ) ) {
			return $this->invalid_query();
		}

		$query = trim( $query );
		if ( '' === $query ) {
			return $this->invalid_query();
		}

		$length = mb_strlen( $query, 'UTF-8' );
		if ( $length > self::MAX_QUERY_LENGTH ) {
			return $this->invalid_query();
		}

		return $query;
	}

	/**
	 * Shared refusal for a query that cannot be searched.
	 *
	 * @return \WP_Error
	 */
	private function invalid_query(): \WP_Error {
		return new \WP_Error(
			'invalid_query',
			sprintf(
				/* translators: %d: maximum number of characters */
				__( 'query must be a string of at most %d characters.', 'power' ),
				self::MAX_QUERY_LENGTH
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Read the page size.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return int|\WP_Error
	 */
	private function limit( array $input ) {
		if ( ! array_key_exists( 'limit', $input ) ) {
			return self::DEFAULT_LIMIT;
		}

		$limit = $input['limit'];
		if ( ! is_int( $limit ) || $limit < 1 || $limit > self::MAX_LIMIT ) {
			return new \WP_Error(
				'invalid_limit',
				sprintf(
					/* translators: %d: maximum page size */
					__( 'limit must be an integer from 1 to %d.', 'power' ),
					self::MAX_LIMIT
				),
				array( 'status' => 400 )
			);
		}

		return $limit;
	}

	/**
	 * Read how many matches to skip.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return int|\WP_Error
	 */
	private function offset( array $input ) {
		if ( ! array_key_exists( 'offset', $input ) ) {
			return 0;
		}

		$offset = $input['offset'];
		if ( ! is_int( $offset ) || $offset < 0 || $offset > self::MAX_OFFSET ) {
			return new \WP_Error(
				'invalid_offset',
				sprintf(
					/* translators: %d: maximum offset */
					__( 'offset must be an integer from 0 to %d.', 'power' ),
					self::MAX_OFFSET
				),
				array( 'status' => 400 )
			);
		}

		return $offset;
	}

	/**
	 * Shape database rows into the ability response.
	 *
	 * @param array<int, array<string, mixed>> $rows     Page of image rows.
	 * @param bool                             $has_more Whether another page exists.
	 * @return array{items: array<int, array<string, int|string>>, has_more: bool}|\WP_Error
	 */
	private function present( array $rows, bool $has_more ) {
		$items = array();
		foreach ( $rows as $row ) {
			$item = $this->item( $row );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			$items[] = $item;
		}

		return array(
			'items'    => $items,
			'has_more' => $has_more,
		);
	}

	/**
	 * One image the caller can use as a featured image.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return array<string, int|string>|\WP_Error
	 */
	private function item( array $row ) {
		$id = isset( $row['id'] ) ? (int) $row['id'] : 0;
		if ( $id < 1 ) {
			return new \WP_Error(
				'media_search_query_failed',
				__( 'The media library search failed.', 'power' ),
				array( 'status' => 500 )
			);
		}

		$url = wp_get_attachment_url( $id );

		return array(
			'attachment_id' => $id,
			'title'         => $this->clip( $row['title'] ?? '' ),
			'alt'           => $this->clip( $row['alt'] ?? '' ),
			'caption'       => $this->clip( $row['caption'] ?? '' ),
			'filename'      => $this->filename( $row['filename'] ?? '' ),
			'url'           => is_string( $url ) ? $url : '',
			'mime'          => $this->clip( $row['mime'] ?? '' ),
		);
	}

	/**
	 * Basename of the stored attachment path.
	 *
	 * @param mixed $value Relative path from _wp_attached_file.
	 * @return string
	 */
	private function filename( $value ): string {
		$path  = is_string( $value ) ? str_replace( '\\', '/', $value ) : '';
		$slash = strrpos( $path, '/' );
		$name  = false === $slash ? $path : substr( $path, $slash + 1 );

		return $this->clip( $name );
	}

	/**
	 * Bound one returned string so a long caption cannot fill the transcript.
	 *
	 * @param mixed $value Stored text.
	 * @return string
	 */
	private function clip( $value ): string {
		$text = is_string( $value ) ? $value : '';
		if ( ! wp_is_valid_utf8( $text ) ) {
			return '';
		}

		$length = mb_strlen( $text, 'UTF-8' );
		if ( $length <= self::MAX_FIELD_CHARS ) {
			return $text;
		}
		return mb_substr( $text, 0, self::MAX_FIELD_CHARS, 'UTF-8' );
	}
}
