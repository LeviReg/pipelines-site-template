<?php
/**
 * Validated search scope and signed continuation state.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Input boundary for content search.
 *
 * @since 0.21.0
 */
final class ContentSearchInput {
	/**
	 * Signed cursor format version.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const CURSOR_VERSION = 4;

	/**
	 * Maximum encoded cursor size.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_CURSOR_BYTES = 96000;

	/**
	 * Validate the literal query, filters and continuation token.
	 *
	 * @since 0.21.0
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|\WP_Error Validated search scope.
	 */
	public function parse( $input ) {
		if ( ! is_array( $input ) ) {
			return new \WP_Error( 'content_search_invalid_input', __( 'Expected a search input object.', 'power' ) );
		}
		$query = $this->literal_query( $input );
		if ( is_wp_error( $query ) ) {
			return $query;
		}

		$types = array();
		foreach ( PostTypes::rest_public() as $type ) {
			if ( current_user_can( $type->cap->edit_posts ) ) {
				$types[] = $type->name;
			}
		}
		if ( array() === $types ) {
			return new \WP_Error( 'content_search_no_post_types', __( 'No editable public REST post types are available.', 'power' ) );
		}
		$post_types = $this->subset( $input, 'post_types', $types, 'content_search_unknown_post_type' );
		if ( is_wp_error( $post_types ) ) {
			return $post_types;
		}
		$statuses = $this->subset( $input, 'statuses', ContentSearchQuery::STATUSES, 'content_search_unknown_status' );
		if ( is_wp_error( $statuses ) ) {
			return $statuses;
		}
		$fields = $this->subset( $input, 'fields', ContentSearchQuery::FIELDS, 'content_search_unknown_field' );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$limit = $input['limit'] ?? ContentSearchQuery::DEFAULT_LIMIT;
		if ( ! is_int( $limit ) || $limit < 1 || $limit > ContentSearchQuery::MAX_LIMIT ) {
			return new \WP_Error( 'content_search_invalid_limit', __( 'limit must be an integer from 1 to 200.', 'power' ) );
		}
		$case_sensitive = $this->case_mode( $input );
		if ( is_wp_error( $case_sensitive ) ) {
			return $case_sensitive;
		}
		$scope  = compact( 'query', 'post_types', 'statuses', 'fields', 'limit', 'case_sensitive' );
		$cursor = $this->read_cursor( $input['cursor'] ?? null, $scope );
		if ( is_wp_error( $cursor ) ) {
			return $cursor;
		}
		$scope['cursor'] = $cursor;
		return $scope;
	}

	/**
	 * Validate the query while preserving meaningful whitespace and markup.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return string|\WP_Error UTF-8 literal query or invalid-input error.
	 */
	private function literal_query( array $input ) {
		$query = $input['query'] ?? null;
		if ( ! is_string( $query ) || '' === trim( $query ) ) {
			return new \WP_Error( 'content_search_query_empty', __( 'Pass a nonempty literal query.', 'power' ) );
		}
		if ( ! mb_check_encoding( $query, 'UTF-8' ) ) {
			return new \WP_Error( 'content_search_invalid_query', __( 'query must be valid UTF-8.', 'power' ) );
		}
		if ( mb_strlen( $query, 'UTF-8' ) > ContentSearchQuery::MAX_QUERY_LENGTH ) {
			return new \WP_Error( 'content_search_query_too_long', __( 'query exceeds 200 characters.', 'power' ) );
		}
		return $query;
	}

	/**
	 * Validate the optional matching mode without coercing non-boolean input.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return bool|\WP_Error Case-sensitive mode or invalid-input error.
	 */
	private function case_mode( array $input ) {
		$value = array_key_exists( 'case_sensitive', $input ) ? $input['case_sensitive'] : false;
		if ( ! is_bool( $value ) ) {
			return new \WP_Error( 'content_search_invalid_case_sensitive', __( 'case_sensitive must be a boolean.', 'power' ) );
		}
		return $value;
	}

