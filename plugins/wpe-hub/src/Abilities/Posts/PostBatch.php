<?php
/**
 * Applies one replace or set across many posts through the REST controllers.
 *
 * Proxies PATCH the way update-<type> does, so core re-checks edit_post and
 * the save hooks still fire. ManagePosts and ReplaceContent own the outer
 * type-aware edit gate. This class does not extend AbstractAbility: the registrar
 * would otherwise try to register it as its own ability.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

use WPE\AI\Power\Abilities\AbilityErrorGuard;
use WPE\AI\Power\Abilities\RestProxy;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostBatch
 *
 * @since 0.21.0
 */
class PostBatch {

	use RestProxy;

	/**
	 * Whether the current post reached a possibly mutating operation.
	 *
	 * @var bool
	 */
	private bool $mutation_attempted = false;

	/**
	 * REST fields read back after a write. Content is omitted on purpose.
	 *
	 * @since 0.21.0
	 * @var string
	 */
	const RESPONSE_FIELDS = 'id,status,categories,tags';

	/**
	 * Most not_applied entries returned on one result.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_NOT_APPLIED = 20;

	/**
	 * Longest string kept in a not_applied requested or stored value.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_VALUE_LENGTH = 200;

	/**
	 * Maximum term IDs in one diagnostic value preview.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_VALUE_IDS = 50;

	/**
	 * Cooperative execution budget, checked before starting each post.
	 *
	 * @since 0.21.0
	 * @var int
	 */
	const MAX_RUN_SECONDS = 10;

	/**
	 * Apply one action to every named post.
	 *
	 * @since 0.21.0
	 *
	 * @param mixed  $input Untrusted ability input, validated by PostBatchInput.
	 * @param string $action Internal operation selected by the ability.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function apply( $input, string $action = 'set' ) {
		$validated = ( new PostBatchInput() )->parse( $action, $input );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$ability  = $this->ability_id( $action );
		$execute  = AbilityErrorGuard::wrap(
			$ability,
			function ( int $id ) use ( $action, $validated ): array {
				return $this->apply_one( $action, $id, $validated['patch'] );
			}
		);
		$deadline = $this->now() + self::MAX_RUN_SECONDS;
		$stopped  = null;
		$results  = array();
		foreach ( $validated['ids'] as $id ) {
			if ( null === $stopped && $this->now() >= $deadline ) {
				$stopped = __( 'The batch time budget was exhausted before this post was attempted. Submit only unattempted IDs in a new approved call.', 'power' );
			}
			if ( null !== $stopped ) {
				$results[] = $this->failed( $id, 'not_attempted', $stopped );
				continue;
			}
			$this->mutation_attempted = false;
			$result                   = $execute( $id );
			if ( is_wp_error( $result ) ) {
				$result  = $this->interrupted_result( $id, $result );
				$stopped = __( 'The batch stopped after an unexpected site error before this post was attempted. Submit only unattempted IDs in a new approved call.', 'power' );
			}
			$results[] = $result;
		}

		return ( new PostBatchResult() )->envelope( $action, $results );
	}

	/**
	 * Ability id logged by AbilityErrorGuard for an action.
	 *
	 * @param string $action Internal operation.
	 * @return string
	 */
	private function ability_id( string $action ): string {
		if ( 'replace' === $action ) {
			return ReplaceContent::ABILITY_ID;
		}

		return 'links' === $action ? PatchLinks::ABILITY_ID : ManagePosts::ABILITY_ID;
	}

	/**
	 * Monotonic seconds, overridable for deterministic deadline tests.
	 *
	 * @since 0.21.0
	 *
	 * @return float
	 */
	protected function now(): float {
		return hrtime( true ) / 1e9;
	}

	/**
	 * Retain a caught failure without claiming an interrupted write did not run.
	 *
	 * @param int       $id Post ID.
	 * @param \WP_Error $error Logged failure from AbilityErrorGuard.
	 * @return array<string, mixed>
	 */
	private function interrupted_result( int $id, \WP_Error $error ): array {
		$result            = $this->failed( $id, $error->get_error_code(), __( 'An unexpected site error interrupted this post. Inspect current state before retrying; any started writes may already have applied changes. Details are in the site error log.', 'power' ) );
		$result['partial'] = $this->mutation_attempted;
		if ( $this->mutation_attempted ) {
			$result['diagnostics_truncated'] = true;
		}
		return $result;
	}

