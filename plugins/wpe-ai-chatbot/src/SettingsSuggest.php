<?php
/**
 * AI-suggested settings REST endpoint for WPE AI Chatbot.
 *
 * Exposes POST /settings/suggest, which calls the AI gateway to generate
 * site-specific chatbot settings and returns them sanitized, without
 * persisting anything.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPE\AI\KnowledgeBase\Sync\CollectionMetadata;

defined( 'ABSPATH' ) || exit;

/**
 * Class SettingsSuggest
 *
 * REST endpoint that calls the gateway for a one-shot, unsaved suggestion.
 * scope=settings/fields=agent_context returns site_prompt; fields=conversation_starters
 * returns suggested_prompts. scope=appearance returns branding colors and font_family.
 */
class SettingsSuggest {

	/**
	 * Gateway model used for the suggestion completion.
	 *
	 * Declares ResponseFormatType json_schema in the gateway catalog
	 * (google/gemini-3.5-flash-lite entry in internal/model/catalog_models.go).
	 *
	 * @var string
	 */
	const SUGGESTION_MODEL = 'google/gemini-3.5-flash-lite';

	/**
	 * Reasoning effort sent with every suggest request.
	 *
	 * Already the model default; pinned so a provider default change can't add latency or exhaust MAX_OUTPUT_TOKENS.
	 *
	 * @var string
	 */
	const SUGGESTION_REASONING_EFFORT = 'minimal';

	/**
	 * REST route for the suggest endpoint.
	 *
	 * @var string
	 */
	const REST_ROUTE_SUGGEST = '/settings/suggest';

	/**
	 * Allowed scope values for the suggest endpoint.
	 *
	 * Each value must have a corresponding branch in handle_suggest().
	 *
	 * @var string[]
	 */
	const ALLOWED_SCOPES = array( 'settings', 'appearance' );

	/**
	 * Allowed color modes for appearance suggestions.
	 *
	 * @var string[]
	 */
	const ALLOWED_COLOR_MODES = array( 'light', 'dark' );

	/**
	 * Allowed fields values for scope=settings.
	 *
	 * @var string[]
	 */
	const ALLOWED_FIELDS = array( 'agent_context', 'conversation_starters', 'tone' );

	/**
	 * PHP time limit (seconds) raised before the appearance CSS+LLM path.
	 *
	 * Worst case is ~80 s (4 × 5 s fetches + 2 × 30 s gateway calls). Hosts
	 * with a 30 s default would otherwise hard-kill the request.
	 *
	 * @var int
	 */
	const APPEARANCE_TIME_LIMIT = 90;

	/**
	 * Maximum number of post-type labels included in the prompt.
	 *
	 * Bounds prompt length on installs with many registered post types.
	 *
	 * @var int
	 */
	const MAX_PROMPT_POST_TYPES = 10;

	/**
	 * Maximum characters of each post-type description included in the prompt.
	 *
	 * @var int
	 */
	const MAX_PROMPT_POST_TYPE_DESCRIPTION_LENGTH = 200;

	/**
	 * Section skeleton the generated site_prompt must follow.
	 *
	 * Describes each section instead of showing a filled-in template, which
	 * the model otherwise copies verbatim when site context is thin.
	 *
	 * @var string
	 */
	const SITE_PROMPT_SKELETON = "Role:\n<One short paragraph: who the assistant is for this specific site, what the site offers, and how it helps visitors.>\n\nRules:\n- <4-6 rules specific to this site's subject: claims, promises, or advice that would be harmful, misleading, or require a professional for this kind of site.>\n- Ask targeted clarifying questions whenever a user's query lacks essential details (use examples relevant to this site) before answering.\n- End responses with an open-ended, contextual follow-up question to guide the user to the next step and sustain conversation.\n- Never invent or assume unverified facts: if requested information is not published on the site, state clearly that you do not have it, then ask a follow-up question prompting the user to rephrase or explore an alternative on-site topic.\n\nConstraints:\n- Scope: Everything published on this site, with a focus on <the site's main subjects>\n- Cannot: <actions or commitments it must not make>\n- Escalation: <which site-specific requests to decline and leave to the site owner>; when the visitor asks for a human, support agent, or help with orders, returns, billing, or account issues, direct them to the site's contact page\n- Format: <list or step formatting suited to this site's content>";

