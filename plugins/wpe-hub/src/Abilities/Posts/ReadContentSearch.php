<?php
/**
 * Exhaustive literal search of authorized editable post fields.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;

/**
 * Search a bounded slice of the site on each invocation.
 *
 * @since 0.21.0
 */
final class ReadContentSearch extends AbstractAbility {
	/**
	 * Registered content-search ability identifier.
	 *
	 * @since 0.21.0
	 * @var string
	 */
	const ABILITY_ID = 'wp-engine-ai/search-content';

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.21.0
	 */
	public function is_enabled(): bool {
		return Enable::content_search();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.21.0
	 */
	public function category(): string {
		return 'wordpress-content';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.21.0
	 */
	public function audience(): Audience {
		return Audience::site();
	}

	/**
	 * Register this independent readonly ability.
	 *
	 * @since 0.21.0
	 *
	 * @return void Register the independent readonly ability.
	 */
	public function register(): void {
		$this->register_power_ability(
			'search-content',
			array(
				'label'               => __( 'Find every occurrence of a word or phrase (exact text search)', 'power' ),
				'description'         => __( 'Find every occurrence of a literal string in editable post content, excerpts and REST-visible meta/ACF string leaves. Matching ignores letter case by default; set case_sensitive to true for exact case. Each result includes a zero-based Unicode character match_offset within its field and a preview. Each call scans up to 200 posts with bounded work and returns up to limit occurrences (default 100, maximum 200). Continue with next_cursor until complete is true; short or empty pages may continue. Only the final page has cumulative totals for the whole search: matched_posts, matched_fields and occurrences. Use those totals verbatim in summaries; never recount a generated table or present a subset as the full result. Snippets preserve stored text and are not replacement source. Re-read the post before updating it. Use the knowledge base for topical search.', 'power' ),
				'category'            => $this->category(),
				'input_schema'        => $this->input_schema(),
				'output_schema'       => $this->output_schema(),
				'execute_callback'    => array( $this, 'search' ),
				'permission_callback' => array( $this, 'can_search' ),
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
	 * Require a supported editable post type.
	 *
	 * @since 0.21.0
	 *
	 * @return bool Whether any public REST post type is editable.
	 */
	public function can_search(): bool {
		return PostTypes::can_edit_any();
	}

	/**
	 * Scan one bounded page and enforce the full encoded envelope cap.
	 *
	 * @since 0.21.0
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|\WP_Error Search envelope.
	 */
	public function search( $input ) {
		$validation = new ContentSearchInput();
		$scope      = $validation->parse( $input );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}
		$query    = new ContentSearchQuery();
		$position = $query->initial_position( $scope['cursor'] );
		if ( is_wp_error( $position ) ) {
			return $position;
		}
		$matches = array();
		$fields  = new ContentSearchFields();
		$posts   = 3 === $position['stage'] ? 0 : 1;
		for ( $step = 0; $step < ContentSearchQuery::SCAN_STEPS && ( $posts < ContentSearchQuery::MAX_SCAN_POSTS || 3 !== $position['stage'] ); ++$step ) {
			$before = $position;
			$match  = $this->advance( $query, $fields, $scope, $position, $posts );
			if ( is_wp_error( $match ) ) {
				return $match;
			}
			if ( null === $match ) {
				$idle = $this->idle_page( $validation, $before, $position, $scope, $matches );
				if ( null !== $idle ) {
					return $idle;
				}
				continue;
			}
			$page = $this->add_match( $validation, $before, $position, $scope, $matches, $match );
			if ( null !== $page ) {
				return $page;
			}
		}
		return $this->continued( $validation, $position, $scope, $matches );
	}

	/**
	 * Include one occurrence only when its full page and cursor fit the response.
	 *
	 * @param ContentSearchInput               $validation Cursor signer.
	 * @param array                            $before Position before the match.
	 * @param array                            $position Position after the match.
	 * @param array<string, mixed>             $scope Request scope.
	 * @param array<int, array<string, mixed>> $matches Accumulated page matches.
	 * @param array<string, mixed>             $next_match Next match.
	 * @return array<string, mixed>|\WP_Error|null Complete page, failure or room to continue.
	 */
	private function add_match( ContentSearchInput $validation, array $before, array &$position, array $scope, array &$matches, array $next_match ) {
		$totals = ContentSearchQuery::count_match( $position['totals'], $next_match );
		if ( is_wp_error( $totals ) ) {
			return $totals;
		}
		$candidate_position           = $position;
		$candidate_position['totals'] = $totals;
		$candidate                    = array_merge( $matches, array( $next_match ) );
		$envelope                     = $this->continued( $validation, $candidate_position, $scope, $candidate );
		if ( is_wp_error( $envelope ) ) {
			return $envelope;
		}
		$encoded = wp_json_encode( $envelope );
		if ( false === $encoded ) {
			return new \WP_Error( 'content_search_encoding_failed', __( 'Could not encode the search response.', 'power' ) );
		}
		if ( strlen( $encoded ) > PostListProjection::MAX_RESPONSE_BYTES ) {
			if ( array() === $matches ) {
				return new \WP_Error( 'content_search_field_too_large', __( 'One field path cannot fit in the search response.', 'power' ) );
			}
			return $this->continued( $validation, $before, $scope, $matches );
		}
		$matches  = $candidate;
		$position = $candidate_position;
		return count( $matches ) >= $scope['limit'] ? $envelope : null;
	}

	/**
	 * Budget cursor growth even when no match was found in this work unit.
	 *
	 * @param ContentSearchInput               $validation Cursor signer.
	 * @param array                            $before Position before this work unit.
	 * @param array                            $position Current position.
	 * @param array<string, mixed>             $scope Request scope.
	 * @param array<int, array<string, mixed>> $matches Matches on this page.
	 * @return array<string, mixed>|\WP_Error|null Page if done or full, otherwise null.
	 */
	private function idle_page( ContentSearchInput $validation, array $before, array $position, array $scope, array $matches ) {
		if ( -1 === $position['stage'] ) {
			return $this->envelope( $matches, null, true, $position['totals'] );
		}
		$next = $this->continued( $validation, $position, $scope, $matches );
		if ( is_wp_error( $next ) ) {
			return $next;
		}
		$encoded = wp_json_encode( $next );
		if ( false === $encoded ) {
			return new \WP_Error( 'content_search_encoding_failed', __( 'Could not encode the search response.', 'power' ) );
		}
		if ( strlen( $encoded ) <= PostListProjection::MAX_RESPONSE_BYTES ) {
			return null;
		}
		if ( array() === $matches ) {
			return new \WP_Error( 'content_search_cursor_too_large', __( 'Search field nesting cannot fit within a response.', 'power' ) );
		}
		return $this->continued( $validation, $before, $scope, $matches );
	}

	/**
	 * Attach a bounded authenticated continuation to this page.
	 *
	 * @param ContentSearchInput               $validation Cursor signer.
	 * @param array                            $position Parser and post progress.
	 * @param array<string, mixed>             $scope Request scope.
	 * @param array<int, array<string, mixed>> $matches Matching occurrences.
	 * @return array<string, mixed>|\WP_Error Page or cursor failure.
	 */
	private function continued( ContentSearchInput $validation, array $position, array $scope, array $matches ) {
		$cursor = $validation->cursor( $position, $scope );
		return is_wp_error( $cursor ) ? $cursor : $this->envelope( $matches, $cursor, false, $position['totals'] );
	}

	/**
	 * Examine one work unit and recheck post permissions.
	 *
	 * @param ContentSearchQuery                                                                                $query Database reader.
	 * @param ContentSearchFields                                                                               $fields Visibility resolver.
	 * @param array<string, mixed>                                                                              $scope Validated scope.
	 * @param array{high: int, post: int, stage: int, offset: int, meta: int, leaf: int, structure: array|null} $position Mutable progress.
	 * @param int                                                                                               $posts Number of eligible posts visited in this request.
	 * @return array<string, mixed>|null|\WP_Error Next match.
	 */
	private function advance( ContentSearchQuery $query, ContentSearchFields $fields, array $scope, array &$position, int &$posts ) {
		$new_post = 3 === $position['stage'];
		if ( $new_post ) {
			$post = $query->next_post( $position['post'], $position['high'], $scope['post_types'], $scope['statuses'] );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			if ( null === $post ) {
				$position['stage'] = -1;
				return null;
			}
			if ( isset( $post['after'] ) ) {
				$position['post'] = (int) $post['after'];
				return null;
			}
			$position['post']      = (int) $post['id'];
			$position['stage']     = 0;
			$position['offset']    = 1;
			$position['meta']      = 0;
			$position['leaf']      = 0;
			$position['structure'] = null;
		}
		$id   = $position['post'];
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, $scope['post_types'], true ) ||
			! in_array( $post->post_status, $scope['statuses'], true ) ||
			! current_user_can( 'read_post', $id ) || ! current_user_can( 'edit_post', $id ) ) {
			$position['stage'] = 3;
			return null;
		}
		if ( $new_post ) {
			++$posts;
		}
		if ( $position['stage'] < 2 ) {
			return $this->core( $query, $scope, $position, (string) $post->post_type );
		}
		return $this->meta( $query, $fields, $scope, $position, (string) $post->post_type );
	}

	/**
	 * Scan a bounded core field fragment without losing boundary matches.
	 *
	 * @param ContentSearchQuery                                                                                $query Database reader.
	 * @param array<string, mixed>                                                                              $scope Search scope.
	 * @param array{high: int, post: int, stage: int, offset: int, meta: int, leaf: int, structure: array|null} $position Progress.
	 * @param string                                                                                            $type Post type.
	 * @return array<string, mixed>|null|\WP_Error Match.
	 */
	private function core( ContentSearchQuery $query, array $scope, array &$position, string $type ) {
		$stage = $position['stage'];
		$name  = 0 === $stage ? 'content' : 'excerpt';
		if ( ! in_array( $name, $scope['fields'], true ) || ! post_type_supports( $type, 'content' === $name ? 'editor' : $name ) ) {
			++$position['stage'];
			$position['offset'] = 1;
			return null;
		}
		$chunk = $query->core_chunk( $position['post'], $stage, $position['offset'] );
		if ( is_wp_error( $chunk ) ) {
			return $chunk;
		}
		$match = $query->occurrence( $chunk, $scope['query'], $scope['case_sensitive'] );
		if ( null !== $match ) {
			$offset             = $position['offset'] - 1 + $match['match_offset'];
			$position['offset'] = $offset + 2;
			return $this->match( $position['post'], $type, '/' . $name, $match['snippet'], $offset );
		}
		$length = mb_strlen( $chunk, 'UTF-8' );
		if ( $length < ContentSearchQuery::CHUNK_CHARS ) {
			++$position['stage'];
			$position['offset'] = 1;
		} else {
			$position['offset'] += ContentSearchQuery::CHUNK_CHARS - mb_strlen( $scope['query'], 'UTF-8' ) + 1;
		}
		return null;
	}

	/**
	 * Step through individual backing metadata rows by meta ID.
	 *
	 * @param ContentSearchQuery                                                                                $query Database reader.
	 * @param ContentSearchFields                                                                               $fields Visibility resolver.
	 * @param array<string, mixed>                                                                              $scope Search scope.
	 * @param array{high: int, post: int, stage: int, offset: int, meta: int, leaf: int, structure: array|null} $position Progress.
	 * @param string                                                                                            $type Post type.
	 * @return array<string, mixed>|null|\WP_Error Match.
	 */
	private function meta( ContentSearchQuery $query, ContentSearchFields $fields, array $scope, array &$position, string $type ) {
		if ( ! in_array( 'meta', $scope['fields'], true ) ) {
			$position['stage'] = 3;
			return null;
		}
		$row = $query->next_meta( $position['post'], max( 0, $position['meta'] - ( $position['offset'] > 0 ? 1 : 0 ) ) );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row ) {
			$position['stage'] = 3;
			return null;
		}
		$id  = (int) $row['meta_id'];
		$key = (string) $row['meta_key'];
		if ( $id !== $position['meta'] ) {
			$position['meta']      = $id;
			$position['offset']    = 1;
			$position['leaf']      = 0;
			$position['structure'] = null;
		}
		$acf       = $fields->acf( $position['post'] );
		$acf_field = $fields->acf_path( $key, $acf, $position['post'], $query );
		if ( is_wp_error( $acf_field ) ) {
			return $acf_field;
		}
		$definitions = $fields->meta( $position['post'], $type );
		$is_acf      = $query->is_acf_row( $position['post'], $key );
		if ( is_wp_error( $is_acf ) ) {
			return $is_acf;
		}
		if ( ( $is_acf && null === $acf_field ) || ( null === $acf_field && ! isset( $definitions[ $key ] ) ) ||
			! current_user_can( 'edit_post_meta', $position['post'], $key ) ) {
			$this->next_meta( $position );
			return null;
		}
		$definition = $definitions[ $key ] ?? array();
		$path       = $acf_field['path'] ?? '/meta/' . ContentSearchFields::escape( (string) $definition['name'] );
		$schema     = $acf_field['schema'] ?? ( $definition['schema'] ?? array() );
		return $this->meta_value(
			$query,
			$scope,
			$position,
			$row,
			array(
				'path'   => $path,
				'schema' => $schema,
				'type'   => $type,
			)
		);
	}

	/**
	 * Enumerate leaves within one registered metadata value.
	 *
	 * @param ContentSearchQuery                                                                                $query Database reader.
	 * @param array<string, mixed>                                                                              $scope Search scope.
	 * @param array{high: int, post: int, stage: int, offset: int, meta: int, leaf: int, structure: array|null} $position Progress.
	 * @param array<string, mixed>                                                                              $row Meta identity.
	 * @param array{path: string, schema: array, type: string}                                                  $field Logical field.
	 * @return array<string, mixed>|null|\WP_Error Match.
	 */
	private function meta_value( ContentSearchQuery $query, array $scope, array &$position, array $row, array $field ) {
		$meta_id = (int) $row['meta_id'];
		$size    = (int) $row['value_bytes'];
		if ( null !== $position['structure'] ) {
			return $this->large_structure( $query, $scope, $position, $field );
		}
		if ( $size > ContentSearchQuery::MAX_STRUCTURED_BYTES || $position['offset'] > 1 ) {
			return $this->large_meta( $query, $scope, $position, $row, $field );
		}
		$raw = $query->meta_chunk( $meta_id, 1, ContentSearchQuery::MAX_STRUCTURED_BYTES );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		if ( is_serialized( $raw ) ) {
			return $this->large_structure( $query, $scope, $position, $field );
		}
		$leaf = $query->leaf_at( $raw, $field['path'], $field['schema'], $position['leaf'] );
		if ( null === $leaf ) {
			$this->next_meta( $position );
			return null;
		}
		$match = $query->occurrence( $leaf['value'], $scope['query'], $scope['case_sensitive'] );
		if ( null === $match ) {
			$this->next_meta( $position );
			return null;
		}
		$position['offset'] = $match['match_offset'] + 2;
		if ( null === $query->occurrence( $leaf['value'], $scope['query'], $scope['case_sensitive'], $match['match_offset'] + 1 ) ) {
			$this->next_meta( $position );
		}
		$item            = $this->match( $position['post'], $field['type'], $leaf['path'], $match['snippet'], $match['match_offset'] );
		$item['meta_id'] = $meta_id;
		return $item;
	}

	/**
	 * Stream one fragment of a large plain-text metadata value.
	 *
	 * @param ContentSearchQuery                                                                                $query Database reader.
	 * @param array<string, mixed>                                                                              $scope Search scope.
	 * @param array{high: int, post: int, stage: int, offset: int, meta: int, leaf: int, structure: array|null} $position Progress.
	 * @param array<string, mixed>                                                                              $row Meta identity.
	 * @param array{path: string, schema: array, type: string}                                                  $field Logical field.
	 * @return array<string, mixed>|null|\WP_Error Match.
	 */
	private function large_meta( ContentSearchQuery $query, array $scope, array &$position, array $row, array $field ) {
		$meta_id = (int) $row['meta_id'];
		if ( 1 === $position['offset'] ) {
			$structured = $query->structured_meta( $meta_id, (int) $row['value_bytes'] );
			if ( is_wp_error( $structured ) ) {
				return $structured;
			}
			if ( $structured ) {
				return $this->large_structure( $query, $scope, $position, $field );
			}
		}
		if ( ! ( new ContentSearchFields() )->string_leaf( $field['schema'] ) ) {
			return new \WP_Error( 'content_search_value_too_large', __( 'A non-string metadata value exceeds the safe traversal budget.', 'power' ) );
		}
		$chunk = $query->meta_chunk( $meta_id, $position['offset'], ContentSearchQuery::CHUNK_CHARS );
		if ( is_wp_error( $chunk ) ) {
			return $chunk;
		}
		$match = $query->occurrence( $chunk, $scope['query'], $scope['case_sensitive'] );
		if ( null !== $match ) {
			$offset             = $position['offset'] - 1 + $match['match_offset'];
			$position['offset'] = $offset + 2;
			$item               = $this->match( $position['post'], $field['type'], $field['path'], $match['snippet'], $offset );
			$item['meta_id']    = $meta_id;
			return $item;
		}
		if ( mb_strlen( $chunk, 'UTF-8' ) < ContentSearchQuery::CHUNK_CHARS ) {
			$this->next_meta( $position );
		} else {
			$position['offset'] += ContentSearchQuery::CHUNK_CHARS - mb_strlen( $scope['query'], 'UTF-8' ) + 1;
		}
		return null;
	}

	/**
	 * Advance a streaming serializer parser by one bounded work unit.
	 *
	 * @param ContentSearchQuery                                                                                $query Database reader.
	 * @param array<string, mixed>                                                                              $scope Search scope.
	 * @param array{high: int, post: int, stage: int, offset: int, meta: int, leaf: int, structure: array|null} $position Scan progress.
	 * @param array                                                                                             $field Logical field and schema.
	 * @return array<string, mixed>|null|\WP_Error Next occurrence.
	 */
	private function large_structure( ContentSearchQuery $query, array $scope, array &$position, array $field ) {
		$parser = new ContentSearchSerialized();
		if ( null === $position['structure'] ) {
			$position['structure'] = $parser->start();
		}
		$match = $parser->step( $query, $position['meta'], $field, $scope['query'], $position['structure'], $scope['case_sensitive'] );
		if ( is_wp_error( $match ) ) {
			return $match;
		}
		if ( $position['structure']['done'] ) {
			$this->next_meta( $position );
		}
		if ( null === $match ) {
			return null;
		}
		$item            = $this->match( $position['post'], $field['type'], $match['path'], $match['snippet'], $match['match_offset'] );
		$item['meta_id'] = $position['meta'];
		return $item;
	}

	/**
	 * Advance past the consumed metadata row.
	 *
	 * @param array{high: int, post: int, stage: int, offset: int, meta: int, leaf: int, structure: array|null} $position Progress.
	 * @return void Next metadata row.
	 */
	private function next_meta( array &$position ): void {
		$position['offset']    = 0;
		$position['leaf']      = 0;
		$position['structure'] = null;
	}

	/**
	 * Build a logical match and leave replacement source untouched.
	 *
	 * @param int    $id Post ID.
	 * @param string $type Type.
	 * @param string $path JSON pointer.
	 * @param string $snippet Preview.
	 * @param int    $offset Zero-based Unicode character position within the field.
	 * @return array<string, mixed> Match.
	 */
	private function match( int $id, string $type, string $path, string $snippet, int $offset ): array {
		return array(
			'post_id'      => $id,
			'post_type'    => $type,
			'field_path'   => $path,
			'snippet'      => $snippet,
			'match_offset' => $offset,
		);
	}

	/**
	 * Build the complete, cursor-consistent response envelope.
	 *
	 * @param array<int, array<string, mixed>> $matches Matching occurrences.
	 * @param string|null                      $cursor Next token.
	 * @param bool                             $complete End reached.
	 * @param array                            $totals Internal cumulative counting state.
	 * @return array<string, mixed> Envelope.
	 */
	private function envelope( array $matches, ?string $cursor, bool $complete, array $totals ): array {
		return array(
			'matches'     => $matches,
			'next_cursor' => $cursor,
			'complete'    => $complete,
			'totals'      => $complete ? array(
				'matched_posts'  => $totals['matched_posts'],
				'matched_fields' => $totals['matched_fields'],
				'occurrences'    => $totals['occurrences'],
			) : null,
		);
	}

	/**
	 * Declare validated search inputs to the Abilities API.
	 *
	 * @return array<string, mixed> Ability input schema.
	 */
	private function input_schema(): array {
		$list = static function ( array $values ): array {
			return array(
				'type'        => 'array',
				'minItems'    => 1,
				'uniqueItems' => true,
				'items'       => array(
					'type' => 'string',
					'enum' => $values,
				),
			);
		};
		return array(
			'type'       => 'object',
			'required'   => array( 'query' ),
			'properties' => array(
				'query'          => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => ContentSearchQuery::MAX_QUERY_LENGTH,
				),
				'case_sensitive' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => __( 'Set true to require exact letter case; false searches all capitalization variants.', 'power' ),
				),
				'post_types'     => array(
					'type'        => 'array',
					'minItems'    => 1,
					'uniqueItems' => true,
					'items'       => array( 'type' => 'string' ),
				),
				'statuses'       => $list( ContentSearchQuery::STATUSES ),
				'fields'         => $list( ContentSearchQuery::FIELDS ),
				'limit'          => array(
					'type'    => 'integer',
					'default' => ContentSearchQuery::DEFAULT_LIMIT,
					'minimum' => 1,
					'maximum' => ContentSearchQuery::MAX_LIMIT,
				),
				'cursor'         => array(
					'type'        => 'string',
					'description' => __( 'Copy next_cursor exactly, including letter case. New cursors use compact base64url. Keep the query, case mode, scope and limit unchanged when continuing.', 'power' ),
				),
			),
		);
	}

	/**
	 * Declare required match and continuation properties.
	 *
	 * @return array<string, mixed> Ability output schema.
	 */
	private function output_schema(): array {
		return array(
			'type'       => 'object',
			'required'   => array( 'matches', 'next_cursor', 'complete', 'totals' ),
			'properties' => array(
				'matches'     => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'required'   => array( 'post_id', 'post_type', 'field_path', 'snippet', 'match_offset' ),
						'properties' => array(
							'post_id'      => array( 'type' => 'integer' ),
							'post_type'    => array( 'type' => 'string' ),
							'field_path'   => array( 'type' => 'string' ),
							'snippet'      => array( 'type' => 'string' ),
							'match_offset' => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'meta_id'      => array( 'type' => 'integer' ),
						),
					),
				),
				'next_cursor' => array( 'type' => array( 'string', 'null' ) ),
				'complete'    => array( 'type' => 'boolean' ),
				'totals'      => array(
					'type'        => array( 'object', 'null' ),
					'description' => __( 'Cumulative counts across all pages, present only when complete is true. Use these values verbatim in summaries.', 'power' ),
					'required'    => array( 'matched_posts', 'matched_fields', 'occurrences' ),
					'properties'  => array(
						'matched_posts'  => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'matched_fields' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'occurrences'    => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
				),
			),
		);
	}
}
