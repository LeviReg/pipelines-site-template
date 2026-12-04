<?php
/**
 * Composite settings sanitizer for WPE AI Chatbot.
 *
 * Aggregates the per-field routing logic for the settings write path.
 * Delegates to FieldSanitizer for primitive scalar sanitizers
 * and to domain-specific helpers (AgentSpec,
 * KbIndexing, SessionPolicy) for richer validation.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class SettingsSanitizer
 *
 * Routes raw settings entries to their typed sanitizers.
 * All methods are static; this class is never instantiated.
 */
class SettingsSanitizer {

	/**
	 * Sanitizes a settings array.
	 *
	 * Each key is routed to the typed sanitizer of its SettingsFieldTable group.
	 * Keys the field table does not declare are dropped.
	 *
	 * Keys are sanitized with sanitize_key() (lowercased). All setting keys
	 * must be snake_case — never camelCase.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $raw Raw settings array.
	 * @return array<string, mixed> Sanitized settings array.
	 */
	public static function sanitize_settings( array $raw ): array {
		$sanitized = array();

		foreach ( $raw as $key => $value ) {
			$clean_key = sanitize_key( (string) $key );
			if ( '' !== SettingsFieldTable::group( $clean_key ) ) {
				$sanitized[ $clean_key ] = self::sanitize_setting_entry( $clean_key, $value );
			}
		}

		// The scope and the selection are only meaningful as a pair, so they are
		// reconciled after the per-key pass rather than inside it.
		if ( isset( $sanitized['kb_post_type_scope'] ) || isset( $sanitized['kb_selected_post_types'] ) ) {
			$sanitized = KbIndexing::normalize_post_type_scope( $sanitized );
		}

		return $sanitized;
	}

	/**
	 * Sanitize one settings entry by its SettingsFieldTable group.
	 *
	 * @since 0.4.0
	 * @param string $clean_key Sanitized setting key declared in SettingsFieldTable.
	 * @param mixed  $value     Raw value.
	 * @return mixed Sanitized value.
	 */
	public static function sanitize_setting_entry( string $clean_key, $value ) {
		switch ( SettingsFieldTable::group( $clean_key ) ) {
			case 'agent':
				return self::sanitize_agent_field( $clean_key, $value );
			case 'kb':
				return self::sanitize_kb_field( $clean_key, $value );
			case 'content':
				return self::sanitize_content_field( $clean_key, $value );
			case 'appearance':
				return self::sanitize_appearance_field( $clean_key, $value );
			case 'personality':
				return self::sanitize_personality_field( $clean_key, $value );
			case 'targeting':
				return self::sanitize_targeting_field( $clean_key, $value );
			case 'branding':
				return self::sanitize_branding( is_array( $value ) ? $value : array() );
			case 'session_policy':
				return self::sanitize_session_policy( is_array( $value ) ? $value : array() );
			case 'proactive_triggers':
				return self::sanitize_proactive_triggers( is_array( $value ) ? $value : array() );
			default:
				return sanitize_text_field( wp_unslash( (string) $value ) );
		}
	}

	/**
	 * Sanitizes an enum field against its SettingsFieldTable allowed values.
	 *
	 * @param string $key   Field key with allowed values.
	 * @param mixed  $value Raw value.
	 * @return string The value when allowed, otherwise the field default.
	 */
	private static function sanitize_enum( string $key, $value ): string {
		$clean = sanitize_key( (string) $value );
		return in_array( $clean, SettingsFieldTable::allowed( $key ), true )
			? $clean
			: (string) SettingsFieldTable::defaults()[ $key ];
	}

	/**
	 * Validate template ID matches canonical hash.
	 *
	 * If template_id is a preset but the hash doesn't match the canonical
	 * template, returns 'custom' to indicate the text was modified.
	 *
	 * @since 0.2.0
	 * @param string $template_id Template ID to validate.
	 * @param string $hash        Hash of the current prompt text.
	 * @return string Original template_id if valid, 'custom' if modified.
	 */
	public static function validate_template_match( string $template_id, string $hash ): string {
		if ( 'custom' === $template_id ) {
			return $template_id;
		}

		$templates = Templates::get_templates();
		if ( ! isset( $templates[ $template_id ] ) ) {
			return 'custom';
		}

		$canonical_sanitized = sanitize_textarea_field( $templates[ $template_id ]['prompt'] );
		$canonical_hash      = Templates::compute_hash( $canonical_sanitized );

		return $hash === $canonical_hash ? $template_id : 'custom';
	}

