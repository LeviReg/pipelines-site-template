<?php
/**
 * Response projection for Power post-type list abilities.
 *
 * An unprojected WordPress REST collection is far too large for an agent: the
 * default page of ten posts carries the rendered body, every ACF field and the
 * full HAL link set, which measured ~156KB (~40k tokens) on a real site. This
 * class supplies the lean default projection applied when the caller asks for
 * no particular fields, trims every item to the requested fields, and trims a
 * response that is still oversized so the caller receives what fits plus
 * continuation metadata instead of an empty error.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostListProjection
 */
class PostListProjection {

	/**
	 * The input key carrying the caller's projection.
	 *
	 * Matches the WordPress REST API's own `_fields` query parameter, which the
	 * REST proxy forwards verbatim to the endpoint.
	 */
	const REQUEST_KEY = '_fields';

	/**
	 * Fields returned per item when the caller passes no `_fields`.
	 *
	 * Deliberately omits `content` (the rendered body), `acf` (custom fields)
	 * and `_links` (the HAL link set) — between them they dominate the payload
	 * and an agent listing content almost never needs them.
	 *
	 * @var string[]
	 */
	const DEFAULT_FIELDS = array( 'id', 'title', 'status', 'date', 'slug', 'link', 'excerpt' );

	/**
	 * Ceiling, in bytes of encoded JSON, on a single listing response.
	 *
	 * Roughly 25k tokens. The lean default keeps a full page of 100 items well
	 * under this; the ceiling exists to catch a caller that opts into `content`
	 * or `acf` for a large page, and to tell that caller so instead of
	 * overflowing the context window it is trying to fill.
	 */
	const MAX_RESPONSE_BYTES = 100000;

	/**
	 * The `_fields` projection to send to the REST endpoint for this request.
	 *
	 * An explicit `_fields` from the caller always wins; the lean default only
	 * fills in when none was given. A non-string is treated as omitted.
	 *
	 * @param array<string, mixed> $input Raw ability input.
	 * @return string Comma-separated field list, never empty.
	 */
	public function effective_fields( array $input ): string {
		$requested = $input[ self::REQUEST_KEY ] ?? '';
		$requested = is_string( $requested ) ? trim( $requested ) : '';

		return '' === $requested ? implode( ',', self::DEFAULT_FIELDS ) : $requested;
	}

	/**
	 * Output-schema properties that describe a truncated listing.
	 *
	 * Present on the envelope only when a page was trimmed. Shared by every
	 * `list-*` ability that runs through this projection.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function truncation_output_properties(): array {
		return array(
			'truncated'   => array(
				'type'        => 'boolean',
				'description' => __( 'True when this page was shortened to stay under the byte limit. More matching items remain; continue with offset set to next_offset. Do not treat a short page as the end of the results while this is true.', 'power' ),
			),
			'requested'   => array(
				'type'        => 'integer',
				'description' => __( 'How many items the listing query produced for this page, before trimming.', 'power' ),
			),
			'returned'    => array(
				'type'        => 'integer',
				'description' => __( 'How many items are in this response after trimming.', 'power' ),
			),
			'next_offset' => array(
				'type'        => 'integer',
				'description' => __( 'Pass as offset on the next list call to resume after the items returned here. Do not increment page — that would skip the omitted items. Present only when truncated is true.', 'power' ),
			),
		);
	}

	/**
	 * Shape a decoded REST collection for return to the model.
	 *
	 * When the encoded page is over the ceiling, trailing items are dropped
	 * until the remainder fits, and `truncated` is set so a short page is not
	 * mistaken for the end of the results. A single item that itself exceeds
	 * the ceiling is still refused: that record cannot be served here.
	 *
	 * @param array<int|string, mixed> $items  Decoded collection from the REST proxy.
	 * @param string                   $fields The effective `_fields` projection.
	 * @return array{items: array<int|string, mixed>, requested: int, returned: int, truncated: bool}|\WP_Error
	 */
	public function shape( array $items, string $fields ) {
		$items     = $this->trim_to_fields( $items, $fields );
		$requested = count( $items );
		$bytes     = $this->encoded_bytes( $items );
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}

		if ( $bytes <= self::MAX_RESPONSE_BYTES ) {
			return array(
				'items'     => $items,
				'requested' => $requested,
				'returned'  => $requested,
				'truncated' => false,
			);
		}

