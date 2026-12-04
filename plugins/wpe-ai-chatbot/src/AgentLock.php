<?php
/**
 * Cross-request lock around gateway agent writes.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class AgentLock
 *
 * An options-row lock taken with INSERT IGNORE, the only atomic acquire
 * available (add_option() uses ON DUPLICATE KEY UPDATE). Re-entrant within
 * one instance, so a save that holds it can run AgentSync inside it.
 */
final class AgentLock {

	/**
	 * Option row holding `<timestamp>:<token>` while the lock is held.
	 *
	 * @var string
	 */
	const OPTION = 'wpe_ai_chatbot_agent_lock';

	/**
	 * Seconds before a held lock is treated as abandoned, so a crashed request
	 * blocks agent writes for at most this long. Covers a normal sync (two
	 * gateway calls) and 404 recovery (up to seven) at the 15 s timeout; a
	 * save can add a status read. Only a run of slow but successful calls can
	 * outlast it, in which case a second writer may overlap and the last
	 * write wins.
	 *
	 * @var int
	 */
	const TTL = 120;

	/**
	 * Stored value written by this instance, or empty when not held.
	 *
	 * @var string
	 */
	private string $value = '';

	/**
	 * Nested acquire count for this instance.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Takes the lock, or joins it when this instance already holds it.
	 *
	 * @since 0.14.0
	 * @return bool True when held after the call.
	 */
	public function acquire(): bool {
		if ( $this->depth > 0 ) {
			++$this->depth;
			return true;
		}

		$existing = $this->read();
		if ( null !== $existing && ( self::is_live( $existing ) || ! $this->delete_value( $existing ) ) ) {
			return false;
		}

		global $wpdb;

		$value = time() . ':' . bin2hex( random_bytes( 16 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE is the only atomic acquire.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::OPTION,
				$value
			)
		);
		if ( ! $inserted ) {
			return false;
		}

		$this->value = $value;
		$this->depth = 1;

		return true;
	}

	/**
	 * Leaves the lock; the outermost release deletes it if still ours.
	 *
	 * @since 0.14.0
	 * @return void
	 */
	public function release(): void {
		if ( 0 === $this->depth ) {
			return;
		}

		--$this->depth;
		if ( $this->depth > 0 ) {
			return;
		}

		$this->delete_value( $this->value );
		$this->value = '';
	}

	/**
	 * Whether this instance currently holds the lock.
	 *
	 * @since 0.14.0
	 * @return bool
	 */
	public function held(): bool {
		return $this->depth > 0;
	}

	/**
	 * Whether another request holds a live lock.
	 *
	 * @since 0.14.0
	 * @return bool
	 */
	public function held_elsewhere(): bool {
		$existing = $this->read();

		return null !== $existing && $existing !== $this->value && self::is_live( $existing );
	}

	/**
	 * Reads the lock row directly, bypassing a possibly stale notoptions cache.
	 *
	 * @return string|null
	 */
	private function read(): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bypass notoptions cache under persistent object caches.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Deletes the lock row only when it still holds the given value.
	 *
	 * @param string $value Expected stored value.
	 * @return bool Whether a row was deleted.
	 */
	private function delete_value( string $value ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-delete.
		$deleted = $wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::OPTION,
				'option_value' => $value,
			),
			array( '%s', '%s' )
		);
		wp_cache_delete( self::OPTION, 'options' );

		return 1 === (int) $deleted;
	}

	/**
	 * Whether a stored value is within the TTL, in either direction, so a
	 * clock jump can never wedge the lock.
	 *
	 * @param string $value Stored `<timestamp>:<token>`.
	 * @return bool
	 */
	private static function is_live( string $value ): bool {
		$timestamp = (int) explode( ':', $value )[0];

		return abs( time() - $timestamp ) <= self::TTL;
	}
}