	/**
	 * Apply the patch to one post.
	 *
	 * @param string               $action replace or set.
	 * @param int                  $id     Post ID.
	 * @param array<string, mixed> $patch  Validated find/replace or set fields.
	 * @return array<string, mixed>
	 */
	private function apply_one( string $action, int $id, array $patch ): array {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return $this->failed( $id, 'post_not_found', __( 'No post with that id exists.', 'power' ) );
		}

		$type = $this->type_of( $post );
		if ( null === $type ) {
			return $this->failed( $id, 'post_type_unsupported', __( 'That id is not a public post type this ability can update.', 'power' ) );
		}

		if ( ! current_user_can( 'edit_post', $id ) ) {
			return $this->failed( $id, 'cannot_edit', __( 'You cannot edit that post.', 'power' ) );
		}

		if ( 'links' === $action ) {
			$write = $this->linked_content( $post, $patch );
			if ( is_wp_error( $write ) ) {
				$unchanged = in_array( $write->get_error_code(), array( 'no_match', 'already_matches' ), true );
				return $this->failed( $id, $write->get_error_code(), $write->get_error_message(), $unchanged ? 'unchanged' : 'failed' );
			}
		} else {
			$write = 'replace' === $action ? $this->replaced_fields( $post, $patch ) : $this->write_body( $patch );
		}
		if ( is_wp_error( $write ) ) {
			return $this->failed( $id, 'no_match', $write->get_error_message(), 'unchanged' );
		}
		if ( array() === $write ) {
			return $this->failed( $id, 'already_matches', '', 'unchanged' );
		}

