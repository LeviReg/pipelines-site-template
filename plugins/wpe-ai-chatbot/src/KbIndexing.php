<?php
/**
 * Knowledge Base indexing settings owned by the chatbot plugin.
 *
 * Post-type selection and the enable toggle live in chatbot settings; this class
 * exposes them to the kb-sync engine via the indexed_post_types filter and
 * reconciles the remote index when those settings change.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WPE\AI\KnowledgeBase\Sync\Plugin as SyncPlugin;
use WPE\AI\KnowledgeBase\Sync\Settings as SyncSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Applies chatbot KB settings to the kb-sync indexing contract.
 *
 * @since 0.4.0
 */
class KbIndexing {

	/**
	 * Allowed values for the post-type scope field.
	 *
	 * @var string[]
	 */
	const ALLOWED_SCOPES = array(
		'all_public',
		'selected',
	);

	/**
	 * Cron hook for deferred collection metadata refresh after a scope change.
	 *
	 * @var string
	 */
	const CRON_APPLY_INDEX_CHANGES = 'wpe_ai_chatbot_kb_apply_index_changes';

	/**
	 * Register the indexed-post-types filter and settings-save hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wpe/ai/knowledgebase/indexed_post_types', array( $this, 'filter_indexed_post_types' ), 20 );
		add_action( 'wpe_ai_chatbot_settings_saved', array( $this, 'on_settings_saved' ), 10, 2 );
		add_action( self::CRON_APPLY_INDEX_CHANGES, array( $this, 'apply_deferred_index_changes' ), 10, 2 );
	}

	/**
	 * Filter callback: add the post types selected in chatbot settings.
	 *
	 * Additive, never replacing: other plugins contribute their own types to
	 * the shared index. The chatbot's selection lives in its settings, which
	 * stay the source for its UI and retrieval scope.
	 *
	 * @param string[] $value Post types other callbacks want indexed.
	 *
	 * @return string[] Incoming slugs plus the chatbot's selection.
	 */
	public function filter_indexed_post_types( array $value ): array {
		return array_values(
			array_unique( array_merge( $value, self::retrieval_slugs_from( Settings::get_settings() ) ) )
		);
	}

	/**
	 * Reconcile kb-sync enable state and the index after chatbot settings save.
	 *
	 * @param array<string, mixed> $sanitized Persisted settings.
	 * @param array<string, mixed> $existing  Settings before this save.
	 *
	 * @return void
	 */
	public function on_settings_saved( array $sanitized, array $existing = array() ): void {
		// Without the previous settings there is nothing to diff.
		if ( array() === $existing ) {
			return;
		}

		if ( ! $this->kb_fields_changed( $sanitized, $existing ) ) {
			return;
		}

		$previous = self::retrieval_slugs_from( $existing );
		$selected = self::retrieval_slugs_from( $sanitized );
		$removed  = array_values( array_diff( $previous, $selected ) );
		$removed  = array_values(
			array_diff( $removed, $this->effective_indexed_slugs() )
		);

		$this->apply_index_changes(
			$removed,
			array_values( array_diff( $selected, $previous ) ),
			self::grounding_enabled_from( $sanitized )
		);
	}

	/**
	 * Resolve whether KB grounding is enabled from a settings snapshot.
	 *
	 * @param array<string, mixed> $settings Chatbot settings (stored shape).
	 *
	 * @return bool
	 */
	public static function grounding_enabled_from( array $settings ): bool {
		return (bool) ( $settings['kb_grounding_enabled'] ?? false );
	}

	/**
	 * Resolve indexed post-type slugs from a chatbot settings array.
	 *
	 * @param array<string, mixed> $settings Chatbot settings (stored shape).
	 *
	 * @return string[] Indexable post-type slugs.
	 */
	public static function indexed_slugs_from( array $settings ): array {
		$kb_settings = self::sync_settings();
		$scope       = self::sanitize_scope( (string) ( $settings['kb_post_type_scope'] ?? 'all_public' ) );

		if ( 'all_public' === $scope ) {
			return $kb_settings->default_slugs();
		}

		$raw = $settings['kb_selected_post_types'] ?? array();
		$raw = is_array( $raw ) ? $raw : array();

		return $kb_settings->resolve_slugs( $raw );
	}

	/**
	 * Resolve the post-type slugs the chatbot agent may retrieve from.
	 *
	 * The retrieval ceiling is always explicit because the shared index can be
	 * broader than the chatbot's own scope — Coworker unions all public types
	 * into it — so an unconstrained filter would answer from content the site
	 * owner never selected here.
	 *
	 * @param array<string, mixed> $settings Chatbot settings (stored shape).
	 *
	 * @return string[] Retrievable post-type slugs.
	 */
	public static function retrieval_slugs_from( array $settings ): array {
		return self::indexed_slugs_from( self::normalize_post_type_scope( $settings ) );
	}

