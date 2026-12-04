<?php
/**
 * Bounded, resumable traversal of PHP-serialized array string leaves.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Parse framing without unserializing or loading the complete metadata row.
 *
 * @since 0.21.0
 */
final class ContentSearchSerialized {
	/**
	 * Maximum bytes per serialized string slice.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const CHUNK_BYTES = 8192;

	/**
	 * Maximum bytes read for a serialized token header.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const HEADER_BYTES = 512;

	/**
	 * Maximum bytes in a structural array key.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_KEY_BYTES = 32768;

	/**
	 * Maximum serialized array nesting depth.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_DEPTH = 64;

	/**
	 * Start at the first byte of a serialized value.
	 *
	 * @since 0.21.0
	 *
	 * @return array<string, mixed> Initial parser progress, without stored values.
	 */
	public function start(): array {
		return array(
			'at'      => 0,
			'started' => false,
			'done'    => false,
			'stack'   => array(),
			'pending' => null,
		);
	}

	/**
	 * Consume at most one serialized token or one bounded string fragment.
	 *
	 * @since 0.21.0
	 *
	 * @param ContentSearchQuery   $query Database reader.
	 * @param int                  $meta_id Backing metadata row ID.
	 * @param array                $field Logical path and schema.
	 * @param string               $needle Literal UTF-8 query.
	 * @param array<string, mixed> $state Signed parser progress.
	 * @param bool                 $case_sensitive Whether letter case must match.
	 * @return array{path: string, snippet: string, match_offset: int}|null|\WP_Error Next occurrence, if any.
	 */
	public function step( ContentSearchQuery $query, int $meta_id, array $field, string $needle, array &$state, bool $case_sensitive = false ) {
		if ( null !== $state['pending'] ) {
			if ( ! $this->string_allowed( $field, $state['pending']['path'] ) ) {
				$this->finish_string( $state );
				return null;
			}
			return $this->scan_string( $query, $meta_id, $needle, $state, $case_sensitive );
		}
		if ( ! $state['started'] ) {
			$state['started'] = true;
			return $this->value( $query, $meta_id, $field, $field['path'], $state );
		}
		if ( array() === $state['stack'] ) {
			$state['done'] = true;
			return null;
		}
		$last = count( $state['stack'] ) - 1;
		if ( $state['stack'][ $last ]['index'] === $state['stack'][ $last ]['count'] ) {
			return $this->close_array( $query, $meta_id, $state );
		}
		if ( null === $state['stack'][ $last ]['key'] ) {
			return $this->read_key( $query, $meta_id, $state );
		}
		$path = $state['stack'][ $last ]['path'] . '/' . ContentSearchFields::escape( (string) $state['stack'][ $last ]['key'] );
		return $this->value( $query, $meta_id, $field, $path, $state );
	}

	/**
	 * Parse one array key without searching its text.
	 *
	 * @param ContentSearchQuery   $query Database reader.
	 * @param int                  $meta_id Metadata row.
	 * @param array<string, mixed> $state Parser progress.
	 * @return null|\WP_Error No match can occur in a key.
	 */
	private function read_key( ContentSearchQuery $query, int $meta_id, array &$state ) {
		$header = $query->meta_bytes( $meta_id, $state['at'], self::HEADER_BYTES );
		if ( is_wp_error( $header ) ) {
			return $header;
		}
		if ( preg_match( '/^i:(-?\d+);/', $header, $match ) ) {
			$key          = (string) (int) $match[1];
			$state['at'] += strlen( $match[0] );
		} elseif ( preg_match( '/^s:(\d+):"/', $header, $match ) ) {
			$key = $this->string_key( $query, $meta_id, $state, $match );
			if ( is_wp_error( $key ) ) {
				return $key;
			}
		} else {
			return $this->decode_error();
		}
		$last                           = count( $state['stack'] ) - 1;
		$state['stack'][ $last ]['key'] = $key;
		return null;
	}

	/**
	 * Read one bounded serialized array key and its closing delimiter.
	 *
	 * @param ContentSearchQuery   $query Database reader.
	 * @param int                  $meta_id Metadata row.
	 * @param array<string, mixed> $state Parser position.
	 * @param string[]             $header_match Matched string header.
	 * @return string|\WP_Error Decoded key without unserializing.
	 */
	private function string_key( ContentSearchQuery $query, int $meta_id, array &$state, array $header_match ) {
		$length = (int) $header_match[1];
		if ( $length > self::MAX_KEY_BYTES ) {
			return $this->decode_error();
		}
		$start = $state['at'] + strlen( $header_match[0] );
		$key   = '';
		for ( $offset = 0; $offset < $length; $offset += self::CHUNK_BYTES ) {
			$piece = $query->meta_bytes( $meta_id, $start + $offset, min( self::CHUNK_BYTES, $length - $offset ) );
			if ( is_wp_error( $piece ) ) {
				return $piece;
			}
			$key .= $piece;
		}
		if ( strlen( $key ) !== $length ) {
			return $this->decode_error();
		}
		$state['at'] = $start + $length;
		$end         = $query->meta_bytes( $meta_id, $state['at'], 2 );
		if ( is_wp_error( $end ) ) {
			return $end;
		}
		if ( '";' !== $end || ! mb_check_encoding( $key, 'UTF-8' ) ) {
			return $this->decode_error();
		}
		$state['at'] += 2;
		return $key;
	}

