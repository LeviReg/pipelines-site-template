<?php
/**
 * Power connection milestone telemetry.
 *
 * @package WPE\AI\Auth
 */

declare( strict_types = 1 );

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Records when a site first connects to Power and when its connection state
 * last changed, for collection by WP Data Collector.
 *
 * Stored as one non-autoloaded option:
 * `{ connected: bool, first_connected_at: int|null, updated_at: int }`, with
 * timestamps as Unix epoch seconds (UTC). `first_connected_at` is write-once:
 * disconnects — including copy detection and revocation, which all run through
 * Core::clear_registration() — never reset it.
 *
 * State is captured by explicit record() calls at the registration write sites
 * plus an admin_init reconcile, rather than by option hooks. The chatbot's
 * EnableMilestones uses option hooks because its source is a single settings
 * option; connection state here is derived from two options written together,
 * so hooking either one would fire mid-update on an inconsistent pair.
 *
 * @since 1.11.0
 */
class ConnectionMilestones {

	/**
	 * Option holding the milestone record.
	 */
	const OPTION = 'wpe_auth_connection_milestones';

	/**
	 * Registers the wp-admin reconcile.
	 *
	 * Connection changes are observable on admin_init — connecting and
	 * disconnecting both happen in wp-admin — and hooking there keeps this
	 * option read out of front-end requests.
	 *
	 * @since 1.11.0
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_init', array( self::class, 'reconcile' ) );
	}

	/**
	 * Records the currently observed connection state.
	 *
	 * Backfills installs that were connected before this option existed, and
	 * catches changes made before these hooks load (e.g. key migrations at
	 * plugins_loaded:0). A backfilled first_connected_at is the observation time.
	 *
	 * @since 1.11.0
	 * @return void
	 */
	public static function reconcile(): void {
		self::record( self::is_connected() );
	}

	/**
	 * Whether the site currently holds a Power registration.
	 *
	 * Delegates to the library's canonical predicate so milestone telemetry can
	 * never disagree with what the rest of the plugin calls "connected".
	 *
	 * @since 1.11.0
	 * @return bool
	 */
	public static function is_connected(): bool {
		return wpe_auth_is_connected();
	}

	/**
	 * Records a connection state, touching timestamps only when the state changes.
	 *
	 * @since 1.11.0
	 * @param bool     $connected Observed connection state.
	 * @param int|null $now       Unix timestamp (UTC); defaults to time().
	 * @return void
	 */
	public static function record( bool $connected, ?int $now = null ): void {
		$stored = self::get();
		if ( null !== $stored && $stored['connected'] === $connected ) {
			return;
		}

		$now   = null === $now ? time() : $now;
		$first = null === $stored ? null : $stored['first_connected_at'];
		if ( $connected && null === $first ) {
			$first = $now;
		}

		update_option(
			self::OPTION,
			array(
				'connected'          => $connected,
				'first_connected_at' => $first,
				'updated_at'         => $now,
			),
			false
		);
	}

	/**
	 * Returns the stored record, or null when missing or malformed.
	 *
	 * @since 1.11.0
	 * @return array{connected: bool, first_connected_at: int|null, updated_at: int}|null
	 */
	public static function get(): ?array {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['connected'], $stored['updated_at'] )
			|| ! is_bool( $stored['connected'] ) || ! is_int( $stored['updated_at'] ) ) {
			return null;
		}

		$first = $stored['first_connected_at'] ?? null;

		return array(
			'connected'          => $stored['connected'],
			'first_connected_at' => is_int( $first ) ? $first : null,
			'updated_at'         => $stored['updated_at'],
		);
	}
}
