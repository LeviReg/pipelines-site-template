<?php
/**
 * Versioned, one-time conversion of legacy chatbot settings shapes.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class SettingsMigrations
 *
 * Rewrites every legacy stored shape into the current one, once per site, so
 * readers only ever see keys with fixed defaults (see SettingsFieldTable).
 * Bump VERSION when adding a step and gate the step on the version it was
 * added in, so steps never re-run over data saved in the current shape.
 */
class SettingsMigrations {

	/**
	 * Option storing the schema version the stored settings were migrated to.
	 *
	 * Autoloaded because maybe_run() reads it on every request.
	 *
	 * @var string
	 */
	const VERSION_OPTION = 'wpe_ai_chatbot_settings_schema_version';

	/**
	 * Current settings schema version.
	 *
	 * @var int
	 */
	const VERSION = 4;

	/**
	 * Retired model ids, remapped to their replacement in version 3.
	 *
	 * @var array<string, string>
	 */
	const LEGACY_MODEL_MAP = array(
		'google/gemini-3.6-flash'   => 'google/gemini-3.8-flash',
		'anthropic/claude-sonnet-5' => 'anthropic/claude-sonnet-5-5',
	);

	/**
	 * Retry flag for grounding-only pushes, merged into AgentSync's flag in version 2.
	 *
	 * @var string
	 */
	const LEGACY_KB_GROUNDING_SYNC_PENDING = 'wpe_ai_chatbot_kb_grounding_sync_pending';

	/**
	 * Grounding save marker, replaced by AgentLock in version 2.
	 *
	 * @var string
	 */
	const LEGACY_KB_GROUNDING_SYNC_IN_PROGRESS = 'wpe_ai_chatbot_kb_grounding_sync_in_progress';

	/**
	 * Old-to-new branding key mapping for the color field rename.
	 *
	 * The shipped pre-0.5 schema stored CSS roles as primary_color/link_color/…
	 * (`--text-primary`, `--link-color`, `--text-placeholder`, `--content-on-color`,
	 * `--bg-primary`, `--bg-secondary`). Those map onto the current tokens by
	 * role, not by array position.
	 *
	 * @var array<string, string>
	 */
	const LEGACY_BRANDING_KEY_MAP = array(
		'primary_color'              => 'primary_text',
		'link_color'                 => 'accent',
		'placeholder_color'          => 'secondary_text',
		'content_on_color'           => 'button_icon',
		'primary_background_color'   => 'background',
		'secondary_background_color' => 'secondary_background',
		'interface_color'            => 'icons',
		'secondary_interface_color'  => 'button_icon',
		'chat_button_color'          => 'accent',
		'chat_text_color'            => 'primary_text',
		'background_color'           => 'background',
	);

	/**
	 * Branding fields shared by the light and dark presets.
	 *
	 * @var string[]
	 */
	const SHARED_BRANDING_KEYS = array(
		'font_family',
		'primary_font_size',
		'secondary_font_size',
		'fab_border_radius',
		'fab_border_radius_rounded',
	);

	/**
	 * Migrates the stored settings when the schema version is behind.
	 *
	 * A failed write leaves the version unchanged so the next request retries.
	 *
	 * @return void
	 */
	public static function maybe_run(): void {
		$from = (int) get_option( self::VERSION_OPTION, 0 );
		if ( self::VERSION <= $from ) {
			return;
		}

		$stored = SettingsFieldTable::stored();
		self::migrate_options( $stored, $from );
		$migrated = self::migrate( $stored, $from );
		if ( $migrated !== $stored ) {
			if ( ! SettingsFieldTable::persist( $migrated ) ) {
				return;
			}
			Frontend::reset_cache();
		}

		update_option( self::VERSION_OPTION, self::VERSION, true );
	}

	/**
	 * Converts standalone plugin options to the current schema. Runs before
	 * the settings are rewritten, so a failed write retries without loss.
	 *
	 * @param array<string, mixed> $stored Stored settings before migration.
	 * @param int                  $from   Schema version the site was last migrated to.
	 * @return void
	 */
	private static function migrate_options( array $stored, int $from ): void {
		if ( $from < 2 ) {
			// Move the agent id out of the settings option into its own.
			$agent_id = (string) ( $stored['default_agent_id'] ?? '' );
			if ( '' !== $agent_id && '' === AgentSync::agent_id() ) {
				AgentSync::store_agent_id( $agent_id );
			}

			// Fold the grounding retry flag into AgentSync's and drop the old marker.
			if ( (bool) get_option( self::LEGACY_KB_GROUNDING_SYNC_PENDING, false ) ) {
				AgentSyncFlag::mark();
			}
			delete_option( self::LEGACY_KB_GROUNDING_SYNC_PENDING );
			delete_option( self::LEGACY_KB_GROUNDING_SYNC_IN_PROGRESS );
		}
	}

	/**
	 * Converts a stored settings array to the current schema.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @param int                  $from   Schema version the settings were last migrated to.
	 * @return array<string, mixed>
	 */
	public static function migrate( array $stored, int $from = 0 ): array {
		if ( $from < 4 ) {
			$stored = self::clear_wpe_privacy_url( $stored );
		}

		if ( $from < 3 ) {
			$stored = self::rename_legacy_model( $stored );
		}

		if ( $from < 2 ) {
			unset( $stored['default_agent_id'] );
		}

		if ( $from < 1 ) {
			$stored = self::rename_legacy_branding_keys( $stored );
			$stored = self::rename_legacy_tone( $stored );
			$stored = self::split_welcome_message( $stored );
			$stored = self::fill_branding_presets( $stored );
			$stored = self::enable_legacy_prompts( $stored );
			$stored = self::disable_logged_in_without_session_scope( $stored );
		}

		return self::drop_unknown_keys( $stored );
	}

