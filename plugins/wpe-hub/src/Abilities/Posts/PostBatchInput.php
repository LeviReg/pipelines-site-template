<?php
/**
 * Shared validation and ID schema for batch post writes.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostBatchInput
 *
 * @since 0.21.0
 */
final class PostBatchInput {

	/**
	 * Maximum input entries, before deduplication.
	 *
	 * @since 0.21.0
	 *
	 * @var int
	 */
	const MAX_IDS = 50;

	/**
	 * Maximum term ID entries in each patch field, before deduplication.
	 *
	 * @since 0.21.0
	 *
	 * @var int
	 */
	const MAX_TERM_IDS = 100;

	/**
	 * Shared explicit target schema.
	 *
	 * @since 0.21.0
	 *
	 * @return array<string, mixed>
	 */
	public static function ids_schema(): array {
		return array(
			'type'        => array( 'array', 'integer' ),
			'minimum'     => 1,
			'minItems'    => 1,
			'maxItems'    => self::MAX_IDS,
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'description' => sprintf(
				/* translators: %d: maximum post IDs per call */
				__( 'Explicit approved positive integer post IDs. When using search-content, collect every page, deduplicate post_id values, and split into batches of at most %d entries. A single ID or a non-empty list. Duplicate IDs are written once.', 'power' ),
				self::MAX_IDS
			),
		);
	}

	/**
	 * Validate the complete request before any post is read or written.
	 *
	 * @since 0.21.0
	 *
	 * @param string $action Internal operation, set, replace or links.
	 * @param mixed  $input Untrusted ability input; validated here.
	 * @return array{ids: int[], patch: array<string, mixed>}|\WP_Error
	 */
	public function parse( string $action, $input ) {
		if ( ! is_array( $input ) && ! $input instanceof \stdClass ) {
			return new \WP_Error( 'post_batch_input_invalid', __( 'Pass an object containing ids and the requested change. No posts were changed.', 'power' ) );
		}
		$input   = (array) $input;
		$allowed = $this->allowed_keys( $action );
		if ( array() !== array_diff( array_keys( $input ), $allowed ) ) {
			if ( 'links' === $action ) {
				return new \WP_Error( 'post_batch_input_invalid', __( 'This tool received unsupported fields. patch-links takes only ids, operation, find and replace. Use replace-content for text replacement and manage-posts for status, categories or tags. No posts were changed.', 'power' ) );
			}
			return new \WP_Error( 'post_batch_input_invalid', __( 'This tool received unsupported fields. Use replace-content for text replacement and manage-posts for status, categories or tags. No posts were changed.', 'power' ) );
		}
		$ids = $this->normalize_ids( $input['ids'] ?? null );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$patch = $this->normalize_patch( $action, $input );
		return is_wp_error( $patch ) ? $patch : array(
			'ids'   => $ids,
			'patch' => $patch,
		);
	}

	/**
	 * Positive, deduplicated IDs, capped before deduplication.
	 *
	 * @param mixed $raw Untrusted ID input.
	 * @return int[]|\WP_Error
	 */
	private function normalize_ids( $raw ) {
		if ( is_int( $raw ) ) {
			$raw = array( $raw );
		}
		if ( ! is_array( $raw ) || array() === $raw ) {
			return new \WP_Error(
				'post_ids_required',
				__( 'Pass ids as a positive integer post ID or a non-empty list, for example [12, 34]. Use search-content to find them.', 'power' ),
				array( 'max_ids' => self::MAX_IDS )
			);
		}
		if ( count( $raw ) > self::MAX_IDS ) {
			return new \WP_Error(
				'post_ids_too_many',
				sprintf(
					/* translators: 1: supplied IDs, 2: maximum IDs per call */
					__( '%1$d posts were named but at most %2$d can be updated in one call. Split them across several calls.', 'power' ),
					count( $raw ),
					self::MAX_IDS
				),
				array(
					'ids_supplied' => count( $raw ),
					'max_ids'      => self::MAX_IDS,
				)
			);
		}
		foreach ( $raw as $value ) {
			if ( ! is_int( $value ) || $value < 1 ) {
				return new \WP_Error( 'post_ids_invalid', __( 'Every post ID must be a positive integer. No posts were changed.', 'power' ) );
			}
		}
		return array_values( array_unique( $raw ) );
	}

	/**
	 * Input keys the selected tool accepts.
	 *
	 * @param string $action Internal operation.
	 * @return string[]
	 */
	private function allowed_keys( string $action ): array {
		if ( 'replace' === $action ) {
			return array( 'ids', 'find', 'replace', 'fields' );
		}
		if ( 'links' === $action ) {
			return array( 'ids', 'operation', 'find', 'replace' );
		}

		return array( 'ids', 'status', 'categories', 'tags', 'tags_add', 'tags_remove' );
	}