		return $this->guarded_store( $type, $post, $write, $action );
	}

	/**
	 * Refuse content that would render differently, otherwise store the write.
	 *
	 * @param \WP_Post_Type        $type   Post type.
	 * @param \WP_Post             $post   Post being patched.
	 * @param array<string, mixed> $write  Fields to write.
	 * @param string               $action replace, set or links.
	 * @return array<string, mixed>
	 */
	private function guarded_store( \WP_Post_Type $type, \WP_Post $post, array $write, string $action ): array {
		if ( isset( $write['content'] ) ) {
			$slug    = PostTypes::ability_slug( PostTypes::rest_base( $type ) );
			$refused = ( new RenderedContentGuard() )->check( $write['content'], $slug, $post->post_content );
			if ( null !== $refused ) {
				return $this->failed( $post->ID, $refused->get_error_code(), $refused->get_error_message() );
			}
		}

		return $this->store_patch( $type, $post->ID, $write, $action );
	}

	/**
	 * Validate terms and dispatch a patch unless current values already match.
	 *
	 * @param \WP_Post_Type       $type   Public REST post type.
	 * @param int                 $id     Post ID.
	 * @param array<string,mixed> $write  Requested fields.
	 * @param string              $action replace or set.
	 * @return array<string, mixed>
	 */
	private function store_patch( \WP_Post_Type $type, int $id, array $write, string $action ): array {
		$terms = ( new TermIdGuard() )->check( $write, $type->name, $id );
		if ( null !== $terms ) {
			return $this->failed( $id, $terms->get_error_code(), $terms->get_error_message() );
		}

		if ( isset( $write['tags_add'] ) || isset( $write['tags_remove'] ) ) {
			return $this->store_delta( $type, $id, $write );
		}

		if ( 'set' === $action ) {
			$matches = $this->already_matches( $type, $id, $write );
			if ( is_wp_error( $matches ) ) {
				return $this->failed( $id, $matches->get_error_code(), $matches->get_error_message() );
			}
			if ( $matches ) {
				return $this->failed( $id, 'already_matches', '', 'unchanged' );
			}
		}

		$write[ PostListProjection::REQUEST_KEY ] = self::RESPONSE_FIELDS;
		$this->mutation_attempted                 = true;
		$stored                                   = $this->execute_rest_request( 'PATCH', PostTypes::endpoint( $type ), $write, $id );
		if ( is_wp_error( $stored ) ) {
			return $this->patch_failure( $type, $id, $write, $stored );
		}

		list( $entries, $count ) = $this->not_applied( $write, $stored );

		return array(
			'id'                => $id,
			'outcome'           => 'changed',
			'reason'            => $action,
			'not_applied'       => $entries,
			'not_applied_count' => $count,
		);
	}

	/**
	 * Read back a failed dispatch: core may save fields before returning an error.
	 *
	 * @param \WP_Post_Type       $type Supported type.
	 * @param int                 $id Post ID.
	 * @param array<string,mixed> $write Requested fields.
	 * @param \WP_Error           $error Dispatch error.
	 * @return array<string, mixed>
	 */
	private function patch_failure( \WP_Post_Type $type, int $id, array $write, \WP_Error $error ): array {
		$result = $this->delta_failure( $id, $error, true );
		$stored = $this->current_values( $type, $id );
		if ( is_wp_error( $stored ) ) {
			return $this->verification_failure( $id, $error, $stored, true );
		}
		list( $result['not_applied'], $result['not_applied_count'] ) = $this->not_applied( $write, $stored );
		return $result;
	}

	/**
	 * Compare a set patch with fresh, authorized REST edit-context values.
	 *
	 * @param \WP_Post_Type       $type  Public REST post type.
	 * @param int                 $id    Post ID.
	 * @param array<string,mixed> $write Requested fields.
	 * @return bool|\WP_Error
	 */
	private function already_matches( \WP_Post_Type $type, int $id, array $write ) {
		$current = $this->current_values( $type, $id );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		list( , $differences ) = $this->not_applied( $write, $current );

		return 0 === $differences;
	}

	/**
	 * Preflight deltas and ordinary fields before changing either.
	 *
	 * @param \WP_Post_Type       $type Supported type.
	 * @param int                 $id Post ID.
	 * @param array<string,mixed> $write Validated patch.
	 * @return array<string, mixed>
	 */
	private function store_delta( \WP_Post_Type $type, int $id, array $write ): array {
		$delta = new PostTagDelta( $write );
		$error = $delta->check( $type, $id );
		if ( null !== $error ) {
			return $this->failed( $id, $error->get_error_code(), $error->get_error_message() );
		}
		$current = $this->current_values( $type, $id );
		if ( is_wp_error( $current ) ) {
			return $this->failed( $id, $current->get_error_code(), $current->get_error_message() );
		}
		$error = $delta->plan( $current );
		if ( null !== $error ) {
			return $this->failed( $id, $error->get_error_code(), $error->get_error_message() );
		}
		unset( $write['tags_add'], $write['tags_remove'] );
		list( , $differences ) = $this->not_applied( $write, $current );
		if ( 0 === $differences && ! $delta->needs_write() ) {
			return $this->failed( $id, 'already_matches', '', 'unchanged' );
		}
		return $this->dispatch_delta( $type, $id, $write, $delta, 0 === $differences );
	}

	/**
	 * Apply ordinary fields first, then incremental tags; never replace all tags.
	 *
	 * @param \WP_Post_Type       $type Supported type.
	 * @param int                 $id Post ID.
	 * @param array<string,mixed> $write Ordinary status/category patch.
	 * @param PostTagDelta        $delta Authorized delta.
	 * @param bool                $matches Whether ordinary fields already match.
	 * @return array<string, mixed>
	 */
	private function dispatch_delta( \WP_Post_Type $type, int $id, array $write, PostTagDelta $delta, bool $matches ): array {
		$error = null;
		if ( ! $matches ) {
			$request                                    = $write;
			$request[ PostListProjection::REQUEST_KEY ] = self::RESPONSE_FIELDS;
			$this->mutation_attempted                   = true;
			$stored                                     = $this->post_values( 'PATCH', $type, $id, $request );
			if ( is_wp_error( $stored ) ) {
				return $this->delta_result( $type, $id, $write, $delta, $stored, true );
			}
			$error = $delta->plan( $stored );
		}
		if ( null === $error ) {
			$this->mutation_attempted = $this->mutation_attempted || $delta->needs_write();
			$error                    = $delta->apply( $type, $id );
		}
		return $this->delta_result( $type, $id, $write, $delta, $error, ! $matches );
	}

	/**
	 * Verify the final state, retaining failed/partial outcomes after mutations.
	 *
	 * @param \WP_Post_Type       $type Supported type.
	 * @param int                 $id Post ID.
	 * @param array<string,mixed> $write Ordinary fields.
	 * @param PostTagDelta        $delta Applied delta.
	 * @param \WP_Error|null      $error Native mutation error, if any.
	 * @param bool                $written Whether ordinary fields were dispatched.
	 * @return array<string, mixed>
	 */
	private function delta_result( \WP_Post_Type $type, int $id, array $write, PostTagDelta $delta, ?\WP_Error $error, bool $written ): array {
		$partial = $written || $delta->was_attempted();
		$stored  = $this->current_values( $type, $id );
		if ( is_wp_error( $stored ) ) {
			return $this->verification_failure( $id, $error ?? $stored, $stored, $partial );
		}
		$changes = $delta->differences( $stored );
		if ( is_wp_error( $changes ) ) {
			return $this->verification_failure( $id, $error ?? $changes, $changes, $partial );
		}
		list( $entries, $count )     = $this->not_applied( $write, $stored );
		$count                      += count( $changes );
		$result                      = null !== $error ? $this->delta_failure( $id, $error, $partial ) : array(
			'id'      => $id,
			'outcome' => 'changed',
			'reason'  => 'set',
		);
		$result['not_applied']       = array_slice( array_merge( $entries, $changes ), 0, self::MAX_NOT_APPLIED );
		$result['not_applied_count'] = $count;
		return $result;
	}

	/**
	 * Explicit failure with a warning that earlier writes may have landed.
	 *
	 * @param int       $id Post ID.
	 * @param \WP_Error $error Mutation or verification error.
	 * @param bool      $partial Whether writes may have been applied.
	 * @return array<string, mixed>
	 */
	private function delta_failure( int $id, \WP_Error $error, bool $partial ): array {
		$result            = $this->failed( $id, $error->get_error_code(), $error->get_error_message() );
		$result['partial'] = $partial;
		return $result;
	}

	/**
	 * Preserve the primary failure without treating missing verification as success.
	 *
	 * @param int       $id Post ID.
	 * @param \WP_Error $error Primary operation error.
	 * @param \WP_Error $verification Read-back or final-state error.
	 * @param bool      $partial Whether writes may have been applied.
	 * @return array<string, mixed>
	 */
	private function verification_failure( int $id, \WP_Error $error, \WP_Error $verification, bool $partial ): array {
		$result                          = $this->delta_failure( $id, $error, $partial );
		$result['diagnostics_truncated'] = true;
		$result['message']               = sprintf(
			/* translators: 1: operation error code, 2: verification error code */
			__( 'The operation failed (%1$s); stored state could not be verified (%2$s). Inspect current state before retrying; any started writes may already have applied changes.', 'power' ),
			$error->get_error_code(),
			$verification->get_error_code()
		);
		return $result;
	}

	/**
	 * Read projected edit-context state without guessing malformed responses.
	 *
	 * @param \WP_Post_Type $type Supported type.
	 * @param int           $id Post ID.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function current_values( \WP_Post_Type $type, int $id ) {
		return $this->post_values(
			'GET',
			$type,
			$id,
			array(
				'context'                       => 'edit',
				PostListProjection::REQUEST_KEY => self::RESPONSE_FIELDS,
			)
		);
	}

	/**
	 * Validate post response data at the REST boundary, including filtered data.
	 *
	 * @param string               $method HTTP method.
	 * @param \WP_Post_Type        $type Supported type.
	 * @param int                  $id Post ID.
	 * @param array<string, mixed> $input Request parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function post_values( string $method, \WP_Post_Type $type, int $id, array $input ) {
		$response = $this->dispatch_rest_request( $method, PostTypes::endpoint( $type ), $input, $id );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$result = $response->get_data();
		return is_array( $result ) ? $result : new \WP_Error( 'post_state_unavailable', __( 'The endpoint did not return verifiable post state.', 'power' ) );
	}

	/**
	 * Replace only selected stored fields whose values actually change.
	 *
	 * The error is the unchanged path: nothing is written.
	 *
	 * @param \WP_Post             $post  The post being updated.
	 * @param array<string, mixed> $patch Validated replacement and field selection.
	 * @return array<string, string>|\WP_Error
	 */
	private function replaced_fields( \WP_Post $post, array $patch ) {
		$write   = array();
		$matched = false;
		foreach ( $patch['fields'] as $field ) {
			$stored = 'content' === $field ? $post->post_content : $post->post_excerpt;
			if ( false === strpos( $stored, $patch['find'] ) ) {
				continue;
			}
			$matched  = true;
			$replaced = str_replace( $patch['find'], $patch['replace'], $stored );
			if ( $replaced !== $stored ) {
				$write[ $field ] = $replaced;
			}
		}
		return $matched ? $write : new \WP_Error( 'no_match', __( 'The selected post fields do not contain find.', 'power' ) );
	}

	/**
	 * Patch the links in stored post content. The error is the unchanged or failed path.
	 *
	 * @param \WP_Post             $post  The post being updated.
	 * @param array<string, mixed> $patch Validated link operation.
	 * @return array<string, string>|\WP_Error
	 */
	private function linked_content( \WP_Post $post, array $patch ) {
		// Elementor and Beaver Builder only; other builders that render outside post_content are a follow-up.
		// Reads the meta rather than the builders' APIs so it still refuses while a builder is deactivated,
		// since reactivating it would bring the old links back.
		if ( 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) || (bool) get_post_meta( $post->ID, '_fl_builder_enabled', true ) ) {
			return new \WP_Error( 'built_with_page_builder', __( 'This post is built with a page builder that renders the page from its own data, so editing its links here would not change the live page. Edit the links in the page builder.', 'power' ) );
		}

		$content = ( new LinkPatcher() )->patch( $post->post_content, $patch );
		return is_wp_error( $content ) ? $content : array( 'content' => $content );
	}

	/**
	 * Metadata REST body, without response-shaping fields.
	 *
	 * @param array<string, mixed> $patch  Validated patch.
	 * @return array<string, mixed>
	 */
	private function write_body( array $patch ): array {
		$write = array();
		foreach ( array( 'status', 'categories', 'tags', 'tags_add', 'tags_remove' ) as $field ) {
			if ( array_key_exists( $field, $patch ) ) {
				$write[ $field ] = $patch[ $field ];
			}
		}

		return $write;
	}

	/**
	 * Fields WordPress did not store, capped for the model.
	 *
	 * Content is not compared: title, content, and excerpt are filtered on
	 * save, so a difference there is not evidence the write was dropped.
	 *
	 * @param array<string, mixed> $requested Fields sent on the PATCH.
	 * @param array<string, mixed> $stored    Decoded REST response.
	 * @return array{0: array<int, array<string, mixed>>, 1: int}
	 */
	private function not_applied( array $requested, array $stored ): array {
		return ( new PostWriteDiff() )->compare( $requested, $stored );
	}

	/**
	 * The public REST post type for a post, or null.
	 *
	 * @param \WP_Post $post Post being updated.
	 * @return \WP_Post_Type|null
	 */
	private function type_of( \WP_Post $post ): ?\WP_Post_Type {
		foreach ( PostTypes::rest_public() as $type ) {
			if ( $type->name === $post->post_type ) {
				return $type;
			}
		}

		return null;
	}

	/**
	 * Per-id failure or unchanged result. No post body.
	 *
	 * @param int    $id      Post ID.
	 * @param string $reason  Machine-readable reason.
	 * @param string $message Human-readable message.
	 * @param string $outcome failed or unchanged.
	 * @return array<string, mixed>
	 */
	private function failed( int $id, string $reason, string $message, string $outcome = 'failed' ): array {
		$result = array(
			'id'                => $id,
			'outcome'           => $outcome,
			'reason'            => $reason,
			'not_applied'       => array(),
			'not_applied_count' => 0,
		);
		if ( 'failed' === $outcome ) {
			$result['message'] = $message;
		}

		return $result;
	}
}