	/**
	 * Parse a value header and descend into arrays, or scan a string leaf.
	 *
	 * @param ContentSearchQuery   $query Database reader.
	 * @param int                  $meta_id Metadata row.
	 * @param array                $field Logical path and schema.
	 * @param string               $path Current JSON pointer.
	 * @param array<string, mixed> $state Parser progress.
	 * @return null|\WP_Error A header itself is never a match.
	 */
	private function value( ContentSearchQuery $query, int $meta_id, array $field, string $path, array &$state ) {
		$header = $query->meta_bytes( $meta_id, $state['at'], self::HEADER_BYTES );
		if ( is_wp_error( $header ) ) {
			return $header;
		}
		if ( preg_match( '/^a:(\d+):\{/', $header, $match ) ) {
			if ( count( $state['stack'] ) >= self::MAX_DEPTH ) {
				return $this->decode_error();
			}
			$state['at']     += strlen( $match[0] );
			$state['stack'][] = array(
				'path'  => $path,
				'count' => (int) $match[1],
				'index' => 0,
				'key'   => null,
			);
			return null;
		}
		if ( preg_match( '/^s:(\d+):"/', $header, $match ) ) {
			$start  = $state['at'] + strlen( $match[0] );
			$length = (int) $match[1];
			if ( $length > PHP_INT_MAX - $start - 2 ) {
				return $this->decode_error();
			}
			$end = $query->meta_bytes( $meta_id, $start + $length, 2 );
			if ( is_wp_error( $end ) ) {
				return $end;
			}
			if ( '";' !== $end ) {
				return $this->decode_error();
			}
			$state['pending'] = array(
				'path'       => $path,
				'start'      => $start,
				'length'     => $length,
				'consumed'   => 0,
				'characters' => 0,
				'after'      => $start + $length + 2,
				'eligible'   => $this->string_allowed( $field, $path ),
			);
			if ( ! $state['pending']['eligible'] ) {
				$this->finish_string( $state );
			}
			return null;
		}
		if ( preg_match( '/^(?:N;|[ibd]:[^;]{1,64};)/', $header, $match ) ) {
			$state['at'] += strlen( $match[0] );
			$this->finish_parent( $state );
			return null;
		}
		return $this->decode_error();
	}

