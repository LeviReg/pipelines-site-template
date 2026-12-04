<?php
/**
 * Settings persistence and REST save endpoint for WPE AI Chatbot.
 *
 * Keys stored in the shared option:
 *   welcome_message_logged_in  string   Greeting for logged-in visitors.
 *   welcome_message_anonymous  string   Greeting for logged-out visitors.
 *   composer_placeholder       string   Composer input placeholder text.
 *   suggested_prompts          string[] Up to 5 quick-action prompts (conversation starters).
 *   custom_css                 string   CSS injected into the widget shadow DOM.
 *                                       CONTRAST CONSTRAINT: overrides MUST satisfy WCAG AA
 *                                       (4.5 : 1 for body text; 3 : 1 for UI components).
 *                                       This is a deployment-time responsibility — the plugin
 *                                       sanitizes for injection safety but cannot enforce contrast.
 *   branding                   array    Nested visual styling fields (see BRANDING_FIELD_KEYS).
 *   proactive_triggers         array    Behavior-based popup prompts (see sanitize_proactive_triggers()).
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Class Settings
 *
 * Owns shared settings persistence and exposes a REST endpoint for saving settings.
 * Persistence goes through SettingsFieldTable.
 */
class Settings {

	/**
	 * WordPress option key used to store plugin settings.
	 *
	 * @var string
	 */
	const OPTION_KEY = 'wpe_ai_chatbot_settings';

	/**
	 * REST API namespace for all plugin endpoints.
	 *
	 * @var string
	 */
	const REST_NAMESPACE = \WPE_AI_CHATBOT_REST_NAMESPACE;

	/**
	 * REST route for the settings endpoint.
	 *
	 * @var string
	 */
	const REST_ROUTE_SETTINGS = '/settings';

	/**
	 * REST route for read-only Knowledge Base grounding health.
	 *
	 * @var string
	 */
	const REST_ROUTE_KB_GROUNDING_STATE = '/settings/kb-grounding-state';

	/**
	 * REST route for the read-only composed system prompt preview.
	 *
	 * @var string
	 */
	const REST_ROUTE_COMPOSED_PROMPT = '/settings/composed-prompt';

	/**
	 * Maximum number of suggested prompts accepted.
	 *
	 * @var int
	 */
	const MAX_PROMPTS = 5;

	/**
	 * Maximum character length of a single suggested prompt.
	 *
	 * @var int
	 */
	const MAX_PROMPT_LENGTH = 200;

	/**
	 * Maximum character length of the custom CSS value.
	 *
	 * @var int
	 */
	const MAX_CUSTOM_CSS_LENGTH = 10000;

	/**
	 * Maximum character length of the font-family value.
	 *
	 * @var int
	 */
	const MAX_FONT_FAMILY_LENGTH = 200;

	/**
	 * Minimum accepted primary/secondary font size, in pixels.
	 *
	 * @var int
	 */
	const MIN_FONT_SIZE_PX = 1;

	/**
	 * Maximum accepted primary/secondary font size, in pixels.
	 *
	 * @var int
	 */
	const MAX_FONT_SIZE_PX = 50;

	/**
	 * Maximum number of page/URL visibility rules stored.
	 *
	 * @var int
	 */
	const MAX_VISIBILITY_RULES = 50;

	/**
	 * Maximum character length of a single visibility rule value.
	 *
	 * @var int
	 */
	const MAX_RULE_VALUE_LENGTH = 500;

	/**
	 * Maximum character length stored for the site prompt (write-time cap).
	 *
	 * Matches the gateway agent's own system-prompt limit. The full stored value
	 * is pushed to the gateway agent via AgentSync.
	 *
	 * @var int
	 */
	const MAX_SITE_PROMPT_STORE_LENGTH = 32768;

	/**
	 * Maximum character length of the custom tone text field.
	 *
	 * @var int
	 */
	const MAX_TONE_CUSTOM_TEXT_LENGTH = 1000;

	/**
	 * Maximum character length of a welcome message.
	 *
	 * @var int
	 */
	const MAX_WELCOME_MESSAGE_LENGTH = 500;

	/**
	 * Default welcome message for logged-in visitors when the admin has not set one.
	 *
	 * @var string
	 */
	const DEFAULT_WELCOME_MESSAGE_LOGGED_IN = '👋 Hi, {name}! How can I help you today?';

