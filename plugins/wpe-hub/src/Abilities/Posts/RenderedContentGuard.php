<?php
/**
 * Refuses rendered block HTML being written back over stored block source.
 *
 * The get and list abilities return the stored block source as `content.raw`
 * and the display HTML as `content.rendered`. An agent that edits the rendered
 * form and writes it back replaces every `<!-- wp:… -->` delimiter with plain
 * HTML, and the post silently loses its block structure — a corruption that
 * returns 200 and shows up only when someone loads the page. This guard turns
 * that write into a loud, recoverable refusal.
 *
 * The refusal is tied to a real loss: it needs both a submitted body that looks
 * rendered *and* a stored body that actually carries block delimiters. A post
 * whose stored source is classic HTML — including the `<div class="wp-block-group">`
 * markup `create-<type>` accepts without delimiters — has no block structure to
 * destroy, so its own `content.raw` always round-trips back through update.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class RenderedContentGuard
 */
class RenderedContentGuard {

	/**
	 * Error code returned when a body looks like rendered block HTML.
	 */
	const ERROR_CODE = 'content_is_rendered_html';

	/**
	 * The opening of every Gutenberg block delimiter. Its presence means the
	 * body carries block source, whatever else it contains.
	 */
	const BLOCK_DELIMITER = '<!-- wp:';

	/**
	 * A block-generated class attribute. The optional backslash also matches
	 * the JSON-escaped form (`class=\"wp-block-…`) that a rendered string
	 * picks up when it travels through a tool result and back.
	 */
	const RENDERED_CLASS_PATTERN = '/class=\\\\?["\']wp-block-/';

	/**
	 * Check a write ability's `content` input before dispatch.
	 *
	 * Accepts the input as given: a string, or an object with a `raw` key
	 * (the two forms the WordPress REST API accepts). Anything else is left
	 * for the endpoint to validate.
	 *
	 * @param mixed  $content     The `content` input, if any.
	 * @param string $get_slug    Ability slug of the matching get ability, e.g. `posts`.
	 * @param string $stored_body The post's stored body, as currently saved. Empty
	 *                            when there is nothing to read — no such post, or
	 *                            not the caller's to edit — and so nothing to refuse.
	 * @return \WP_Error|null The refusal, or null when the body may be written.
	 */
	public function check( $content, string $get_slug, string $stored_body ): ?\WP_Error {
		if ( ! $this->has_block_delimiter( $stored_body ) ) {
			return null;
		}

		$body = $this->body_of( $content );
		if ( null === $body || ! $this->looks_rendered( $body ) ) {
			return null;
		}

		return new \WP_Error(
			self::ERROR_CODE,
			sprintf(
				/* translators: %s: get-ability slug for this post type */
				__( 'The content was not saved: this item is stored as Gutenberg blocks, but the body you sent contains wp-block classes and no <!-- wp: --> block delimiters, so it is rendered display HTML rather than the stored block source, and writing it would destroy the block layout. Re-read the item with get-%s, make the change in content.raw, and send that as content.', 'power' ),
				$get_slug
			),
			array(
				'field' => 'content',
			)
		);
	}

	/**
	 * Extract the body string from either accepted input form.
	 *
	 * @param mixed $content The `content` input.
	 * @return string|null The body, or null when there is no string to check.
	 */
	private function body_of( $content ): ?string {
		if ( is_string( $content ) ) {
			return $content;
		}

		if ( is_array( $content ) && isset( $content['raw'] ) && is_string( $content['raw'] ) ) {
			return $content['raw'];
		}

		return null;
	}

	/**
	 * Whether a body carries block-generated classes with no block delimiter.
	 *
	 * @param string $body The post body.
	 * @return bool
	 */
	private function looks_rendered( string $body ): bool {
		if ( $this->has_block_delimiter( $body ) ) {
			return false;
		}

		return 1 === preg_match( self::RENDERED_CLASS_PATTERN, $body );
	}

	/**
	 * Whether a body carries block source, i.e. at least one block delimiter.
	 *
	 * @param string $body The post body.
	 * @return bool
	 */
	private function has_block_delimiter( string $body ): bool {
		return false !== strpos( $body, self::BLOCK_DELIMITER );
	}
}
