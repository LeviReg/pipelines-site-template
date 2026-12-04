<?php
/**
 * Upload a public image URL into the media library.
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
 * Class UploadImage
 *
 * Sideloads one public http(s) image and returns its attachment ID. The
 * attachment is not attached to a post; featured_media on create or update
 * does that.
 */
class UploadImage extends AbstractAbility {

	/**
	 * Largest response body that will be saved, in bytes (25 MiB).
	 *
	 * A body of exactly this size is saved; one byte more is refused. This
	 * matches the largest image the Coworker chat accepts as an attachment, so
	 * an original the user attached can be imported.
	 *
	 * @var int
	 */
	public const MAX_BYTES = 26214400;

	/**
	 * Largest image that will be saved, in pixels (25 megapixels).
	 *
	 * Core resizes every sub-size from the original. Hosts cap Imagick's pixel
	 * cache by policy; on WP Engine a 48 MP image spills it to disk, so one
	 * upload outlasts the request limit, core's scaled copy fails without an
	 * error, and the largest sub-sizes go missing. A 24 MP phone or camera
	 * photo still fits.
	 *
	 * @since 0.23.0
	 * @var int
	 */
	public const MAX_PIXELS = 25000000;

	/**
	 * Seconds to wait for the image response.
	 *
	 * @var int
	 */
	private const TIMEOUT_SECONDS = 30;

	/**
	 * Age in seconds below which an unfinished reused attachment may still
	 * be running.
	 *
	 * WP Engine stops a web request at about 70 seconds, but the gateway gives
	 * up sooner, so a retry can arrive while the first request is still making
	 * sub-sizes. Finishing that attachment would make the same sizes twice in
	 * two processes. A future post_date is not treated as in progress: a
	 * negative age would otherwise refuse the upload forever.
	 *
	 * @var int
	 */
	private const IN_PROGRESS_SECONDS = 90;

	/**
	 * Maximum length of alt text, caption, and title.
	 *
	 * @var int
	 */
	private const MAX_TEXT_LENGTH = 500;

	/**
	 * Product name sent as the download user agent.
	 *
	 * The default WordPress agent is rejected by some image CDNs, and it
	 * advertises this site's URL to the remote host.
	 *
	 * @var string
	 */
	private const USER_AGENT_PRODUCT = 'WPEngine-Power';

	/**
	 * URL safety checks for this ability.
	 *
	 * @var UploadImageUrlGuard
	 */
	private $urls;