	/**
	 * Match one bounded byte fragment of a logical string.
	 *
	 * @param ContentSearchQuery   $query Database reader.
	 * @param int                  $meta_id Metadata row.
	 * @param string               $needle Literal query.
	 * @param array<string, mixed> $state Parser progress.
	 * @param bool                 $case_sensitive Whether letter case must match.
	 * @return array{path: string, snippet: string, match_offset: int}|null|\WP_Error Match.
	 */
	private function scan_string( ContentSearchQuery $query, int $meta_id, string $needle, array &$state, bool $case_sensitive ) {
		$pending   = $state['pending'];
		$remaining = $pending['length'] - $pending['consumed'];
		$bytes     = $query->meta_bytes( $meta_id, $pending['start'] + $pending['consumed'], min( self::CHUNK_BYTES, $remaining ) );
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}
		if ( strlen( $bytes ) !== min( self::CHUNK_BYTES, $remaining ) ) {
			return $this->decode_error();
		}
		$text = $this->valid_fragment( $bytes );
		if ( null === $text || ( $remaining <= self::CHUNK_BYTES && strlen( $text ) !== strlen( $bytes ) ) ) {
			return $this->decode_error();
		}
		$match = $query->occurrence( $text, $needle, $case_sensitive );
		if ( null !== $match ) {
			$this->consume_text( $state, $text, $match['match_offset'] + 1 );
			return array(
				'path'         => $pending['path'],
				'snippet'      => $match['snippet'],
				'match_offset' => $pending['characters'] + $match['match_offset'],
			);
		}
		if ( $remaining <= self::CHUNK_BYTES ) {
			$this->finish_string( $state );
			return null;
		}
		$this->consume_text( $state, $text, mb_strlen( $text, 'UTF-8' ) - mb_strlen( $needle, 'UTF-8' ) + 1 );
		return null;
	}

	/**
	 * Advance on a complete UTF-8 boundary without storing any source text.
	 *
	 * @param array<string, mixed> $state Parser progress.
	 * @param string               $text Valid UTF-8 fragment.
	 * @param int                  $characters Number of characters consumed.
	 * @return void
	 */
	private function consume_text( array &$state, string $text, int $characters ): void {
		$state['pending']['consumed']   += strlen( mb_substr( $text, 0, $characters, 'UTF-8' ) );
		$state['pending']['characters'] += $characters;
	}

	/**
	 * Remove only an incomplete trailing UTF-8 code point from an aligned fragment.
	 *
	 * @param string $bytes Potentially split UTF-8 fragment.
	 * @return string|null Valid bounded text or malformed input.
	 */
	private function valid_fragment( string $bytes ): ?string {
		for ( $trim = 0; $trim < 4; ++$trim ) {
			$text = substr( $bytes, 0, strlen( $bytes ) - $trim );
			if ( mb_check_encoding( $text, 'UTF-8' ) ) {
				return $text;
			}
		}
		return null;
	}

	/**
	 * Resolve this path against the current REST schema.
	 *
	 * @param array  $field Registered field and root schema.
	 * @param string $path Current JSON pointer.
	 * @return bool Whether the field resolves to a writable REST string leaf.
	 */
	private function string_allowed( array $field, string $path ): bool {
		if ( 0 !== strpos( $path . '/', $field['path'] . '/' ) ) {
			return false;
		}
		$schema = $field['schema'];
		$rest   = substr( $path, strlen( $field['path'] ) );
		foreach ( '' === $rest ? array() : explode( '/', substr( $rest, 1 ) ) as $part ) {
			$part = str_replace( array( '~1', '~0' ), array( '/', '~' ), $part );
			$type = $schema['type'] ?? '';
			if ( 'array' === $type || ( is_array( $type ) && in_array( 'array', $type, true ) ) ) {
				$schema = $schema['items'] ?? array();
			} else {
				if ( '' !== $type && ! in_array( 'object', (array) $type, true ) ) {
					return false;
				}
				$schema = $this->schema_property( $schema, $part );
			}
			if ( ! is_array( $schema ) || ! ( new ContentSearchFields() )->editable( $schema ) ) {
				return false;
			}
		}
		return ( new ContentSearchFields() )->string_leaf( $schema );
	}

	/**
	 * Resolve a writable object property or permitted additional property.
	 *
	 * @param array  $schema Parent schema.
	 * @param string $part Property name.
	 * @return array|null Child schema, or null if not exposed.
	 */
	private function schema_property( array $schema, string $part ): ?array {
		$property = $schema['properties'][ $part ] ?? rest_find_matching_pattern_property_schema( $part, $schema );
		if ( null === $property ) {
			$property = $schema['additionalProperties'] ?? ( isset( $schema['properties'] ) ? false : array() );
		}
		if ( true === $property ) {
			return array();
		}
		return is_array( $property ) ? $property : null;
	}

	/**
	 * Verify and consume one array closing delimiter.
	 *
	 * @param ContentSearchQuery   $query Database reader.
	 * @param int                  $meta_id Metadata row.
	 * @param array<string, mixed> $state Parser progress.
	 * @return null|\WP_Error Array closing delimiter.
	 */
	private function close_array( ContentSearchQuery $query, int $meta_id, array &$state ) {
		$end = $query->meta_bytes( $meta_id, $state['at'], 1 );
		if ( is_wp_error( $end ) ) {
			return $end;
		}
		if ( '}' !== $end ) {
			return $this->decode_error();
		}
		++$state['at'];
		array_pop( $state['stack'] );
		$this->finish_parent( $state );
		return null;
	}

	/**
	 * Advance past a string leaf without storing its source.
	 *
	 * @param array<string, mixed> $state Parser progress.
	 * @return void Resume at the next serialized token.
	 */
	private function finish_string( array &$state ): void {
		$state['at']      = $state['pending']['after'];
		$state['pending'] = null;
		$this->finish_parent( $state );
	}

	/**
	 * Finish one array value or the root value.
	 *
	 * @param array<string, mixed> $state Parser progress.
	 * @return void Complete one array entry or the root.
	 */
	private function finish_parent( array &$state ): void {
		$last = count( $state['stack'] ) - 1;
		if ( $last < 0 ) {
			$state['done'] = true;
			return;
		}
		++$state['stack'][ $last ]['index'];
		$state['stack'][ $last ]['key'] = null;
	}

	/**
	 * Fail on malformed or unsupported serialization.
	 *
	 * @return \WP_Error Explicit malformed or unsupported serialized value.
	 */
	private function decode_error(): \WP_Error {
		return new \WP_Error( 'content_search_decode_failed', __( 'A registered metadata value cannot be safely decoded.', 'power' ) );
	}
}
