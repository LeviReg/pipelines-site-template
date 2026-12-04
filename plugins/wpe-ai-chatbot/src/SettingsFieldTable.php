<?php
/**
 * Field table and single access point for the chatbot settings option.
 *
 * Every key the option may hold is declared here with its group, fixed
 * default and allowed values. This class is the only plugin code that reads
 * or writes Settings::OPTION_KEY, apart from uninstall.php and the
 * EnableMilestones option-hook observer (SettingsFieldTableTest enforces this).
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class SettingsFieldTable
 *
 * Legacy stored shapes are converted once by SettingsMigrations, so every
 * missing key resolves to a fixed default here. All methods are static.
 */
class SettingsFieldTable {

	/**
	 * Memoized field table.
	 *
	 * @var array<string, array{group: string, default: mixed, allowed?: array<int, string>, writable?: bool, merge?: bool}>|null
	 */
	private static ?array $fields = null;

	/**
	 * Returns the field table keyed by option key.
	 *
	 * `group` selects the sanitizer. `writable` false keeps a key out of REST
	 * saves. `merge` true fills a stored object's missing sub-keys from the
	 * default instead of replacing it whole.
	 *
	 * @return array<string, array{group: string, default: mixed, allowed?: array<int, string>, writable?: bool, merge?: bool}>
	 */
	public static function fields(): array {
		if ( null !== self::$fields ) {
			return self::$fields;
		}

		self::$fields = array_merge(
			self::agent_and_content_fields(),
			self::appearance_fields(),
			self::personality_and_targeting_fields()
		);

		return self::$fields;
	}

	/**
	 * Agent, internal, KB and content fields.
	 *
	 * @return array<string, array{group: string, default: mixed, allowed?: array<int, string>, writable?: bool, merge?: bool}>
	 */
	private static function agent_and_content_fields(): array {
		return array(
			'model'                     => array(
				'group'   => 'agent',
				'default' => AgentSpec::DEFAULT_MODEL,
				'allowed' => AgentSpec::ALLOWED_MODELS,
			),
			'site_prompt'               => array(
				'group'   => 'agent',
				'default' => '',
			),
			'template_id'               => array(
				'group'   => 'agent',
				'default' => '',
			),
			'kb_grounding_enabled'      => array(
				'group'   => 'agent',
				'default' => false,
			),
			'default_agent_id'          => array(
				'group'    => 'internal',
				'default'  => '',
				'writable' => false,
			),
			'kb_post_type_scope'        => array(
				'group'   => 'kb',
				'default' => 'all_public',
				'allowed' => KbIndexing::ALLOWED_SCOPES,
			),
			'kb_selected_post_types'    => array(
				'group'   => 'kb',
				'default' => array(),
			),
			'welcome_message_logged_in' => array(
				'group'   => 'content',
				'default' => Settings::DEFAULT_WELCOME_MESSAGE_LOGGED_IN,
			),
			'welcome_message_anonymous' => array(
				'group'   => 'content',
				'default' => Settings::DEFAULT_WELCOME_MESSAGE_ANONYMOUS,
			),
			'composer_placeholder'      => array(
				'group'   => 'content',
				'default' => Settings::DEFAULT_COMPOSER_PLACEHOLDER,
			),
			'suggested_prompts'         => array(
				'group'   => 'content',
				'default' => Settings::DEFAULT_SUGGESTED_PROMPTS,
			),
			'suggested_prompts_enabled' => array(
				'group'   => 'content',
				'default' => false,
			),
		);
	}

	/**
	 * Appearance and branding fields.
	 *
	 * @return array<string, array{group: string, default: mixed, allowed?: array<int, string>, writable?: bool, merge?: bool}>
	 */
	private static function appearance_fields(): array {
		$branding = array_merge(
			array_fill_keys( Settings::BRANDING_FIELD_KEYS, '' ),
			array( 'fab_border_radius_rounded' => true )
		);

		return array(
			'custom_css'             => array(
				'group'   => 'appearance',
				'default' => '',
			),
			'privacy_policy_url'     => array(
				'group'   => 'appearance',
				'default' => '',
			),
			'privacy_banner_message' => array(
				'group'   => 'appearance',
				'default' => Settings::DEFAULT_PRIVACY_BANNER_MESSAGE,
			),
			'privacy_banner_enabled' => array(
				'group'   => 'appearance',
				'default' => true,
			),
			'privacy_policy_label'   => array(
				'group'   => 'appearance',
				'default' => Settings::DEFAULT_PRIVACY_POLICY_LABEL,
			),
			'default_layout'         => array(
				'group'   => 'appearance',
				'default' => 'floating',
				'allowed' => Settings::ALLOWED_LAYOUTS,
			),
			'fab_label'              => array(
				'group'   => 'appearance',
				'default' => '',
			),
			'theme'                  => array(
				'group'   => 'appearance',
				'default' => 'automatic',
				'allowed' => array( 'automatic', 'light', 'dark' ),
			),
			'branding'               => array(
				'group'   => 'branding',
				'default' => $branding,
				'merge'   => true,
			),
			'branding_light'         => array(
				'group'   => 'branding',
				'default' => $branding,
				'merge'   => true,
			),
			'branding_dark'          => array(
				'group'   => 'branding',
				'default' => $branding,
				'merge'   => true,
			),
		);
	}