	/**
	 * Default welcome message for anonymous visitors when the admin has not set one.
	 *
	 * @var string
	 */
	const DEFAULT_WELCOME_MESSAGE_ANONYMOUS = '👋 Hi there! How can I help you today?';

	/**
	 * Default composer placeholder when the admin has not set one.
	 *
	 * @var string
	 */
	const DEFAULT_COMPOSER_PLACEHOLDER = 'Ask AI Assistant anything...';

	/**
	 * Maximum character length of the composer placeholder.
	 *
	 * @var int
	 */
	const MAX_COMPOSER_PLACEHOLDER_LENGTH = 120;

	/**
	 * Default conversation starters shown until the admin customizes them.
	 *
	 * @var string[]
	 */
	const DEFAULT_SUGGESTED_PROMPTS = array( 'Where is my order?', 'Start a return', 'Contact support' );

	/**
	 * Default proactive bubble message when stored trigger copy is empty.
	 *
	 * @var string
	 */
	const DEFAULT_PROACTIVE_MESSAGE = 'Have a question? Chat with us!';

	/**
	 * Default widget content msgids used when the admin leaves a field blank.
	 *
	 * Admin UI shows these English source strings. The widget translates them
	 * in the browser when locale JED / .po entries exist.
	 *
	 * @return array{
	 *     welcome_message_logged_in: string,
	 *     welcome_message_anonymous: string,
	 *     composer_placeholder: string,
	 *     suggested_prompts: string[],
	 *     proactive_message: string
	 * }
	 */
	public static function content_defaults(): array {
		return array(
			'welcome_message_logged_in' => self::DEFAULT_WELCOME_MESSAGE_LOGGED_IN,
			'welcome_message_anonymous' => self::DEFAULT_WELCOME_MESSAGE_ANONYMOUS,
			'composer_placeholder'      => self::DEFAULT_COMPOSER_PLACEHOLDER,
			'suggested_prompts'         => self::DEFAULT_SUGGESTED_PROMPTS,
			'proactive_message'         => self::DEFAULT_PROACTIVE_MESSAGE,
		);
	}

	/**
	 * Validation limits for widget content fields (admin UI + sanitizer).
	 *
	 * @return array{
	 *     welcome_message: int,
	 *     composer_placeholder: int,
	 *     suggested_prompts: int,
	 *     suggested_prompt: int
	 * }
	 */
	public static function content_limits(): array {
		return array(
			'welcome_message'      => self::MAX_WELCOME_MESSAGE_LENGTH,
			'composer_placeholder' => self::MAX_COMPOSER_PLACEHOLDER_LENGTH,
			'suggested_prompts'    => self::MAX_PROMPTS,
			'suggested_prompt'     => self::MAX_PROMPT_LENGTH,
		);
	}

	/**
	 * Maximum character length of the privacy policy URL value.
	 *
	 * @var int
	 */
	const MAX_PRIVACY_URL_LENGTH = 2083;

	/**
	 * Maximum character length of the privacy banner message.
	 *
	 * @var int
	 */
	const MAX_PRIVACY_MESSAGE_LENGTH = 500;

	/**
	 * Maximum character length of the privacy policy link label.
	 *
	 * @var int
	 */
	const MAX_PRIVACY_LABEL_LENGTH = 100;

	/**
	 * Maximum character length of the floating button label.
	 *
	 * @var int
	 */
	const MAX_FAB_LABEL_LENGTH = 40;

	/**
	 * Brace-style placeholder replaced with the privacy policy link.
	 *
	 * @since 0.15.0
	 * @var string
	 */
	const PRIVACY_PLACEHOLDER = '{privacy_policy}';

	/**
	 * Bracket-style placeholder kept for sites that saved a custom message
	 * before the brace syntax shipped.
	 *
	 * @since 0.15.0
	 * @var string
	 */
	const LEGACY_PRIVACY_PLACEHOLDER = '[privacy_policy]';

	/**
	 * Default privacy banner message when the admin leaves the field blank.
	 *
	 * @var string
	 */
	const DEFAULT_PRIVACY_BANNER_MESSAGE = 'By chatting to AI Assistant, you agree to our {privacy_policy}.';

