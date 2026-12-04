<?php
/**
 * Chatbot-enabled milestone telemetry.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class EnableMilestones
 *
 * Records when the chatbot is first enabled and when its enabled setting last
 * changed, plus configuration milestones, for collection by WP Data Collector.
 *
 * The enabled state is stored as one non-autoloaded option:
 * `{ enabled: bool, first_enabled_at: int|null, updated_at: int }`, with
 * timestamps as Unix epoch seconds (UTC). `first_enabled_at` is write-once.
 *
 * Three further non-autoloaded scalar booleans track configuration:
 * `OPTION_INSTRUCTIONS_CONFIGURED` (write-once true on the first non-empty
 * `site_prompt`), and `OPTION_PRIVATE`/`OPTION_PUBLIC`, which mirror the
 * current `audience_anonymous`/`audience_logged_in` settings and are kept
 * current rather than write-once.
 *
 * Observes every writer of Settings::OPTION_KEY through option hooks, so
 * migrations and REST saves are both covered.
 *
 * @since 0.12.0
 */
class EnableMilestones {

	/**
	 * Option holding the milestone record.
	 */
	const OPTION = 'wpe_ai_chatbot_enabled_milestones';

	/**
	 * Option recording whether a non-empty site prompt has ever been observed.
	 *
	 * @since 0.16.0
	 */
	const OPTION_INSTRUCTIONS_CONFIGURED = 'wpe_ai_chatbot_instructions_configured_milestone';

	/**
	 * Option mirroring the current `audience_anonymous` setting.
	 *
	 * @since 0.16.0
	 */
	const OPTION_PRIVATE = 'wpe_ai_chatbot_private_milestone';

	/**
	 * Option mirroring the current `audience_logged_in` setting.
	 *
	 * @since 0.16.0
	 */
	const OPTION_PUBLIC = 'wpe_ai_chatbot_public_milestone';

	/**
	 * Registers the settings-option hooks and the wp-admin reconcile.
	 *
	 * The option hooks are unconditional because settings may be written from
	 * REST (is_admin() false). The reconcile only needs to catch writes that
	 * happened before those hooks were registered, so admin_init is early
	 * enough and keeps this option read out of front-end requests.
	 *
	 * @since 0.12.0
	 * @return void
	 */
	public function register(): void {
		// add_option_ covers the first write: update_option() delegates to add_option() when the option is missing.
		add_action( 'add_option_' . Settings::OPTION_KEY, array( self::class, 'on_settings_added' ), 10, 2 );
		add_action( 'update_option_' . Settings::OPTION_KEY, array( self::class, 'on_settings_updated' ), 10, 2 );
		add_action( 'delete_option_' . Settings::OPTION_KEY, array( self::class, 'on_settings_deleted' ), 10, 0 );
		add_action( 'admin_init', array( self::class, 'reconcile' ) );
	}

	/**
	 * Handles the first write of the settings option.
	 *
	 * @since 0.12.0
	 * @param string $option Option name.
	 * @param mixed  $value  New settings value.
	 * @return void
	 */
	public static function on_settings_added( string $option, $value ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- NOSONAR S1172: WordPress add_option_{$option} hook callback signature requires $option param.
		self::record( self::enabled_in( $value ) );
		self::record_configuration( $value );
	}

	/**
	 * Handles updates to the settings option.
	 *
	 * @since 0.12.0
	 * @param mixed $old_value Previous settings value (unused; record() compares stored state).
	 * @param mixed $value     New settings value.
	 * @return void
	 */
	public static function on_settings_updated( $old_value, $value ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- NOSONAR S1172: WordPress update_option_{$option} hook callback signature requires $old_value param.
		self::record( self::enabled_in( $value ) );
		self::record_configuration( $value );
	}

	/**
	 * Handles deletion of the settings option, which leaves the chatbot disabled
	 * and both audience milestones unset.
	 *
	 * @since 0.12.0
	 * @return void
	 */
	public static function on_settings_deleted(): void {
		self::record( false );
		self::update_bool_milestone( self::OPTION_PRIVATE, false );
		self::update_bool_milestone( self::OPTION_PUBLIC, false );
	}

	/**
	 * Records the currently stored enabled state.
	 *
	 * Backfills installs enabled before this option existed, and catches writes
	 * made before these hooks load (activation-time migrations). A backfilled
	 * first_enabled_at is the observation time.
	 *
	 * @since 0.12.0
	 * @return void
	 */
	public static function reconcile(): void {
		$settings = get_option( Settings::OPTION_KEY, array() );
		self::record( self::enabled_in( $settings ) );
		self::record_configuration( $settings );
	}

