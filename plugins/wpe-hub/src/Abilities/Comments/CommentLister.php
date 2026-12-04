<?php
/**
 * Lists comments through the core `/wp/v2/comments` controller.
 *
 * Proxies REST rather than querying comments tables directly so core's
 * `edit_posts` gate on status/type/author/context stays on the dispatch path.
 * The shaping — strip HAL links, trim an oversized page and attach continuation
 * metadata rather than refuse it — is shared with post listings via
 * {@see PostListProjection}; only the default field set differs.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Comments;

use WPE\AI\Power\Abilities\Posts\PostListProjection;
use WPE\AI\Power\Abilities\RestProxy;

defined( 'ABSPATH' ) || exit;

/**
 * Class CommentLister
 */
class CommentLister {

	use RestProxy;

	/**
	 * Core REST collection this helper proxies.
	 *
	 * @var string
	 */
	const ENDPOINT = '/wp/v2/comments';

	/**
	 * Collection query keys forwarded to `/wp/v2/comments`.
	 *
	 * An allow-list rather than a passthrough: extra keys (context, author,
	 * author_email) must not leak through to the controller.
	 *
	 * @var string[]
	 */
	const LIST_QUERY_KEYS = array( 'page', 'per_page', 'offset', 'search', 'status', 'post', 'parent', 'type', 'orderby', 'order' );

	/**
	 * Fields returned per comment when the caller passes no `_fields`.
	 *
	 * Deliberately omits `author_avatar_urls` (four URLs per comment, never
	 * read by an agent), `author_url`, `author_user_agent` and the HAL link set.
	 * `content` is kept: unlike a post body a comment body is short, and it is
	 * the thing a caller triaging spam actually has to read.
	 *
	 * @var string[]
	 */
	const DEFAULT_FIELDS = array( 'id', 'post', 'parent', 'author_name', 'date', 'status', 'type', 'link', 'content' );

	/**
	 * List comments under the projection rules.
	 *
	 * Resolves the effective `_fields` (the caller's, or the lean comment
	 * default when they gave none) before dispatch so the endpoint never
	 * assembles fields nobody asked for, then shapes the items on the collection
	 * envelope. An oversized page is trimmed to what fits, with truncation
	 * metadata so the omitted tail is not mistaken for the end of the results.
	 *
	 * @since 0.9.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array{items: array, total: int, total_pages: int, truncated?: bool, requested?: int, returned?: int, next_offset?: int}|\WP_Error
	 */
	public function list_comments( $input ) {
		$input  = (array) $input;
		$fields = $this->effective_fields( $input );

		$resolved_params = array();
		$result          = $this->execute_collection_request( self::ENDPOINT, $this->list_params( $input, $fields ), $resolved_params );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// The core comments controller uses page-based pagination for an empty offset.
		// Posts honor an explicit zero, so keep this normalization specific to comments.
		if ( empty( $resolved_params['offset'] ) ) {
			unset( $resolved_params['offset'] );
		}

		return ( new PostListProjection() )->apply_to_collection( $result, $fields, $resolved_params );
	}

	/**
	 * The `_fields` projection to send for this listing.
	 *
	 * An explicit `_fields` from the caller always wins; the lean comment
	 * default only fills in when none was given.
	 *
	 * @param array<string, mixed> $input Raw ability input.
	 * @return string Comma-separated field list, never empty.
	 */
	private function effective_fields( array $input ): string {
		$requested = $input[ PostListProjection::REQUEST_KEY ] ?? '';
		$requested = is_string( $requested ) ? trim( $requested ) : '';

		return '' === $requested ? implode( ',', self::DEFAULT_FIELDS ) : $requested;
	}

	/**
	 * Collection parameters to send to `/wp/v2/comments`.
	 *
	 * @param array<string, mixed> $input  Raw ability input.
	 * @param string               $fields Resolved `_fields` projection.
	 * @return array<string, mixed>
	 */
	private function list_params( array $input, string $fields ): array {
		$params = array( PostListProjection::REQUEST_KEY => $fields );

		foreach ( self::LIST_QUERY_KEYS as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			if ( '' === $input[ $key ] && 'type' !== $key ) {
				continue;
			}
			$params[ $key ] = $input[ $key ];
		}

		return $params;
	}
}
