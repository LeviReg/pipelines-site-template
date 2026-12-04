<?php
/**
 * Bounded outline of a site's public structure for "Suggest with AI" prompts.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Post;
use WP_Taxonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Collects public, published site structure (static front-page text, pages,
 * taxonomies, recent titles), each list capped and truncated.
 *
 * @since 0.13.0
 */
class SiteOutline {

	/**
	 * Maximum characters kept per title or label.
	 *
	 * @var int
	 */
	const MAX_ITEM_LENGTH = 80;

	/**
	 * Maximum characters of static front-page text.
	 *
	 * @var int
	 */
	const MAX_FRONT_PAGE_TEXT_LENGTH = 1500;

	/**
	 * Maximum top-level page titles.
	 *
	 * @var int
	 */
	const MAX_PAGES = 15;

	/**
	 * Maximum terms per taxonomy.
	 *
	 * @var int
	 */
	const MAX_TERMS = 10;

	/**
	 * Maximum recent titles per post type.
	 *
	 * @var int
	 */
	const MAX_RECENT_ITEMS = 10;

	/**
	 * Maximum post types contributing recent titles.
	 *
	 * @var int
	 */
	const MAX_RECENT_POST_TYPES = 5;

	/**
	 * Outline for generating chatbot instructions.
	 *
	 * @since 0.13.0
	 * @param string[] $post_types Post types the chatbot answers from.
	 * @return array{front_page_text: string, pages: string[], categories: string[], product_categories: string[], recent: array<string, array{label: string, titles: string[]}>}
	 */
	public function for_instructions( array $post_types ): array {
		return array_merge(
			array( 'front_page_text' => $this->front_page_text() ),
			$this->for_conversation_starters( $post_types )
		);
	}

	/**
	 * Outline for generating conversation starters.
	 *
	 * @since 0.13.0
	 * @param string[] $post_types Post types the chatbot answers from.
	 * @return array{pages: string[], categories: string[], product_categories: string[], recent: array<string, array{label: string, titles: string[]}>}
	 */
	public function for_conversation_starters( array $post_types ): array {
		return array(
			'pages'              => $this->pages( $post_types ),
			'categories'         => $this->terms( 'category', 'default_category', $post_types ),
			'product_categories' => $this->terms( 'product_cat', 'default_product_cat', $post_types ),
			'recent'             => $this->recent( $post_types ),
		);
	}

	/**
	 * Plain text of the static front page, when one is set and public.
	 *
	 * @return string
	 */
	private function front_page_text(): string {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return '';
		}

		$post = get_post( (int) get_option( 'page_on_front' ) );
		if ( ! $post instanceof WP_Post || ! $this->is_public( $post ) ) {
			return '';
		}

