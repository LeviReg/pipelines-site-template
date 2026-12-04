<?php
/**
 * Page context builder for WPE AI Chatbot.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Builds ephemeral page context for the current request.
 *
 * All methods are static; this class is never instantiated. The result is
 * added to the widget config after the cached appearance block is read, so it
 * is always per-visitor and never stored in the transient.
 */
class PageContextBuilder {

	/**
	 * Maximum title length in characters (mb_strlen / Unicode code points).
	 *
	 * 200 is our decided contract; adjust if the gateway cap changes.
	 *
	 * @since 0.5.0
	 */
	const MAX_TITLE_LENGTH = 200;

	/**
	 * Builds page context for the current request.
	 *
	 * Returns null for archives, search results, 404s, and any other request
	 * type not explicitly supported.
	 *
	 * @since 0.5.0
	 * @return array{url:string,title:string,content_type:string}|null
	 */
	public static function build(): ?array {
		$queried_id = get_queried_object_id();

		if ( is_singular() && $queried_id > 0 ) {
			return self::build_singular( $queried_id );
		}

		if ( is_front_page() && is_home() ) {
			return self::build_posts_index();
		}

		return null;
	}

	/**
	 * Builds context for a single post, page, or custom post type.
	 *
	 * @since 0.5.0
	 * @param int $post_id Queried post ID.
	 * @return array{url:string,title:string,content_type:string}|null
	 */
	private static function build_singular( int $post_id ): ?array {
		$url = get_permalink( $post_id );
		if ( false === $url ) {
			return null;
		}

		$content_type = get_post_type( $post_id );
		if ( false === $content_type ) {
			return null;
		}

		if ( 1 !== preg_match( '/^[a-z0-9_-]+$/', $content_type ) ) {
			return null;
		}

		$sanitized_url = esc_url_raw( $url );
		if ( '' === $sanitized_url ) {
			return null;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return null;
		}

		$title = FieldSanitizer::sanitize_text_bounded(
			html_entity_decode( get_the_title( $post_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			self::MAX_TITLE_LENGTH
		);
		if ( '' === $title ) {
			return null;
		}

		return array(
			'url'          => $sanitized_url,
			'title'        => $title,
			'content_type' => $content_type,
		);
	}

	/**
	 * Builds context for the latest-posts index when it is also the front page.
	 *
	 * @since 0.5.0
	 * @return array{url:string,title:string,content_type:string}|null
	 */
	private static function build_posts_index(): ?array {
		$sanitized_url = esc_url_raw( home_url( '/' ) );
		if ( '' === $sanitized_url ) {
			return null;
		}

		return array(
			'url'          => $sanitized_url,
			'title'        => FieldSanitizer::sanitize_text_bounded(
				get_bloginfo( 'name' ),
				self::MAX_TITLE_LENGTH
			),
			'content_type' => 'home',
		);
	}
}