	/**
	 * Drop unregistered selected slugs without widening scope.
	 *
	 * An emptied `selected` list must stay empty: collapsing it to `all_public`
	 * would retrieve every public type after the last chosen CPT disappears.
	 *
	 * @param array<string, mixed> $settings Chatbot settings (stored shape).
	 *
	 * @return array<string, mixed> Settings with a coherent scope/selection pair.
	 */
	public static function normalize_post_type_scope( array $settings ): array {
		$settings['kb_post_type_scope'] = self::sanitize_scope(
			(string) ( $settings['kb_post_type_scope'] ?? 'all_public' )
		);

		$settings['kb_selected_post_types'] = self::sanitize_selected_post_types( $settings['kb_selected_post_types'] ?? array() );

		return $settings;
	}

	/**
	 * Sanitize the post-type scope value.
	 *
	 * @param string $scope Raw scope.
	 *
	 * @return string One of {@see ALLOWED_SCOPES}.
	 */
	public static function sanitize_scope( string $scope ): string {
		$scope = sanitize_key( $scope );

		return in_array( $scope, self::ALLOWED_SCOPES, true ) ? $scope : 'all_public';
	}

	/**
	 * Sanitize the selected post-type slug list.
	 *
	 * Any offerable type is accepted, including private `show_ui` types: an
	 * explicit selection is the site owner opting that content in. Only the
	 * `all_public` scope is limited to public types.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return string[] Clean slugs.
	 */
	public static function sanitize_selected_post_types( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return self::sync_settings()->resolve_slugs( $value );
	}

	/**
	 * Whether any KB indexing field changed between two settings snapshots.
	 *
	 * @param array<string, mixed> $sanitized Persisted settings.
	 * @param array<string, mixed> $existing  Prior settings.
	 *
	 * @return bool
	 */
	private function kb_fields_changed( array $sanitized, array $existing ): bool {
		$was_enabled = self::grounding_enabled_from( $existing );
		$enabled     = self::grounding_enabled_from( $sanitized );

		if ( $was_enabled !== $enabled ) {
			return true;
		}

		return self::retrieval_slugs_from( $sanitized ) !== self::retrieval_slugs_from( $existing );
	}

	/**
	 * Reconcile the index after a KB settings change.
	 *
	 * @param string[] $removed Post types removed from the selection.
	 * @param string[] $added   Post types added to the selection.
	 * @param bool     $enabled Whether Chatbot grounding remains enabled.
	 *
	 * @return void
	 */
	private function apply_index_changes( array $removed, array $added, bool $enabled ): void {
		if ( ! empty( $added ) && $enabled ) {
			do_action( 'wpe/ai/knowledgebase/trigger_index', $added );
		}

		if ( ! empty( $removed ) || ! empty( $added ) ) {
			wp_schedule_single_event( time(), self::CRON_APPLY_INDEX_CHANGES, array( $removed, $added ) );
		}
	}

	/**
	 * Refresh collection metadata after an index scope change.
	 *
	 * Removed documents stay in the shared collection but cannot be retrieved
	 * because the agent's type filter is narrowed before this event is queued.
	 * Targeted deletion is intentionally omitted until the gateway can delete
	 * documents in bulk without racing a later save that re-adds the type.
	 *
	 * @param string[] $removed Post types removed from the selection.
	 * @param string[] $added   Post types added to the selection.
	 *
	 * @return void
	 */
	public function apply_deferred_index_changes( array $removed, array $added ): void {
		if ( ! empty( $removed ) || ! empty( $added ) ) {
			$this->sync()->collections()->refresh_metadata();
		}
	}

	/**
	 * The kb-sync settings helper (post-type catalog + slug sanitization).
	 *
	 * @return SyncSettings
	 */
	private static function sync_settings(): SyncSettings {
		return SyncPlugin::instance()->settings();
	}

	/**
	 * The kb-sync orchestrator.
	 *
	 * @return SyncPlugin
	 */
	private function sync(): SyncPlugin {
		return SyncPlugin::instance();
	}

	/**
	 * Post-type slugs indexed after all `wpe/ai/knowledgebase/indexed_post_types` filters.
	 *
	 * @return string[]
	 */
	private function effective_indexed_slugs(): array {
		return $this->sync()->post_query()->indexable_post_types();
	}
}
