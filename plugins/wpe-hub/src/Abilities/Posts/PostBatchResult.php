<?php
/**
 * Bounded batch-write responses that never omit mutation outcomes.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Posts;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostBatchResult
 *
 * @since 0.21.0
 */
final class PostBatchResult {

	/**
	 * Maximum bytes of an individual diagnostic string.
	 *
	 * @since 0.21.0
	 *
	 * @var int
	 */
	const MAX_STRING_BYTES = 200;

	/**
	 * Shared result contract.
	 *
	 * @since 0.21.0
	 *
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		return array(
			'type'       => 'object',
			'required'   => array( 'action', 'requested_count', 'changed_count', 'unchanged_count', 'failed_count', 'results', 'diagnostics_truncated' ),
			'properties' => array(
				'action'                => array(
					'type' => 'string',
					'enum' => array( 'set', 'replace', 'links' ),
				),
				'requested_count'       => array( 'type' => 'integer' ),
				'changed_count'         => array( 'type' => 'integer' ),
				'unchanged_count'       => array( 'type' => 'integer' ),
				'failed_count'          => array( 'type' => 'integer' ),
				'results'               => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'required'   => array( 'id', 'outcome', 'reason', 'not_applied', 'not_applied_count', 'diagnostics_truncated' ),
						'properties' => array(
							'id'                    => array( 'type' => 'integer' ),
							'outcome'               => array(
								'type' => 'string',
								'enum' => array( 'changed', 'unchanged', 'failed' ),
							),
							'reason'                => array( 'type' => 'string' ),
							'not_applied'           => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
							'not_applied_count'     => array( 'type' => 'integer' ),
							'diagnostics_truncated' => array( 'type' => 'boolean' ),
							'message'               => array( 'type' => 'string' ),
							'partial'               => array(
								'type'        => 'boolean',
								'description' => __( 'A failed operation may already have applied some changes. No rollback was performed; inspect current state before retrying.', 'power' ),
							),
						),
					),
				),
				'diagnostics_truncated' => array(
					'type'        => 'boolean',
					'description' => __( 'Some diagnostics were shortened to fit the response. Every ID, outcome and exact not_applied_count is preserved. Do not retry changed IDs to retrieve missing diagnostics.', 'power' ),
				),
				'diagnostics_error'     => array( 'type' => 'string' ),
				'message'               => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Tally all outcomes and bound the complete encoded envelope.
	 *
	 * @since 0.21.0
	 *
	 * @param string                           $action Internal operation.
	 * @param array<int, array<string, mixed>> $results One result for each unique ID.
	 * @return array<string, mixed>
	 */
	public function envelope( string $action, array $results ): array {
		$tally = array(
			'changed'   => 0,
			'unchanged' => 0,
			'failed'    => 0,
		);
		foreach ( $results as $result ) {
			++$tally[ $result['outcome'] ];
		}
		$envelope = array(
			'action'                => $action,
			'requested_count'       => count( $results ),
			'changed_count'         => $tally['changed'],
			'unchanged_count'       => $tally['unchanged'],
			'failed_count'          => $tally['failed'],
			'results'               => $results,
			'diagnostics_truncated' => false,
			'message'               => sprintf(
				/* translators: 1: changed posts, 2: unchanged posts, 3: failed posts, 4: requested posts */
				__( '%1$d changed, %2$d unchanged, %3$d failed, of %4$d posts requested.', 'power' ),
				$tally['changed'],
				$tally['unchanged'],
				$tally['failed'],
				count( $results )
			),
		);
		return $this->bound( $envelope );
	}

	/**
	 * Reduce diagnostics geometrically without dropping results after writes.
	 *
	 * @param array<string, mixed> $envelope Full mutation summary.
	 * @return array<string, mixed>
	 */
	private function bound( array $envelope ): array {
		$envelope['diagnostics_truncated'] = strlen( $envelope['message'] ) > self::MAX_STRING_BYTES;
		$envelope['message']               = mb_strcut( $envelope['message'], 0, self::MAX_STRING_BYTES, 'UTF-8' );
		$limit                             = PostBatch::MAX_NOT_APPLIED;
		do {
			foreach ( $envelope['results'] as &$result ) {
				$result                            = $this->bound_result( $result, $limit );
				$envelope['diagnostics_truncated'] = $envelope['diagnostics_truncated'] || $result['diagnostics_truncated'];
			}
			unset( $result );
			$encoded = wp_json_encode( $envelope );
			if ( false === $encoded ) {
				return $this->without_diagnostics( $envelope, 'encoding_failed' );
			}
			if ( strlen( $encoded ) <= PostListProjection::MAX_RESPONSE_BYTES ) {
				return $envelope;
			}
			if ( 0 === $limit ) {
				return $this->without_diagnostics( $envelope, 'diagnostics_too_large' );
			}
			$limit = intdiv( $limit, 2 );
		} while ( true );
	}

	/**
	 * Bound one result while retaining its earlier truncation flags.
	 *
	 * @param array<string, mixed> $result Post outcome and diagnostics.
	 * @param int                  $limit Diagnostic entry limit.
	 * @return array<string, mixed>
	 */
	private function bound_result( array $result, int $limit ): array {
		$truncated = count( $result['not_applied'] ) < $result['not_applied_count'];
		foreach ( $result['not_applied'] as $entry ) {
			$truncated = $truncated || ! empty( $entry['values_truncated'] );
		}
		foreach ( array( 'reason', 'message' ) as $field ) {
			if ( isset( $result[ $field ] ) && strlen( $result[ $field ] ) > self::MAX_STRING_BYTES ) {
				$result[ $field ] = mb_strcut( $result[ $field ], 0, self::MAX_STRING_BYTES, 'UTF-8' );
				$truncated        = true;
			}
		}
		if ( count( $result['not_applied'] ) > $limit ) {
			$result['not_applied'] = array_slice( $result['not_applied'], 0, $limit );
			$truncated             = true;
		}
		$result['diagnostics_truncated'] = ! empty( $result['diagnostics_truncated'] ) || $truncated;
		return $result;
	}

	/**
	 * Explicit diagnostic failure, retaining every completed mutation outcome.
	 *
	 * @param array<string, mixed> $envelope Completed outcomes and counts.
	 * @param string               $error Bounded diagnostic error code.
	 * @return array<string, mixed>
	 */
	private function without_diagnostics( array $envelope, string $error ): array {
		foreach ( $envelope['results'] as &$result ) {
			$result['reason']                = 'diagnostics_unavailable';
			$result['not_applied']           = array();
			$result['diagnostics_truncated'] = true;
			unset( $result['message'] );
		}
		unset( $result );
		$envelope['diagnostics_truncated'] = true;
		$envelope['diagnostics_error']     = $error;
		$envelope['message']               = mb_strcut(
			__( 'Detailed diagnostics are unavailable. All post outcomes are preserved; do not retry changed IDs.', 'power' ),
			0,
			self::MAX_STRING_BYTES,
			'UTF-8'
		);
		return $envelope;
	}
}