	/**
	 * Default privacy policy link label when the admin leaves the field blank.
	 *
	 * @var string
	 */
	const DEFAULT_PRIVACY_POLICY_LABEL = 'privacy policy';

	/**
	 * Allowed browser session scope names for the session_policy scopes array.
	 *
	 * Only session_events is currently validated and used by the chatbot runtime.
	 *
	 * @var string[]
	 */
	const ALLOWED_SESSION_SCOPES = array(
		'session_events',
	);

	/**
	 * Allowed proactive trigger types.
	 *
	 * @var string[]
	 */
	const ALLOWED_PROACTIVE_TRIGGER_TYPES = array( 'time_on_page', 'tab_blur', 'scroll_depth' );

	/**
	 * Allowed proactive trigger actions.
	 *
	 * @var string[]
	 */
	const ALLOWED_PROACTIVE_TRIGGER_ACTIONS = array( 'bubble', 'auto_open' );

	/**
	 * Maximum number of proactive triggers accepted.
	 *
	 * @var int
	 */
	const MAX_PROACTIVE_TRIGGERS = 10;

	/**
	 * Maximum character length of a proactive trigger's bubble message.
	 *
	 * @var int
	 */
	const MAX_PROACTIVE_MESSAGE_LENGTH = 200;

	/**
	 * Maximum delay (seconds) accepted for time_on_page / tab_blur thresholds.
	 *
	 * @var int
	 */
	const MAX_PROACTIVE_THRESHOLD_SECONDS = 3600;

	/**
	 * Maximum scroll_depth percentage accepted.
	 *
	 * @var int
	 */
	const MAX_PROACTIVE_SCROLL_PERCENT = 100;

	/**
	 * Maximum cooldown window (hours) accepted between proactive nudges.
	 *
	 * @var int
	 */
	const MAX_PROACTIVE_COOLDOWN_HOURS = 720;

	/**
	 * Maximum lifetime nudge count accepted per visitor (0 = unlimited).
	 *
	 * @var int
	 */
	const MAX_PROACTIVE_MAX_PER_VISITOR = 100;

	/**
	 * Default lifetime nudge count per visitor when proactive triggers are enabled.
	 *
	 * @var int
	 */
	const DEFAULT_PROACTIVE_MAX_PER_VISITOR = 3;

	/**
	 * Default cooldown window (hours) between proactive nudges.
	 *
	 * @var int
	 */
	const DEFAULT_PROACTIVE_COOLDOWN_HOURS = 24;

	/**
	 * Allowed values for the default_layout setting.
	 *
	 * @var string[]
	 */
	const ALLOWED_LAYOUTS = array( 'floating', 'side_panel', 'embedded_block' );

	/**
	 * Branding sub-field keys — the typed fields nested under the `branding` key.
	 *
	 * @var string[]
	 */
	const BRANDING_FIELD_KEYS = array(
		'background',
		'secondary_background',
		'primary_text',
		'secondary_text',
		'accent',
		'icons',
		'button_icon',
		'font_family',
		'primary_font_size',
		'secondary_font_size',
		'fab_border_radius',
		'fab_border_radius_rounded',
	);

	/**
	 * Allowed visibility rule types.
	 *
	 * @var string[]
	 */
	const ALLOWED_RULE_TYPES = array( 'url_exact', 'url_prefix', 'post_type' );

	/**
	 * Agent side effects of a save, or null when the agent is not wired.
	 *
	 * @var SettingsSaveHooks|null
	 */
	private ?SettingsSaveHooks $agent_hooks;

