<?php
/**
 * Keeps Elementor's render caches in step with layout writes.
 *
 * Elementor renders a page from its `_elementor_data` meta, but serves a
 * cached copy of that render (`_elementor_element_cache`, 24 hours by default),
 * a generated post CSS file, and a record of the assets its controls need
 * (`_elementor_page_assets`). Its own save and Clear Files & Data reset them. A write
 * through the REST API only updates the meta, so the live page — and the
 * `content.rendered` in the write's own response — kept the old layout while
 * the stored data held the new one, and the agent reported a change nobody
 * could see.
 *
 * This clears the same per-post caches, around an update that
 * carries `_elementor_data`:
 *
 * - before dispatch, so a write that resends the stored layout (the retry an
 *   agent makes when the page looks unchanged) still repairs a stale render;
 * - and again as the meta is written, before the endpoint renders its
 *   response, so a page view that re-caches the old layout between the two
 *   cannot survive the write.
 *
 * Without Elementor active only the two meta keys are deleted, which is a no-op
 * when it does not exist.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class ElementorCache
 *
 * @since 0.22.0
 */
class ElementorCache {

	/**
	 * The meta key Elementor stores a document's element tree in.
	 */
	const DATA_META_KEY = '_elementor_data';

	/**
	 * The meta key Elementor caches a document's rendered elements in
	 * (`Elementor\Core\Base\Document::CACHE_META_KEY`).
	 */
	const ELEMENT_CACHE_META_KEY = '_elementor_element_cache';

	/**
	 * The meta key Elementor records a document's control-driven assets in
	 * (`Elementor\Core\Base\Elements_Iteration_Actions\Assets::ASSETS_META_KEY`).
	 * Elementor only re-registers them once it is gone, so a layout that adds
	 * an animation would otherwise render without that animation's CSS.
	 */
	const PAGE_ASSETS_META_KEY = '_elementor_page_assets';

	/**
	 * Post meta actions that mean `_elementor_data` changed.
	 */
	const META_ACTIONS = array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' );

	/**
	 * Run a post update, clearing the post's Elementor caches when the update
	 * writes its layout.
	 *
	 * @since 0.22.0
	 *
	 * @param array    $input   The update ability's input.
	 * @param int      $post_id The post being updated.
	 * @param callable $write   Performs the update and returns its result.
	 * @return mixed The result of $write.
	 */
	public function around_update( array $input, int $post_id, callable $write ) {
		if ( ! $this->writes_layout( $input ) ) {
			return $write();
		}

		// Only for a caller core would let edit this post, so an unauthorised
		// write cannot be used to drop another post's caches.
		if ( $post_id > 0 && current_user_can( 'edit_post', $post_id ) ) {
			$this->clear( $post_id );
		}

		foreach ( self::META_ACTIONS as $action ) {
			add_action( $action, array( $this, 'on_meta_change' ), 10, 3 );
		}

		try {
			return $write();
		} finally {
			foreach ( self::META_ACTIONS as $action ) {
				remove_action( $action, array( $this, 'on_meta_change' ), 10 );
			}
		}
	}

	/**
	 * Clear a post's caches when its `_elementor_data` meta is written.
	 *
	 * Hooked only while an update ability is dispatching.
	 *
	 * @since 0.22.0
	 *
	 * @param mixed  $meta_id   The meta ID, or IDs for a delete.
	 * @param mixed  $object_id The post ID.
	 * @param string $meta_key  The meta key written.
	 * @return void
	 */
	public function on_meta_change( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );

		if ( self::DATA_META_KEY !== $meta_key ) {
			return;
		}

		$this->clear( (int) $object_id );
	}

	/**
	 * Delete a post's cached element render, recorded page assets and
	 * generated CSS, as Elementor's Clear Files & Data does for every post.
	 *
	 * @since 0.22.0
	 *
	 * @param int $post_id The post ID.
	 * @return void
	 */
	public function clear( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}

		delete_post_meta( $post_id, self::ELEMENT_CACHE_META_KEY );
		delete_post_meta( $post_id, self::PAGE_ASSETS_META_KEY );

		if ( ! class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
			return;
		}

		// The layout is already written or about to be; a failure inside
		// Elementor must not turn that write into an error, but it would leave
		// the page's styles stale, so it is logged.
		try {
			\Elementor\Core\Files\CSS\Post::create( $post_id )->delete();
		} catch ( \Throwable $throwable ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- No logger is available inside an ability callback; this is the only record of a stale-CSS failure.
			error_log(
				sprintf(
					'[wpe-ai-hub] clearing Elementor post CSS for post %1$d failed with %2$s — %3$s',
					$post_id,
					get_class( $throwable ),
					$throwable->getMessage()
				)
			);
		}
	}

	/**
	 * Whether an update's input writes the Elementor layout.
	 *
	 * @param array $input The update ability's input.
	 * @return bool
	 */
	private function writes_layout( array $input ): bool {
		$meta = $input['meta'] ?? null;
		if ( ! is_array( $meta ) && ! is_object( $meta ) ) {
			return false;
		}

		return array_key_exists( self::DATA_META_KEY, (array) $meta );
	}
}