		return mb_substr( self::clean( strip_shortcodes( (string) $post->post_content ) ), 0, self::MAX_FRONT_PAGE_TEXT_LENGTH );
	}

	/**
	 * Top-level public page titles, when pages are in the chatbot's scope.
	 *
	 * @param string[] $post_types Post types the chatbot answers from.
	 * @return string[]
	 */
	private function pages( array $post_types ): array {
		if ( ! in_array( 'page', $post_types, true ) ) {
			return array();
		}

		return self::normalize(
			self::titles(
				$this->public_posts(
					array(
						'post_type'    => 'page',
						'post_parent'  => 0,
						'post__not_in' => array_filter( array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ) ),
						'orderby'      => array(
							'menu_order' => 'ASC',
							'date'       => 'ASC',
						),
					),
					self::MAX_PAGES
				)
			),
			self::MAX_PAGES
		);
	}

	/**
	 * Most-used term names in a taxonomy, excluding its default term, when the
	 * taxonomy is registered for a post type in the chatbot's scope.
	 *
	 * @param string   $taxonomy       Taxonomy slug.
	 * @param string   $default_option Option holding the default term id.
	 * @param string[] $post_types     Post types the chatbot answers from.
	 * @return string[]
	 */
	private function terms( string $taxonomy, string $default_option, array $post_types ): array {
		$object = get_taxonomy( $taxonomy );
		if ( ! $object instanceof WP_Taxonomy || array() === array_intersect( (array) $object->object_type, $post_types ) ) {
			return array();
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'hide_empty' => true,
				'number'     => self::MAX_TERMS,
				'exclude'    => array( (int) get_option( $default_option ) ),
				'fields'     => 'names',
			)
		);

		if ( ! is_array( $terms ) ) {
			return array();
		}

		return self::normalize( array_map( 'strval', $terms ), self::MAX_TERMS );
	}

	/**
	 * Newest public titles per non-page post type in the chatbot's scope, keyed by slug.
	 *
	 * @param string[] $post_types Post types the chatbot answers from.
	 * @return array<string, array{label: string, titles: string[]}>
	 */
	private function recent( array $post_types ): array {
		$recent = array();

		foreach ( array_slice( array_values( array_diff( $post_types, array( 'page' ) ) ), 0, self::MAX_RECENT_POST_TYPES ) as $post_type ) {
			$titles = $this->recent_titles( $post_type );
			if ( array() === $titles ) {
				continue;
			}

			$object               = get_post_type_object( $post_type );
			$recent[ $post_type ] = array(
				'label'  => self::clean( (string) ( $object->labels->name ?? $post_type ) ),
				'titles' => $titles,
			);
		}

		return $recent;
	}

	/**
	 * Newest public titles of a post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return string[]
	 */
	private function recent_titles( string $post_type ): array {
		return self::normalize(
			self::titles(
				$this->public_posts(
					array(
						'post_type' => $post_type,
						'orderby'   => 'date',
						'order'     => 'DESC',
					),
					self::MAX_RECENT_ITEMS
				)
			),
			self::MAX_RECENT_ITEMS
		);
	}

	/**
	 * Published, non-password-protected posts matching the query.
	 *
	 * @param array<string, mixed> $query Extra get_posts() arguments.
	 * @param int                  $limit Maximum posts.
	 * @return WP_Post[]
	 */
	private function public_posts( array $query, int $limit ): array {
		$posts = get_posts(
			array_merge(
				array(
					'post_status'            => 'publish',
					'has_password'           => false,
					'numberposts'            => $limit,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				),
				$query
			)
		);

		// Re-check: pre_get_posts still runs under get_posts() and can rewrite the query.
		return array_values( array_filter( $posts, array( $this, 'is_public' ) ) );
	}

	/**
	 * Whether a post is published and not password-protected.
	 *
	 * @param mixed $post Candidate post.
	 * @return bool
	 */
	private function is_public( $post ): bool {
		return $post instanceof WP_Post && 'publish' === $post->post_status && '' === (string) $post->post_password;
	}

	/**
	 * Raw titles of the given posts.
	 *
	 * @param WP_Post[] $posts Posts.
	 * @return string[]
	 */
	private static function titles( array $posts ): array {
		return array_map(
			static function ( WP_Post $post ): string {
				return (string) $post->post_title;
			},
			$posts
		);
	}

	/**
	 * Cleans, truncates, deduplicates, and caps a list of labels.
	 *
	 * @param string[] $items Raw labels.
	 * @param int      $limit Maximum items kept.
	 * @return string[]
	 */
	private static function normalize( array $items, int $limit ): array {
		$out = array();

		foreach ( $items as $item ) {
			$clean = mb_substr( self::clean( $item ), 0, self::MAX_ITEM_LENGTH );
			if ( '' !== $clean && ! in_array( $clean, $out, true ) ) {
				$out[] = $clean;
			}

			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Strips markup and entities and collapses whitespace.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function clean( string $text ): string {
		// Space before each tag keeps adjacent blocks from gluing words together.
		$text = html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $text ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
