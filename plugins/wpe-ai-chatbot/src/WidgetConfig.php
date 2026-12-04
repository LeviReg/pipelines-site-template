<?php
/**
 * Widget appearance config builder for WPE AI Chatbot.
 *
 * Projects stored settings into the widget-facing config object sent to the
 * browser. Reads from Settings and delegates scalar sanitization
 * to FieldSanitizer. This is the read path — it never writes to
 * WordPress options.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class WidgetConfig
 *
 * Builds the widget-facing appearance configuration from stored settings.
 * All methods are static; this class is never instantiated.
 */
class WidgetConfig {

	/**
	 * Returns the appearance fields from the stored option, sanitized for widget injection.
	 *
	 * Keys are camelCased to match the TypeScript Config interface.
	 * Visual styling fields are nested under a `branding` key.
	 *
	 * Admin-owned copy is emitted as gettext msgids; the widget applies
	 * runtime translations via bootstrapWidgetI18n() once locale data is loaded.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed> Widget-facing appearance config.
	 */
	public static function get_widget_appearance_config(): array {
		$s       = Settings::get_settings();
		$theme   = self::resolve_theme( $s );
		$prompts = is_array( $s['suggested_prompts'] ) ? $s['suggested_prompts'] : array();
		// Caps prompts saved before MAX_PROMPTS was lowered — sanitize_settings()
		// only re-truncates on the next save, not on every read.
		$prompts = array_slice( $prompts, 0, Settings::MAX_PROMPTS );
		$prompts = (bool) $s['suggested_prompts_enabled'] ? $prompts : array();

		$layout_raw     = sanitize_key( (string) ( $s['default_layout'] ?? '' ) );
		$default_layout = in_array( $layout_raw, Settings::ALLOWED_LAYOUTS, true ) ? $layout_raw : 'floating';

		return array_merge(
			array(
				'branding'            => self::get_branding_config( $s['branding'] ),
				'brandingLight'       => self::get_branding_config( $s['branding_light'] ),
				'brandingDark'        => self::get_branding_config( $s['branding_dark'] ),
				'theme'               => $theme,
				'welcomeMessage'      => self::resolve_welcome_message( $s ),
				'composerPlaceholder' => self::resolve_composer_placeholder( $s ),
				'suggestedPrompts'    => self::resolve_prompts( $prompts ),
				'customCss'           => FieldSanitizer::sanitize_custom_css( $s['custom_css'] ?? '' ),
				'defaultLayout'       => $default_layout,
				'fabLabel'            => self::resolve_fab_label( $s ),
			),
			self::get_privacy_banner_config( $s ),
			array( 'proactiveTriggers' => self::get_proactive_triggers_config( $s ) )
		);
	}

	/**
	 * Resolves the audience-specific welcome message from stored settings.
	 *
	 * @since 0.6.0
	 * @param array<string, mixed> $s Effective settings array.
	 * @return string Sanitized welcome message for the current visitor.
	 */
	public static function resolve_welcome_message( array $s ): string {
		$logged_in = is_user_logged_in();
		$key       = $logged_in
			? 'welcome_message_logged_in'
			: 'welcome_message_anonymous';
		$default   = $logged_in
			? Settings::DEFAULT_WELCOME_MESSAGE_LOGGED_IN
			: Settings::DEFAULT_WELCOME_MESSAGE_ANONYMOUS;

		return self::resolve_content_field( (string) ( $s[ $key ] ?? '' ), $default );
	}

	/**
	 * Resolves stored widget copy, falling back to default msgids when blank.
	 *
	 * @param string $stored   Value persisted in settings.
	 * @param string $fallback Default msgid when stored is empty.
	 * @return string Sanitized message for the widget.
	 */
	private static function resolve_content_field( string $stored, string $fallback ): string {
		if ( '' === $stored ) {
			return sanitize_text_field( $fallback );
		}

		return sanitize_text_field( $stored );
	}

	/**
	 * Resolves the composer placeholder from stored settings.
	 *
	 * @param array<string, mixed> $s Effective settings array.
	 * @return string Sanitized placeholder for the widget.
	 */
	private static function resolve_composer_placeholder( array $s ): string {
		return self::resolve_content_field(
			(string) ( $s['composer_placeholder'] ?? '' ),
			Settings::DEFAULT_COMPOSER_PLACEHOLDER
		);
	}