	/**
	 * Sanitizes the branding sub-array.
	 *
	 * Only keys listed in BRANDING_FIELD_KEYS are kept; unknown keys are dropped.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $raw Raw branding sub-array.
	 * @return array<string, mixed> Sanitized branding sub-array.
	 */
	public static function sanitize_branding( array $raw ): array {
		$branding_keys = array_flip( Settings::BRANDING_FIELD_KEYS );
		$sanitized     = array();

		foreach ( $raw as $key => $value ) {
			$clean_key = sanitize_key( (string) $key );
			if ( isset( $branding_keys[ $clean_key ] ) ) {
				$sanitized[ $clean_key ] = self::sanitize_appearance_field( $clean_key, $value );
			}
		}

		return $sanitized;
	}

	/**
	 * Sanitizes a single agent settings field by key.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Raw value.
	 * @return mixed Sanitized value.
	 */
	public static function sanitize_agent_field( string $key, $value ) {
		switch ( $key ) {
			case 'model':
				return AgentSpec::normalize_model( (string) $value );

			case 'template_id':
				return sanitize_key( (string) $value );

			case 'kb_grounding_enabled':
				return (bool) $value;

			case 'site_prompt':
				return mb_substr( sanitize_textarea_field( wp_unslash( (string) $value ) ), 0, Settings::MAX_SITE_PROMPT_STORE_LENGTH );

			default:
				return '';
		}
	}

	/**
	 * Sanitizes a single Knowledge Base indexing field by key.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Raw value.
	 * @return mixed Sanitized value.
	 */
	public static function sanitize_kb_field( string $key, $value ) {
		if ( 'kb_post_type_scope' === $key ) {
			return KbIndexing::sanitize_scope( (string) $value );
		}

		if ( 'kb_selected_post_types' === $key ) {
			return KbIndexing::sanitize_selected_post_types( $value );
		}

		return '';
	}

	/**
	 * Sanitizes a single widget content field by key.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Raw value.
	 * @return mixed Sanitized value.
	 */
	public static function sanitize_content_field( string $key, $value ) {
		if ( 'welcome_message_logged_in' === $key || 'welcome_message_anonymous' === $key ) {
			return FieldSanitizer::sanitize_text_bounded( $value, Settings::MAX_WELCOME_MESSAGE_LENGTH );
		}

		if ( 'composer_placeholder' === $key ) {
			return FieldSanitizer::sanitize_text_bounded(
				$value,
				Settings::MAX_COMPOSER_PLACEHOLDER_LENGTH
			);
		}

		if ( 'suggested_prompts_enabled' === $key ) {
			return (bool) $value;
		}

		$prompts = is_array( $value ) ? $value : array();
		$prompts = array_filter( $prompts, 'is_string' );
		$prompts = array_slice( $prompts, 0, Settings::MAX_PROMPTS );
		return array_values(
			array_map(
				static function ( string $prompt ): string {
					return FieldSanitizer::sanitize_text_bounded( $prompt, Settings::MAX_PROMPT_LENGTH );
				},
				$prompts
			)
		);
	}

