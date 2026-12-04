<?php
/**
 * Shows what the knowledge base holds for one post (debug panel).
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Puts side by side, for one post: the document the gateway stores, its
 * indexed elements (which document fetch never returns, so they are read
 * through the listing), and the document this plugin would send now, with a
 * verdict on whether the two still match. Debug builds only.
 *
 * @since 0.4.0
 */
final class DocumentInspector {

	/**
	 * Gateway transport.
	 *
	 * @var RestClient
	 */
	private $client;

	/**
	 * Collection binding.
	 *
	 * @var CollectionManager
	 */
	private $collections;

	/**
	 * Document builder for the local copy.
	 *
	 * @var DocumentBuilder
	 */
	private $builder;

	/**
	 * Constructor.
	 *
	 * @param RestClient        $client      Gateway transport.
	 * @param CollectionManager $collections Collection binding.
	 * @param DocumentBuilder   $builder     Document builder.
	 */
	public function __construct( RestClient $client, CollectionManager $collections, DocumentBuilder $builder ) {
		$this->client      = $client;
		$this->collections = $collections;
		$this->builder     = $builder;
	}

	/**
	 * Inspect one post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return array<string, mixed> Inspection, or an error descriptor.
	 */
	public function inspect( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return self::error( 'post_not_found', __( 'No post has that ID.', 'wpe-kb-sync' ) );
		}

		$binding       = $this->collections->binding();
		$collection_id = (string) $binding['collection_id'];
		if ( '' === $collection_id ) {
			return self::error( 'no_collection', __( 'This site has no knowledge base collection yet.', 'wpe-kb-sync' ) );
		}

		$document_id = DocumentBuilder::document_id( $post );
		$local       = $this->local_document( $post );
		$indexed     = $this->client->get_document( $collection_id, $document_id );
		$elements    = $this->indexed_elements( $collection_id, $post );

		return array(
			'post_id'          => $post_id,
			'document_id'      => $document_id,
			'collection_id'    => $collection_id,
			'in_sync'          => self::in_sync( $indexed, $elements, $local ),
			'indexed'          => is_wp_error( $indexed ) ? self::wp_error( $indexed ) : $indexed,
			'indexed_elements' => $elements,
			'local'            => $local,
		);
	}

	/**
	 * The document the plugin would send now, built as the sync builds it:
	 * as an anonymous visitor, so private content cannot leak in.
	 *
	 * @param WP_Post $post The post.
	 *
	 * @return array<string, mixed> Document, or an error descriptor.
	 */
	private function local_document( WP_Post $post ): array {
		$previous = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			return $this->builder->build( $post );
		} catch ( \Throwable $e ) {
			return self::error( 'build_failed', get_class( $e ) . ': ' . $e->getMessage() );
		} finally {
			wp_set_current_user( $previous );
		}
	}

	/**
	 * The post's indexed elements, read through the listing.
	 *
	 * @param string  $collection_id Collection ID.
	 * @param WP_Post $post          The post.
	 *
	 * @return array<string, mixed> Elements and their truncation, or an error descriptor.
	 */
	private function indexed_elements( string $collection_id, WP_Post $post ): array {
		$page = $this->client->list_documents(
			$collection_id,
			array(
				'fields'   => array( 'elements' ),
				'post_ids' => array( (int) $post->ID ),
				'filters'  => array( 'type' => array( (string) $post->post_type ) ),
				'limit'    => 1,
			)
		);
		if ( is_wp_error( $page ) ) {
			return self::wp_error( $page );
		}

		$rows = isset( $page['documents'] ) && is_array( $page['documents'] ) ? $page['documents'] : array();
		$row  = isset( $rows[0] ) && is_array( $rows[0] ) ? $rows[0] : array();
		if ( isset( $page['error'] ) || array() === $row ) {
			return self::error( 'not_indexed', __( 'The knowledge base has no document for this post.', 'wpe-kb-sync' ) );
		}

		$elements = isset( $row['elements'] ) && is_array( $row['elements'] ) ? $row['elements'] : array();

		return array(
			'count'     => count( $elements ),
			// The listing shows at most 50 elements per row.
			'truncated' => ! empty( $row['elements_truncated'] ),
			'elements'  => $elements,
		);
	}

	/**
	 * Whether the stored document still matches what the plugin would send.
	 *
	 * @param array<string, mixed>|\WP_Error $indexed  Stored document.
	 * @param array<string, mixed>           $elements Indexed elements.
	 * @param array<string, mixed>           $local    Local document.
	 *
	 * @return array<string, bool|null> Per part: true, false, or null when it cannot be told.
	 */
	private static function in_sync( $indexed, array $elements, array $local ): array {
		$content = null;
		if ( is_array( $indexed ) && isset( $indexed['content_hash'], $local['content'] ) ) {
			$content = hash( 'sha256', (string) $local['content'] ) === (string) $indexed['content_hash'];
		}

		$element_match = null;
		if ( isset( $elements['elements'], $local['elements'] ) && empty( $elements['truncated'] ) ) {
			$element_match = self::canonical( $elements['elements'] ) === self::canonical( (array) $local['elements'] );
		}

		return array(
			'content'  => $content,
			'elements' => $element_match,
		);
	}

	/**
	 * Elements as sorted canonical JSON strings, whatever their key order.
	 *
	 * @param array<int, mixed> $elements Elements.
	 *
	 * @return string[]
	 */
	private static function canonical( array $elements ): array {
		$out = array();
		foreach ( $elements as $element ) {
			// The gateway returns a one-item keyword list as a plain string.
			if ( is_array( $element ) && isset( $element['ext']['keyword'] ) && is_array( $element['ext']['keyword'] ) ) {
				foreach ( $element['ext']['keyword'] as $name => $value ) {
					if ( is_array( $value ) && 1 === count( $value ) ) {
						$element['ext']['keyword'][ $name ] = reset( $value );
					}
				}
			}
			$out[] = (string) wp_json_encode( CollectionMetadataNormalizer::canonicalize( $element ) );
		}
		sort( $out, SORT_STRING );

		return $out;
	}

	/**
	 * An error descriptor from a WP_Error.
	 *
	 * @param \WP_Error $error The error.
	 *
	 * @return array{error: string, message: string}
	 */
	private static function wp_error( \WP_Error $error ): array {
		return self::error( (string) $error->get_error_code(), $error->get_error_message() );
	}

	/**
	 * An error descriptor.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 *
	 * @return array{error: string, message: string}
	 */
	private static function error( string $code, string $message ): array {
		return array(
			'error'   => $code,
			'message' => $message,
		);
	}
}