	/**
	 * Sanitizes a stored FAB label when the owner configured one.
	 *
	 * @param array<string, mixed> $s Effective settings array.
	 * @return string Sanitized label, or empty when unset.
	 */
	private static function resolve_fab_label( array $s ): string {
		return FieldSanitizer::sanitize_text_bounded(
			(string) ( $s['fab_label'] ?? '' ),
			Settings::MAX_FAB_LABEL_LENGTH
		);
	}

	/**
	 * Sanitizes conversation starter labels for the widget config.
	 *
	 * @param string[] $prompts Raw or default prompt strings.
	 * @return string[] Sanitized prompts for the widget config.
	 */
	private static function resolve_prompts( array $prompts ): array {
		return array_values(
			array_map(
				static function ( string $prompt ): string {
					return sanitize_text_field( $prompt );
				},
				array_filter( $prompts, 'is_string' )
			)
		);
	}

	/**
	 * Resolves and validates the stored theme value.
	 *
	 * Extracted to keep get_widget_appearance_config() under the cyclomatic-complexity limit.
	 *
	 * @since 0.4.0
	 * @param array<string, mixed> $s Effective settings array.
	 * @return string One of 'automatic', 'light', or 'dark'.
	 */
	public static function resolve_theme( array $s ): string {
		$raw = sanitize_key( (string) ( $s['theme'] ?? 'automatic' ) );
		return in_array( $raw, array( 'automatic', 'light', 'dark' ), true ) ? $raw : 'automatic';
	}

	/**
	 * Builds the proactive-triggers portion of the widget config.
	 *
	 * Extracted to keep get_widget_appearance_config() under the cyclomatic-complexity limit.
	 *
	 * @since 0.4.0
	 * @param array<string, mixed> $s Effective settings array.
	 * @return array<string, mixed> Widget-facing proactive triggers config.
	 */
	public static function get_proactive_triggers_config( array $s ): array {
		$stored             = is_array( $s['proactive_triggers'] ?? null ) ? $s['proactive_triggers'] : array();
		$sanitized_triggers = is_array( $stored['triggers'] ?? null ) ? $stored['triggers'] : array();
		$default_message    = Settings::DEFAULT_PROACTIVE_MESSAGE;

		return array(
			'enabled'          => (bool) ( $stored['enabled'] ?? false ),
			'triggers'         => array_map(
				static function ( array $trigger ) use ( $default_message ): array {
					return array(
						'id'               => $trigger['id'],
						'type'             => $trigger['type'],
						'enabled'          => $trigger['enabled'],
						'action'           => $trigger['action'],
						'message'          => self::resolve_content_field(
							(string) ( $trigger['message'] ?? '' ),
							$default_message
						),
						'thresholdSeconds' => $trigger['threshold_seconds'],
						'scrollPercent'    => $trigger['scroll_percent'],
					);
				},
				$sanitized_triggers
			),
			'maxPerVisitor'    => $stored['max_per_visitor'] ?? Settings::DEFAULT_PROACTIVE_MAX_PER_VISITOR,
			'cooldownHours'    => $stored['cooldown_hours'] ?? Settings::DEFAULT_PROACTIVE_COOLDOWN_HOURS,
			'stopAfterDismiss' => (bool) ( $stored['stop_after_dismiss'] ?? true ),
		);
	}

	/**
	 * Builds the branding portion of the widget config.
	 *
	 * Extracted to keep get_widget_appearance_config() under the cyclomatic-complexity limit.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $b Stored branding settings.
	 * @return array<string, mixed> Sanitized branding config.
	 */
	public static function get_branding_config( array $b ): array {
		$fab_border_radius_rounded = isset( $b['fab_border_radius_rounded'] ) ? (bool) $b['fab_border_radius_rounded'] : true;
		$fab_border_radius         = $fab_border_radius_rounded ? '100vh' : FieldSanitizer::sanitize_px_value( $b['fab_border_radius'] ?? '' );
		$font_config               = self::build_font_config( FieldSanitizer::sanitize_font_family( $b['font_family'] ?? '' ) );

		return array(
			'background'          => FieldSanitizer::sanitize_hex_color( $b['background'] ?? '' ),
			'secondaryBackground' => FieldSanitizer::sanitize_hex_color( $b['secondary_background'] ?? '' ),
			'primaryText'         => FieldSanitizer::sanitize_hex_color( $b['primary_text'] ?? '' ),
			'secondaryText'       => FieldSanitizer::sanitize_hex_color( $b['secondary_text'] ?? '' ),
			'accent'              => FieldSanitizer::sanitize_hex_color( $b['accent'] ?? '' ),
			'icons'               => FieldSanitizer::sanitize_hex_color( $b['icons'] ?? '' ),
			'buttonIcon'          => FieldSanitizer::sanitize_hex_color( $b['button_icon'] ?? '' ),
			'fontFamily'          => $font_config['fontFamily'],
			'fontFamilyName'      => $font_config['fontFamilyName'],
			'fontFaces'           => $font_config['fontFaces'],
			'primaryFontSize'     => FieldSanitizer::sanitize_font_size( $b['primary_font_size'] ?? '' ),
			'secondaryFontSize'   => FieldSanitizer::sanitize_font_size( $b['secondary_font_size'] ?? '' ),
			'fabBorderRadius'     => $fab_border_radius,
			'fabBorderRounded'    => $fab_border_radius_rounded,
		);
	}