	/**
	 * Constructor. Registers the REST API init hook.
	 *
	 * @since 0.1.0
	 * @param SettingsSaveHooks|null $agent_hooks Agent save hooks; null skips agent locking.
	 */
	public function __construct( ?SettingsSaveHooks $agent_hooks = null ) {
		$this->agent_hooks = $agent_hooks;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the settings REST API route.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE_SETTINGS,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_save' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE_KB_GROUNDING_STATE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_get_kb_grounding_state' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE_COMPOSED_PROMPT,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_get_composed_prompt' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	/**
	 * Return Knowledge Base grounding health without persisting settings.
	 *
	 * @return WP_REST_Response Current grounding state.
	 */
	public function handle_get_kb_grounding_state(): WP_REST_Response {
		$state = AgentServices::instance()->status()->status( self::get_settings() );

		return new WP_REST_Response( $state, 200 );
	}

	/**
	 * Return the fully composed system prompt (site prompt + tone + guardrails).
	 *
	 * @since 0.11.0
	 * @return WP_REST_Response The composed prompt string.
	 */
	public function handle_get_composed_prompt(): WP_REST_Response {
		return new WP_REST_Response( array( 'composed_prompt' => AgentSpec::for_settings( self::get_settings() )->system_prompt() ), 200 );
	}

	/**
	 * Permission callback for the settings REST endpoint.
	 *
	 * @since 0.1.0
	 * @return bool True if the current user has the Chatbot capability, false otherwise.
	 */
	public function check_permission(): bool {
		return current_user_can( Plugin::required_capability() );
	}

	/**
	 * Handles a POST request to save plugin settings.
	 *
	 * Merges the incoming JSON body with existing stored settings, sanitizes all
	 * values, persists the result, and returns the saved settings.
	 *
	 * Merge is shallow (array_merge). All panel setting keys must be flat — nested
	 * objects are overwritten whole on partial update, not deep-merged.
	 *
	 * Response body: the persisted settings with defaults. Panels may attach transient
	 * response-only keys via the wpe_ai_chatbot_settings_response filter;
	 * these are not persisted and may change between releases.
	 *
	 * @since 0.1.0
	 * @param WP_REST_Request $request The incoming REST request.
	 * @return WP_REST_Response|WP_Error Saved settings on success, WP_Error on failure.
	 */
	public function handle_save( WP_REST_Request $request ) {
		$params = $request->get_json_params();

		// @phpstan-ignore function.alreadyNarrowedType (WP stub types get_json_params() as array; it returns null for invalid JSON at runtime)
		if ( ! is_array( $params ) ) {
			return new WP_Error(
				'invalid_json',
				__( 'Request body must be a JSON object.', 'wpe-ai-chatbot' ),
				array( 'status' => 400 )
			);
		}

		$prepared = self::prepare_save_payload( $params );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$params        = $prepared['params'];
		$action_params = $prepared['action_params'];
		$existing      = $prepared['existing'];
		$sanitized     = $prepared['sanitized'];
		$effective     = SettingsFieldTable::with_defaults( $sanitized );
		$agent_locked  = null === $this->agent_hooks ? false : $this->agent_hooks->begin( $effective, $existing, $action_params );
		if ( is_wp_error( $agent_locked ) ) {
			return $agent_locked;
		}

		try {
			$response = $this->persist_and_respond( $sanitized, $effective, $existing, $prepared['stored'], $params, $action_params );
		} finally {
			if ( null !== $this->agent_hooks ) {
				$this->agent_hooks->end( $agent_locked );
			}
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return new WP_REST_Response( $response, 200 );
	}

	/**
	 * Persists a prepared save, fires the saved action and builds the response.
	 *
	 * @param array<string,mixed> $sanitized     Writable settings to persist.
	 * @param array<string,mixed> $effective     Persisted settings with defaults.
	 * @param array<string,mixed> $existing      Settings with defaults before this save.
	 * @param array<string,mixed> $stored        Stored option before this save.
	 * @param array<string,mixed> $params        Sanitized request params.
	 * @param array<string,bool>  $action_params Save actions such as `kb_reconnect`.
	 * @return array<string,mixed>|WP_Error Response body, or an error when persisting failed.
	 */
	private function persist_and_respond( array $sanitized, array $effective, array $existing, array $stored, array $params, array $action_params ) {
		$saved = SettingsFieldTable::persist( $sanitized );

		if ( false === $saved && $sanitized !== $stored ) {
			return new WP_Error(
				'settings_save_failed',
				__( 'Failed to save settings.', 'wpe-ai-chatbot' ),
				array( 'status' => 500 )
			);
		}

		if ( null !== $this->agent_hooks ) {
			$this->agent_hooks->after_persist( $effective, $existing );
		}

		$effective = $this->sync_selected_font( $effective );

		if ( isset( $params['fab_icon'] ) ) {
			$effective = $this->sync_fab_icon( (string) $params['fab_icon'], $effective );
		}

		/**
		 * Fires after plugin settings are successfully persisted (or unchanged)
		 * AND after all derived writes (fonts, fab_icon) have completed.
		 *
		 * Used to invalidate downstream caches (e.g. the widget config transient).
		 * Not fired when update_option() fails with a genuine DB error.
		 *
		 * Moved after sync_selected_font() and sync_fab_icon() to ensure cache
		 * purges happen after ALL database writes, preventing a race where cached
		 * pages are rebuilt with stale font/icon data.
		 *
		 * @since 0.1.0
		 * @param array<string,mixed> $effective The persisted settings with defaults.
		 * @param array<string,mixed> $existing  Settings with defaults prior to this save.
		 */
		do_action( 'wpe_ai_chatbot_settings_saved', $effective, $existing );

		// Match AdminConfig: the admin form expects a complete policy, never the empty default.
		$effective['session_policy'] = SessionAllowance::effective_session_policy();

		$effective = array_merge( $effective, ChatEligibility::admin_status_payload() );

		/**
		 * Filters the REST response body returned after a settings save.
		 *
		 * Runs after persistence, so attached keys (e.g. a transient agent update status)
		 * are response-only and never written to the option.
		 *
		 * @since 0.1.0
		 * @param array<string,mixed> $effective The persisted settings with defaults.
		 * @param array<string,mixed> $existing  Settings with defaults prior to this save.
		 * @param array<string,mixed> $params    The raw request params.
		 */
		return apply_filters( 'wpe_ai_chatbot_settings_response', $effective, $existing, array_merge( $params, $action_params ) );
	}

	/**
	 * Validate and sanitize a settings save payload.
	 *
	 * Only writable field-table keys are taken from the request; everything
	 * else (response-only keys, internal keys, unknown keys) is ignored.
	 *
	 * @param array<string,mixed> $params Raw request parameters.
	 * @return array{params: array<string,mixed>, action_params: array<string,bool>, stored: array<string,mixed>, existing: array<string,mixed>, sanitized: array<string,mixed>}|WP_Error
	 */
	private static function prepare_save_payload( array $params ) {
		$action_params = array();
		if ( array_key_exists( 'kb_reconnect', $params ) ) {
			$action_params['kb_reconnect'] = self::sanitize_action_boolean( $params['kb_reconnect'] );
		}

		$input = array_intersect_key( $params, array_flip( SettingsFieldTable::writable_keys() ) );
		if ( array_key_exists( 'session_policy', $input ) && ! self::is_valid_session_policy_shape( $input['session_policy'] ) ) {
			return new WP_Error(
				'invalid_session_policy',
				__( 'Session policy must contain audience objects.', 'wpe-ai-chatbot' ),
				array( 'status' => 400 )
			);
		}

		$stored   = SettingsFieldTable::stored();
		$existing = SettingsFieldTable::with_defaults( $stored );
		if ( is_array( $input['session_policy'] ?? null ) ) {
			$stored_policy           = is_array( $stored['session_policy'] ?? null ) ? $stored['session_policy'] : array();
			$input['session_policy'] = self::merge_session_policy_for_save( $stored_policy, $input['session_policy'] );
		}

		$sanitized = SettingsSanitizer::sanitize_settings( array_merge( $stored, $input ) );

		if ( 'selected' === ( $sanitized['kb_post_type_scope'] ?? '' ) && empty( $sanitized['kb_selected_post_types'] ) ) {
			return new WP_Error(
				'invalid_kb_selected_post_types',
				__( 'Select at least one post type, or switch to all public post types.', 'wpe-ai-chatbot' ),
				array( 'status' => 400 )
			);
		}

		$tone_error = self::validate_tone_for_save( $sanitized, $existing );
		if ( is_wp_error( $tone_error ) ) {
			return $tone_error;
		}

		if ( isset( $sanitized['template_id'] ) ) {
			$template_id   = sanitize_key( (string) $sanitized['template_id'] );
			$stored_prompt = isset( $sanitized['site_prompt'] ) ? (string) $sanitized['site_prompt'] : '';
			$prompt_hash   = Templates::compute_hash( $stored_prompt );

			$sanitized['template_id'] = SettingsSanitizer::validate_template_match( $template_id, $prompt_hash );
		}

		return compact( 'params', 'action_params', 'stored', 'existing', 'sanitized' );
	}

	/**
	 * Sanitize a response-only action boolean.
	 *
	 * @param mixed $value Raw request value.
	 * @return bool
	 */
	private static function sanitize_action_boolean( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), array( '1', 'true' ), true );
		}