	/**
	 * Wire the URL guard. Tests pass a stub.
	 *
	 * @param UploadImageUrlGuard|null $urls URL guard, or null for the default.
	 */
	public function __construct( ?UploadImageUrlGuard $urls = null ) {
		$this->urls = $urls ?? new UploadImageUrlGuard();
	}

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
	 * Register the upload-image-from-url ability.
	 *
	 * @since 0.21.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'upload-image-from-url',
			array(
				'label'               => __( 'Upload image from URL', 'power' ),
				'description'         => __( 'Download one public http or https image into the media library. Call search-media first when the image may already be on the site under a different address. Repeating the exact source URL returns that attachment, updates its alt text, and updates caption or title when those are provided. Reusing an attachment requires permission to edit it; otherwise the call returns 403 without changes. When an earlier upload of the same URL is still being processed, the call returns upload_in_progress and changes nothing; call again with the same source URL. For an Openverse result, pass its url (the full image, not the thumbnail) and put its attribution in caption. Returns attachment_id, the local attachment URL, and the image MIME type. Set featured_media to that attachment_id on create-<type> or update-<type>. To show the image in content, use a core/image block with id set to attachment_id, the returned URL as src, and the class wp-image-<attachment_id>, so WordPress serves smaller sizes. Images over 25 MB or 25 megapixels are refused; pass a smaller version when the host offers one. Private, loopback, and link-local URLs are refused.', 'power' ),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'url', 'alt' ),
					'properties' => array(
						'url'     => array(
							'type'        => 'string',
							'maxLength'   => 2048,
							'description' => __( 'Public http or https URL of the image. For Openverse, use the result url, not the thumbnail.', 'power' ),
						),
						'alt'     => array(
							'type'        => 'string',
							'maxLength'   => self::MAX_TEXT_LENGTH,
							'description' => __( 'Alt text stored on the attachment. Required.', 'power' ),
						),
						'caption' => array(
							'type'        => 'string',
							'maxLength'   => self::MAX_TEXT_LENGTH,
							'description' => __( 'Optional caption. For an Openverse image, put the result attribution here.', 'power' ),
						),
						'title'   => array(
							'type'        => 'string',
							'maxLength'   => self::MAX_TEXT_LENGTH,
							'description' => __( 'Optional title. When omitted, a new attachment uses the filename and an existing attachment keeps its title.', 'power' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'attachment_id' => array( 'type' => 'integer' ),
						'url'           => array( 'type' => 'string' ),
						'mime'          => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'upload' ),
				'permission_callback' => static function () {
					return current_user_can( 'upload_files' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Download a public image and store it in the media library.
	 *
	 * @since 0.21.0
	 *
	 * @param mixed $context Ability input, array or object.
	 * @return array<string, int|string>|\WP_Error Attachment fields, or an error.
	 */
	public function upload( $context ) {
		$denied = $this->authorize();
		if ( is_wp_error( $denied ) ) {
			return $denied;
		}

		$fields = $this->fields( is_array( $context ) ? $context : (array) $context );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		$url = $this->urls->allowed_url( $fields['url'] );
		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$source   = $this->persistent_source_url( $url );
		$existing = '' === $source ? null : ( new MediaLibraryQuery() )->by_source_url( $source );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( is_array( $existing ) ) {
			return $this->existing_attachment( $existing, $fields );
		}

		$body = $this->download( $url );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return $this->store( $url, $body, $fields );
	}

	/**
	 * Re-check upload_files inside the callback.
	 *
	 * The permission callback is also used while listing abilities, when there
	 * is no input yet. The execute path checks again before any request.
	 *
	 * @return true|\WP_Error True when the caller may upload.
	 */
	private function authorize() {
		if ( current_user_can( 'upload_files' ) ) {
			return true;
		}

		return new \WP_Error(
			'forbidden',
			__( 'You do not have permission to upload files.', 'power' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Read and bound the text fields.
	 *
	 * @param array<string, mixed> $input Raw ability input.
	 * @return array{url: string, alt: string, caption: string, title: string}|\WP_Error
	 */
	private function fields( array $input ) {
		$url = isset( $input['url'] ) ? trim( (string) $input['url'] ) : '';
		if ( '' === $url ) {
			return new \WP_Error( 'invalid_url', __( 'A public image URL is required.', 'power' ) );
		}

		$alt = $this->text_field( $input['alt'] ?? '' );
		if ( is_wp_error( $alt ) ) {
			return $alt;
		}
		if ( '' === $alt ) {
			return new \WP_Error( 'invalid_input', __( 'Alt text is required.', 'power' ) );
		}

		$caption = $this->text_field( $input['caption'] ?? '' );
		if ( is_wp_error( $caption ) ) {
			return $caption;
		}

		$title = $this->text_field( $input['title'] ?? '' );
		if ( is_wp_error( $title ) ) {
			return $title;
		}

		return array(
			'url'     => $url,
			'alt'     => $alt,
			'caption' => $caption,
			'title'   => $title,
		);
	}

	/**
	 * Sanitize one optional or required text field and enforce its length.
	 *
	 * @param mixed $value Raw field value.
	 * @return string|\WP_Error The sanitized text, or an error when it is too long.
	 */
	private function text_field( $value ) {
		$text = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
		if ( $this->text_length( $text ) > self::MAX_TEXT_LENGTH ) {
			return new \WP_Error(
				'invalid_input',
				sprintf(
					/* translators: %d: maximum number of characters */
					__( 'Text fields must be %d characters or fewer.', 'power' ),
					self::MAX_TEXT_LENGTH
				)
			);
		}

		return $text;
	}

	/**
	 * Character length of a string, falling back to bytes when mbstring is absent.
	 *
	 * @param string $text Sanitized text.
	 * @return int
	 */
	private function text_length( string $text ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $text );
		}

		return strlen( $text );
	}

	/**
	 * Fetch the image body, refusing an oversized response.
	 *
	 * The limit_response_size argument stops the read one byte past the cap, so a
	 * body of exactly the cap can be told apart from a truncated one. A
	 * Content-Length above the cap, or a body longer than the cap, is refused and
	 * nothing is saved. The remote body is never copied into the error.
	 *
	 * @param string $url URL already accepted by allowed_url().
	 * @return string|\WP_Error Image bytes, or an error.
	 */
	private function download( string $url ) {
		// The body is held in memory before it is written to a temp file, and the
		// image editor needs more after that. REST requests start at the front-end limit.
		wp_raise_memory_limit( 'image' );

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT_SECONDS,
				'limit_response_size' => self::MAX_BYTES + 1,
				'redirection'         => 5,
				'user-agent'          => self::USER_AGENT_PRODUCT . '/' . POWER_HUB_VERSION . ' (image sideload)',
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'download_failed', __( 'The image could not be downloaded.', 'power' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new \WP_Error(
				'download_failed',
				sprintf(
					/* translators: %d: HTTP response code */
					__( 'The image host returned HTTP %d.', 'power' ),
					$code
				)
			);
		}

		$redirected = $this->urls->redirect_target( $response, $url );
		if ( is_wp_error( $redirected ) ) {
			return $redirected;
		}

		$length = wp_remote_retrieve_header( $response, 'content-length' );
		if ( is_numeric( $length ) && (int) $length > self::MAX_BYTES ) {
			return new \WP_Error( 'too_large', __( 'The image is larger than 25 MB.', 'power' ) );
		}

		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return new \WP_Error( 'too_large', __( 'The image is larger than 25 MB.', 'power' ) );
		}

		if ( '' === $body ) {
			return new \WP_Error( 'download_failed', __( 'The image could not be downloaded.', 'power' ) );
		}

		return $body;
	}

	/**
	 * Sniff the body, sideload it, and store alt text.
	 *
	 * @param string $url    Fetched URL, used only to name the file.
	 * @param string $body   Image bytes.
	 * @param array  $fields Sanitized url, alt, caption, and title.
	 * @return array{attachment_id: int, url: string, mime: string}|\WP_Error
	 */
	private function store( string $url, string $body, array $fields ) {
		$this->load_media_api();

		$checked = $this->sniff( $body, $url );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		$oversized = $this->oversized( $checked['path'] );
		if ( is_wp_error( $oversized ) ) {
			$this->delete_temp( $checked['path'] );
			return $oversized;
		}

		$saved = $this->sideload( $checked['path'], $checked['name'], $fields, $this->persistent_source_url( $url ) );
		$this->delete_temp( $checked['path'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$local = wp_get_attachment_url( $saved );

		return array(
			'attachment_id' => $saved,
			'url'           => is_string( $local ) ? $local : '',
			'mime'          => $checked['mime'],
		);
	}

	/**
	 * Do not retain expiring GCS bearer credentials as attachment identity.
	 *
	 * @param string $url Validated download URL.
	 * @return string Persistent source URL, or empty for signed GCS downloads.
	 */
	private function persistent_source_url( string $url ): string {
		$host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$args  = array();
		parse_str( $query, $args );
		if (
			( 'storage.googleapis.com' === $host || '.storage.googleapis.com' === substr( $host, -23 ) ) &&
			isset( $args['X-Goog-Signature'], $args['X-Goog-Credential'], $args['X-Goog-Expires'] )
		) {
			return '';
		}
		return $url;
	}

	/**
	 * Write the body to a temp file and accept it only as an allowed image.
	 *
	 * @param string $body Image bytes.
	 * @param string $url  Source URL, used for the filename hint.
	 * @return array{path: string, name: string, mime: string}|\WP_Error
	 */
	private function sniff( string $body, string $url ) {
		$path = (string) wp_tempnam( $this->basename_from_url( $url ) );
		if ( '' === $path ) {
			return new \WP_Error( 'download_failed', __( 'The image could not be saved.', 'power' ) );
		}

		$written = file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temp file consumed by media_handle_sideload.
		if ( false === $written || strlen( $body ) !== $written ) {
			$this->delete_temp( $path );
			return new \WP_Error( 'download_failed', __( 'The image could not be saved.', 'power' ) );
		}

		$name    = $this->basename_from_url( $url );
		$checked = wp_check_filetype_and_ext( $path, $name );

		// WordPress takes the type from the filename alone, so a CDN URL with no
		// extension in its path comes back untyped whatever the bytes are.
		if ( ! $this->has_type( $checked ) && '' === pathinfo( $name, PATHINFO_EXTENSION ) ) {
			$checked = $this->check_by_content( $path );
		}

		$mime = is_string( $checked['type'] ) ? $checked['type'] : '';
		$ext  = is_string( $checked['ext'] ) ? $checked['ext'] : '';
		if ( ! $this->mime_is_allowed_image( $mime ) ) {
			$this->delete_temp( $path );
			return new \WP_Error( 'not_an_image', __( 'The URL did not return an allowed image.', 'power' ) );
		}

		return array(
			'path' => $path,
			'name' => $this->filename_for( $url, $checked, $ext ),
			'mime' => $mime,
		);
	}

	/**
	 * Whether a wp_check_filetype_and_ext() result carries a type.
	 *
	 * @param array<string, mixed> $checked Result of wp_check_filetype_and_ext().
	 * @return bool
	 */
	private function has_type( array $checked ): bool {
		return isset( $checked['type'] ) && is_string( $checked['type'] ) && '' !== $checked['type'];
	}

	/**
	 * Type an image from its bytes when the URL names no extension.
	 *
	 * Only the file content decides. The response Content-Type header and any
	 * hint in the URL are controlled by the remote host and are not read.
	 * wp_get_image_mime() recognises raster image formats only, so text, HTML,
	 * XML and SVG stay untyped and are refused. The detected type must still be
	 * one this site allows. WordPress then validates the bytes again against a
	 * name built from the detected extension, so the extension never comes from
	 * the URL.
	 *
	 * @param string $path Temp file path.
	 * @return array<string, mixed> wp_check_filetype_and_ext() shape, with an empty type when refused.
	 */
	private function check_by_content( string $path ): array {
		$none = array(
			'ext'             => false,
			'type'            => false,
			'proper_filename' => false,
		);

		$detected = wp_get_image_mime( $path );
		if ( ! is_string( $detected ) || ! $this->mime_is_allowed_image( $detected ) ) {
			return $none;
		}

		$ext = $this->extension_for_mime( $detected );
		if ( '' === $ext ) {
			return $none;
		}

		return wp_check_filetype_and_ext( $path, 'image.' . $ext );
	}

	/**
	 * Preferred file extension for an allowed MIME type.
	 *
	 * @param string $mime Allowed MIME type.
	 * @return string Extension without the dot, or empty when the site has none for it.
	 */
	private function extension_for_mime( string $mime ): string {
		foreach ( get_allowed_mime_types() as $extensions => $allowed ) {
			if ( $allowed === $mime ) {
				$first = explode( '|', (string) $extensions )[0];
				return strtolower( preg_replace( '/[^A-Za-z0-9]/', '', $first ) ?? '' );
			}
		}

		return '';
	}

	/**
	 * Whether the sniffed MIME type is an image this site allows.
	 *
	 * @param string $mime Sniffed MIME type.
	 * @return bool
	 */
	private function mime_is_allowed_image( string $mime ): bool {
		if ( 0 !== strpos( $mime, 'image/' ) ) {
			return false;
		}

		return in_array( $mime, get_allowed_mime_types(), true );
	}

	/**
	 * Build a sanitized filename, preferring WordPress's sniffed name.
	 *
	 * The suggested name is sanitized again. When it does not end in the
	 * sniffed extension, that extension is appended so a name like photo.php
	 * cannot replace the image extension.
	 *
	 * @param string               $url     Source URL.
	 * @param array<string, mixed> $checked Result of wp_check_filetype_and_ext().
	 * @param string               $ext     Sniffed extension.
	 * @return string
	 */
	private function filename_for( string $url, array $checked, string $ext ): string {
		$name = sanitize_file_name( $this->basename_from_url( $url ) );
		if ( isset( $checked['proper_filename'] ) && is_string( $checked['proper_filename'] ) && '' !== $checked['proper_filename'] ) {
			$suggested = sanitize_file_name( $checked['proper_filename'] );
			if ( '' !== $suggested ) {
				$name = $suggested;
			}
		}

		if ( '' === $name ) {
			$name = 'image';
		}

		if ( '' !== $ext && ! $this->name_has_ext( $name, $ext ) ) {
			$name .= '.' . $ext;
		}

		return $name;
	}

	/**
	 * Whether a filename already ends in an extension.
	 *
	 * @param string $name Filename.
	 * @param string $ext  Extension without the dot.
	 * @return bool
	 */
	private function name_has_ext( string $name, string $ext ): bool {
		$suffix = '.' . strtolower( $ext );

		return strlen( $name ) >= strlen( $suffix ) && strtolower( substr( $name, -strlen( $suffix ) ) ) === $suffix;
	}

	/**
	 * Basename of a URL path, or "image" when the path has none.
	 *
	 * @param string $url Source URL.
	 * @return string
	 */
	private function basename_from_url( string $url ): string {
		$parts = wp_parse_url( $url );
		$path  = is_array( $parts ) ? (string) ( $parts['path'] ?? '' ) : '';
		$base  = basename( $path );

		return '' === $base ? 'image' : $base;
	}

	/**
	 * Sideload a sniffed temp file. The attachment is not given a parent post.
	 *
	 * Alt text and the source URL are written as soon as the attachment row
	 * exists, before core processes the image, so a request the host cuts off
	 * during processing still leaves a complete entry that a retry reuses.
	 * Core would then replace that alt text with any alt embedded in the file,
	 * so the embedded value is dropped for this sideload.
	 *
	 * @param string $path   Temp file path.
	 * @param string $name   Sanitized filename.
	 * @param array  $fields Sanitized url, alt, caption, and title.
	 * @param string $source Persistent source URL, or empty when it expires.
	 * @return int|\WP_Error Attachment ID, or an error.
	 */
	private function sideload( string $path, string $name, array $fields, string $source ) {
		$post_data = array();
		if ( '' !== $fields['title'] ) {
			$post_data['post_title'] = $fields['title'];
		}
		if ( '' !== $fields['caption'] ) {
			$post_data['post_excerpt'] = $fields['caption'];
		}

		$recorded        = false;
		$record          = function ( $attachment_id ) use ( $fields, $source, &$recorded ): void {
			if ( ! $recorded ) {
				$recorded = true;
				$this->record_fields( (int) $attachment_id, $fields['alt'], $source );
			}
		};
		$no_embedded_alt = static function ( $meta ) {
			if ( is_array( $meta ) ) {
				$meta['alt'] = '';
			}
			return $meta;
		};

		add_action( 'add_attachment', $record );
		add_filter( 'wp_read_image_metadata', $no_embedded_alt, PHP_INT_MAX );
		try {
			$attachment_id = media_handle_sideload(
				array(
					'name'     => $name,
					'tmp_name' => $path,
				),
				0,
				null,
				$post_data
			);
		} finally {
			remove_filter( 'wp_read_image_metadata', $no_embedded_alt, PHP_INT_MAX );
			remove_action( 'add_attachment', $record );
		}

		if ( is_wp_error( $attachment_id ) ) {
			return new \WP_Error( 'download_failed', __( 'The image could not be saved to the media library.', 'power' ) );
		}

		$attachment_id = (int) $attachment_id;
		$this->record_fields( $attachment_id, $fields['alt'], $source );

		return $attachment_id;
	}

	/**
	 * Store alt text and, when it does not expire, the source URL.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $alt           Sanitized alt text.
	 * @param string $source        Persistent source URL, or empty.
	 * @return void
	 */
	private function record_fields( int $attachment_id, string $alt, string $source ): void {
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
		if ( '' !== $source ) {
			update_post_meta( $attachment_id, MediaLibraryQuery::SOURCE_URL_META, $source );
		}
	}

	/**
	 * Return an attachment already stored for this source URL.
	 *
	 * Alt text is always written. Caption and title are written only when the
	 * caller sent them, so an omitted field does not clear the stored value.
	 *
	 * @param array{id: int, mime: string}                                    $existing Lookup result.
	 * @param array{url: string, alt: string, caption: string, title: string} $fields Sanitized input.
	 * @return array{attachment_id: int, url: string, mime: string}|\WP_Error
	 */
	private function existing_attachment( array $existing, array $fields ) {
		$id = $existing['id'];
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error(
				'forbidden',
				__( 'You do not have permission to edit this attachment.', 'power' ),
				array( 'status' => 403 )
			);
		}

		$pending = $this->reuse_still_in_progress( $id );
		if ( is_wp_error( $pending ) ) {
			return $pending;
		}

		update_post_meta( $id, '_wp_attachment_image_alt', $fields['alt'] );

		$post = array( 'ID' => $id );
		if ( '' !== $fields['caption'] ) {
			$post['post_excerpt'] = $fields['caption'];
		}
		if ( '' !== $fields['title'] ) {
			$post['post_title'] = $fields['title'];
		}
		if ( count( $post ) > 1 ) {
			$updated = wp_update_post( $post, true );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		}

		$this->finish_cut_off_upload( $id );
		$local = wp_get_attachment_url( $id );

		return array(
			'attachment_id' => $id,
			'url'           => is_string( $local ) ? $local : '',
			'mime'          => $existing['mime'],
		);
	}

	/**
	 * Finish an attachment whose upload request the host cut off.
	 *
	 * The source URL is stored before processing, so a retry can find an
	 * attachment cut off before core saved its metadata, or while it was still
	 * making sub-sizes. Without this, the retry would return the unscaled,
	 * unrotated original, or an image missing sizes. Core's own upload retry
	 * does the same. Core works from the original, not the scaled copy, so this
	 * only runs when the original is within MAX_PIXELS; an older oversized
	 * attachment cannot stall the retry. An unfinished attachment younger than
	 * IN_PROGRESS_SECONDS is refused by reuse_still_in_progress() before this
	 * runs, so a second request does not make the same sizes.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private function finish_cut_off_upload( int $attachment_id ): void {
		if ( ! $this->attachment_unfinished( $attachment_id ) ) {
			return;
		}

		if ( $this->original_within_limit( $attachment_id ) ) {
			wp_update_image_subsizes( $attachment_id );
		}
	}

	/**
	 * Refuse reuse while a young attachment is still missing metadata or sizes.
	 *
	 * A success URL would tell the caller to stop, so a first request killed
	 * inside this window would leave the original unscaled. A finished
	 * attachment, one with no timestamp, and one whose post_date is in the
	 * future are not in progress.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return \WP_Error|null Retryable error, or null when reuse may continue.
	 */
	private function reuse_still_in_progress( int $attachment_id ) {
		if ( ! $this->attachment_unfinished( $attachment_id ) ) {
			return null;
		}

		$created = get_post_timestamp( $attachment_id );
		if ( false === $created ) {
			return null;
		}

		$age = time() - $created;
		if ( $age < 0 || $age >= self::IN_PROGRESS_SECONDS ) {
			return null;
		}

		$wait = max( 1, self::IN_PROGRESS_SECONDS - $age );

		return new \WP_Error(
			'upload_in_progress',
			sprintf(
				/* translators: %d: seconds to wait before calling again with the same source URL. */
				__( 'This image is still being processed by an earlier upload. Nothing was changed. Call again with the same source URL in %d seconds. Do not use the image until that call returns its attachment URL.', 'power' ),
				$wait
			),
			array(
				'status'      => 409,
				'retry_after' => $wait,
			)
		);
	}

	/**
	 * Whether an attachment is missing its file metadata or any sub-size.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function attachment_unfinished( int $attachment_id ): bool {
		$this->load_media_api();
		$meta      = wp_get_attachment_metadata( $attachment_id );
		$processed = is_array( $meta ) && ! empty( $meta['file'] );

		return ! $processed || array() !== wp_get_missing_image_subsizes( $attachment_id );
	}

	/**
	 * Whether an attachment's original image is within MAX_PIXELS.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool False when the original is over the limit or cannot be measured.
	 */
	private function original_within_limit( int $attachment_id ): bool {
		$path = wp_get_original_image_path( $attachment_id );
		$size = is_string( $path ) ? wp_getimagesize( $path ) : false;

		return is_array( $size ) && (int) $size[0] * (int) $size[1] <= self::MAX_PIXELS;
	}

	/**
	 * Refuse an image with more pixels than the site can resize within one request.
	 *
	 * @param string $path Sniffed temp file.
	 * @return \WP_Error|null An error for an oversized image, otherwise null.
	 */
	private function oversized( string $path ) {
		$size = wp_getimagesize( $path );
		if ( ! is_array( $size ) ) {
			return null;
		}

		$width  = (int) $size[0];
		$height = (int) $size[1];
		if ( $width * $height <= self::MAX_PIXELS ) {
			return null;
		}

		return new \WP_Error(
			'too_many_pixels',
			sprintf(
				/* translators: 1: image width in pixels, 2: image height in pixels */
				__( 'The image is %1$d x %2$d pixels; images over 25 megapixels are refused because resizing them can outlast the request. Nothing was saved. Use a smaller version of the image, for example one 2560 pixels wide, and try again.', 'power' ),
				$width,
				$height
			)
		);
	}

	/**
	 * Load the admin media API when this request has not already loaded it.
	 *
	 * Ability calls arrive over REST, where wp-admin includes are not loaded.
	 *
	 * @return void
	 */
	private function load_media_api(): void {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
	}

	/**
	 * Delete a temp file when it is still on disk.
	 *
	 * The media_handle_sideload call moves the file on success, so a missing path is
	 * the normal outcome and not an error.
	 *
	 * @param string $path Temp path.
	 * @return void
	 */
	private function delete_temp( string $path ): void {
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
