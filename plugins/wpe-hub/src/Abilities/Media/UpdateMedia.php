<?php
/**
 * Edit alt text, caption, description and title on images in the media library.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Media;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;
use WPE\AI\Power\Abilities\Posts\ElementorCache;
use WPE\AI\Power\Abilities\Posts\PostBatchInput;

defined( 'ABSPATH' ) || exit;

/**
 * Class UpdateMedia
 *
 * Edits up to 50 images that are already in the media library in one call.
 * The whole batch is validated before anything is written; after that each
 * image succeeds, is unchanged or fails on its own.
 *
 * @since 0.25.0
 */
class UpdateMedia extends AbstractAbility {

	/**
	 * Registered ability identifier.
	 *
	 * @since 0.25.0
	 * @var string
	 */
	const ABILITY_ID = 'wp-engine-ai/update-media';

	/**
	 * Maximum length of alt text, caption, and title, in characters.
	 *
	 * @since 0.25.0
	 * @var int
	 */
	const MAX_TEXT_LENGTH = 500;

	/**
	 * Maximum length of a description, in characters.
	 *
	 * @since 0.25.0
	 * @var int
	 */
	const MAX_DESCRIPTION_LENGTH = 5000;

	/**
	 * Maximum bytes of each stored value echoed back.
	 *
	 * Without this clip, 50 images with four long fields each would exceed
	 * PostListProjection::MAX_RESPONSE_BYTES (100,000). wp_json_encode()
	 * escapes non-ASCII text as \uXXXX, at most three bytes out for each byte
	 * in, and a control character would take six. Alt text and title have
	 * control characters stripped, and wp_kses_post() removes the same set from
	 * caption and description (wp_kses_no_null). Tab, line feed and carriage
	 * return survive but encode in two bytes, so the worst case is 3x: 120 bytes of
	 * value take at most 360 encoded bytes and the 200 values total at most
	 * 72,000, leaving room for the ids, keys and message.
	 *
	 * @since 0.25.0
	 * @var int
	 */
	const MAX_VALUE_BYTES = 120;

	/**
	 * Editable fields, mapped to their maximum length.
	 *
	 * @var array<string, int>
	 */
	private const FIELD_LIMITS = array(
		'alt'         => self::MAX_TEXT_LENGTH,
		'title'       => self::MAX_TEXT_LENGTH,
		'caption'     => self::MAX_TEXT_LENGTH,
		'description' => self::MAX_DESCRIPTION_LENGTH,
	);

