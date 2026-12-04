<?php
/**
 * Admin script configuration for WPE AI Chatbot.
 *
 * Projects stored settings into the payload localized onto the admin React app.
 * Mirrors the role WidgetConfig fills for the widget.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class AdminConfig
 *
 * Builds the settings payload localized onto the admin script. All methods are
 * static — no instance needed.
 */
class AdminConfig {

	/**
	 * Builds the settings array for the admin script: the effective settings
	 * plus admin-only data (FAB icon, session policy metadata, KB state).
	 *
	 * @since 0.2.0
	 * @return array<string, mixed> Settings ready for JS localisation.
	 */
	public static function get_settings_for_admin(): array {
		$settings = KbIndexing::normalize_post_type_scope( Settings::get_settings() );

		// The admin form shows the privacy defaults in the admin's locale.
		if ( Settings::DEFAULT_PRIVACY_BANNER_MESSAGE === $settings['privacy_banner_message'] ) {
			/* translators: {privacy_policy} is replaced with the privacy policy hyperlink — do not translate the placeholder. */
			$settings['privacy_banner_message'] = __( 'By chatting to AI Assistant, you agree to our {privacy_policy}.', 'wpe-ai-chatbot' );
		}
		if ( Settings::DEFAULT_PRIVACY_POLICY_LABEL === $settings['privacy_policy_label'] ) {
			$settings['privacy_policy_label'] = __( 'privacy policy', 'wpe-ai-chatbot' );
		}

		$widget_config                   = get_option( Frontend::OPTION_WIDGET_CONFIG, array() );
		$settings['fab_icon']            = is_array( $widget_config ) ? ( (string) ( $widget_config['fab_icon'] ?? '' ) ) : '';
		$settings['session_policy']      = SessionAllowance::effective_session_policy();
		$settings['session_policy_meta'] = SessionPolicy::definition();

		$kb_binding                     = get_option( AgentSpec::KB_BINDING_OPTION, array() );
		$settings['kb_collection_id']   = is_array( $kb_binding ) ? (string) ( $kb_binding['collection_id'] ?? '' ) : '';
		$settings['kb_grounding_state'] = AgentServices::instance()->status()->status( $settings );

		return array_merge( $settings, ChatEligibility::admin_status_payload() );
	}

	/**
	 * Builds the config object localized onto the admin script handle.
	 *
	 * @since 0.2.0
	 * @param bool $show_provision_notice Whether to include the provision notice config block.
	 * @return array<string,mixed>
	 */
	public static function build_script_settings( bool $show_provision_notice ): array {
		$settings = array(
			'restUrl'     => esc_url_raw( rest_url( Settings::REST_NAMESPACE . Settings::REST_ROUTE_SETTINGS ) ),
			'restNonce'   => wp_create_nonce( 'wp_rest' ),
			'pluginUrl'   => esc_url_raw( (string) WPE_AI_CHATBOT_PLUGIN_URL ),
			'settings'    => self::get_settings_for_admin(),
			'templates'   => Templates::get_templates(),
			'kbRestUrl'   => esc_url_raw( rest_url( 'wpe-kb/v1' ) ),
			'kbRestNonce' => wp_create_nonce( 'wp_rest' ),
		);

		if ( $show_provision_notice ) {
			$error_code                  = (string) get_transient( AgentProvisioner::TRANSIENT_PROVISION_ERROR );
			$settings['provisionNotice'] = array(
				'restUrl'  => esc_url_raw( rest_url( Settings::REST_NAMESPACE . ProvisionNotice::REST_ROUTE ) ),
				'retryUrl' => esc_url_raw( rest_url( Settings::REST_NAMESPACE . ProvisionNotice::REST_ROUTE_RETRY ) ),
				'message'  => '' !== $error_code
					? ProvisionNotice::provision_error_message( $error_code )
					: null,
			);
		}

		$settings['wpPrivacyPolicyUrl'] = FieldSanitizer::sanitize_privacy_url( get_privacy_policy_url() );
		$settings['toneOptions']        = ToneOfVoice::get_admin_options();
		$settings['contentLimits']      = Settings::content_limits();
		$settings['contentDefaults']    = Settings::content_defaults();

		return $settings;
	}
}