	/**
	 * Personality, targeting, session policy and proactive trigger fields.
	 *
	 * @return array<string, array{group: string, default: mixed, allowed?: array<int, string>, writable?: bool, merge?: bool}>
	 */
	private static function personality_and_targeting_fields(): array {
		return array(
			'tone_seriousness'           => array(
				'group'   => 'personality',
				'default' => ToneOfVoice::DEFAULT_SERIOUSNESS,
				'allowed' => array( 'polished', 'balanced', 'casual', 'custom' ),
			),
			'tone_custom_text'           => array(
				'group'   => 'personality',
				'default' => '',
			),
			'tone_energy'                => array(
				'group'   => 'personality',
				'default' => ToneOfVoice::DEFAULT_ENERGY,
				'allowed' => array( 'enthusiastic', 'neutral', 'matter_of_fact', 'custom' ),
			),
			'tone_energy_custom_text'    => array(
				'group'   => 'personality',
				'default' => '',
			),
			'tone_verbosity'             => array(
				'group'   => 'personality',
				'default' => ToneOfVoice::DEFAULT_VERBOSITY,
				'allowed' => array( 'concise', 'balanced', 'thorough', 'custom' ),
			),
			'tone_verbosity_custom_text' => array(
				'group'   => 'personality',
				'default' => '',
			),
			'tone_use_emoji'             => array(
				'group'   => 'personality',
				'default' => null,
			),
			'chatbot_enabled'            => array(
				'group'   => 'targeting',
				'default' => false,
			),
			'audience_anonymous'         => array(
				'group'   => 'targeting',
				'default' => false,
			),
			'audience_logged_in'         => array(
				'group'   => 'targeting',
				'default' => true,
			),
			'visibility_mode'            => array(
				'group'   => 'targeting',
				'default' => 'all',
				'allowed' => array( 'all', 'include', 'exclude' ),
			),
			'visibility_rules'           => array(
				'group'   => 'targeting',
				'default' => array(),
			),
			'session_policy'             => array(
				'group'   => 'session_policy',
				'default' => array(),
			),
			'proactive_triggers'         => array(
				'group'   => 'proactive_triggers',
				'default' => array(
					'enabled'            => false,
					'triggers'           => array(),
					'max_per_visitor'    => Settings::DEFAULT_PROACTIVE_MAX_PER_VISITOR,
					'cooldown_hours'     => Settings::DEFAULT_PROACTIVE_COOLDOWN_HOURS,
					'stop_after_dismiss' => true,
				),
				'merge'   => true,
			),
		);
	}

	/**
	 * Returns the fixed default for every field.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array_map(
			static function ( array $field ) {
				return $field['default'];
			},
			self::fields()
		);
	}

	/**
	 * Returns the allowed values of an enum field, or an empty array.
	 *
	 * @param string $key Field key.
	 * @return array<int, string>
	 */
	public static function allowed( string $key ): array {
		return self::fields()[ $key ]['allowed'] ?? array();
	}

	/**
	 * Returns the sanitizer group of a field, or '' when the key is unknown.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	public static function group( string $key ): string {
		return self::fields()[ $key ]['group'] ?? '';
	}

	/**
	 * Returns the keys a REST save may write.
	 *
	 * @return array<int, string>
	 */
	public static function writable_keys(): array {
		return array_keys(
			array_filter(
				self::fields(),
				static function ( array $field ): bool {
					return $field['writable'] ?? true;
				}
			)
		);
	}

	/**
	 * Returns whether the option has ever been written.
	 *
	 * @return bool
	 */
	public static function exists(): bool {
		return null !== get_option( Settings::OPTION_KEY, null );
	}

	/**
	 * Returns the stored option exactly as persisted. Never writes.
	 *
	 * @return array<string, mixed>
	 */
	public static function stored(): array {
		$stored = get_option( Settings::OPTION_KEY, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Returns the stored option with fixed defaults for every missing key.
	 *
	 * @return array<string, mixed>
	 */
	public static function effective(): array {
		return self::with_defaults( self::stored() );
	}

	/**
	 * Fills a stored-shape settings array with fixed defaults.
	 *
	 * @param array<string, mixed> $stored Stored-shape settings.
	 * @return array<string, mixed>
	 */
	public static function with_defaults( array $stored ): array {
		$effective = array_replace( self::defaults(), $stored );

		// The agent id lives in its own option; expose it read-only here.
		$effective['default_agent_id'] = AgentSync::agent_id();

		foreach ( self::fields() as $key => $field ) {
			if ( ! ( $field['merge'] ?? false ) ) {
				continue;
			}
			$effective[ $key ] = is_array( $stored[ $key ] ?? null )
				? array_replace( $field['default'], $stored[ $key ] )
				: $field['default'];
		}

		return $effective;
	}

	/**
	 * Writes the stored option. The only writer of Settings::OPTION_KEY.
	 *
	 * @param array<string, mixed> $stored Stored-shape settings to persist.
	 * @return bool update_option() result (false also when unchanged).
	 */
	public static function persist( array $stored ): bool {
		// The agent id lives in its own option. A legacy value is moved there
		// first, so a write that runs before the settings migration keeps it.
		$legacy_agent_id = (string) ( $stored['default_agent_id'] ?? '' );
		if ( '' !== $legacy_agent_id && '' === AgentSync::agent_id() ) {
			AgentSync::store_agent_id( $legacy_agent_id );
		}
		unset( $stored['default_agent_id'] );
		$saved = update_option( Settings::OPTION_KEY, $stored, false );
		SessionAllowance::reset_cache();
		return $saved;
	}
}