	/**
	 * Sanitizes a single appearance field by key.
	 *
	 * @since 0.1.0
	 * @param string $key   Field key.
	 * @param mixed  $value Raw value.
	 * @return mixed Sanitized value.
	 */
	public static function sanitize_appearance_field( string $key, $value ) { // phpcs:ignore Generic.Metrics.CyclomaticComplexity.MaxExceeded -- A single switch dispatching on $key is more readable than the previous fragmented if-chain; each branch is a simple one-line delegate to a dedicated sanitizer.
		switch ( $key ) {
			case 'background':
			case 'secondary_background':
			case 'primary_text':
			case 'secondary_text':
			case 'accent':
			case 'icons':
			case 'button_icon':
				return FieldSanitizer::sanitize_hex_color( (string) $value );

			case 'font_family':
				return FieldSanitizer::sanitize_font_family( (string) $value );

			case 'primary_font_size':
			case 'secondary_font_size':
				return FieldSanitizer::sanitize_font_size( (string) $value );

			case 'fab_border_radius':
				return FieldSanitizer::sanitize_px_value( (string) $value );

			case 'fab_border_radius_rounded':
				return (bool) $value;

			case 'privacy_banner_message':
				return FieldSanitizer::sanitize_text_bounded( $value, Settings::MAX_PRIVACY_MESSAGE_LENGTH );

			case 'privacy_policy_label':
				return FieldSanitizer::sanitize_text_bounded( $value, Settings::MAX_PRIVACY_LABEL_LENGTH );

			case 'fab_label':
				return FieldSanitizer::sanitize_text_bounded( $value, Settings::MAX_FAB_LABEL_LENGTH );

			case 'privacy_policy_url':
				return FieldSanitizer::sanitize_privacy_url( (string) $value );

			case 'privacy_banner_enabled':
				return (bool) $value;

			case 'custom_css':
				return FieldSanitizer::sanitize_custom_css( (string) $value );

			case 'default_layout':
			case 'theme':
				return self::sanitize_enum( $key, $value );

			default:
				return sanitize_text_field( wp_unslash( (string) $value ) );
		}
	}

	/**
	 * Sanitizes a personality tab field by key.
	 *
	 * @since 0.6.0
	 * @param string $key   Field key.
	 * @param mixed  $value Raw value.
	 * @return mixed Sanitized value.
	 */
	public static function sanitize_personality_field( string $key, $value ) {
		switch ( $key ) {
			case 'tone_seriousness':
				return 'professional' === sanitize_key( (string) $value ) ? 'polished' : self::sanitize_enum( $key, $value );

			case 'tone_custom_text':
			case 'tone_energy_custom_text':
			case 'tone_verbosity_custom_text':
				return mb_substr(
					trim( sanitize_textarea_field( wp_unslash( (string) $value ) ) ),
					0,
					Settings::MAX_TONE_CUSTOM_TEXT_LENGTH
				);

			case 'tone_energy':
			case 'tone_verbosity':
				return self::sanitize_enum( $key, $value );

			case 'tone_use_emoji':
				return is_bool( $value ) ? $value : null;

			default:
				return sanitize_text_field( wp_unslash( (string) $value ) );
		}
	}

	/**
	 * Sanitizes a single targeting field by key.
	 *
	 * @since 0.2.0
	 * @param string $key   Field key.
	 * @param mixed  $value Raw value.
	 * @return mixed Sanitized value.
	 */
	public static function sanitize_targeting_field( string $key, $value ) {
		switch ( $key ) {
			case 'chatbot_enabled':
			case 'audience_anonymous':
			case 'audience_logged_in':
				return (bool) $value;

			case 'visibility_mode':
				return self::sanitize_enum( $key, $value );

			case 'visibility_rules':
				return self::sanitize_visibility_rules( is_array( $value ) ? $value : array() );

			default:
				return '';
		}
	}

	/**
	 * Sanitizes the visibility rules array.
	 *
	 * Drops rules with invalid types or empty values. Truncates long values.
	 * Caps the total number of rules at MAX_VISIBILITY_RULES.
	 *
	 * @since 0.2.0
	 * @param array<mixed> $rules Raw rules array.
	 * @return array<array{type: string, value: string}> Sanitized rules.
	 */
	public static function sanitize_visibility_rules( array $rules ): array {
		$sanitized = array();

		foreach ( array_slice( $rules, 0, Settings::MAX_VISIBILITY_RULES ) as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$type      = sanitize_key( (string) ( $rule['type'] ?? '' ) );
			$raw_value = wp_unslash( (string) ( $rule['value'] ?? '' ) );
			$value     = 'post_type' === $type ? sanitize_key( $raw_value ) : self::sanitize_visibility_url_value( $raw_value, $type );

			if ( ! in_array( $type, Settings::ALLOWED_RULE_TYPES, true ) || '' === $value ) {
				continue;
			}

			if ( mb_strlen( $value ) > Settings::MAX_RULE_VALUE_LENGTH ) {
				$value = mb_substr( $value, 0, Settings::MAX_RULE_VALUE_LENGTH );
			}

			$sanitized[] = array(
				'type'  => $type,
				'value' => $value,
			);
		}

		return $sanitized;
	}