		return $this->trim_to_fit( $items, $requested, $bytes );
	}

	/**
	 * Apply {@see shape()} to a collection envelope, attaching continuation
	 * metadata when the page was trimmed.
	 *
	 * @param array{items: array<int|string, mixed>, total: int, total_pages: int} $result Collection envelope from a list dispatch.
	 * @param string                                                               $fields The effective `_fields` projection.
	 * @param array<string, mixed>                                                 $input  Resolved REST parameters, used to compute `next_offset`.
	 * @return array{items: array<int|string, mixed>, total: int, total_pages: int, truncated?: bool, requested?: int, returned?: int, next_offset?: int}|\WP_Error
	 */
	public function apply_to_collection( array $result, string $fields, array $input ) {
		$shaped = $this->shape( $result['items'], $fields );
		if ( is_wp_error( $shaped ) ) {
			return $shaped;
		}

		$result['items'] = $shaped['items'];
		if ( $shaped['truncated'] ) {
			$next_offset = $this->next_offset( $input, $shaped['returned'] );
			if ( is_wp_error( $next_offset ) ) {
				return $next_offset;
			}

			$result['truncated']   = true;
			$result['requested']   = $shaped['requested'];
			$result['returned']    = $shaped['returned'];
			$result['next_offset'] = $next_offset;
		}

		return $result;
	}

	/**
	 * Absolute offset of the first item omitted by a truncated page.
	 *
	 * WordPress REST `offset` skips that many matching items and takes
	 * precedence over `page`. Continuing from here returns the omitted tail
	 * instead of jumping to the next page and losing it.
	 *
	 * @param array<string, mixed> $input    Resolved REST parameters, including filtered defaults.
	 * @param int                  $returned Number of items kept on this page.
	 * @return int|\WP_Error Non-negative offset, or an error when REST did not resolve pagination.
	 */
	public function next_offset( array $input, int $returned ) {
		$returned = max( 0, $returned );

		if ( array_key_exists( 'offset', $input ) && is_numeric( $input['offset'] ) ) {
			return max( 0, (int) $input['offset'] ) + $returned;
		}

		$page     = $this->positive_int( $input['page'] ?? 1, 1 );
		$per_page = $this->positive_int( $input['per_page'] ?? null, 0 );
		if ( $page > 1 && 0 === $per_page ) {
			// A short-circuiting REST filter may return before defaults are resolved.
			// Never guess a cursor from item counts or rounded pagination totals.
			return new \WP_Error(
				'list_pagination_unavailable',
				__( 'The REST endpoint did not resolve per_page, so a safe continuation offset could not be determined. Retry with an explicit per_page or offset.', 'power' ),
			);
		}

		return ( $page - 1 ) * $per_page + $returned;
	}

	/**
	 * Trim each item to the requested fields, as core does for a response served over HTTP.
	 *
	 * `rest_do_request()` skips core's `rest_filter_response_fields()`, so keys
	 * added by other plugins' `rest_prepare_{type}` filters and unnamed `meta`
	 * subkeys would otherwise reach the model and the size ceiling.
	 *
	 * @param array<int|string, mixed> $items  Decoded collection.
	 * @param string                   $fields The effective `_fields` projection.
	 * @return array<int|string, mixed> The collection with each item reduced to `$fields`.
	 */
	private function trim_to_fields( array $items, string $fields ): array {
		$request = new \WP_REST_Request( 'GET' );
		$request->set_param( self::REQUEST_KEY, $fields );
		$server = rest_get_server();

		// One call per page so core parses `_fields` once. Int-keyed items are
		// skipped: core reads them as a collection and throws on scalars.
		$trimmable = array();
		foreach ( $items as $index => $item ) {
			if ( is_array( $item ) && ! wp_is_numeric_array( $item ) ) {
				$trimmable[ $index ] = $item;
			}
		}
		if ( array() === $trimmable ) {
			return $items;
		}

		$trimmed = rest_filter_response_fields( new \WP_REST_Response( array_values( $trimmable ) ), $server, $request )->get_data();
		foreach ( array_keys( $trimmable ) as $position => $index ) {
			$items[ $index ] = $trimmed[ $position ];
		}

		return $items;
	}

	/**
	 * Drop trailing items until the encoded listing fits under the ceiling.
	 *
	 * @param array<int|string, mixed> $items     Trimmed collection.
	 * @param int                      $requested Original item count.
	 * @param int                      $bytes     Encoded size of the full collection.
	 * @return array{items: array<int|string, mixed>, requested: int, returned: int, truncated: bool}|\WP_Error
	 */
	private function trim_to_fit( array $items, int $requested, int $bytes ) {
		$fit = $this->largest_fitting_prefix( $items, $requested, $bytes );
		if ( is_wp_error( $fit ) ) {
			return $fit;
		}

		return array(
			'items'     => array_slice( $items, 0, $fit ),
			'requested' => $requested,
			'returned'  => $fit,
			'truncated' => true,
		);
	}

	/**
	 * Largest prefix length whose encoding is at most {@see MAX_RESPONSE_BYTES}.
	 *
	 * @param array<int|string, mixed> $items     Trimmed collection.
	 * @param int                      $requested Original item count.
	 * @param int                      $bytes     Encoded size of the full collection.
	 * @return int|\WP_Error Prefix length, or WP_Error when even one item exceeds the ceiling.
	 */
	private function largest_fitting_prefix( array $items, int $requested, int $bytes ) {
		$first_bytes = $this->encoded_bytes( array_slice( $items, 0, 1 ) );
		if ( is_wp_error( $first_bytes ) ) {
			return $first_bytes;
		}
		if ( $first_bytes > self::MAX_RESPONSE_BYTES ) {
			return $this->too_large_error( $requested, $bytes );
		}

		$lo   = 1;
		$hi   = $requested - 1;
		$best = 1;
		while ( $lo <= $hi ) {
			$mid       = intdiv( $lo + $hi, 2 );
			$mid_bytes = $this->encoded_bytes( array_slice( $items, 0, $mid ) );
			if ( is_wp_error( $mid_bytes ) ) {
				return $mid_bytes;
			}
			if ( $mid_bytes <= self::MAX_RESPONSE_BYTES ) {
				$best = $mid;
				$lo   = $mid + 1;
			} else {
				$hi = $mid - 1;
			}
		}

		return $best;
	}

	/**
	 * Encoded size of a collection, or the encode-failed error.
	 *
	 * @param array<int|string, mixed> $items Collection to encode.
	 * @return int|\WP_Error Byte length, or WP_Error when JSON encoding fails.
	 */
	private function encoded_bytes( array $items ) {
		$encoded = wp_json_encode( $items );
		if ( ! is_string( $encoded ) ) {
			return $this->encode_failed_error( count( $items ) );
		}

		return strlen( $encoded );
	}

	/**
	 * A positive integer from ability input, or $fallback when the value is missing or invalid.
	 *
	 * @param mixed $value    Raw input value.
	 * @param int   $fallback Used when $value is not a positive number.
	 * @return int
	 */
	private function positive_int( $value, int $fallback ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}

		$parsed = (int) $value;

		return $parsed > 0 ? $parsed : $fallback;
	}

	/**
	 * The encode-failed error, written so the model can recover from it.
	 *
	 * The listing is not returned: handing back a PHP array that JSON cannot
	 * represent would fail again when the Abilities API serialises the result,
	 * with no message the model can act on.
	 *
	 * @param int $count Number of items that could not be encoded.
	 * @return \WP_Error
	 */
	private function encode_failed_error( int $count ): \WP_Error {
		return new \WP_Error(
			'list_response_unencodable',
			__( 'The listing response could not be encoded as JSON, so no items were returned. Retry with a smaller per_page or a narrower _fields projection, or fetch one record with the matching get ability for that post type.', 'power' ),
			array(
				'items_requested' => $count,
			)
		);
	}

	/**
	 * The over-ceiling error for a page whose first item itself exceeds the limit.
	 *
	 * A multi-item page that is over the ceiling is trimmed instead. This error
	 * is only for the case where even a one-item prefix cannot be served.
	 *
	 * @param int $count Number of items in the oversized response.
	 * @param int $bytes Encoded size of the oversized response.
	 * @return \WP_Error
	 */
	private function too_large_error( int $count, int $bytes ): \WP_Error {
		return new \WP_Error(
			'list_response_too_large',
			sprintf(
				/* translators: 1: number of items requested, 2: encoded response size in bytes, 3: maximum response size in bytes */
				__( 'The %1$d items requested encode to %2$d bytes, over the %3$d byte limit for one listing response, so no items were returned. Fetch full records (content, acf) with the matching get ability for that post type, one item at a time, or retry with a smaller per_page or a narrower _fields projection that omits content and acf.', 'power' ),
				$count,
				$bytes,
				self::MAX_RESPONSE_BYTES
			),
			array(
				'items_requested'    => $count,
				'response_bytes'     => $bytes,
				'max_response_bytes' => self::MAX_RESPONSE_BYTES,
			)
		);
	}
}