	/**
	 * Records an enabled state, touching timestamps only when the state changes.
	 *
	 * @since 0.12.0
	 * @param bool     $enabled Observed enabled state.
	 * @param int|null $now     Unix timestamp (UTC); defaults to time().
	 * @return void
	 */
	public static function record( bool $enabled, ?int $now = null ): void {
		$stored = self::get();
		if ( null !== $stored && $stored['enabled'] === $enabled ) {
			return;
		}

		$now   = null === $now ? time() : $now;
		$first = null === $stored ? null : $stored['first_enabled_at'];
		if ( $enabled && null === $first ) {
			$first = $now;
		}

		update_option(
			self::OPTION,
			array(
				'enabled'          => $enabled,
				'first_enabled_at' => $first,
				'updated_at'       => $now,
			),
			false
		);
	}

	/**
	 * Returns the stored record, or null when missing or malformed.
	 *
	 * @since 0.12.0
	 * @return array{enabled: bool, first_enabled_at: int|null, updated_at: int}|null
	 */
	public static function get(): ?array {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['enabled'], $stored['updated_at'] )
			|| ! is_bool( $stored['enabled'] ) || ! is_int( $stored['updated_at'] ) ) {
			return null;
		}

		$first = $stored['first_enabled_at'] ?? null;

		return array(
			'enabled'          => $stored['enabled'],
			'first_enabled_at' => is_int( $first ) ? $first : null,
			'updated_at'       => $stored['updated_at'],
		);
	}

	/**
	 * Reads the enabled flag from a settings value; missing means disabled.
	 *
	 * @param mixed $settings Settings option value (untrusted, PHP-18).
	 * @return bool
	 */
	private static function enabled_in( $settings ): bool {
		return is_array( $settings ) && ! empty( $settings['chatbot_enabled'] );
	}

	/**
	 * Records the instructions-configured and audience milestones from an
	 * observed settings value.
	 *
	 * @since 0.16.0
	 * @param mixed $settings Settings option value (untrusted, PHP-18).
	 * @return void
	 */
	private static function record_configuration( $settings ): void {
		$effective = SettingsFieldTable::with_defaults( is_array( $settings ) ? $settings : array() );

		self::record_instructions_configured( $effective['site_prompt'] ?? '' );
		self::update_bool_milestone( self::OPTION_PRIVATE, (bool) ( $effective['audience_anonymous'] ?? false ) );
		self::update_bool_milestone( self::OPTION_PUBLIC, (bool) ( $effective['audience_logged_in'] ?? true ) );
	}

	/**
	 * Marks the instructions-configured milestone the first time a non-empty,
	 * trimmed site prompt is observed. Write-once: never reset once true.
	 *
	 * @since 0.16.0
	 * @param mixed $site_prompt Effective `site_prompt` setting value.
	 * @return void
	 */
	private static function record_instructions_configured( $site_prompt ): void {
		if ( true === self::get_bool_option( self::OPTION_INSTRUCTIONS_CONFIGURED ) ) {
			return;
		}

		if ( is_string( $site_prompt ) && '' !== trim( $site_prompt ) ) {
			update_option( self::OPTION_INSTRUCTIONS_CONFIGURED, true, false );
		}
	}

	/**
	 * Writes a scalar boolean milestone only when the observed value differs
	 * from what is currently stored.
	 *
	 * Deletes then adds rather than using update_option(): WordPress core
	 * routes update_option() through add_option() whenever the stored value
	 * reads back as the `false` default, which no-ops when the option already
	 * exists — so update_option() cannot reliably change a boolean option
	 * away from a stored `false`.
	 *
	 * @since 0.16.0
	 * @param string $option Option name.
	 * @param bool   $value  Observed state.
	 * @return void
	 */
	private static function update_bool_milestone( string $option, bool $value ): void {
		if ( self::get_bool_option( $option ) === $value ) {
			return;
		}

		delete_option( $option );
		add_option( $option, $value, '', false );
	}

	/**
	 * Reads a scalar boolean milestone, treating malformed or missing values
	 * as absent so they self-heal on the next qualifying observation.
	 *
	 * @since 0.16.0
	 * @param string $option Option name.
	 * @return bool|null
	 */
	private static function get_bool_option( string $option ): ?bool {
		$stored = get_option( $option, null );
		return is_bool( $stored ) ? $stored : null;
	}

	/**
	 * Whether a non-empty site prompt has ever been observed.
	 *
	 * @since 0.16.0
	 * @return bool
	 */
	public static function is_instructions_configured(): bool {
		return true === self::get_bool_option( self::OPTION_INSTRUCTIONS_CONFIGURED );
	}

	/**
	 * The last-observed `audience_anonymous` (private) setting, or null if unset.
	 *
	 * @since 0.16.0
	 * @return bool|null
	 */
	public static function is_private_milestone(): ?bool {
		return self::get_bool_option( self::OPTION_PRIVATE );
	}

	/**
	 * The last-observed `audience_logged_in` (public) setting, or null if unset.
	 *
	 * @since 0.16.0
	 * @return bool|null
	 */
	public static function is_public_milestone(): ?bool {
		return self::get_bool_option( self::OPTION_PUBLIC );
	}
}