	/**
	 * Validate only fields supported by the selected tool.
	 *
	 * @param string               $action Internal operation.
	 * @param array<string, mixed> $input Validated object.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function normalize_patch( string $action, array $input ) {
		if ( 'replace' === $action ) {
			return $this->replacement( $input );
		}
		if ( 'links' === $action ) {
			return $this->link_patch( $input );
		}
		$patch = array();
		if ( array_key_exists( 'status', $input ) ) {
			if ( ! is_string( $input['status'] ) || '' === $input['status'] ) {
				return new \WP_Error( 'manage_posts_status_invalid', __( 'status must be a non-empty string, for example draft or publish.', 'power' ) );
			}
			$patch['status'] = $input['status'];
		}
		foreach ( array( 'categories', 'tags', 'tags_add', 'tags_remove' ) as $field ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			$ids = $this->term_ids( $input[ $field ], $field );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			$patch[ $field ] = $ids;
		}
		$conflict = $this->tag_conflict( $patch );
		if ( null !== $conflict ) {
			return $conflict;
		}
		if ( array() === $patch ) {
			return new \WP_Error( 'manage_posts_set_required', __( 'Send at least one of status, categories, tags, tags_add or tags_remove. The same change is applied to every id.', 'power' ) );
		}
		return $patch;
	}

	/**
	 * Reject ambiguous tag operations before any post is read or written.
	 *
	 * @param array<string, mixed> $patch Validated patch fields.
	 * @return \WP_Error|null
	 */
	private function tag_conflict( array $patch ): ?\WP_Error {
		if ( isset( $patch['tags'] ) && ( isset( $patch['tags_add'] ) || isset( $patch['tags_remove'] ) ) ) {
			return new \WP_Error( 'manage_posts_tags_conflict', __( 'Use tags to replace the complete set, or tags_add/tags_remove to change only selected tags. Do not combine them. No posts were changed.', 'power' ) );
		}
		if ( array() !== array_intersect( $patch['tags_add'] ?? array(), $patch['tags_remove'] ?? array() ) ) {
			return new \WP_Error( 'manage_posts_tags_conflict', __( 'The same tag cannot be added and removed in one call. No posts were changed.', 'power' ) );
		}
		return null;
	}

	/**
	 * Preserve literal UTF-8 text, including meaningful whitespace.
	 *
	 * @param array<string, mixed> $input Untrusted replacement fields.
	 * @return array{find: string, replace: string, fields: string[]}|\WP_Error
	 */
	private function replacement( array $input ) {
		$find = $input['find'] ?? null;
		if ( ! is_string( $find ) || '' === $find ) {
			return new \WP_Error( 'replace_content_find_required', __( 'Send a non-empty literal find string.', 'power' ) );
		}
		$replace = $input['replace'] ?? null;
		if ( ! is_string( $replace ) ) {
			return new \WP_Error( 'replace_content_replace_required', __( 'Send a replace string. An empty string deletes find.', 'power' ) );
		}
		if ( ! wp_is_valid_utf8( $find ) || ! wp_is_valid_utf8( $replace ) ) {
			return new \WP_Error( 'replace_content_text_invalid', __( 'find and replace must contain valid UTF-8 text. No posts were changed.', 'power' ) );
		}
		$fields = $this->replacement_fields( array_key_exists( 'fields', $input ) ? $input['fields'] : array( 'content' ) );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		return array(
			'find'    => $find,
			'replace' => $replace,
			'fields'  => $fields,
		);
	}

	/**
	 * Validate a link fix: an operation, plus a URL pair for replace_url only.
	 *
	 * @param array<string, mixed> $input Untrusted link fields.
	 * @return array{operation: string, find: string, replace: string}|\WP_Error
	 */
	private function link_patch( array $input ) {
		$operation = $input['operation'] ?? null;
		if ( ! in_array( $operation, array( 'replace_url', 'open_external_in_new_tab' ), true ) ) {
			return new \WP_Error( 'patch_links_operation_invalid', __( 'operation must be replace_url or open_external_in_new_tab. No posts were changed.', 'power' ) );
		}
		if ( 'open_external_in_new_tab' === $operation ) {
			if ( array_key_exists( 'find', $input ) || array_key_exists( 'replace', $input ) ) {
				return new \WP_Error( 'post_batch_input_invalid', __( 'This operation received unsupported fields: find and replace belong to replace_url only. No posts were changed.', 'power' ) );
			}
			return array(
				'operation' => $operation,
				'find'      => '',
				'replace'   => '',
			);
		}
		$find = $input['find'] ?? null;
		if ( ! $this->is_link_url( $find ) ) {
			return new \WP_Error(
				'patch_links_find_required',
				sprintf(
					/* translators: %d: maximum URL length in characters */
					__( 'Send find as a non-empty URL with no spaces, at most %d characters. No posts were changed.', 'power' ),
					PatchLinks::MAX_URL_LENGTH
				)
			);
		}
		$replace = $input['replace'] ?? null;
		if ( ! $this->is_link_url( $replace ) ) {
			return new \WP_Error(
				'patch_links_replace_required',
				sprintf(
					/* translators: %d: maximum URL length in characters */
					__( 'Send replace as a non-empty URL with no spaces, at most %d characters. No posts were changed.', 'power' ),
					PatchLinks::MAX_URL_LENGTH
				)
			);
		}
		if ( $find === $replace ) {
			return new \WP_Error( 'patch_links_replace_unchanged', __( 'replace must differ from find. No posts were changed.', 'power' ) );
		}
		if ( ! $this->is_safe_replacement( $replace ) ) {
			return new \WP_Error( 'patch_links_replace_unsafe', __( 'replace must be an absolute http or https URL with a host, or start with / (not //), # or ?. Other schemes, scheme-less values such as page.html and values WordPress would rewrite on save (characters such as { or }, or an uppercase scheme such as HTTPS://) are refused. No posts were changed.', 'power' ) );
		}
		return array(
			'operation' => $operation,
			'find'      => $find,
			'replace'   => $replace,
		);
	}

