<?php
/**
 * The agent retry flag.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class AgentSyncFlag
 *
 * Set when the agent may not match the settings; the next save retries and
 * grounding status reports drift. Holds a unique token so a finishing sync
 * clears only the flag it saw, never one set meanwhile.
 */
final class AgentSyncFlag {

	/**
	 * Option holding the flag token.
	 *
	 * @var string
	 */
	const OPTION = 'wpe_ai_chatbot_agent_sync_pending';

	/**
	 * Whether a previous write left the agent possibly out of sync.
	 *
	 * @since 0.14.0
	 * @return bool
	 */
	public static function is_set(): bool {
		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * Flags the agent as possibly out of sync with a fresh token.
	 *
	 * @since 0.14.0
	 * @return string The token written.
	 */
	public static function mark(): string {
		$value = time() . ':' . bin2hex( random_bytes( 8 ) );
		update_option( self::OPTION, $value, false );

		return $value;
	}

	/**
	 * Reads the raw token from the database, bypassing the option cache.
	 *
	 * @since 0.14.0
	 * @return string|null
	 */
	public static function read(): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cached value may predate the lock.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Clears the flag only if it still holds the given token.
	 *
	 * @since 0.14.0
	 * @param string $value Token the caller saw.
	 * @return void
	 */
	public static function clear( string $value ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-delete.
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::OPTION,
				'option_value' => $value,
			),
			array( '%s', '%s' )
		);
		wp_cache_delete( self::OPTION, 'options' );
	}
}