	/**
	 * Post columns behind each field that is not alt text.
	 *
	 * @var array<string, string>
	 */
	private const POST_COLUMNS = array(
		'title'       => 'post_title',
		'caption'     => 'post_excerpt',
		'description' => 'post_content',
	);

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.25.0
	 */
	public function is_enabled(): bool {
		return Enable::media();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.25.0
	 */
	public function category(): string {
		return 'wordpress-content';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.25.0
	 */
	public function audience(): Audience {
		return Audience::site();
	}

	/**
	 * Register the update-media ability.
	 *
	 * @since 0.25.0
	 *
	 * @return void
	 */
	public function register(): void {
		$text = static function ( int $max, string $description ): array {
			return array(
				'type'        => 'string',
				'maxLength'   => $max,
				'description' => $description,
			);
		};

		$this->register_power_ability(
			'update-media',
			array(
				'label'               => __( 'Update media alt text, caption, description and title', 'power' ),
				'description'         => sprintf(
					/* translators: 1: maximum images per call, 2: maximum bytes of each echoed value */
					__( 'Edit the alt text, caption, description and title of images already in the media library, up to %1$d images per call, in one approval. Send items, each with an id and at least one of alt, caption, description or title. A field you omit is left alone; an empty string clears it, and an empty alt marks the image as decorative. Use search-media first to find the attachment IDs. Elementor image widgets picked from the media library show the attachment alt text, so updating it here fixes the alt on pages that use the image directly (a page that only shows it through a nested template or global widget can keep the old alt until the Elementor cache expires); an image inserted by URL keeps the alt stored in the widget. Images already inserted in block-editor or classic post content keep the alt saved in that content; edit the post to change it. The whole batch is checked before any write: a repeated id, an id that is not an image in the media library, or an invalid field rejects the batch and changes nothing. After that each image is changed, unchanged or failed independently, and an image you may not edit fails with reason forbidden. Returns every id with its outcome and the stored value of each field you sent, clipped to %2$d bytes; values_truncated is true when an echoed value was clipped, which does not mean the stored value was cut.', 'power' ),
					PostBatchInput::MAX_IDS,
					self::MAX_VALUE_BYTES
				),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'items' ),
					'properties'           => array(
						'items' => array(
							'type'        => 'array',
							'minItems'    => 1,
							'maxItems'    => PostBatchInput::MAX_IDS,
							'description' => __( 'Images to edit. Each id may appear once.', 'power' ),
							'items'       => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'required'             => array( 'id' ),
								'properties'           => array(
									'id'          => array(
										'type'        => 'integer',
										'minimum'     => 1,
										'description' => __( 'Attachment ID of an image in the media library, from search-media.', 'power' ),
									),
									'alt'         => $text( self::MAX_TEXT_LENGTH, __( 'Alt text. HTML tags are removed. An empty string clears it.', 'power' ) ),
									'title'       => $text( self::MAX_TEXT_LENGTH, __( 'Title. HTML tags are removed. An empty string clears it.', 'power' ) ),
									'caption'     => $text( self::MAX_TEXT_LENGTH, __( 'Caption. Unsafe HTML is removed. An empty string clears it.', 'power' ) ),
									'description' => $text( self::MAX_DESCRIPTION_LENGTH, __( 'Description. Unsafe HTML is removed. An empty string clears it.', 'power' ) ),
								),
							),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'required'   => array( 'requested_count', 'changed_count', 'unchanged_count', 'failed_count', 'results', 'message' ),
					'properties' => array(
						'requested_count' => array( 'type' => 'integer' ),
						'changed_count'   => array( 'type' => 'integer' ),
						'unchanged_count' => array( 'type' => 'integer' ),
						'failed_count'    => array( 'type' => 'integer' ),
						'results'         => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'required'   => array( 'id', 'outcome', 'reason', 'values', 'values_truncated' ),
								'properties' => array(
									'id'               => array( 'type' => 'integer' ),
									'outcome'          => array(
										'type' => 'string',
										'enum' => array( 'changed', 'unchanged', 'failed' ),
									),
									'reason'           => array( 'type' => 'string' ),
									'values'           => array( 'type' => 'object' ),
									'values_truncated' => array( 'type' => 'boolean' ),
									'partial'          => array(
										'type'        => 'boolean',
										'description' => __( 'The alt text was already written before the failure. No rollback was performed.', 'power' ),
									),
								),
							),
						),
						'message'         => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'update' ),
				'permission_callback' => static function () {
					return current_user_can( 'upload_files' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Edit the requested images.
	 *
	 * @since 0.25.0
	 *
	 * @param mixed $context Ability input, array or object.
	 * @return array<string, mixed>|\WP_Error Per-image outcomes, or an error that changed nothing.
	 */
	public function update( $context ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new \WP_Error(
				'forbidden',
				__( 'You do not have permission to upload files.', 'power' ),
				array( 'status' => 403 )
			);
		}

		$items = $this->validate( is_array( $context ) ? $context : (array) $context );
		if ( is_wp_error( $items ) ) {
			return $items;
		}

		$results  = array();
		$editable = array();
		foreach ( $items as $item ) {
			$result    = $this->apply( $item['id'], $item['fields'] );
			$results[] = $result;
			if ( 'forbidden' !== $result['reason'] ) {
				$editable[] = $item['id'];
			}
		}

		// Also when nothing changed, so a retry repairs a page left stale by an earlier edit.
		$this->clear_elementor_renders( $editable );

		return $this->envelope( $results );
	}

	/**
	 * Check the whole batch before any write.
	 *
	 * Shape checks run for every item first, then the per-id image checks.
	 * A repeated id is rejected rather than merged: two entries for one image
	 * could carry conflicting values.
	 *
	 * @param array<string, mixed> $input Raw ability input.
	 * @return array<int, array{id: int, fields: array<string, string>}>|\WP_Error
	 */
	private function validate( array $input ) {
		if ( array() !== array_diff( array_keys( $input ), array( 'items' ) ) ) {
			return $this->invalid( __( 'Send only items. No images were changed.', 'power' ) );
		}

		$raw = $input['items'] ?? null;
		if ( ! is_array( $raw ) || array() === $raw || array_keys( $raw ) !== range( 0, count( $raw ) - 1 ) ) {
			return $this->invalid( __( 'Send items as a non-empty list of objects. No images were changed.', 'power' ) );
		}
		if ( count( $raw ) > PostBatchInput::MAX_IDS ) {
			return $this->invalid(
				sprintf(
					/* translators: 1: supplied images, 2: maximum images per call */
					__( '%1$d images were sent but at most %2$d can be updated in one call. Split them across several calls. No images were changed.', 'power' ),
					count( $raw ),
					PostBatchInput::MAX_IDS
				)
			);
		}

		$items = array();
		$seen  = array();
		foreach ( $raw as $item ) {
			$parsed = $this->parse_item( $item );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}
			if ( isset( $seen[ $parsed['id'] ] ) ) {
				return $this->invalid(
					sprintf(
						/* translators: %d: attachment ID */
						__( 'Image %d appears more than once. Send each image once. No images were changed.', 'power' ),
						$parsed['id']
					)
				);
			}
			$seen[ $parsed['id'] ] = true;
			$items[]               = $parsed;
		}

		foreach ( $items as $item ) {
			if ( 'attachment' !== get_post_type( $item['id'] ) || 'trash' === get_post_status( $item['id'] ) || ! wp_attachment_is_image( $item['id'] ) ) {
				return $this->invalid(
					sprintf(
						/* translators: %d: attachment ID */
						__( '%d is not an image in the media library. Find image IDs with search-media. No images were changed.', 'power' ),
						$item['id']
					)
				);
			}
		}

		return $items;
	}

	/**
	 * Check the shape of one item.
	 *
	 * @param mixed $item Raw item.
	 * @return array{id: int, fields: array<string, string>}|\WP_Error
	 */
	private function parse_item( $item ) {
		if ( $item instanceof \stdClass ) {
			$item = (array) $item;
		}
		if ( ! is_array( $item ) ) {
			return $this->invalid( __( 'Each item must be an object with an id. No images were changed.', 'power' ) );
		}
		if ( array() !== array_diff( array_keys( $item ), array_merge( array( 'id' ), array_keys( self::FIELD_LIMITS ) ) ) ) {
			return $this->invalid( __( 'An item has an unsupported field. Use only id, alt, title, caption and description. No images were changed.', 'power' ) );
		}
		if ( ! isset( $item['id'] ) || ! is_int( $item['id'] ) || $item['id'] < 1 ) {
			return $this->invalid( __( 'Every item needs an id that is a positive integer. No images were changed.', 'power' ) );
		}

		$fields = array();
		foreach ( self::FIELD_LIMITS as $field => $limit ) {
			if ( ! array_key_exists( $field, $item ) ) {
				continue;
			}
			if ( ! is_string( $item[ $field ] ) ) {
				return $this->invalid(
					sprintf(
						/* translators: %s: field name */
						__( '%s must be a string. No images were changed.', 'power' ),
						$field
					)
				);
			}
			if ( mb_strlen( $item[ $field ] ) > $limit ) {
				return $this->invalid(
					sprintf(
						/* translators: 1: field name, 2: maximum number of characters */
						__( '%1$s must be %2$d characters or fewer. No images were changed.', 'power' ),
						$field,
						$limit
					)
				);
			}
			$fields[ $field ] = $item[ $field ];
		}
		if ( array() === $fields ) {
			return $this->invalid( __( 'Every item needs at least one of alt, title, caption or description. No images were changed.', 'power' ) );
		}

		return array(
			'id'     => $item['id'],
			'fields' => $fields,
		);
	}

	/**
	 * Write one image's changed fields.
	 *
	 * @param int                   $id     Attachment ID.
	 * @param array<string, string> $fields Raw fields that were sent.
	 * @return array<string, mixed> Result for this image.
	 */
	private function apply( int $id, array $fields ): array {
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return $this->result( $id, 'failed', 'forbidden', array() );
		}

		$clean = array();
		foreach ( $fields as $field => $value ) {
			$clean[ $field ] = $this->sanitize( $field, $value );
		}

		$stored  = $this->stored( $id, array_keys( $clean ) );
		$changed = array();
		foreach ( $clean as $field => $value ) {
			if ( $this->expected_stored( $id, $field, $value ) !== $stored[ $field ] ) {
				$changed[ $field ] = $value;
			}
		}

		$failure = $this->write( $id, $changed );
		if ( null !== $failure ) {
			return $failure;
		}

		return $this->result(
			$id,
			array() === $changed ? 'unchanged' : 'changed',
			'',
			$this->stored( $id, array_keys( $clean ) )
		);
	}

	/**
	 * Store one image's changed fields.
	 *
	 * @param int                   $id      Attachment ID.
	 * @param array<string, string> $changed Sanitised fields that differ from what is stored.
	 * @return array<string, mixed>|null Failed result, or null when every write succeeded.
	 */
	private function write( int $id, array $changed ): ?array {
		if ( array() === $changed ) {
			return null;
		}

		$alt_written = false;
		if ( array_key_exists( 'alt', $changed ) ) {
			if ( false === update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $changed['alt'] ) ) ) {
				return $this->result( $id, 'failed', 'write_failed', array() );
			}
			$alt_written = true;
		}

		// Also runs when only alt changed, so edit_attachment fires and post_modified moves, as in core.
		$post = array( 'ID' => $id );
		foreach ( array_intersect_key( self::POST_COLUMNS, $changed ) as $field => $column ) {
			$post[ $column ] = $changed[ $field ];
		}
		$updated = wp_update_post( wp_slash( $post ), true );
		// With only alt changed, the alt is stored and this call only fires the hooks, so the image is changed.
		if ( is_wp_error( $updated ) && ( count( $post ) > 1 || ! $alt_written ) ) {
			$result = $this->result( $id, 'failed', 'write_failed', array() );
			if ( $alt_written ) {
				$result['partial'] = true;
			}
			return $result;
		}

		return null;
	}