		return 1 === $value;
	}

	/**
	 * Rejects saves that introduce or change a blank custom-tone pair on any axis.
	 *
	 * An already-stored custom + blank pair is left unchanged so Appearance
	 * and Settings saves still persist. Repair (preset or non-blank text) is
	 * allowed; a request that newly creates or alters that invalid pair is not.
	 *
	 * @since 0.6.0
	 * @param array<string, mixed> $sanitized Sanitized settings about to be persisted.
	 * @param array<string, mixed> $existing  Settings prior to this save.
	 * @return true|WP_Error True when valid, WP_Error when custom tone text is blank.
	 */
	private static function validate_tone_for_save( array $sanitized, array $existing ) {
		$axes = array(
			array( 'tone_seriousness', 'tone_custom_text', 'invalid_tone_custom_text', __( 'Enter a custom tone description before saving.', 'wpe-ai-chatbot' ) ),
			array( 'tone_energy', 'tone_energy_custom_text', 'invalid_tone_energy_custom_text', __( 'Enter a custom energy description before saving.', 'wpe-ai-chatbot' ) ),
			array( 'tone_verbosity', 'tone_verbosity_custom_text', 'invalid_tone_verbosity_custom_text', __( 'Enter a custom length description before saving.', 'wpe-ai-chatbot' ) ),
		);

		foreach ( $axes as list( $value_key, $text_key, $code, $message ) ) {
			if ( self::introduces_blank_custom( $sanitized, $existing, $value_key, $text_key ) ) {
				return new WP_Error( $code, $message, array( 'status' => 400 ) );
			}
		}

		return true;
	}

	/**
	 * Whether a save newly creates or alters a custom + blank-text pair for one axis.
	 *
	 * @param array<string, mixed> $sanitized Sanitized settings about to be persisted.
	 * @param array<string, mixed> $existing  Settings prior to this save.
	 * @param string               $value_key Axis setting key.
	 * @param string               $text_key  Custom text setting key for the axis.
	 * @return bool
	 */
	private static function introduces_blank_custom( array $sanitized, array $existing, string $value_key, string $text_key ): bool {
		$new_value = (string) ( $sanitized[ $value_key ] ?? '' );
		$new_text  = trim( (string) ( $sanitized[ $text_key ] ?? '' ) );
		if ( 'custom' !== $new_value || '' !== $new_text ) {
			return false;
		}

		$old_value = (string) ( $existing[ $value_key ] ?? '' );
		$old_text  = trim( (string) ( $existing[ $text_key ] ?? '' ) );

		return ! ( 'custom' === $old_value && '' === $old_text );
	}

	/**
	 * Persists a new fab_icon SVG and injects the result into the response array.
	 *
	 * Extracted from handle_save() to keep that method's cyclomatic complexity ≤15.
	 * On DB failure a non-fatal warning is appended and the previous icon is returned.
	 *
	 * @since 0.1.0
	 * @param string               $raw_icon  The unsanitized SVG string from the request.
	 * @param array<string, mixed> $sanitized The persisted settings to augment.
	 * @return array<string, mixed> Settings with fab_icon (and optionally save_warnings) set.
	 */
	private function sync_fab_icon( string $raw_icon, array $sanitized ): array {
		$existing_widget_config    = get_option( Frontend::OPTION_WIDGET_CONFIG, array() );
		$widget_config             = is_array( $existing_widget_config ) ? $existing_widget_config : array();
		$widget_config['fab_icon'] = Frontend::sanitize_svg( $raw_icon );
		$wc_saved                  = update_option( Frontend::OPTION_WIDGET_CONFIG, $widget_config, false );

		if ( false === $wc_saved && $widget_config !== $existing_widget_config ) {
			$sanitized['save_warnings']   = is_array( $sanitized['save_warnings'] ?? null ) ? $sanitized['save_warnings'] : array();
			$sanitized['save_warnings'][] = __( 'Settings were saved, but the button icon could not be updated.', 'wpe-ai-chatbot' );
			$sanitized['fab_icon']        = is_array( $existing_widget_config )
				? (string) ( $existing_widget_config['fab_icon'] ?? '' )
				: '';
			return $sanitized;
		}

		// Inject the stored value into the response so the frontend resets the form to
		// the actual persisted icon rather than '' (which would wipe the icon on the next save).
		$sanitized['fab_icon'] = $widget_config['fab_icon'];
		return $sanitized;
	}

	/**
	 * Downloads (or prunes) the selected font after a successful save.
	 *
	 * When a font family is selected, ensures the woff2 files are cached locally
	 * and all other cached families are pruned. When "Site default" (empty string)
	 * is selected, prunes every cached family. On download failure the save still
	 * succeeds — a non-fatal warning is appended to the response.
	 *
	 * A retry that finally lands the manifest schedules its own purge: the
	 * settings themselves are unchanged on that save, so the render-affecting
	 * diff is empty, yet cached HTML still carries `fontFaces: []` from the
	 * failed attempt.
	 *
	 * @since 0.1.0
	 * @param array<string, mixed> $sanitized Persisted settings array.
	 * @return array<string, mixed> Settings array, possibly with save_warnings appended.
	 */
	private function sync_selected_font( array $sanitized ): array {
		$family = FieldSanitizer::normalize_font_family_name(
			isset( $sanitized['branding']['font_family'] )
				? (string) $sanitized['branding']['font_family']
				: ''
		);

		if ( '' === $family ) {
			Fonts::prune_except( '' );
			return $sanitized;
		}

		$was_cached = array() !== Fonts::get_manifest( $family );

		$result = Fonts::ensure_cached( $family );
		if ( is_wp_error( $result ) ) {
			$sanitized['save_warnings']   = is_array( $sanitized['save_warnings'] ?? null ) ? $sanitized['save_warnings'] : array();
			$sanitized['save_warnings'][] = __(
				'Settings were saved, but the selected font could not be downloaded and will use the site default until the next save.',
				'wpe-ai-chatbot'
			);

			return $sanitized;
		}

		if ( ! $was_cached && array() !== $result ) {
			CachePurge::schedule();
		}

		return $sanitized;
	}

	/**
	 * Returns the effective plugin settings: stored values over fixed defaults.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed> Every field in SettingsFieldTable, never empty.
	 */
	public static function get_settings(): array {
		return SettingsFieldTable::effective();
	}

	/**
	 * Option storing the version of the chatbot_enabled-default migration
	 * that has already run, so it executes at most once per site.
	 *
	 * @var string
	 */
	const CHATBOT_ENABLED_MIGRATION_OPTION = 'wpe_ai_chatbot_enabled_migration_version';

	/**
	 * Option storing the last agent backfill version pushed to an existing agent.
	 *
	 * Named for its first use (tone); it re-pushes prompt, model and output limit. A
	 * separate option is used as the completion marker so it only advances
	 * after the gateway push succeeds, independent of what the settings hold.
	 *
	 * @since 0.6.0
	 * @var string
	 */
	const TONE_BACKFILL_MIGRATION_OPTION = 'wpe_ai_chatbot_tone_backfill_version';

	/**
	 * Current version of the agent backfill: composed prompt, model and output limit.
	 *
	 * @since 0.6.0
	 * @var int
	 */
	const TONE_BACKFILL_MIGRATION_VERSION = 3;

	/**
	 * Current version of the server-owned Chatbot profile adoption.
	 *
	 * @var int
	 */
	const PROFILE_MIGRATION_VERSION = 1;

	/**
	 * Option storing the version of the profile adoption migration.
	 *
	 * @var string
	 */
	const PROFILE_MIGRATION_OPTION = 'wpe_ai_chatbot_profile_migration_version';

	/**
	 * Current version of the chatbot_enabled-default migration.
	 *
	 * @var int
	 */
	const CHATBOT_ENABLED_MIGRATION_VERSION = 1;

	/**
	 * Option storing the version of the audience_anonymous-default migration
	 * that has already run, so it executes at most once per site.
	 *
	 * @var string
	 */
	const AUDIENCE_ANONYMOUS_MIGRATION_OPTION = 'wpe_ai_chatbot_audience_anonymous_migration_version';

	/**
	 * Current version of the audience_anonymous-default migration.
	 *
	 * @var int
	 */
	const AUDIENCE_ANONYMOUS_MIGRATION_VERSION = 1;

	/**
	 * One-time, activation-triggered migration that preserves existing
	 * installs' current (disabled) anonymous-audience behavior when
	 * `audience_anonymous` changed from defaulting to false to defaulting to
	 * true — only a genuinely new install (nothing stored yet) is seeded
	 * with the new default; `SessionAllowance::anonymous_enabled()` still
	 * falls back to `false` for a missing key, so an upgraded site's absent
	 * key keeps resolving to its pre-upgrade behavior.
	 *
	 * Must run from the plugin activation hook — before any other activation
	 * step has a chance to write to this option — so a genuinely new install
	 * (nothing stored yet) is never mistaken for an upgrade. Gated by its own
	 * version option so it only ever applies once per site, per PHP-61.
	 *
	 * @return void
	 */
	public static function migrate_audience_anonymous_default(): void {
		$migration_version = (int) get_option( self::AUDIENCE_ANONYMOUS_MIGRATION_OPTION, 0 );
		if ( self::AUDIENCE_ANONYMOUS_MIGRATION_VERSION <= $migration_version ) {
			return;
		}

		if ( ! SettingsFieldTable::exists() ) {
			SettingsFieldTable::persist( array( 'audience_anonymous' => true ) );
		}

		update_option( self::AUDIENCE_ANONYMOUS_MIGRATION_OPTION, self::AUDIENCE_ANONYMOUS_MIGRATION_VERSION, false );
	}

	/**
	 * One-time, activation-triggered migration that preserves the widget's
	 * prior visibility for existing installs when `chatbot_enabled` changed
	 * from defaulting to true to defaulting to false.
	 *
	 * Must run from the plugin activation hook — before any other activation
	 * step has a chance to write to this option — so a genuinely new install
	 * (nothing stored yet) is never mistaken for an upgrade. Gated by its own
	 * version option so it only ever applies once per site, per PHP-61.
	 *
	 * @since 0.5.0
	 * @return void
	 */
	public static function migrate_chatbot_enabled_default(): void {
		$migration_version = (int) get_option( self::CHATBOT_ENABLED_MIGRATION_OPTION, 0 );
		if ( self::CHATBOT_ENABLED_MIGRATION_VERSION <= $migration_version ) {
			return;
		}

		$stored = SettingsFieldTable::stored();
		if ( ! empty( $stored ) && ! array_key_exists( 'chatbot_enabled', $stored ) ) {
			$stored['chatbot_enabled'] = true;
			SettingsFieldTable::persist( $stored );
		}

		update_option( self::CHATBOT_ENABLED_MIGRATION_OPTION, self::CHATBOT_ENABLED_MIGRATION_VERSION, false );
	}

	/**
	 * Returns a single setting value by key.
	 *
	 * @since 0.1.0
	 * @param string $key Setting key.
	 * @return mixed Effective value, or null for a key the field table does not declare.
	 */
	public static function get( string $key ) {
		return self::get_settings()[ $key ] ?? null;
	}

	/**
	 * Deep-merges a partial session policy request with the stored policy.
	 *
	 * @param array<string, mixed> $stored   Stored session policy.
	 * @param array<string, mixed> $incoming Session policy from the request.
	 * @return array<string, mixed>
	 */
	private static function merge_session_policy_for_save( array $stored, array $incoming ): array {
		$merged = array_merge( $stored, $incoming );

		foreach ( array( SessionAllowance::AUDIENCE_LOGGED_IN, SessionAllowance::AUDIENCE_ANONYMOUS ) as $audience ) {
			if ( is_array( $stored[ $audience ] ?? null ) && is_array( $incoming[ $audience ] ?? null ) ) {
				$merged[ $audience ] = array_merge( $stored[ $audience ], $incoming[ $audience ] );
			}
		}

		return $merged;
	}

	/**
	 * Validates the structural shape of a session policy request.
	 *
	 * Numeric values and scopes are sanitized separately; this guard prevents a
	 * malformed audience value from replacing an existing custom policy with
	 * defaults.
	 *
	 * @param mixed $value Raw session policy request value.
	 * @return bool
	 */
	private static function is_valid_session_policy_shape( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}

		foreach ( array( SessionAllowance::AUDIENCE_LOGGED_IN, SessionAllowance::AUDIENCE_ANONYMOUS ) as $audience ) {
			if ( array_key_exists( $audience, $value ) && ! is_array( $value[ $audience ] ) ) {
				return false;
			}
		}

		return true;
	}
}
