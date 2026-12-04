<?php
/**
 * Shared agent provisioning routine.
 *
 * Runs the provisioning sequence (agent backfill, ensure agent, migration
 * marker) so Admin page-load and the REST retry endpoint share one path.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class ProvisionRoutine
 *
 * Runs agent provisioning with its follow-up steps under the agent lock.
 */
class ProvisionRoutine {

	/**
	 * Agent writer.
	 *
	 * @var AgentSync
	 */
	private AgentSync $sync;

	/**
	 * Constructor.
	 *
	 * @since 0.14.0
	 * @param AgentServices|null $services Agent graph. Defaults to the request's shared graph.
	 */
	public function __construct( ?AgentServices $services = null ) {
		$services   = $services ?? AgentServices::instance();
		$this->sync = $services->sync();
	}

	/**
	 * Checks whether the site is connected to WP Engine.
	 *
	 * Shared between Admin page-load and the REST retry endpoint so the same
	 * gates apply to both paths.
	 *
	 * @since 0.14.0
	 * @return bool
	 */
	public static function is_site_connected(): bool {
		if ( ! class_exists( 'Power_Base' ) || ! \Power_Base::is_hub_connected() ) {
			return false;
		}

		if ( ! function_exists( 'wpe_auth_get_token' ) || ! class_exists( 'WpeAuthCore' ) ) {
			return false;
		}

		$token = wpe_auth_get_token();

		if ( is_wp_error( $token ) && in_array( $token->get_error_code(), array( 'wpe_auth_site_copied', 'wpe_auth_not_registered', 'wpe_auth_missing_credentials' ), true ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Runs the agent backfill, then makes sure the agent exists.
	 *
	 * Verifies a stored agent even when an id exists, so a deleted agent is
	 * replaced and the widget can always open sessions. Only an agent this call
	 * created already carries the current spec, so only that marks the backfill
	 * done; an adopted agent is backfilled on the next visit once its id is stored.
	 *
	 * @since 0.14.0
	 * @param bool $ignore_backoff Whether an explicit retry may bypass the provisioning backoff.
	 * @return string|WP_Error Agent id on success, WP_Error on failure.
	 */
	public function run( bool $ignore_backoff = false ) {
		if ( ! $this->sync->acquire() ) {
			return new WP_Error(
				'provision_locked',
				__( 'Another provisioning attempt is in progress.', 'wpe-ai-chatbot' )
			);
		}

		try {
			$settings = Settings::get_settings();

			$this->maybe_backfill_default_tone( $settings );
			$this->maybe_adopt_profile();

			$result = $this->sync->ensure( $settings, $ignore_backoff );
			if ( ! $result->ok() ) {
				return new WP_Error( 'provision_failed', __( 'Could not provision the default agent.', 'wpe-ai-chatbot' ) );
			}

			if ( AgentSyncResult::PROVISIONED === $result->code() ) {
				update_option( Settings::TONE_BACKFILL_MIGRATION_OPTION, Settings::TONE_BACKFILL_MIGRATION_VERSION, false );
			}

			return $result->agent_id();
		} finally {
			$this->sync->release();
		}
	}

	/**
	 * Adopts an existing stored agent onto the Chatbot profile.
	 *
	 * @return void
	 */
	private function maybe_adopt_profile(): void {
		if ( '' === AgentSync::agent_id() ) {
			return;
		}

		if ( Settings::PROFILE_MIGRATION_VERSION <= (int) get_option( Settings::PROFILE_MIGRATION_OPTION, 0 ) ) {
			return;
		}

		if ( $this->sync->adopt_profile()->ok() ) {
			update_option( Settings::PROFILE_MIGRATION_OPTION, Settings::PROFILE_MIGRATION_VERSION, false );
		}
	}

	/**
	 * Pushes prompt, model and output limit to an agent backfilled at an older
	 * version, without attaching or removing grounding.
	 *
	 * The marker is written only on success, so a failure retries next visit.
	 *
	 * @param array<string, mixed> $settings Current settings.
	 * @return void
	 */
	private function maybe_backfill_default_tone( array $settings ): void {
		if ( '' === AgentSync::agent_id() ) {
			return;
		}

		if ( Settings::TONE_BACKFILL_MIGRATION_VERSION <= (int) get_option( Settings::TONE_BACKFILL_MIGRATION_OPTION, 0 ) ) {
			return;
		}

		if ( $this->sync->refresh_prompt( $settings )->ok() ) {
			update_option( Settings::TONE_BACKFILL_MIGRATION_OPTION, Settings::TONE_BACKFILL_MIGRATION_VERSION, false );
		}
	}
}
