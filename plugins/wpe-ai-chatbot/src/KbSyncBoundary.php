<?php
/**
 * Calls into the shared kb-sync singleton used by grounding status and Connect.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

use WPE\AI\KnowledgeBase\Sync\Plugin as SyncPlugin;

/**
 * Class KbSyncBoundary
 *
 * Supplies the kb-sync calls as callables so tests can replace any of them.
 */
final class KbSyncBoundary {

	/**
	 * The kb-sync calls, with any overrides applied.
	 *
	 * Keys: `collection_id`, `ensure_collection`, `sync_state`, `start_index`,
	 * `sync_enabled`, `enable_sync`.
	 *
	 * @since 0.14.0
	 * @param array<string,callable> $overrides Replacements, for tests.
	 * @return array<string,callable>
	 */
	public static function calls( array $overrides = array() ): array {
		return $overrides + array(
			'collection_id'     => static function (): string {
				return SyncPlugin::instance()->collections()->collection_id();
			},
			'ensure_collection' => static function () {
				return SyncPlugin::instance()->collections()->ensure_for_reconnect();
			},
			'sync_state'        => static function (): string {
				return SyncPlugin::instance()->sync_engine()->status()->state();
			},
			'start_index'       => static function (): void {
				SyncPlugin::instance()->sync_engine()->trigger( true );
			},
			'sync_enabled'      => static function (): bool {
				return SyncPlugin::instance()->is_enabled();
			},
			'enable_sync'       => static function (): void {
				SyncPlugin::instance()->set_enabled( true );
			},
		);
	}
}