	/**
	 * Target length for a generated site_prompt.
	 *
	 * Keeps output inside MAX_OUTPUT_TOKENS; the stored cap stays Settings::MAX_SITE_PROMPT_STORE_LENGTH.
	 *
	 * @var int
	 */
	const SITE_PROMPT_TARGET_LENGTH = 3000;

	/**
	 * Target length for generated conversation starters.
	 *
	 * Popover chips truncate at roughly this width; the stored cap stays Settings::MAX_PROMPT_LENGTH.
	 *
	 * @var int
	 */
	const SUGGESTED_PROMPT_TARGET_LENGTH = 40;

	/**
	 * Output token ceiling per suggest field.
	 *
	 * Runaway guard only; thinking tokens count toward it, so it sits well above typical output.
	 *
	 * @var array<string, int>
	 */
	const MAX_OUTPUT_TOKENS = array(
		'agent_context'         => 4096,
		'conversation_starters' => 2048,
		'tone'                  => 2048,
	);

	/**
	 * Prompt headings for SiteOutline list sections.
	 *
	 * @var array<string, string>
	 */
	const OUTLINE_LABELS = array(
		'pages'              => 'Pages',
		'categories'         => 'Top categories',
		'product_categories' => 'Product categories',
	);

	/**
	 * Site-context metadata builder.
	 *
	 * @var CollectionMetadata
	 */
	private CollectionMetadata $metadata;

	/**
	 * Site structure outline builder.
	 *
	 * @var SiteOutline
	 */
	private SiteOutline $outline;

	/**
	 * Optional gateway completion client override (null resolves at runtime).
	 *
	 * @var GatewayCompletionClient|null
	 */
	private $completion_client;

	/**
	 * Optional gateway base URL override (null resolves at runtime).
	 *
	 * @var string|null
	 */
	private $gateway_url_override;