	/**
	 * Renames pre-0.5 branding colour keys in every branding block.
	 *
	 * A legacy key never overwrites a current key that is already present.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function rename_legacy_branding_keys( array $stored ): array {
		foreach ( array( 'branding', 'branding_light', 'branding_dark' ) as $block_key ) {
			if ( ! is_array( $stored[ $block_key ] ?? null ) ) {
				continue;
			}

			$block    = $stored[ $block_key ];
			$migrated = array();
			foreach ( $block as $key => $value ) {
				$new_key = self::LEGACY_BRANDING_KEY_MAP[ $key ] ?? $key;
				if ( $new_key === $key || ( ! array_key_exists( $new_key, $block ) && ! array_key_exists( $new_key, $migrated ) ) ) {
					$migrated[ $new_key ] = $value;
				}
			}
			$stored[ $block_key ] = $migrated;
		}

		return $stored;
	}

	/**
	 * Clears the hardcoded WP Engine privacy policy URL that was the default
	 * before version 4. Sites that saved Appearance while the default was in
	 * effect have it persisted — reset it so the WordPress default takes over.
	 *
	 * @since 0.15.0
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function clear_wpe_privacy_url( array $stored ): array {
		if ( 'https://wpengine.com/legal/privacy/' === ( $stored['privacy_policy_url'] ?? null ) ) {
			$stored['privacy_policy_url'] = '';
		}

		return $stored;
	}

	/**
	 * Remaps a retired model id to its replacement.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function rename_legacy_model( array $stored ): array {
		$model = $stored['model'] ?? null;
		if ( is_string( $model ) && isset( self::LEGACY_MODEL_MAP[ $model ] ) ) {
			$stored['model'] = self::LEGACY_MODEL_MAP[ $model ];
		}

		return $stored;
	}

	/**
	 * Renames the retired `professional` seriousness to `polished`.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function rename_legacy_tone( array $stored ): array {
		if ( 'professional' === ( $stored['tone_seriousness'] ?? null ) ) {
			$stored['tone_seriousness'] = 'polished';
		}

		return $stored;
	}

	/**
	 * Copies the pre-0.6 single greeting into missing per-audience greetings.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function split_welcome_message( array $stored ): array {
		$legacy = $stored['welcome_message'] ?? '';
		if ( is_string( $legacy ) && '' !== $legacy ) {
			$stored += array(
				'welcome_message_logged_in' => $legacy,
				'welcome_message_anonymous' => $legacy,
			);
		}

		return $stored;
	}

	/**
	 * Derives missing light and dark presets from the base branding block.
	 *
	 * Pre-0.15 installs stored only `branding`, and early dark presets were an
	 * auto-copy of it. The light preset becomes a copy of `branding`; the dark
	 * preset keeps only the shared typography and shape, so every other field
	 * resolves to its default.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function fill_branding_presets( array $stored ): array {
		if ( ! is_array( $stored['branding'] ?? null ) ) {
			return $stored;
		}

		$branding = $stored['branding'];
		if ( ! is_array( $stored['branding_light'] ?? null ) ) {
			$stored['branding_light'] = $branding;
		}

		$empty     = array_fill_keys( Settings::BRANDING_FIELD_KEYS, '' );
		$dark      = $stored['branding_dark'] ?? null;
		$dark_copy = is_array( $dark ) && array_replace( $empty, $dark ) === array_replace( $empty, $branding );
		if ( ! is_array( $dark ) || $dark_copy ) {
			$stored['branding_dark'] = array_intersect_key( $branding, array_flip( self::SHARED_BRANDING_KEYS ) );
		}

		return $stored;
	}

	/**
	 * Keeps conversation starters on for sites that stored prompts before the toggle.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function enable_legacy_prompts( array $stored ): array {
		$prompts = $stored['suggested_prompts'] ?? null;
		if ( ! isset( $stored['suggested_prompts_enabled'] ) && is_array( $prompts ) && array() !== $prompts ) {
			$stored['suggested_prompts_enabled'] = true;
		}

		return $stored;
	}

	/**
	 * Turns the logged-in audience off for sites whose stored policy never granted it.
	 *
	 * Before the toggle was stored, the admin derived it from the policy's
	 * session_events scope. Without the scope no session mints either way, so
	 * this keeps the admin toggle matching what the site already does.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function disable_logged_in_without_session_scope( array $stored ): array {
		$policy = $stored['session_policy']['logged_in'] ?? null;
		if ( isset( $stored['audience_logged_in'] ) || ! is_array( $policy ) || array() === $policy ) {
			return $stored;
		}

		$scopes = is_array( $policy['scopes'] ?? null ) ? $policy['scopes'] : array();
		if ( ! in_array( SessionAllowance::SCOPE_SESSION_EVENTS, $scopes, true ) ) {
			$stored['audience_logged_in'] = false;
		}

		return $stored;
	}

	/**
	 * Drops keys the field table does not declare, top-level and inside branding.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function drop_unknown_keys( array $stored ): array {
		$stored        = array_intersect_key( $stored, SettingsFieldTable::fields() );
		$branding_keys = array_flip( Settings::BRANDING_FIELD_KEYS );

		foreach ( array( 'branding', 'branding_light', 'branding_dark' ) as $block_key ) {
			if ( is_array( $stored[ $block_key ] ?? null ) ) {
				$stored[ $block_key ] = array_intersect_key( $stored[ $block_key ], $branding_keys );
			}
		}

		return $stored;
	}
}