	/**
	 * Sanitizes a URL visibility value without stripping valid percent encoding.
	 *
	 * @since 0.11.1
	 * @param string $value Raw URL value.
	 * @param string $type Visibility rule type.
	 * @return string
	 */
	private static function sanitize_visibility_url_value( string $value, string $type ): string {
		if ( 'url_exact' !== $type || ! preg_match( '#^https?://#i', $value ) ) {
			return sanitize_text_field( $value );
		}

		$value = trim( wp_strip_all_tags( $value ) );
		if ( preg_match( '/[\x00-\x20\x7f]/', $value ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * Sanitizes the session_policy nested array.
	 *
	 * Accepts per-audience (logged_in, anonymous) configuration for max_rpm,
	 * ttl_seconds, and scopes. Clamps values to gateway limits and filters scopes
	 * to a known allowlist. Always returns a fully-populated array for both audiences
	 * (fills defaults for missing values) to guard against partial-save data loss
	 * from the shallow array_merge in handle_save().
	 *
	 * @since 0.4.0
	 * @param array<mixed> $raw Raw session_policy value.
	 * @return array<string, array<string, mixed>> Sanitized session_policy.
	 */
	public static function sanitize_session_policy( array $raw ): array {
		$policy_definition = SessionPolicy::definition();
		$allowed_audiences = array(
			SessionAllowance::AUDIENCE_LOGGED_IN,
			SessionAllowance::AUDIENCE_ANONYMOUS,
		);

		$sanitized = array();

		foreach ( $allowed_audiences as $audience ) {
			$audience_raw           = is_array( $raw[ $audience ] ?? null ) ? $raw[ $audience ] : array();
			$audience_default       = $policy_definition['audiences'][ $audience ];
			$sanitized[ $audience ] = self::sanitize_audience_policy(
				$audience_raw,
				$audience_default,
				$policy_definition['constraints']
			);
		}

		return $sanitized;
	}

	/**
	 * Sanitizes a single audience policy (max_rpm, ttl_seconds, scopes).
	 *
	 * @since 0.4.0
	 * @param array<mixed> $raw         Raw audience policy.
	 * @param array<mixed> $defaults    Default values for this audience.
	 * @param array<mixed> $constraints Gateway min/max constraints.
	 * @return array<string, mixed> Sanitized audience policy.
	 */
	private static function sanitize_audience_policy( array $raw, array $defaults, array $constraints ): array {
		$max_rpm = FieldSanitizer::clamp_int(
			is_numeric( $raw['max_rpm'] ?? null ) ? $raw['max_rpm'] : $defaults['max_rpm'],
			$constraints['rpm']['min'],
			$constraints['rpm']['max'],
			$defaults['max_rpm']
		);

		$ttl = FieldSanitizer::clamp_int(
			is_numeric( $raw['ttl_seconds'] ?? null ) ? $raw['ttl_seconds'] : $defaults['ttl_seconds'],
			$constraints['ttl_seconds']['min'],
			$constraints['ttl_seconds']['max'],
			$defaults['ttl_seconds']
		);

		$scopes = self::sanitize_scopes_field(
			is_array( $raw['scopes'] ?? null ) ? $raw['scopes'] : array(),
			$defaults['scopes']
		);

		return array(
			'max_rpm'     => $max_rpm,
			'ttl_seconds' => $ttl,
			'scopes'      => $scopes,
		);
	}

	/**
	 * Filters scopes to the allowlist, de-duplicates, and re-indexes.
	 * Falls back to defaults when no valid scopes are provided.
	 *
	 * @since 0.4.0
	 * @param array<mixed>  $raw      Raw scopes list.
	 * @param array<string> $defaults Default scopes for this audience.
	 * @return array<string> Sanitized scopes list.
	 */
	private static function sanitize_scopes_field( array $raw, array $defaults ): array {
		$scopes = array();

		foreach ( $raw as $scope ) {
			if ( ! is_string( $scope ) ) {
				continue;
			}

			$clean_scope = sanitize_key( $scope );
			if ( in_array( $clean_scope, Settings::ALLOWED_SESSION_SCOPES, true ) && ! in_array( $clean_scope, $scopes, true ) ) {
				$scopes[] = $clean_scope;
			}
		}

		return empty( $scopes ) ? $defaults : $scopes;
	}

	/**
	 * Sanitizes the proactive_triggers nested array.
	 *
	 * Behavior-based popup prompts (time on page, tab blur, scroll depth) that
	 * nudge a visitor to start a chat while the widget is closed. Individual
	 * triggers with an unrecognized type are dropped entirely rather than
	 * coerced, since a malformed trigger cannot be safely evaluated client-side.
	 *
	 * @since 0.5.0
	 * @param array<mixed> $raw Raw proactive_triggers value.
	 * @return array<string, mixed> Sanitized proactive_triggers.
	 */
	public static function sanitize_proactive_triggers( array $raw ): array {
		$triggers_raw = is_array( $raw['triggers'] ?? null ) ? $raw['triggers'] : array();
		$triggers     = array();

		foreach ( array_slice( $triggers_raw, 0, Settings::MAX_PROACTIVE_TRIGGERS ) as $trigger ) {
			if ( ! is_array( $trigger ) ) {
				continue;
			}
			$sanitized_trigger = self::sanitize_proactive_trigger( $trigger );
			if ( null !== $sanitized_trigger ) {
				$triggers[] = $sanitized_trigger;
			}
		}

		return array(
			'enabled'            => (bool) ( $raw['enabled'] ?? false ),
			'triggers'           => $triggers,
			'max_per_visitor'    => FieldSanitizer::clamp_int(
				$raw['max_per_visitor'] ?? Settings::DEFAULT_PROACTIVE_MAX_PER_VISITOR,
				0,
				Settings::MAX_PROACTIVE_MAX_PER_VISITOR,
				Settings::DEFAULT_PROACTIVE_MAX_PER_VISITOR
			),
			'cooldown_hours'     => FieldSanitizer::clamp_int(
				$raw['cooldown_hours'] ?? Settings::DEFAULT_PROACTIVE_COOLDOWN_HOURS,
				0,
				Settings::MAX_PROACTIVE_COOLDOWN_HOURS,
				Settings::DEFAULT_PROACTIVE_COOLDOWN_HOURS
			),
			'stop_after_dismiss' => (bool) ( $raw['stop_after_dismiss'] ?? true ),
		);
	}

	/**
	 * Sanitizes a single proactive trigger definition.
	 *
	 * @since 0.5.0
	 * @param array<mixed> $raw Raw trigger value.
	 * @return array<string, mixed>|null Sanitized trigger, or null when the type is invalid.
	 */
	public static function sanitize_proactive_trigger( array $raw ): ?array {
		$type = sanitize_key( (string) ( $raw['type'] ?? '' ) );
		if ( ! in_array( $type, Settings::ALLOWED_PROACTIVE_TRIGGER_TYPES, true ) ) {
			return null;
		}

		$action = sanitize_key( (string) ( $raw['action'] ?? '' ) );
		if ( ! in_array( $action, Settings::ALLOWED_PROACTIVE_TRIGGER_ACTIONS, true ) ) {
			$action = 'bubble';
		}

		$id = sanitize_key( (string) ( $raw['id'] ?? '' ) );
		if ( '' === $id ) {
			$id = $type;
		}

		return array(
			'id'                => $id,
			'type'              => $type,
			'enabled'           => (bool) ( $raw['enabled'] ?? false ),
			'action'            => $action,
			'message'           => FieldSanitizer::sanitize_text_bounded( $raw['message'] ?? '', Settings::MAX_PROACTIVE_MESSAGE_LENGTH ),
			'threshold_seconds' => FieldSanitizer::clamp_int( $raw['threshold_seconds'] ?? 0, 0, Settings::MAX_PROACTIVE_THRESHOLD_SECONDS, 0 ),
			'scroll_percent'    => FieldSanitizer::clamp_int( $raw['scroll_percent'] ?? 0, 0, Settings::MAX_PROACTIVE_SCROLL_PERCENT, 0 ),
		);
	}
}