	/**
	 * Constructor.
	 *
	 * @since 0.7.0
	 * @param CollectionMetadata|null      $metadata             Optional metadata builder for testing.
	 * @param GatewayCompletionClient|null $completion_client    Optional completion client override for testing.
	 * @param SiteOutline|null             $outline              Optional site outline builder for testing.
	 * @param string|null                  $gateway_url_override Optional gateway URL override for testing.
	 */
	public function __construct( ?CollectionMetadata $metadata = null, ?GatewayCompletionClient $completion_client = null, ?SiteOutline $outline = null, ?string $gateway_url_override = null ) {
		$this->metadata             = $metadata ?? new CollectionMetadata();
		$this->completion_client    = $completion_client;
		$this->outline              = $outline ?? new SiteOutline();
		$this->gateway_url_override = $gateway_url_override;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the suggest REST route.
	 *
	 * @since 0.7.0
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			Settings::REST_NAMESPACE,
			self::REST_ROUTE_SUGGEST,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_suggest' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'scope'      => array(
						'required'          => false,
						'default'           => 'settings',
						'type'              => 'string',
						'enum'              => self::ALLOWED_SCOPES,
						'sanitize_callback' => 'sanitize_key',
					),
					'fields'     => array(
						'required'          => false,
						'default'           => 'agent_context',
						'type'              => 'string',
						'enum'              => self::ALLOWED_FIELDS,
						'sanitize_callback' => 'sanitize_key',
					),
					'color_mode' => array(
						'required'          => false,
						'default'           => 'light',
						'type'              => 'string',
						'enum'              => self::ALLOWED_COLOR_MODES,
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	/**
	 * Permission callback — requires the Chatbot capability (Plugin::required_capability()).
	 *
	 * Returns false for unauthenticated requests (WordPress maps this to 401)
	 * and for authenticated users without the capability (mapped to 403).
	 *
	 * @since 0.7.0
	 * @return bool
	 */
	public function check_permission(): bool {
		return current_user_can( Plugin::required_capability() );
	}

	/**
	 * Handles POST /settings/suggest.
	 *
	 * Dispatches to the appropriate handler based on the validated `scope` arg.
	 *
	 * @since 0.7.0
	 * @param WP_REST_Request $request The incoming REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_suggest( WP_REST_Request $request ) {
		$scope = (string) $request->get_param( 'scope' );

		if ( 'appearance' === $scope ) {
			$color_mode = (string) $request->get_param( 'color_mode' );
			if ( ! in_array( $color_mode, self::ALLOWED_COLOR_MODES, true ) ) {
				$color_mode = 'light';
			}
			return $this->handle_suggest_appearance( $color_mode );
		}

		return $this->handle_suggest_settings( (string) $request->get_param( 'fields' ) );
	}

	/**
	 * Handles scope=appearance: derives branding from the active block theme
	 * and falls back to model-based role assignment from homepage CSS candidates
	 * when no usable theme.json palette is found.
	 *
	 * @since 0.7.0
	 * @param string $color_mode Requested light or dark mode.
	 * @return WP_REST_Response|WP_Error
	 */
	private function handle_suggest_appearance( string $color_mode ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express WP_REST_Response|WP_Error as a native union return type.
		// CSS extraction, role assignment, and palette generation can reach
		// ~80 s total. Raise the PHP time limit
		// defensively so hosts with a 30 s default return a clean error rather
		// than a hard kill. Disabled PHP functions are unavailable to
		// function_exists(), so no error suppression is required.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( self::APPEARANCE_TIME_LIMIT );
		}

		$client = $this->resolve_completion_client();

		$raw = AppearanceThemeDeriver::derive();
		if ( null !== $raw ) {
			return $this->appearance_response_for_mode( $raw, 'theme_palette', $color_mode, $client );
		}

		$candidates = HomepageCssExtractor::extract();

		if ( null === $candidates ) {
			return new WP_Error(
				'no_visual_data_found',
				__( 'No visual data could be extracted from this site. Add a site title, use a block theme with a colour palette, or ensure the homepage is publicly accessible.', 'wpe-ai-chatbot' ),
				array( 'status' => 422 )
			);
		}

		if ( null === $client ) {
			return new WP_Error(
				'gateway_error',
				__( 'The AI gateway is not configured.', 'wpe-ai-chatbot' ),
				array( 'status' => 502 )
			);
		}

		$derived = AppearanceLlmDeriver::derive( $candidates, $client );

		if ( is_wp_error( $derived ) ) {
			if ( 'no_visual_data_found' === $derived->get_error_code() ) {
				return $derived;
			}

			return $this->appearance_gateway_rest_error( $derived );
		}

		return $this->appearance_response_for_mode( $derived, 'css_extraction', $color_mode, $client );
	}

	/**
	 * Resolves and builds an appearance response for the requested color mode.
	 *
	 * @param array<string, string>        $raw        Observed, role-assigned palette.
	 * @param string                       $source     Original palette source.
	 * @param string                       $color_mode Requested light or dark mode.
	 * @param GatewayCompletionClient|null $client     Gateway completion client, or null when unavailable.
	 * @return WP_REST_Response|WP_Error
	 */
	private function appearance_response_for_mode( array $raw, string $source, string $color_mode, ?GatewayCompletionClient $client ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express WP_REST_Response|WP_Error as a native union return type.
		$resolved = AppearancePaletteResolver::resolve(
			$raw,
			$color_mode,
			$client
		);

		if ( is_wp_error( $resolved ) ) {
			return $this->appearance_gateway_rest_error( $resolved );
		}

		return $this->appearance_response_from_raw(
			$resolved['branding'],
			$resolved['generated'] ? 'generated_variant' : $source
		);
	}

