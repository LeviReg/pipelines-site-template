<?php
/**
 * Rewrites `<a>` tags in stored post content; the returned string differs only in the touched tags.
 *
 * Plain class, not an ability: the registrar would otherwise try to register
 * it. PostBatch calls it for the `links` action.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class LinkPatcher
 *
 * @since 0.26.0
 */
final class LinkPatcher {

	/**
	 * Fix links in one post's stored content.
	 *
	 * @since 0.26.0
	 *
	 * @param string               $content Stored post_content.
	 * @param array<string, mixed> $patch   Validated patch: operation, find, replace.
	 * @return string|\WP_Error The new content, or an error coded no_match, already_matches,
	 *                          url_in_block_attributes, url_rejected or block_markup_changed.
	 */
	public function patch( string $content, array $patch ) {
		$replace_url = 'replace_url' === $patch['operation'];
		$blocks      = parse_blocks( $content );
		if ( $replace_url && $this->in_block_attributes( $blocks, (string) $patch['find'] ) ) {
			return $this->block_attributes_error();
		}

		$site_host = $this->host_key( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$matched   = 0;
		$changed   = 0;
		$processor = new \WP_HTML_Tag_Processor( $content );
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) ) {
				continue;
			}
			$result = $replace_url
				? $this->replace_href( $processor, trim( $href ), $patch )
				: $this->open_in_new_tab( $processor, trim( $href ), $site_host, $blocks );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$matched += (int) ( 'none' !== $result );
			$changed += (int) ( 'changed' === $result );
		}

		if ( 0 === $matched ) {
			return new \WP_Error( 'no_match', __( 'No matching link found in the post content.', 'power' ) );
		}
		if ( 0 === $changed ) {
			return new \WP_Error( 'already_matches', __( 'The matching links already have the requested values.', 'power' ) );
		}

		$updated = $this->preserved_delimiters( $content, $processor->get_updated_html() );
		// Untested defence in depth: the tag processor does not edit comments, so no test input can change a delimiter.
		if ( null === $updated ) {
			return new \WP_Error( 'block_markup_changed', __( 'The edit would have changed block comment markup, so the post was not changed.', 'power' ) );
		}

		return $updated;
	}

	/**
	 * Swap the current link's href when it is exactly the one to find.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Processor positioned on a link.
	 * @param string                 $href      Trimmed, decoded href.
	 * @param array<string, mixed>   $patch     Validated patch.
	 * @return string|\WP_Error none or changed.
	 */
	private function replace_href( \WP_HTML_Tag_Processor $processor, string $href, array $patch ) {
		if ( $href !== $patch['find'] ) {
			return 'none';
		}
		// Untested defence in depth: set_attribute() returns false only when esc_url() empties a non-empty value,
		// which PostBatchInput's replacement check already refuses, and the test esc_url() stub never empties.
		if ( ! $processor->set_attribute( 'href', (string) $patch['replace'] ) ) {
			return new \WP_Error( 'url_rejected', __( 'WordPress refused the new URL for a link in this post, so the post was not changed.', 'power' ) );
		}

		return 'changed';
	}

	/**
	 * Make the current link open in a new tab when it points at another site.
	 *
	 * @param \WP_HTML_Tag_Processor           $processor Processor positioned on a link.
	 * @param string                           $href      Trimmed, decoded href.
	 * @param string                           $site_host Site host without a leading www.
	 * @param array<int, array<string, mixed>> $blocks    Parsed blocks of the post.
	 * @return string|\WP_Error none, matched (already opens in a new tab) or changed.
	 */
	private function open_in_new_tab( \WP_HTML_Tag_Processor $processor, string $href, string $site_host, array $blocks ) {
		if ( ! $this->is_external( $href, $site_host ) ) {
			return 'none';
		}
		$edit = $this->new_tab_edit( $processor );
		if ( ! $edit['target'] && ! $edit['rel'] ) {
			return 'matched';
		}
		// A block that keeps this URL in its settings would be invalidated by editing its link tag.
		if ( $this->in_block_attributes( $blocks, $href ) ) {
			return $this->block_attributes_error();
		}
		if ( $edit['target'] ) {
			$processor->set_attribute( 'target', '_blank' );
		}
		if ( $edit['rel'] ) {
			$processor->set_attribute( 'rel', implode( ' ', array_merge( $edit['tokens'], array( 'noopener' ) ) ) );
		}

		return 'changed';
	}

	/**
	 * The refusal for a URL that blocks store in their settings.
	 *
	 * @return \WP_Error
	 */
	private function block_attributes_error(): \WP_Error {
		return new \WP_Error( 'url_in_block_attributes', __( 'That URL is stored in block settings, so the post was not changed. Edit the block in the editor instead.', 'power' ) );
	}

	/**
	 * What the current external link still needs to open in a new tab.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Processor positioned on an external link.
	 * @return array{target: bool, rel: bool, tokens: string[]} Whether target and rel need setting, and the current rel tokens.
	 */
	private function new_tab_edit( \WP_HTML_Tag_Processor $processor ): array {
		$target = $processor->get_attribute( 'target' );
		$rel    = $processor->get_attribute( 'rel' );
		$tokens = is_string( $rel ) ? preg_split( '/\s+/', trim( $rel ), -1, PREG_SPLIT_NO_EMPTY ) : array();
		$tokens = false === $tokens ? array() : $tokens;

		return array(
			'target' => ! is_string( $target ) || '_blank' !== strtolower( trim( $target ) ),
			'rel'    => ! in_array( 'noopener', array_map( 'strtolower', $tokens ), true ),
			'tokens' => $tokens,
		);
	}

	/**
	 * The edited content, or null if any block delimiter differs from the original.
	 *
	 * A backstop: the tag processor does not edit comments today.
	 *
	 * @param string $content Original content.
	 * @param string $updated Edited content.
	 * @return string|null
	 */
	private function preserved_delimiters( string $content, string $updated ): ?string {
		return $this->delimiters( $content ) === $this->delimiters( $updated ) ? $updated : null;
	}

	/**
	 * Whether an href is an absolute http(s) or protocol-relative link to a different host than the site.
	 *
	 * @param string $href      Trimmed, decoded href.
	 * @param string $site_host Site host without a leading www.
	 * @return bool
	 */
	private function is_external( string $href, string $site_host ): bool {
		if ( 1 !== preg_match( '#^(?:https?:)?//#i', $href ) ) {
			return false;
		}
		$host = wp_parse_url( 0 === strpos( $href, '//' ) ? 'https:' . $href : $href, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}

		return $this->host_key( $host ) !== $site_host;
	}

	/**
	 * Lowercase ASCII (punycode) host with a leading www. removed, so www and apex hosts compare equal.
	 *
	 * @param string $host Host name.
	 * @return string
	 */
	private function host_key( string $host ): string {
		if ( function_exists( 'idn_to_ascii' ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			$host  = is_string( $ascii ) && '' !== $ascii ? $ascii : $host;
		}
		$host = strtolower( $host );

		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Whether any block's attributes, at any depth, contain the URL.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param string                           $find   URL to look for.
	 * @return bool
	 */
	private function in_block_attributes( array $blocks, string $find ): bool {
		$flags   = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		$needles = array( $find );
		$escaped = substr( (string) wp_json_encode( $find, $flags ), 1, -1 );
		if ( $escaped !== $find ) {
			$needles[] = $escaped;
		}
		foreach ( $blocks as $block ) {
			$encoded = wp_json_encode( $block['attrs'] ?? array(), $flags );
			// Deliberately a substring match so it errs towards refusing; the JSON-escaped form of the URL is checked too, for a " or \.
			if ( is_string( $encoded ) ) {
				foreach ( $needles as $needle ) {
					if ( false !== strpos( $encoded, $needle ) ) {
						return true;
					}
				}
			}
			if ( ! empty( $block['innerBlocks'] ) && $this->in_block_attributes( $block['innerBlocks'], $find ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every block delimiter comment, in document order.
	 *
	 * @param string $content Post content.
	 * @return string[]
	 */
	private function delimiters( string $content ): array {
		preg_match_all( '/<!--\s+\/?wp:[^>]*?-->/', $content, $matches );

		return $matches[0];
	}
}
