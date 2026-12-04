<?php
/**
 * The hook names kb-sync answered to before 0.4.0.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the released `wpe/knowledgebase/*` commands working now that kb-sync
 * listens on `wpe/ai/knowledgebase/*`: a plugin or site that still fires an
 * old name is forwarded to the new one, with a deprecation notice.
 *
 * Filters kb-sync applies, and actions it fires, run their old names through
 * apply_filters_deprecated() / do_action_deprecated() where they are called.
 * Remove this class with those calls in a later minor release.
 *
 * @since 0.4.0
 */
final class LegacyHooks {

	/**
	 * Lib version that renamed the hooks. _deprecated_hook() calls repeat it as
	 * a literal, which the output-escaping sniff accepts.
	 *
	 * @var string
	 */
	const RENAMED_IN = '0.4.0';

	/**
	 * Old command name => [bridge method, accepted args, new name].
	 *
	 * @var array<string, array{string, int, string}>
	 */
	const COMMANDS = array(
		'wpe/knowledgebase/trigger_index'        => array( 'trigger_index', 3, 'wpe/ai/knowledgebase/trigger_index' ),
		'wpe/knowledgebase/empty'                => array( 'empty_index', 1, 'wpe/ai/knowledgebase/empty' ),
		'wpe/knowledgebase/reconcile_collection' => array( 'reconcile_collection', 0, 'wpe/ai/knowledgebase/reconcile_collection' ),
	);

	/**
	 * The registered bridge, so a command fired under its new name can tell
	 * listeners on the old name.
	 *
	 * @var self|null
	 */
	private static $registered = null;

	/**
	 * Whether the bridge is forwarding an old name to the new one, so the
	 * new name's handler does not tell the old listeners a second time.
	 *
	 * @var bool
	 */
	private static $forwarding = false;

	/**
	 * Register the old command names.
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( self::COMMANDS as $old => list( $method, $accepted ) ) {
			add_action( $old, array( $this, $method ), 10, $accepted );
		}
		add_filter( 'wpe/knowledgebase/index_status', array( $this, 'index_status' ), 10, 1 );
		self::$registered = $this;
	}

	/**
	 * Tell listeners on a command's old name that it ran under its new name,
	 * with a deprecation notice, so a site watching the old name keeps seeing
	 * the syncs kb-sync starts itself. The bridge's own listener is detached
	 * meanwhile: it would forward the call back to the new name, and only
	 * other listeners should count towards the notice.
	 *
	 * @param string       $new_name The command's current name.
	 * @param array<mixed> $args     Its arguments.
	 *
	 * @return void
	 */
	public static function notify_old_listeners( string $new_name, array $args ): void {
		$bridge = self::$registered;
		if ( null === $bridge || self::$forwarding ) {
			return;
		}
		foreach ( self::COMMANDS as $old => list( $method, $accepted, $new ) ) {
			if ( $new !== $new_name ) {
				continue;
			}
			$detached = remove_action( $old, array( $bridge, $method ), 10 );
			try {
				do_action_deprecated( $old, array_slice( $args, 0, $accepted ), self::RENAMED_IN, $new );
			} finally {
				if ( $detached ) {
					add_action( $old, array( $bridge, $method ), 10, $accepted );
				}
			}
		}
	}

	/**
	 * Forward `wpe/knowledgebase/trigger_index`.
	 *
	 * @param mixed ...$args The action's arguments, passed on unchanged.
	 *
	 * @return void
	 */
	public function trigger_index( ...$args ): void {
		_deprecated_hook( 'wpe/knowledgebase/trigger_index', '0.4.0', 'wpe/ai/knowledgebase/trigger_index' );
		self::$forwarding = true;
		try {
			do_action( 'wpe/ai/knowledgebase/trigger_index', ...$args );
		} finally {
			self::$forwarding = false;
		}
	}

	/**
	 * Forward `wpe/knowledgebase/empty`.
	 *
	 * @param mixed ...$args The action's arguments, passed on unchanged.
	 *
	 * @return void
	 */
	public function empty_index( ...$args ): void {
		_deprecated_hook( 'wpe/knowledgebase/empty', '0.4.0', 'wpe/ai/knowledgebase/empty' );
		self::$forwarding = true;
		try {
			do_action( 'wpe/ai/knowledgebase/empty', ...$args );
		} finally {
			self::$forwarding = false;
		}
	}

	/**
	 * Forward `wpe/knowledgebase/reconcile_collection`.
	 *
	 * @return void
	 */
	public function reconcile_collection(): void {
		_deprecated_hook( 'wpe/knowledgebase/reconcile_collection', '0.4.0', 'wpe/ai/knowledgebase/reconcile_collection' );
		self::$forwarding = true;
		try {
			do_action( 'wpe/ai/knowledgebase/reconcile_collection' );
		} finally {
			self::$forwarding = false;
		}
	}

	/**
	 * Answer `wpe/knowledgebase/index_status` from the new read filter.
	 *
	 * @param mixed $status The incoming value; untyped because callers pass anything.
	 *
	 * @return mixed The status array from `wpe/ai/knowledgebase/index_status`.
	 */
	public function index_status( $status ) {
		_deprecated_hook( 'wpe/knowledgebase/index_status', '0.4.0', 'wpe/ai/knowledgebase/index_status' );

		return apply_filters( 'wpe/ai/knowledgebase/index_status', $status );
	}
}
