<?php
/**
 * Knowledge Base sync status value object.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable snapshot of the sync engine's progress.
 *
 * This is the single shape returned by the `wpe/ai/knowledgebase/index_status`
 * filter and the `wpe/ai/knowledgebase/trigger_index` action, and consumed by the
 * settings REST status endpoint.
 *
 * @since 0.1.0
 */
class Status {

	/**
	 * No sync has run, or the index is empty.
	 *
	 * @var string
	 */
	const STATE_IDLE = 'idle';

	/**
	 * A sync is currently running.
	 *
	 * @var string
	 */
	const STATE_IN_PROGRESS = 'in_progress';

	/**
	 * The most recent sync completed successfully.
	 *
	 * @var string
	 */
	const STATE_FINISHED = 'finished';

	/**
	 * The most recent sync ended in an error.
	 *
	 * @var string
	 */
	const STATE_ERROR = 'error';

	/**
	 * Largest progress percentage.
	 *
	 * @var int
	 */
	const PROGRESS_COMPLETE = 100;

	/**
	 * One of the STATE_* constants.
	 *
	 * @var string
	 */
	private $state;

	/**
	 * Number of items indexed so far in the current/last run.
	 *
	 * @var int
	 */
	private $items_indexed;

	/**
	 * Total number of items the current/last run will process.
	 *
	 * @var int
	 */
	private $total;

	/**
	 * Unix timestamp (GMT) of the last state change.
	 *
	 * @var int
	 */
	private $timestamp;

	/**
	 * Number of items rejected by the gateway in the current/last run.
	 *
	 * @var int
	 */
	private $items_rejected;

	/**
	 * Optional human-readable, already-translated status message.
	 *
	 * @var string
	 */
	private $message;

	/**
	 * Posts recorded as not indexed, once a sync has settled.
	 *
	 * @var int
	 */
	private $failed_documents;

	/**
	 * Whether more posts failed than are recorded, so the count is a minimum.
	 *
	 * @var bool
	 */
	private $failed_documents_more;

	/**
	 * Constructor.
	 *
	 * @param string $state          One of the STATE_* constants.
	 * @param int    $items_indexed  Items indexed so far.
	 * @param int    $total          Total items to process.
	 * @param int    $timestamp      Unix timestamp (GMT) of the snapshot.
	 * @param string $message        Optional translated status message.
	 * @param int    $items_rejected Items rejected by the gateway.
	 */
	public function __construct( string $state, int $items_indexed, int $total, int $timestamp, string $message = '', int $items_rejected = 0 ) {
		$this->state          = $state;
		$this->items_indexed  = max( 0, $items_indexed );
		$this->total          = max( 0, $total );
		$this->timestamp      = $timestamp;
		$this->message        = $message;
		$this->items_rejected = max( 0, $items_rejected );

		$this->failed_documents      = 0;
		$this->failed_documents_more = false;
	}

	/**
	 * A copy that also reports the posts recorded as not indexed.
	 *
	 * @since 0.4.0
	 *
	 * @param int  $count Posts recorded as not indexed.
	 * @param bool $more  Whether more failed than are recorded.
	 *
	 * @return self
	 */
	public function with_failed_documents( int $count, bool $more ): self {
		$copy                        = clone $this;
		$copy->failed_documents      = max( 0, $count );
		$copy->failed_documents_more = $more;

		return $copy;
	}

	/**
	 * The idle (never-run) status.
	 *
	 * @return self
	 */
	public static function idle(): self {
		return new self( self::STATE_IDLE, 0, 0, 0, '' );
	}

	/**
	 * Current state.
	 *
	 * @return string
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * Items indexed so far.
	 *
	 * @return int
	 */
	public function items_indexed(): int {
		return $this->items_indexed;
	}

	/**
	 * Items rejected by the gateway.
	 *
	 * @return int
	 */
	public function items_rejected(): int {
		return $this->items_rejected;
	}

	/**
	 * Total items to process.
	 *
	 * @return int
	 */
	public function total(): int {
		return $this->total;
	}

	/**
	 * Timestamp of the snapshot.
	 *
	 * @return int
	 */
	public function timestamp(): int {
		return $this->timestamp;
	}

	/**
	 * Translated status message.
	 *
	 * @return string
	 */
	public function message(): string {
		return $this->message;
	}

	/**
	 * Posts recorded as not indexed, once a sync has settled.
	 *
	 * @since 0.4.0
	 *
	 * @return int
	 */
	public function failed_documents(): int {
		return $this->failed_documents;
	}

	/**
	 * Whether more posts failed than {@see self::failed_documents()} counts.
	 *
	 * @since 0.4.0
	 *
	 * @return bool
	 */
	public function failed_documents_more(): bool {
		return $this->failed_documents_more;
	}

	/**
	 * Progress as a whole percentage between 0 and 100.
	 *
	 * @return int
	 */
	public function progress(): int {
		if ( self::STATE_FINISHED === $this->state ) {
			return self::PROGRESS_COMPLETE;
		}

		if ( $this->total <= 0 ) {
			return 0;
		}

		$percent = (int) floor( ( $this->items_indexed / $this->total ) * self::PROGRESS_COMPLETE );

		return min( self::PROGRESS_COMPLETE, max( 0, $percent ) );
	}

	/**
	 * Serialise for storage or REST output.
	 *
	 * @return array<string, int|string|bool> Serialised status.
	 */
	public function to_array(): array {
		return array(
			'status'                => $this->state,
			'progress'              => $this->progress(),
			'items_indexed'         => $this->items_indexed,
			'items_rejected'        => $this->items_rejected,
			'total'                 => $this->total,
			'timestamp'             => $this->timestamp,
			'message'               => $this->message,
			'failed_documents'      => $this->failed_documents,
			'failed_documents_more' => $this->failed_documents_more,
		);
	}

	/**
	 * Rehydrate from a stored array.
	 *
	 * @param array<string, mixed> $data Serialised status (as produced by to_array()).
	 *
	 * @return self
	 */
	public static function from_array( array $data ): self {
		$status = new self(
			isset( $data['status'] ) ? (string) $data['status'] : self::STATE_IDLE,
			isset( $data['items_indexed'] ) ? (int) $data['items_indexed'] : 0,
			isset( $data['total'] ) ? (int) $data['total'] : 0,
			isset( $data['timestamp'] ) ? (int) $data['timestamp'] : 0,
			isset( $data['message'] ) ? (string) $data['message'] : '',
			isset( $data['items_rejected'] ) ? (int) $data['items_rejected'] : 0
		);

		return $status->with_failed_documents(
			isset( $data['failed_documents'] ) ? (int) $data['failed_documents'] : 0,
			! empty( $data['failed_documents_more'] )
		);
	}
}