	/**
	 * Validate a requested subset without broadening the caller's scope.
	 *
	 * @param array<string, mixed> $input Input.
	 * @param string               $key Array name.
	 * @param string[]             $allowed Allowed choices.
	 * @param string               $error Error code.
	 * @return string[]|\WP_Error Validated choices.
	 */
	private function subset( array $input, string $key, array $allowed, string $error ) {
		if ( ! array_key_exists( $key, $input ) ) {
			return $allowed;
		}
		if ( ! is_array( $input[ $key ] ) || array() === $input[ $key ] || array_values( $input[ $key ] ) !== $input[ $key ] ) {
			return new \WP_Error( $error, __( 'Expected a nonempty array of allowed values.', 'power' ) );
		}
		foreach ( $input[ $key ] as $value ) {
			if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) {
				return new \WP_Error( $error, __( 'Requested search scope is not available.', 'power' ) );
			}
		}
		return array_values( array_intersect( $allowed, $input[ $key ] ) );
	}

	/**
	 * Verify version, signature, scope and progress shape.
	 *
	 * @param mixed                $token Encoded cursor or null.
	 * @param array<string, mixed> $scope Current request.
	 * @return array{high: int, post: int, stage: int, offset: int, meta: int, leaf: int, structure: array|null}|null|\WP_Error Verified progress.
	 */
	private function read_cursor( $token, array $scope ) {
		if ( null === $token ) {
			return null;
		}
		if ( ! is_string( $token ) || strlen( $token ) > self::MAX_CURSOR_BYTES ) {
			return $this->invalid_cursor();
		}
		$decoded = $this->decode_cursor( $token );
		if ( is_wp_error( $decoded ) ) {
			return $decoded;
		}
		$binary = $decoded['binary'];
		if ( ! hash_equals( hash_hmac( 'sha256', $binary, wp_salt( 'auth' ), true ), $decoded['signature'] ) ) {
			return $this->invalid_cursor();
		}
		$data = json_decode( $binary, true );
		if ( ! is_array( $data ) || ( $data['v'] ?? null ) !== self::CURSOR_VERSION || ( $data['scope'] ?? null ) !== $this->fingerprint( $scope ) ) {
			return $this->invalid_cursor();
		}
		$progress = $data['position'] ?? null;
		if ( ! $this->valid_position( $progress ) ) {
			return $this->invalid_cursor();
		}
		return $progress;
	}

	/**
	 * Decode canonical base64url cursors.
	 *
	 * @param string $token Bounded continuation token.
	 * @return array{binary: string, signature: string}|\WP_Error Decoded bytes or invalid encoding.
	 */
	private function decode_cursor( string $token ) {
		if ( ! preg_match( '/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]{43})$/D', $token, $parts ) ) {
			return $this->invalid_cursor();
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode authenticated cursor transport, not executable code.
		$binary = base64_decode( strtr( $parts[1], '-_', '+/' ), true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode the complete HMAC signature for constant-time verification.
		$signature = base64_decode( strtr( $parts[2], '-_', '+/' ), true );
		if ( false === $binary || false === $signature ) {
			return $this->invalid_cursor();
		}
		if ( $token !== $this->base64url_encode( $binary ) . '.' . $this->base64url_encode( $signature ) ) {
			return $this->invalid_cursor();
		}
		return array(
			'binary'    => $binary,
			'signature' => $signature,
		);
	}

	/**
	 * Encode bytes using unpadded URL-safe base64.
	 *
	 * @param string $binary Raw cursor or signature bytes.
	 * @return string Canonical base64url.
	 */
	private function base64url_encode( string $binary ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Compact authenticated cursor transport encoding.
		return rtrim( strtr( base64_encode( $binary ), '+/', '-_' ), '=' );
	}

	/**
	 * Validate the integer progress, stage and optional parser state.
	 *
	 * @param mixed $progress Cursor position.
	 * @return bool Whether this position can be resumed.
	 */
	private function valid_position( $progress ): bool {
		if ( ! is_array( $progress ) || array_keys( $progress ) !== array( 'high', 'post', 'stage', 'offset', 'meta', 'leaf', 'structure', 'totals' ) ) {
			return false;
		}
		foreach ( array_slice( $progress, 0, 6 ) as $part ) {
			if ( ! is_int( $part ) || $part < 0 ) {
				return false;
			}
		}
		return $progress['post'] <= $progress['high'] && $progress['stage'] <= 3 &&
			$this->valid_totals( $progress['totals'], $progress['post'] ) &&
			( null === $progress['structure'] || $this->valid_structure( $progress['structure'] ) );
	}

	/**
	 * Validate constant-sized counting state without storing matched content.
	 *
	 * @param mixed $totals Decoded counts.
	 * @param int   $post Current post walk position.
	 * @return bool Whether the totals can be resumed.
	 */
	private function valid_totals( $totals, int $post ): bool {
		if ( ! is_array( $totals ) || array_keys( $totals ) !== array( 'matched_posts', 'matched_fields', 'occurrences', 'last_post', 'last_field' ) ) {
			return false;
		}
		foreach ( array_slice( $totals, 0, 4 ) as $count ) {
			if ( ! is_int( $count ) || $count < 0 ) {
				return false;
			}
		}
		if ( 0 === $totals['occurrences'] ) {
			return array(
				'matched_posts'  => 0,
				'matched_fields' => 0,
				'occurrences'    => 0,
				'last_post'      => 0,
				'last_field'     => null,
			) === $totals;
		}
		return $totals['matched_posts'] > 0 && $totals['matched_posts'] <= $totals['matched_fields'] &&
			$totals['matched_fields'] <= $totals['occurrences'] && $totals['matched_posts'] <= $totals['last_post'] &&
			$totals['last_post'] <= $post && is_string( $totals['last_field'] ) &&
			1 === preg_match( '/^[a-f0-9]{64}$/D', $totals['last_field'] );
	}

	/**
	 * Check that signed parser state is bounded and shaped as expected.
	 *
	 * @param mixed $state Decoded state.
	 * @return bool Whether the state can be resumed.
	 */
	private function valid_structure( $state ): bool {
		if ( ! is_array( $state ) || array_keys( $state ) !== array( 'at', 'started', 'done', 'stack', 'pending' ) ||
			! is_int( $state['at'] ) || $state['at'] < 0 || ! is_bool( $state['started'] ) || ! is_bool( $state['done'] ) ||
			! is_array( $state['stack'] ) || count( $state['stack'] ) > ContentSearchSerialized::MAX_DEPTH ) {
			return false;
		}
		foreach ( $state['stack'] as $frame ) {
			if ( ! is_array( $frame ) || ! is_string( $frame['path'] ?? null ) ||
				! is_int( $frame['count'] ?? null ) || ! is_int( $frame['index'] ?? null ) ||
				$frame['count'] < 0 || $frame['index'] < 0 || $frame['index'] > $frame['count'] ||
				! ( null === ( $frame['key'] ?? null ) || is_string( $frame['key'] ) ) ) {
				return false;
			}
		}
		return null === $state['pending'] || ( is_array( $state['pending'] ) && is_string( $state['pending']['path'] ?? null ) &&
			is_int( $state['pending']['start'] ?? null ) && is_int( $state['pending']['length'] ?? null ) &&
			is_int( $state['pending']['consumed'] ?? null ) && is_int( $state['pending']['after'] ?? null ) &&
			is_int( $state['pending']['characters'] ?? null ) && $state['pending']['characters'] >= 0 &&
			is_bool( $state['pending']['eligible'] ?? null ) );
	}

	/**
	 * Sign, but do not encrypt, progress including structural field paths.
	 * The payload has no literal query or string-leaf values.
	 *
	 * @since 0.21.0
	 *
	 * @param array{high: int, post: int, stage: int, offset: int, meta: int, leaf: int, structure: array|null} $position Next scan position.
	 * @param array<string, mixed>                                                                              $scope Request scope.
	 * @return string|\WP_Error Authenticated opaque token.
	 */
	public function cursor( array $position, array $scope ) {
		$binary = wp_json_encode(
			array(
				'v'        => self::CURSOR_VERSION,
				'scope'    => $this->fingerprint( $scope ),
				'position' => $position,
			)
		);
		$binary = (string) $binary;
		$token  = $this->base64url_encode( $binary ) . '.' . $this->base64url_encode( hash_hmac( 'sha256', $binary, wp_salt( 'auth' ), true ) );
		if ( strlen( $token ) > self::MAX_CURSOR_BYTES ) {
			return new \WP_Error( 'content_search_cursor_too_large', __( 'Search field nesting cannot fit a safe continuation cursor.', 'power' ) );
		}
		return $token;
	}

	/**
	 * Bind the cursor to the site, user and exact normalized request.
	 *
	 * @param array<string, mixed> $scope Request scope.
	 * @return string Site, caller and request binding.
	 */
	private function fingerprint( array $scope ): string {
		$data = array(
			get_current_blog_id(),
			get_current_user_id(),
			$scope['query'],
			$scope['post_types'],
			$scope['statuses'],
			$scope['fields'],
			$scope['limit'],
			$scope['case_sensitive'],
		);
		return hash( 'sha256', (string) wp_json_encode( $data ) );
	}

	/**
	 * Reject malformed or stale cursors explicitly.
	 *
	 * @return \WP_Error Invalid token.
	 */
	private function invalid_cursor(): \WP_Error {
		return new \WP_Error( 'content_search_invalid_cursor', __( 'Invalid or expired search cursor; restart the search.', 'power' ) );
	}
}