	/**
	 * Builds the appearance REST response from a sanitized branding map.
	 *
	 * The font is reduced to its primary family name because the admin font
	 * picker matches values against bare Google family names. Block themes may
	 * declare full stacks such as `"Source Serif Pro", serif`.
	 *
	 * @param array<string, string> $raw    Sanitized color/font map.
	 * @param string                $source Response source label.
	 * @return WP_REST_Response
	 */
	private function appearance_response_from_raw( array $raw, string $source ): WP_REST_Response {
		$branding = array();
		foreach ( AppearanceLlmDeriver::COLOR_ROLES as $key ) {
			$branding[ $key ] = FieldSanitizer::sanitize_hex_color( $raw[ $key ] ?? '' );
		}
		$branding['button_icon'] = AppearanceButtonIconDeriver::derive( $branding );

		$font_family = FieldSanitizer::normalize_font_family_name(
			FieldSanitizer::sanitize_font_family( $raw['font_family'] ?? '' )
		);

		return new WP_REST_Response(
			array(
				'branding'    => $branding,
				'font_family' => $font_family,
				'source'      => $source,
				'template_id' => 'custom',
			),
			200
		);
	}

	/**
	 * Handles scope=settings: AI-generates site_prompt or suggested_prompts.
	 *
	 * Agent-context requests return site_prompt; conversation-starter
	 * requests return suggested_prompts.
	 *
	 * @since 0.7.0
	 * @param string $fields Which fields to generate ('agent_context'|'conversation_starters').
	 * @return WP_REST_Response|WP_Error
	 */
	private function handle_suggest_settings( string $fields ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express WP_REST_Response|WP_Error as a native union return type.
		$post_types = KbIndexing::retrieval_slugs_from( Settings::get_settings() );
		$context    = $this->metadata->build( $post_types );

		if ( $this->is_context_insufficient( $context ) ) {
			return new WP_Error(
				'insufficient_site_context',
				__( 'Not enough site information to generate suggestions. Add a site title, tagline, or post-type content.', 'wpe-ai-chatbot' ),
				array( 'status' => 422 )
			);
		}

		$client = $this->resolve_completion_client();
		if ( null === $client ) {
			return new WP_Error(
				'gateway_error',
				__( 'The AI gateway is not configured.', 'wpe-ai-chatbot' ),
				array( 'status' => 502 )
			);
		}

		if ( 'agent_context' === $fields ) {
			$context['outline'] = $this->outline->for_instructions( $post_types );
		} elseif ( 'conversation_starters' === $fields ) {
			$context['outline'] = $this->outline->for_conversation_starters( $post_types );
		}

		$gateway_result = $client->complete( $this->build_request_payload( $context, $fields ) );
		if ( is_wp_error( $gateway_result ) ) {
			return $this->rest_error_from_gateway( $gateway_result, 'settings_suggest' );
		}

		$parsed = $this->parse_completion( $gateway_result, $fields );
		if ( is_wp_error( $parsed ) ) {
			GatewayFailure::log_gateway_failure(
				'settings_suggest',
				GatewayFailure::gateway_error_status( $parsed ),
				GatewayFailure::gateway_error_detail( $parsed )
			);

			return $parsed;
		}

		$sanitized = $this->sanitize_suggestion( $parsed );

		return new WP_REST_Response(
			array_merge( $sanitized, array( 'template_id' => 'custom' ) ),
			200
		);
	}

