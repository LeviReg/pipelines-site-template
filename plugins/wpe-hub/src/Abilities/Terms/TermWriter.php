<?php
/**
 * Creates terms in REST-visible taxonomies through the core REST controllers.
 *
 * Each item is POSTed as the REST create body. Core returns 400 term_exists
 * when the name is already in the taxonomy; that is reported as unchanged
 * with the existing id, which is the identifier create-posts and update-posts
 * need. Anything else core rejects is failed for that item only.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Terms;

use WPE\AI\Power\Abilities\RestProxy;

defined( 'ABSPATH' ) || exit;

/**
 * Class TermWriter
 */
class TermWriter {

	use RestProxy;

	/**
	 * REST create fields forwarded besides `name`.
	 *
	 * `parent` is included only for hierarchical taxonomies.
	 *
	 * @var string[]
	 */
	const OPTIONAL_STRINGS = array( 'slug', 'description' );

	/**
	 * Create every named term.
	 *
	 * @since 0.20.0
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_terms( $input ) {
		$input  = (array) $input;
		$action = $this->normalize_action( $input['action'] ?? null );
		if ( is_wp_error( $action ) ) {
			return $action;
		}

		$taxonomy = Taxonomies::normalize( $input['taxonomy'] ?? null );
		if ( '' === $taxonomy ) {
			return Taxonomies::unknown_error();
		}

		$items = ( new TermBatch() )->normalize( $input['terms'] ?? null );
		if ( is_wp_error( $items ) ) {
			return $items;
		}

		$acf = $this->acf_values_error( $items );
		if ( null !== $acf ) {
			return $acf;
		}

		$hierarchical = Taxonomies::is_hierarchical( $taxonomy );
		$results      = array();
		$tally        = array(
			'changed'   => 0,
			'unchanged' => 0,
			'failed'    => 0,
		);

		foreach ( $items as $item ) {
			$result    = $this->create_one( $taxonomy, $hierarchical, $item );
			$results[] = $result;

			$outcome = (string) $result['outcome'];
			if ( isset( $tally[ $outcome ] ) ) {
				++$tally[ $outcome ];
			}
		}

		return array(
			'action'          => $action,
			'taxonomy'        => $taxonomy,
			'requested_count' => count( $items ),
			'changed_count'   => $tally['changed'],
			'unchanged_count' => $tally['unchanged'],
			'failed_count'    => $tally['failed'],
			'results'         => $results,
			'message'         => sprintf(
				/* translators: 1: taxonomy slug, 2: number of terms created, 3: number that already existed, 4: number that failed, 5: number of terms requested */
				__( 'Created terms in "%1$s": %2$d changed, %3$d already existed, %4$d failed, of %5$d terms requested.', 'power' ),
				$taxonomy,
				$tally['changed'],
				$tally['unchanged'],
				$tally['failed'],
				count( $items )
			),
		);
	}

	/**
	 * Whether the current user may create terms for this input.
	 *
	 * A probe with no taxonomy is allowed when the user can create terms in any
	 * REST-visible taxonomy. An unknown taxonomy is a no. The named taxonomy
	 * uses the same split as `WP_REST_Terms_Controller::create_item_permissions_check()`.
	 *
	 * @since 0.20.0
	 *
	 * @param mixed $input Ability input, when the Abilities API supplies it.
	 * @return bool
	 */
	public function can_create( $input = null ): bool {
		$input    = is_array( $input ) ? $input : (array) $input;
		$taxonomy = Taxonomies::normalize( $input['taxonomy'] ?? null );
		if ( '' === $taxonomy ) {
			if ( array_key_exists( 'taxonomy', $input ) ) {
				return false;
			}

			return Taxonomies::user_can_create_any();
		}

		$cap = Taxonomies::create_cap( $taxonomy );

		return '' !== $cap && current_user_can( $cap );
	}

	/**
	 * POST one REST create body.
	 *
	 * @param string $taxonomy     REST-visible taxonomy slug.
	 * @param bool   $hierarchical Whether `parent` may be forwarded.
	 * @param mixed  $item         One term body.
	 * @return array<string, mixed>
	 */
	private function create_one( string $taxonomy, bool $hierarchical, $item ): array {
		$body = $this->prepare_body( $hierarchical, $item );
		if ( is_wp_error( $body ) ) {
			return $this->failed_result( $this->name_of( $item ), $body );
		}

		$created = $this->execute_rest_request( 'POST', Taxonomies::endpoint( $taxonomy ), $body );
		if ( is_wp_error( $created ) ) {
			$existing = $this->existing_term_id( $created );
			if ( $existing > 0 ) {
				return $this->existing_term_result( $taxonomy, (string) $body['name'], $existing );
			}

			return $this->failed_result( (string) $body['name'], $created );
		}

		$id   = isset( $created['id'] ) && is_numeric( $created['id'] ) ? (int) $created['id'] : 0;
		$name = (string) $body['name'];
		if ( isset( $created['name'] ) && is_string( $created['name'] ) && '' !== $created['name'] ) {
			$name = $this->decode_term_name( $created['name'] );
		}
		if ( $id <= 0 ) {
			return $this->failed_result(
				(string) $body['name'],
				new \WP_Error(
					'term_create_failed',
					__( 'WordPress did not return an id for the created term.', 'power' )
				)
			);
		}

		return array(
			'name'    => $name,
			'id'      => $id,
			'outcome' => 'changed',
			'reason'  => 'create',
		);
	}

	/**
	 * Refuse the call when a term includes ACF values this ability does not save.
	 *
	 * Dropping them and reporting the term as created would hide the lost fields.
	 *
	 * @param array<int, mixed> $items Normalized term bodies.
	 * @return \WP_Error|null
	 */
	private function acf_values_error( array $items ): ?\WP_Error {
		foreach ( $items as $item ) {
			$row = is_object( $item ) ? (array) $item : $item;
			if ( is_array( $row ) && array_key_exists( 'acf', $row ) ) {
				return new \WP_Error(
					'term_acf_unsupported',
					__( 'This ability does not save ACF field values on terms. Remove acf from the term, or create the term with the ACF ability that accepts those fields. Nothing was saved.', 'power' ),
					array( 'status' => 400 )
				);
			}
		}

		return null;
	}

	/**
	 * The REST create body for one item, or an error when it cannot be sent.
	 *
	 * @param bool  $hierarchical Whether `parent` may be forwarded.
	 * @param mixed $item         One term body.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function prepare_body( bool $hierarchical, $item ) {
		if ( is_object( $item ) ) {
			$item = (array) $item;
		}

		if ( ! is_array( $item ) ) {
			return new \WP_Error(
				'term_item_invalid',
				__( 'Each term must be an object with a name, for example {"name":"residential"}.', 'power' )
			);
		}

		$name = $item['name'] ?? null;
		if ( ! is_string( $name ) || '' === trim( $name ) ) {
			return new \WP_Error(
				'term_name_required',
				__( 'Each term needs a name. Example: {"name":"residential"}.', 'power' )
			);
		}

		$body  = array( 'name' => trim( $name ) );
		$error = $this->append_string_fields( $body, $item );
		if ( is_wp_error( $error ) ) {
			return $error;
		}

		$error = $this->append_parent( $body, $item, $hierarchical );
		if ( is_wp_error( $error ) ) {
			return $error;
		}

		return $this->append_meta( $body, $item );
	}

	/**
	 * Copy slug and description onto the REST body when the caller set them.
	 *
	 * @param array<string, mixed> $body Term body being built.
	 * @param array<mixed>         $item Raw term item.
	 * @return \WP_Error|null
	 */
	private function append_string_fields( array &$body, array $item ) {
		foreach ( self::OPTIONAL_STRINGS as $key ) {
			if ( ! array_key_exists( $key, $item ) ) {
				continue;
			}
			if ( ! is_string( $item[ $key ] ) ) {
				return new \WP_Error(
					'term_field_invalid',
					sprintf(
						/* translators: %s: field name */
						__( 'Term field "%s" must be a string.', 'power' ),
						$key
					)
				);
			}
			$body[ $key ] = $item[ $key ];
		}

		return null;
	}

	/**
	 * Copy a category parent onto the REST body.
	 *
	 * Tags are not hierarchical, so a parent on a tag is ignored rather than
	 * sent to a controller that rejects it.
	 *
	 * @param array<string, mixed> $body         Term body being built.
	 * @param array<mixed>         $item         Raw term item.
	 * @param bool                 $hierarchical Whether parent may be forwarded.
	 * @return \WP_Error|null
	 */
	private function append_parent( array &$body, array $item, bool $hierarchical ) {
		if ( ! $hierarchical || ! array_key_exists( 'parent', $item ) ) {
			return null;
		}

		if ( ! is_numeric( $item['parent'] ) ) {
			return new \WP_Error(
				'term_parent_invalid',
				__( 'Category parent must be a term ID. Omit it, or send 0, for a top-level category.', 'power' )
			);
		}

		$parent = (int) $item['parent'];
		if ( $parent < 1 ) {
			return null;
		}

		$body['parent'] = $parent;

		return null;
	}

	/**
	 * Copy registered term meta onto the REST body.
	 *
	 * @param array<string, mixed> $body Term body being built.
	 * @param array<mixed>         $item Raw term item.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function append_meta( array $body, array $item ) {
		if ( ! array_key_exists( 'meta', $item ) ) {
			return $body;
		}

		if ( ! is_array( $item['meta'] ) ) {
			return new \WP_Error(
				'term_meta_invalid',
				__( 'Term meta must be an object of registered meta keys.', 'power' )
			);
		}

		$body['meta'] = $item['meta'];

		return $body;
	}

	/**
	 * Report an existing term only when it is the name that was requested.
	 *
	 * Core also returns term_exists when the slug belongs to a different name.
	 * Reusing that id would attach the wrong category or tag to a post.
	 *
	 * @param string $taxonomy       REST-visible taxonomy slug.
	 * @param string $requested_name Name from the create body.
	 * @param int    $existing_id    Term id from the term_exists error.
	 * @return array<string, mixed>
	 */
	private function existing_term_result( string $taxonomy, string $requested_name, int $existing_id ): array {
		$term = function_exists( 'get_term' ) ? get_term( $existing_id, $taxonomy ) : null;
		if ( is_wp_error( $term ) || ! is_object( $term ) || '' === $term->name ) {
			return $this->failed_result(
				$requested_name,
				new \WP_Error(
					'term_exists',
					sprintf(
						/* translators: %d: existing term ID */
						__( 'A term already exists (id %d), but its name could not be read. Do not pass this id to a post until you have read the term.', 'power' ),
						$existing_id
					)
				)
			);
		}

		if ( ! $this->term_names_match( $term->name, $requested_name ) ) {
			return array(
				'name'    => $requested_name,
				'id'      => $existing_id,
				'outcome' => 'failed',
				'reason'  => 'term_exists',
				'message' => sprintf(
					/* translators: 1: existing term name, 2: existing term ID, 3: requested term name */
					__( 'The slug is already used by "%1$s" (id %2$d). That is a different name from "%3$s", so it was not reused. Read that term, or choose another slug.', 'power' ),
					$this->decode_term_name( $term->name ),
					$existing_id,
					$requested_name
				),
			);
		}

		return array(
			'name'    => $this->decode_term_name( $term->name ),
			'id'      => $existing_id,
			'outcome' => 'unchanged',
			'reason'  => 'term_exists',
			'message' => __( 'This term already exists. Create does not change its slug, description, parent, or meta.', 'power' ),
		);
	}

	/**
	 * Whether two term names are the same after core's stored encoding.
	 *
	 * `wp_insert_term()` runs the name through `wp_filter_kses` before it is
	 * stored, so `&` is saved as `&amp;`. `get_term()` returns that stored
	 * string. Compare the decoded forms, case-insensitively, the same way
	 * core's name match uses `strtolower`.
	 *
	 * @param string $stored    Name returned by `get_term()`.
	 * @param string $requested Name from the create body.
	 * @return bool
	 */
	private function term_names_match( string $stored, string $requested ): bool {
		return 0 === strcasecmp( $this->decode_term_name( $stored ), $this->decode_term_name( $requested ) );
	}

	/**
	 * Decode a stored term name back to the characters the caller sent.
	 *
	 * @param string $name Stored or requested term name.
	 * @return string
	 */
	private function decode_term_name( string $name ): string {
		return html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Existing term id from a term_exists error, or 0 when the error is something else.
	 *
	 * Core sends the id as an integer, then the REST controller replaces that
	 * data with an array that includes term_id. Both shapes are accepted.
	 *
	 * @param \WP_Error $error REST error.
	 * @return int
	 */
	private function existing_term_id( \WP_Error $error ): int {
		if ( 'term_exists' !== $error->get_error_code() ) {
			return 0;
		}

		$data = $error->get_error_data();
		if ( is_numeric( $data ) ) {
			return max( 0, (int) $data );
		}

		if ( is_array( $data ) && isset( $data['term_id'] ) && is_numeric( $data['term_id'] ) ) {
			return max( 0, (int) $data['term_id'] );
		}

		return 0;
	}

	/**
	 * Best-effort name from a raw item, for a failure that never reached REST.
	 *
	 * @param mixed $item Raw term item.
	 * @return string
	 */
	private function name_of( $item ): string {
		if ( is_object( $item ) ) {
			$item = (array) $item;
		}

		if ( is_array( $item ) && isset( $item['name'] ) && is_string( $item['name'] ) ) {
			return trim( $item['name'] );
		}

		return '';
	}

	/**
	 * Per-term result for a failure.
	 *
	 * @param string    $name  Term name, when known.
	 * @param \WP_Error $error The error.
	 * @return array<string, mixed>
	 */
	private function failed_result( string $name, \WP_Error $error ): array {
		return array(
			'name'    => $name,
			'outcome' => 'failed',
			'reason'  => $error->get_error_code(),
			'message' => $error->get_error_message(),
		);
	}

	/**
	 * Validate the requested action.
	 *
	 * The Abilities API validates `enum` before the callback runs, but an
	 * ability may also be invoked directly.
	 *
	 * @param mixed $raw Raw `action` input.
	 * @return string|\WP_Error
	 */
	private function normalize_action( $raw ) {
		$action = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';

		if ( 'create' === $action ) {
			return $action;
		}

		return new \WP_Error(
			'term_action_invalid',
			__( 'Unknown term action. Use "create".', 'power' ),
			array( 'valid_actions' => array( 'create' ) )
		);
	}
}