	/**
	 * A URL, absolute or relative: non-empty, no whitespace, valid UTF-8, at most PatchLinks::MAX_URL_LENGTH characters.
	 *
	 * @param mixed $value Untrusted value.
	 * @return bool
	 */
	private function is_link_url( $value ): bool {
		return is_string( $value )
			&& '' !== $value
			&& wp_is_valid_utf8( $value )
			&& 1 !== preg_match( '/\s/u', $value )
			&& mb_strlen( $value, 'UTF-8' ) <= PatchLinks::MAX_URL_LENGTH;
	}

	/**
	 * A new href that esc_url() keeps exactly as written: absolute http(s) with a host, or a root-relative, fragment or query URL.
	 *
	 * Anything esc_url() would refuse or rewrite (javascript:, data:, a bare page.html, braces) is rejected, because the
	 * tag processor escapes the attribute with it. A & is the one allowed change: it is stored as &#038; and decodes back.
	 *
	 * @param string $url Validated replacement URL.
	 * @return bool
	 */
	private function is_safe_replacement( string $url ): bool {
		if ( html_entity_decode( esc_url( $url ), ENT_QUOTES | ENT_HTML5 ) !== $url ) {
			return false;
		}
		if ( 1 === preg_match( '#^/(?!/)|^[\#?]#', $url ) ) {
			return true;
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );

		return is_string( $scheme ) && in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) && is_string( $host ) && '' !== $host;
	}

	/**
	 * Require an explicit non-empty selection of supported stored text fields.
	 *
	 * @param mixed $raw Untrusted field selection.
	 * @return string[]|\WP_Error
	 */
	private function replacement_fields( $raw ) {
		$error = new \WP_Error( 'replace_content_fields_invalid', __( 'fields must be a non-empty list containing content, excerpt, or both, without duplicates. Meta and ACF replacements are not supported. No posts were changed.', 'power' ) );
		if ( ! is_array( $raw ) || array() === $raw || count( $raw ) > 2 ) {
			return $error;
		}
		$fields = array();
		foreach ( $raw as $field ) {
			if ( ! in_array( $field, array( 'content', 'excerpt' ), true ) || isset( $fields[ $field ] ) ) {
				return $error;
			}
			$fields[ $field ] = true;
		}
		return array_keys( $fields );
	}

	/**
	 * Validate lists of positive integer term IDs.
	 *
	 * @param mixed  $raw Untrusted term list.
	 * @param string $field Taxonomy input field.
	 * @return int[]|\WP_Error
	 */
	private function term_ids( $raw, string $field ) {
		if ( is_array( $raw ) ) {
			if ( count( $raw ) > self::MAX_TERM_IDS ) {
				return new \WP_Error(
					'manage_posts_terms_too_many',
					sprintf(
						/* translators: 1: term field, 2: maximum entries */
						__( '%1$s accepts at most %2$d term ID entries before deduplication. No posts were changed.', 'power' ),
						$field,
						self::MAX_TERM_IDS
					),
					array(
						'field'          => $field,
						'terms_supplied' => count( $raw ),
						'max_terms'      => self::MAX_TERM_IDS,
					)
				);
			}
			foreach ( $raw as $value ) {
				if ( ! is_int( $value ) || $value < 1 ) {
					return $this->invalid_terms( $field );
				}
			}
			return array_values( $raw );
		}
		return $this->invalid_terms( $field );
	}

	/**
	 * Explicit validation failure before mutations.
	 *
	 * @param string $field Term input name.
	 * @return \WP_Error
	 */
	private function invalid_terms( string $field ): \WP_Error {
		return new \WP_Error(
			'manage_posts_terms_invalid',
			sprintf(
				/* translators: %s: taxonomy input field */
				__( '%s must be a list of positive integer term IDs.', 'power' ),
				$field
			)
		);
	}
}