	/**
	 * Returns true when there is not enough site context to generate suggestions.
	 *
	 * Insufficient means title, tagline, and all post-type labels are all absent.
	 * Any one present is enough context for the model.
	 *
	 * @param array<string, mixed> $context Result of CollectionMetadata::build().
	 * @return bool
	 */
	private function is_context_insufficient( array $context ): bool {
		if ( '' !== (string) ( $context['site']['title'] ?? '' ) ) {
			return false;
		}

		if ( '' !== (string) ( $context['site']['tagline'] ?? '' ) ) {
			return false;
		}

		foreach ( (array) ( $context['post_types'] ?? array() ) as $entry ) {
			if ( '' !== (string) ( $entry['label'] ?? '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Builds the chat completions request payload array.
	 *
	 * The schema and prompt are scoped to the requested fields so the model
	 * generates only what will be applied to the form.
	 *
	 * @param array<string, mixed> $context Site context from CollectionMetadata::build().
	 * @param string               $fields  Which fields to generate.
	 * @return array<string, mixed>
	 */
	private function build_request_payload( array $context, string $fields ): array {
		if ( 'conversation_starters' === $fields ) {
			$schema = array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'suggested_prompts' ),
				'properties'           => array(
					'suggested_prompts' => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => Settings::MAX_PROMPTS,
						'items'    => array(
							'type'      => 'string',
							'maxLength' => Settings::MAX_PROMPT_LENGTH,
						),
					),
				),
			);
		} elseif ( 'tone' === $fields ) {
			$schema = array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'tone_custom_text' ),
				'properties'           => array(
					'tone_custom_text' => array(
						'type'      => 'string',
						'maxLength' => Settings::MAX_TONE_CUSTOM_TEXT_LENGTH,
					),
				),
			);
		} else {
			$schema = array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'site_prompt' ),
				'properties'           => array(
					'site_prompt' => array(
						'type'      => 'string',
						'maxLength' => Settings::MAX_SITE_PROMPT_STORE_LENGTH,
					),
				),
			);
		}

		return array(
			'model'            => self::SUGGESTION_MODEL,
			'max_tokens'       => self::MAX_OUTPUT_TOKENS[ $fields ] ?? self::MAX_OUTPUT_TOKENS['agent_context'],
			'reasoning_effort' => self::SUGGESTION_REASONING_EFFORT,
			'messages'         => array(
				array(
					'role'    => 'user',
					'content' => $this->build_prompt( $context, $fields ),
				),
			),
			'response_format'  => array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => 'chatbot_settings_suggestion',
					'strict' => true,
					'schema' => $schema,
				),
			),
		);
	}

	/**
	 * Extracts suggestion fields from a completions response body.
	 *
	 * Only validates fields that match the requested $fields scope — the model
	 * is only asked to generate one set at a time.
	 *
	 * @param array<string, mixed> $body   Decoded gateway response body.
	 * @param string               $fields Which fields were requested.
	 * @return array<string, mixed>|WP_Error
	 */
	private function parse_completion( array $body, string $fields ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		if ( 'length' === ( $body['choices'][0]['finish_reason'] ?? null ) ) {
			return $this->malformed_response_error( 'output truncated at max_tokens' );
		}

		$content = $body['choices'][0]['message']['content'] ?? null;

		if ( ! is_string( $content ) ) {
			return $this->malformed_response_error();
		}

		$decoded = json_decode( $content, true );

		if ( ! is_array( $decoded ) ) {
			return $this->malformed_response_error();
		}

		if ( 'conversation_starters' === $fields ) {
			if ( ! is_array( $decoded['suggested_prompts'] ?? null ) ) {
				return $this->malformed_response_error();
			}

			$prompts = array_values( array_filter( (array) $decoded['suggested_prompts'], 'is_string' ) );
			if ( empty( $prompts ) ) {
				return $this->malformed_response_error();
			}

			return array( 'suggested_prompts' => $prompts );
		}

		if ( 'tone' === $fields ) {
			if (
				! is_string( $decoded['tone_custom_text'] ?? null )
				|| '' === trim( $decoded['tone_custom_text'] )
			) {
				return $this->malformed_response_error();
			}

			return array( 'tone_custom_text' => $decoded['tone_custom_text'] );
		}

		if ( ! is_string( $decoded['site_prompt'] ?? null ) || '' === trim( $decoded['site_prompt'] ) ) {
			return $this->malformed_response_error();
		}

		return array( 'site_prompt' => $decoded['site_prompt'] );
	}

	/**
	 * Returns the standard malformed-response WP_Error.
	 *
	 * @param string $detail Optional safe diagnostic detail for logs.
	 * @return WP_Error
	 */
	private function malformed_response_error( string $detail = '' ): WP_Error {
		$data = array( 'status' => 502 );
		if ( '' !== $detail ) {
			$data['detail'] = $detail;
		}

		return new WP_Error(
			'malformed_suggestion_response',
			__( 'The AI gateway returned an unexpected response.', 'wpe-ai-chatbot' ),
			$data
		);
	}

	/**
	 * Sanitizes raw suggestion fields through the existing field sanitizers.
	 *
	 * Only keys present in $raw are sanitized and returned; each button only
	 * generates the fields it owns.
	 *
	 * @param array<string, mixed> $raw Parsed suggestion from the model.
	 * @return array<string, mixed>
	 */
	private function sanitize_suggestion( array $raw ): array {
		$sanitized = array();

		if ( isset( $raw['site_prompt'] ) ) {
			$sanitized['site_prompt'] = SettingsSanitizer::sanitize_agent_field( 'site_prompt', $raw['site_prompt'] );
		}

		if ( isset( $raw['suggested_prompts'] ) ) {
			$sanitized['suggested_prompts'] = SettingsSanitizer::sanitize_content_field( 'suggested_prompts', $raw['suggested_prompts'] );
		}

		if ( isset( $raw['tone_custom_text'] ) ) {
			$sanitized['tone_custom_text'] = SettingsSanitizer::sanitize_personality_field( 'tone_custom_text', $raw['tone_custom_text'] );
		}

		return $sanitized;
	}

	/**
	 * Builds the user prompt from the site context array.
	 *
	 * The instruction at the end is scoped to the requested fields so the
	 * model only generates what will be applied.
	 *
	 * @param array<string, mixed> $context Site metadata from CollectionMetadata::build().
	 * @param string               $fields  Which fields to generate.
	 * @return string
	 */
	private function build_prompt( array $context, string $fields ): string {
		$site_title = (string) ( $context['site']['title'] ?? '' );
		$site_url   = (string) ( $context['site']['url'] ?? '' );
		$tagline    = (string) ( $context['site']['tagline'] ?? '' );

		$type_labels = $this->post_type_prompt_labels( $context );

		$lines = array(
			'You are configuring an AI chat assistant for a WordPress website.',
			'',
			'Site information:',
		);

		if ( '' !== $site_title ) {
			$lines[] = '- Title: ' . $site_title;
		}
		if ( '' !== $site_url ) {
			$lines[] = '- URL: ' . $site_url;
		}
		if ( '' !== $tagline ) {
			$lines[] = '- Tagline: ' . $tagline;
		}
		if ( ! empty( $type_labels ) ) {
			$lines[] = '- Content types: ' . implode( ', ', $type_labels );
		}

		$outline_lines = $this->outline_prompt_lines( (array) ( $context['outline'] ?? array() ) );
		$lines         = array_merge( $lines, $outline_lines );
		$lines[]       = '';

		if ( 'conversation_starters' === $fields ) {
			$lines[] = sprintf(
				/* translators: 1: max prompt count, 2: target prompt length */
				__(
					'Generate %1$d suggested_prompts — short conversation starters a visitor might click to start chatting. Each must fit on a small button: a few words, under %2$d characters.',
					'wpe-ai-chatbot'
				),
				Settings::MAX_PROMPTS,
				self::SUGGESTED_PROMPT_TARGET_LENGTH
			);
			if ( array() !== $outline_lines ) {
				$lines[] = __(
					'Base every starter on an item listed in the site structure so the site\'s content can answer it. Do not invent topics the site does not list.',
					'wpe-ai-chatbot'
				);
			}
			$lines[] = __(
				'Write natural visitor questions, but keep them general rather than asking for an assessment of the visitor\'s own situation (their results, symptoms, case, or finances) or for live stock, prices, availability, or bookings.',
				'wpe-ai-chatbot'
			);
		} elseif ( 'tone' === $fields ) {
			$lines[] = sprintf(
				/* translators: %d: max tone custom text length */
				__(
					'Generate tone_custom_text — a short custom tone-of-voice instruction for this site\'s chatbot (personality, seriousness, and voice). Not a site_prompt and not conversation starters. Max %1$d characters.',
					'wpe-ai-chatbot'
				),
				Settings::MAX_TONE_CUSTOM_TEXT_LENGTH
			);
		} else {
			$lines[] = sprintf(
				/* translators: 1: target site_prompt length */
				__(
					'Generate a site_prompt — system instructions describing this site\'s purpose, the chatbot\'s responsibilities, key topics, and operational constraints. Do not include tone, personality, energy, verbosity, emoji, or writing-style instructions; those are configured separately. Max %1$d characters.',
					'wpe-ai-chatbot'
				),
				self::SITE_PROMPT_TARGET_LENGTH
			);
			$lines[] = __(
				'Follow the structure below exactly: keep the "Role:", "Rules:", and "Constraints:" headings and bullet formats, and replace every <...> placeholder with content written for this site. Infer the site\'s subject and audience from the site information and write rules that only make sense for this kind of site, not generic rules that fit any website. If the site information does not reveal the subject, describe the site generically instead of guessing one. Only name products or services that appear in the site information. Use plain text with no markdown headings or bold.',
				'wpe-ai-chatbot'
			);
			$lines[] = __(
				'The site structure is a partial snapshot and the site keeps growing: use it to understand the site, but never list page, post, or category names in Scope or anywhere else, and keep the fixed Scope wording so no site content is ever out of scope. Rules must only prevent harmful, misleading, or unqualified advice; never forbid helpful answers about topics the site covers.',
				'wpe-ai-chatbot'
			);
			$lines[] = __(
				'Always include the clarifying-question, follow-up-question, missing-information, and human-handoff rules shown in the structure below. Adapt examples to this site when helpful, but keep each rule\'s meaning. For handoffs, say "the contact page" without inventing URLs, emails, or phone numbers unless they appear in the site information.',
				'wpe-ai-chatbot'
			);
			$lines[] = '';
			$lines[] = 'Structure:';
			$lines[] = self::SITE_PROMPT_SKELETON;
		}

		return implode( "\n", $lines );
	}

	/**
	 * Formats a SiteOutline result as "Site structure" prompt lines.
	 *
	 * @param array<string, mixed> $outline SiteOutline::for_instructions() or for_conversation_starters() result.
	 * @return string[]
	 */
	private function outline_prompt_lines( array $outline ): array {
		$lines = array();

		foreach ( self::OUTLINE_LABELS as $key => $label ) {
			$items = array_filter( (array) ( $outline[ $key ] ?? array() ), 'is_string' );
			if ( array() !== $items ) {
				$lines[] = '- ' . $label . ': ' . implode( '; ', $items );
			}
		}

		foreach ( (array) ( $outline['recent'] ?? array() ) as $recent ) {
			$titles = array_filter( (array) ( $recent['titles'] ?? array() ), 'is_string' );
			if ( array() !== $titles ) {
				$lines[] = '- Recent ' . (string) ( $recent['label'] ?? '' ) . ': ' . implode( '; ', $titles );
			}
		}

		$front_page_text = (string) ( $outline['front_page_text'] ?? '' );
		if ( '' !== $front_page_text ) {
			$lines[] = '- Homepage text: ' . $front_page_text;
		}

		if ( array() === $lines ) {
			return array();
		}

		return array_merge( array( '', 'Site structure:' ), $lines );
	}

	/**
	 * Formats post-type labels for the prompt, appending descriptions when set.
	 *
	 * @param array<string, mixed> $context Site metadata from CollectionMetadata::build().
	 * @return string[]
	 */
	private function post_type_prompt_labels( array $context ): array {
		$type_labels = array();
		foreach ( (array) ( $context['post_types'] ?? array() ) as $entry ) {
			$label = (string) ( $entry['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}

			$description = trim( (string) ( $entry['description'] ?? '' ) );
			if ( '' !== $description ) {
				$label .= ' (' . mb_substr( $description, 0, self::MAX_PROMPT_POST_TYPE_DESCRIPTION_LENGTH ) . ')';
			}

			$type_labels[] = $label;
		}

		return array_slice( $type_labels, 0, self::MAX_PROMPT_POST_TYPES );
	}

	/**
	 * Re-expresses an admission refusal as a REST 403, keeping the cause and
	 * Portal link an access refusal carries.
	 *
	 * @param WP_Error $error Admission refusal from the gateway client.
	 * @return WP_Error
	 */
	private function admission_refusal_rest_error( WP_Error $error ): WP_Error {
		$data           = $error->get_error_data();
		$data           = is_array( $data ) ? $data : array();
		$data['status'] = 403;

		return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
	}

	/**
	 * Maps appearance LLM/resolver gateway failures to public REST errors.
	 *
	 * @param WP_Error $error Error from AppearanceLlmDeriver or AppearancePaletteResolver.
	 * @return WP_Error
	 */
	private function appearance_gateway_rest_error( WP_Error $error ): WP_Error {
		if ( 'insufficient_credits' === $error->get_error_code() ) {
			return $this->insufficient_credits_rest_error( $error );
		}

		if ( in_array( $error->get_error_code(), array( 'billing_account_pending', 'maintenance', 'entitlement_required' ), true ) ) {
			return $this->admission_refusal_rest_error( $error );
		}

		$this->log_gateway_suggest_failure( $error, 'appearance_suggest' );

		if ( 'malformed_suggestion_response' === $error->get_error_code() ) {
			return new WP_Error(
				$error->get_error_code(),
				$error->get_error_message(),
				array( 'status' => 502 )
			);
		}

		return new WP_Error(
			'gateway_error',
			__( 'The AI gateway request failed.', 'wpe-ai-chatbot' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Maps a gateway WP_Error to a REST error, preserving insufficient_credits.
	 *
	 * @param WP_Error $error   Error from a gateway completion call.
	 * @param string   $context Short label for diagnostic logging.
	 * @return WP_Error
	 */
	private function rest_error_from_gateway( WP_Error $error, string $context ): WP_Error {
		if ( 'insufficient_credits' === $error->get_error_code() ) {
			return $this->insufficient_credits_rest_error( $error );
		}

		if ( in_array( $error->get_error_code(), array( 'billing_account_pending', 'maintenance', 'entitlement_required' ), true ) ) {
			return $this->admission_refusal_rest_error( $error );
		}

		$this->log_gateway_suggest_failure( $error, $context );

		return new WP_Error(
			'gateway_error',
			__( 'The AI gateway request failed.', 'wpe-ai-chatbot' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Logs a gateway failure using safe detail from the WP_Error when present.
	 *
	 * @param WP_Error $error   Error from a gateway completion call.
	 * @param string   $context Short label for diagnostic logging.
	 * @return void
	 */
	private function log_gateway_suggest_failure( WP_Error $error, string $context ): void {
		$detail = GatewayFailure::gateway_error_detail( $error );
		if ( '' === $detail ) {
			$detail = $error->get_error_message();
		}

		GatewayFailure::log_gateway_failure(
			$context,
			GatewayFailure::gateway_error_status( $error ),
			$detail
		);
	}

	/**
	 * Maps an insufficient_credits gateway error to REST 402.
	 *
	 * @param WP_Error $error Error from a gateway completion call.
	 * @return WP_Error
	 */
	private function insufficient_credits_rest_error( WP_Error $error ): WP_Error {
		return new WP_Error(
			'insufficient_credits',
			$error->get_error_message(),
			array( 'status' => 402 )
		);
	}

	/**
	 * Resolves a gateway completion client for server-side requests.
	 *
	 * Returns the injected override when set, or creates an HTTP client from
	 * the runtime URL. Uses wpe_ai_gateway_url (internal docker/server-to-server
	 * URL) first, then falls back to the POWER_AI_GATEWAY_URL constant.
	 * Intentionally does NOT use wpe_ai_gateway_public_url — that option is the
	 * browser-facing URL (embedded in the widget page) and is not reachable
	 * from server-side PHP.
	 *
	 * @return GatewayCompletionClient|null Client, or null when unavailable.
	 */
	private function resolve_completion_client(): ?GatewayCompletionClient {
		if ( null !== $this->completion_client ) {
			return $this->completion_client;
		}

		if ( null !== $this->gateway_url_override ) {
			$base_url = rtrim( $this->gateway_url_override, '/' );
			return '' === $base_url ? null : new GatewayCompletionHttpClient( $base_url );
		}

		$internal = (string) get_option( 'wpe_ai_gateway_url', '' );
		if ( '' !== $internal ) {
			return new GatewayCompletionHttpClient( rtrim( $internal, '/' ) );
		}

		if ( defined( 'POWER_AI_GATEWAY_URL' ) && is_string( POWER_AI_GATEWAY_URL ) && '' !== POWER_AI_GATEWAY_URL ) {
			return new GatewayCompletionHttpClient( rtrim( POWER_AI_GATEWAY_URL, '/' ) );
		}

		return null;
	}
}