	/**
	 * Drop the cached Elementor render of every document that shows these images.
	 *
	 * Elementor renders image alt and caption from the attachment, but serves a
	 * cached render that it never invalidates on attachment edits. This clears
	 * only the Elementor documents (pages, templates and theme-builder parts,
	 * which are their own documents) whose layout references an image the
	 * caller may edit. It is scoped like ElementorCache (#2045): the caller is
	 * authorised on the image, so dropping the renders that show it is the same
	 * as their natural expiry. Ceiling: 1,000 documents per call, plus a REGEXP
	 * scan over the _elementor_data rows (meta_key is indexed). A near-miss id
	 * only over-clears, which is harmless. Known gap: a page that holds only a
	 * template ID (a nested Elementor Pro template or global widget) is not found.
	 * Skipped when Elementor is not loaded, so sites without it never run the
	 * scan, and when element caching is disabled, as in Elementor's
	 * core/base/document.php.
	 *
	 * @param int[] $ids Attachment IDs the caller may edit.
	 * @return void
	 */
	private function clear_elementor_renders( array $ids ): void {
		if ( array() === $ids || ! did_action( 'elementor/loaded' ) || 'disable' === get_option( 'elementor_element_cache_ttl', '' ) ) {
			return;
		}

		global $wpdb;
		// The ids are validated positive integers, so nothing in the pattern comes
		// from user text. Elementor stores the media control id as an int
		// ("id":5, or "id":5}) or as a string ("id":"5"). An atomic widget (such as
		// e-image) stores {"$$type":"image-attachment-id","value":5}; the key order
		// is written by the editor, so both orders are matched, and the reversed one
		// uses ".." for "$$" so no dollar sign has to be escaped.
		$alternatives = implode( '|', array_map( 'intval', $ids ) );
		$pattern      = '"id":((' . $alternatives . ')[,}]|"(' . $alternatives . ')")'
			. '|"image-attachment-id","value":(' . $alternatives . ')[,}]'
			. '|"value":(' . $alternatives . '),"..type":"image-attachment-id"';
		// Revisions (autosaves included) are never rendered, so they are left out.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type <> 'revision' AND m.meta_value REGEXP %s LIMIT 1000",
				ElementorCache::DATA_META_KEY,
				$pattern
			)
		);
		if ( '' !== (string) $wpdb->last_error ) {
			// The ability result stays as it is: the writes succeeded and only the render clear failed.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- No logger is available inside an ability callback; this is the only record of a failed render clear.
			error_log( sprintf( '[wpe-ai-hub] update-media could not look up Elementor renders for %d image(s); they may stay stale until they expire.', count( $ids ) ) );
		}
		foreach ( (array) $post_ids as $post_id ) {
			delete_post_meta( (int) $post_id, ElementorCache::ELEMENT_CACHE_META_KEY );
		}
	}

	/**
	 * Sanitise one field. Caption and description go through wp_kses_post even
	 * for users with unfiltered_html, because the text is model-authored.
	 *
	 * @param string $field Field name.
	 * @param string $value Raw value.
	 * @return string
	 */
	private function sanitize( string $field, string $value ): string {
		// Control characters go first: strip_tags() reads "<\v" as text, so removing
		// the \v after tag stripping would let a tag such as <script> re-form.
		// Title matches alt, not sanitize_text_field(), which deletes %XX sequences
		// ("100%Beef" → "100ef") and core's media modal doesn't run it.
		if ( 'alt' === $field || 'title' === $field ) {
			return wp_strip_all_tags( $this->strip_control_characters( $value ), true );
		}

		return wp_kses_post( $value );
	}

	/**
	 * Remove control characters other than tab, line feed and carriage return.
	 *
	 * @param string $value Text.
	 * @return string
	 */
	private function strip_control_characters( string $value ): string {
		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value );
	}

	/**
	 * The value the database will hold after a write of this sanitised value.
	 *
	 * Core's save filters change post fields on the way in (for a user without
	 * unfiltered_html, title_save_pre turns & into &amp;), so comparing the
	 * sanitised input with the stored value would report every repeat as changed.
	 * Alt text is post meta and is stored as sent.
	 *
	 * wp_insert_post() also runs wp_encode_emoji() on utf8 and utf8mb3 tables and
	 * the wp_insert_attachment_data filter, so on those sites a repeat can still
	 * report changed. That is accepted: it is rare on utf8mb4.
	 *
	 * @param int    $id    Attachment ID.
	 * @param string $field Field name.
	 * @param string $value Sanitised value.
	 * @return string
	 */
	private function expected_stored( int $id, string $field, string $value ): string {
		if ( 'alt' === $field ) {
			return $value;
		}

		return wp_unslash( sanitize_post_field( self::POST_COLUMNS[ $field ], wp_slash( $value ), $id, 'db' ) );
	}

	/**
	 * Read stored values from the database.
	 *
	 * @param int      $id     Attachment ID.
	 * @param string[] $fields Fields to read.
	 * @return array<string, string>
	 */
	private function stored( int $id, array $fields ): array {
		$post   = get_post( $id );
		$values = array();
		foreach ( $fields as $field ) {
			if ( 'alt' === $field ) {
				$values[ $field ] = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
				continue;
			}
			$column           = self::POST_COLUMNS[ $field ];
			$values[ $field ] = is_object( $post ) ? (string) $post->$column : '';
		}

		return $values;
	}

	/**
	 * Build one result, clipping the echoed values.
	 *
	 * @param int                   $id      Attachment ID.
	 * @param string                $outcome changed, unchanged or failed.
	 * @param string                $reason  Reason code, empty when the write succeeded.
	 * @param array<string, string> $values  Stored values of the fields that were sent.
	 * @return array<string, mixed>
	 */
	private function result( int $id, string $outcome, string $reason, array $values ): array {
		$truncated = false;
		foreach ( $values as $field => $value ) {
			if ( strlen( $value ) > self::MAX_VALUE_BYTES ) {
				$values[ $field ] = mb_strcut( $value, 0, self::MAX_VALUE_BYTES, 'UTF-8' );
				$truncated        = true;
			}
		}

		return array(
			'id'               => $id,
			'outcome'          => $outcome,
			'reason'           => $reason,
			'values'           => array() === $values ? (object) array() : $values,
			'values_truncated' => $truncated,
		);
	}

	/**
	 * Tally the results.
	 *
	 * @param array<int, array<string, mixed>> $results One result per image.
	 * @return array<string, mixed>
	 */
	private function envelope( array $results ): array {
		$tally = array(
			'changed'   => 0,
			'unchanged' => 0,
			'failed'    => 0,
		);
		foreach ( $results as $result ) {
			++$tally[ $result['outcome'] ];
		}

		return array(
			'requested_count' => count( $results ),
			'changed_count'   => $tally['changed'],
			'unchanged_count' => $tally['unchanged'],
			'failed_count'    => $tally['failed'],
			'results'         => $results,
			'message'         => sprintf(
				/* translators: 1: changed images, 2: unchanged images, 3: failed images, 4: requested images */
				__( '%1$d changed, %2$d unchanged, %3$d failed, of %4$d images requested.', 'power' ),
				$tally['changed'],
				$tally['unchanged'],
				$tally['failed'],
				count( $results )
			),
		);
	}

	/**
	 * Validation failure that changed nothing.
	 *
	 * @param string $message Explanation.
	 * @return \WP_Error
	 */
	private function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'invalid_input', $message, array( 'status' => 400 ) );
	}
}