	/**
	 * Builds the fontFamily fallback stack, fontFamilyName, and fontFaces manifest for the widget config.
	 *
	 * Empty family → fontFamily '' and fontFaces []. Non-empty → CSS fallback stack
	 * (e.g. '"Roboto", sans-serif') and the cached manifest entries. The generic
	 * fallback comes from the font's category in googleFonts.json so the widget
	 * degrades sensibly when the font files are unavailable.
	 *
	 * @since 0.3.0
	 * @param string $family Sanitized font-family value (output of sanitize_font_family()).
	 * @return array{fontFamily:string,fontFamilyName:string,fontFaces:array<int,array{weight:int,unicodeRange:string,url:string}>}
	 */
	public static function build_font_config( string $family ): array {
		$family = FieldSanitizer::normalize_font_family_name( $family );

		if ( '' === $family ) {
			return array(
				'fontFamily'     => '',
				'fontFamilyName' => '',
				'fontFaces'      => array(),
			);
		}

		$generic = Fonts::category_generic( $family );

		return array(
			'fontFamily'     => '"' . $family . '", ' . $generic,
			'fontFamilyName' => $family,
			'fontFaces'      => Fonts::get_manifest( $family ),
		);
	}

	/**
	 * Builds the privacy banner portion of the widget config.
	 *
	 * Extracted to keep get_widget_appearance_config() under the cyclomatic-complexity limit.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $s Effective settings array.
	 * @return array<string, mixed> Privacy banner config keys.
	 */
	public static function get_privacy_banner_config( array $s ): array {
		$url     = FieldSanitizer::sanitize_privacy_url( $s['privacy_policy_url'] ?? '' );
		$message = $s['privacy_banner_message'] ?? '';
		$label   = $s['privacy_policy_label'] ?? '';

		if ( '' === $url ) {
			$url = FieldSanitizer::sanitize_privacy_url( get_privacy_policy_url() );
		}

		$resolved_message = FieldSanitizer::sanitize_text_bounded(
			self::resolve_content_field(
				(string) $message,
				Settings::DEFAULT_PRIVACY_BANNER_MESSAGE
			),
			Settings::MAX_PRIVACY_MESSAGE_LENGTH
		);

		$enabled = isset( $s['privacy_banner_enabled'] ) ? (bool) $s['privacy_banner_enabled'] : true;

		if ( $enabled && '' === $url && self::message_has_privacy_placeholder( $resolved_message ) ) {
			$enabled = false;
		}

		return array(
			'privacyPolicyUrl'     => $url,
			'privacyBannerEnabled' => $enabled,
			'privacyBannerMessage' => $resolved_message,
			'privacyPolicyLabel'   => FieldSanitizer::sanitize_text_bounded(
				self::resolve_content_field(
					(string) $label,
					Settings::DEFAULT_PRIVACY_POLICY_LABEL
				),
				Settings::MAX_PRIVACY_LABEL_LENGTH
			),
		);
	}

	/**
	 * Whether the message text contains a privacy-policy placeholder.
	 *
	 * @since 0.15.0
	 * @param string $message Resolved banner message.
	 * @return bool
	 */
	private static function message_has_privacy_placeholder( string $message ): bool {
		return str_contains( $message, Settings::PRIVACY_PLACEHOLDER )
			|| str_contains( $message, Settings::LEGACY_PRIVACY_PLACEHOLDER );
	}
}
