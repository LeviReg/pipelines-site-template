<?php
/**
 * Keeps the agent in step with the shared KB collection binding.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class KbBindingHooks
 *
 * Syncs the agent when kb-sync binds, rebinds or clears the collection.
 * Grounding is attached only when it is enabled in settings; the admin UI
 * enables it only through Connect.
 */
final class KbBindingHooks {

	/**
	 * Agent writer.
	 *
	 * @var AgentSync
	 */
	private AgentSync $sync;

	/**
	 * Whether an explicit Connect is replacing the binding.
	 *
	 * @var bool
	 */
	private bool $rebind_in_progress = false;

	/**
	 * Constructor. Registers the binding lifecycle hooks.
	 *
	 * The first bind fires add_option_ rather than update_option_, and
	 * kb-sync's compare-and-swap repair fires updated_option_ directly, so
	 * all of them are observed.
	 *
	 * @since 0.14.0
	 * @param AgentSync $sync Agent writer.
	 */
	public function __construct( AgentSync $sync ) {
		$this->sync = $sync;
		add_action( 'add_option_' . AgentSpec::KB_BINDING_OPTION, array( $this, 'on_added' ), 10, 2 );
		add_action( 'update_option_' . AgentSpec::KB_BINDING_OPTION, array( $this, 'on_changed' ), 10, 2 );
		add_action( 'updated_option_' . AgentSpec::KB_BINDING_OPTION, array( $this, 'on_changed' ), 10, 2 );
		add_action( 'delete_option_' . AgentSpec::KB_BINDING_OPTION, array( $this, 'on_deleted' ), 10, 0 );
		add_action( \WPE\AI\KnowledgeBase\Sync\CollectionManager::ACTION_REBIND_START, array( $this, 'on_rebind_start' ) );
		add_action( \WPE\AI\KnowledgeBase\Sync\CollectionManager::ACTION_REBIND_END, array( $this, 'on_rebind_end' ) );
	}

	/**
	 * Suppresses binding notifications during an explicit Connect.
	 *
	 * @since 0.14.0
	 * @return void
	 */
	public function on_rebind_start(): void {
		$this->rebind_in_progress = true;
	}

	/**
	 * Resumes binding notifications after an explicit Connect.
	 *
	 * @since 0.14.0
	 * @return void
	 */
	public function on_rebind_end(): void {
		$this->rebind_in_progress = false;
	}

	/**
	 * First bind on a site.
	 *
	 * @since 0.14.0
	 * @param string $option Option name.
	 * @param mixed  $value  New binding.
	 * @return void
	 */
	public function on_added( string $option, $value ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- NOSONAR S1172: add_option_{$option} callback signature.
		if ( '' !== self::collection_id( $value ) ) {
			$this->maybe_sync();
		}
	}

	/**
	 * Binding replaced; ignores changes that keep the same collection.
	 *
	 * @since 0.14.0
	 * @param mixed $old_value Previous binding.
	 * @param mixed $new_value New binding.
	 * @return void
	 */
	public function on_changed( $old_value, $new_value ): void {
		if ( self::collection_id( $old_value ) !== self::collection_id( $new_value ) ) {
			$this->maybe_sync();
		}
	}

	/**
	 * Binding removed, e.g. a full KB reset.
	 *
	 * @since 0.14.0
	 * @return void
	 */
	public function on_deleted(): void {
		$this->maybe_sync();
	}

	/**
	 * Syncs an existing agent unless a Connect is mid-rebind.
	 *
	 * @return void
	 */
	private function maybe_sync(): void {
		if ( $this->rebind_in_progress || '' === AgentSync::agent_id() ) {
			return;
		}

		$this->sync->sync( Settings::get_settings() );
	}

	/**
	 * Collection id from a binding option value.
	 *
	 * @param mixed $value Binding.
	 * @return string
	 */
	private static function collection_id( $value ): string {
		return is_array( $value ) && isset( $value['collection_id'] ) ? (string) $value['collection_id'] : '';
	}
}
