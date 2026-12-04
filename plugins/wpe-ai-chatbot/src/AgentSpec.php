<?php
/**
 * The gateway agent a settings snapshot describes.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WPE\AI\Agents\KnowledgeBase;

defined( 'ABSPATH' ) || exit;

/**
 * Class AgentSpec
 *
 * The only place that composes the system prompt and resolves grounding.
 * Preview and every gateway write build it from a settings snapshot, so they
 * cannot drift.
 */
final class AgentSpec {

	const DEFAULT_MODEL  = 'google/gemini-3.5-flash-lite';
	const ALLOWED_MODELS = array(
		'google/gemini-3.5-flash-lite',
		'google/gemini-3.8-flash',
		'anthropic/claude-sonnet-5-5',
	);

	/**
	 * Output-token ceiling per turn. On reasoning models it covers thinking and answer.
	 *
	 * @since 0.14.0
	 * @var int
	 */
	const MAX_TOKENS = 10240;

	/**
	 * Option key holding the site's KB collection binding, written by kb-sync.
	 * Mirrors CollectionManager::OPTION_BINDING.
	 */
	const KB_BINDING_OPTION = 'wpe_kb_sync_collection';

	/**
	 * Maximum character length of the fully-composed system prompt accepted by the gateway.
	 *
	 * The site prompt is stored at Settings::MAX_SITE_PROMPT_STORE_LENGTH (32 768), which
	 * equals this value, but tone-of-voice and guardrail blocks are appended after storage,
	 * so the composed prompt can exceed this limit.
	 *
	 * @var int
	 */
	const MAX_PROMPT_LENGTH = 32768;

	/**
	 * Composed system prompt.
	 *
	 * @var string
	 */
	private $system_prompt;

	/**
	 * Gateway model id.
	 *
	 * @var string
	 */
	private $model;

	/**
	 * Knowledge base grounding, or null when the agent has none.
	 *
	 * @var KnowledgeBase|null
	 */
	private $grounding;

	/**
	 * Constructor.
	 *
	 * @since 0.14.0
	 * @param string             $system_prompt Composed system prompt.
	 * @param string             $model         Gateway model id.
	 * @param KnowledgeBase|null $grounding     Knowledge base grounding.
	 */
	private function __construct( string $system_prompt, string $model, ?KnowledgeBase $grounding ) {
		$this->system_prompt = $system_prompt;
		$this->model         = $model;
		$this->grounding     = $grounding;
	}

	/**
	 * Builds the spec from a settings snapshot and grounding facts.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings  Chatbot settings (stored shape); missing keys use defaults.
	 * @param KnowledgeBase|null  $grounding Grounding bound to the agent, or null when none.
	 * @return self
	 */
	public static function from_settings( array $settings, ?KnowledgeBase $grounding ): self {
		$with_tone = ToneOfVoice::compose(
			(string) ( $settings['site_prompt'] ?? '' ),
			(string) ( $settings['tone_seriousness'] ?? ToneOfVoice::DEFAULT_SERIOUSNESS ),
			(string) ( $settings['tone_custom_text'] ?? '' ),
			ToneOfVoice::axes_from_settings( $settings )
		);

		return new self(
			Guardrails::compose( $with_tone, null !== $grounding ),
			self::normalize_model( (string) ( $settings['model'] ?? self::DEFAULT_MODEL ) ),
			$grounding
		);
	}

	/**
	 * Builds the spec for a settings snapshot, resolving grounding from the
	 * site's KB binding.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings Chatbot settings (stored shape).
	 * @return self
	 */
	public static function for_settings( array $settings ): self {
		return self::from_settings( $settings, self::grounding_for( $settings ) );
	}

	/**
	 * Resolves the grounding the agent should carry for a settings snapshot.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings Settings snapshot.
	 * @return KnowledgeBase|null Grounding, or null when disabled or unbound.
	 */
	public static function grounding_for( array $settings ): ?KnowledgeBase {
		return KbIndexing::grounding_enabled_from( $settings ) ? self::build_grounding( $settings ) : null;
	}

	/**
	 * Builds the grounding configuration from the site's bound KB collection.
	 *
	 * The collection is shared with other consumers that index a wider scope,
	 * so the post-type filter is always explicit. Does not check whether
	 * grounding is enabled; use grounding_for() for that.
	 *
	 * @since 0.14.0
	 * @param array<string,mixed> $settings Settings snapshot to read the post-type scope from.
	 * @return KnowledgeBase|null KB grounding, or null when unbound or nothing is retrievable.
	 */
	public static function build_grounding( array $settings ): ?KnowledgeBase {
		$binding = get_option( self::KB_BINDING_OPTION, array() );

		if ( ! is_array( $binding ) || ! isset( $binding['collection_id'] ) ) {
			return null;
		}

		$collection_id = (string) $binding['collection_id'];
		if ( '' === $collection_id ) {
			return null;
		}

		$post_types = KbIndexing::retrieval_slugs_from( $settings );

		// KnowledgeBase drops an empty list and serialises `filters: null`, which
		// would hand the agent the whole shared collection. No grounding at all
		// is the safer read of a site with nothing retrievable.
		if ( array() === $post_types ) {
			return null;
		}

		$grounding = new KnowledgeBase();
		$grounding->add( $collection_id, $collection_id, array( 'type' => $post_types ) );

		return $grounding;
	}

	/**
	 * Returns an allowed chatbot model or the default model.
	 *
	 * @since 0.14.0
	 * @param string $model Model identifier to normalize.
	 * @return string Allowed model identifier.
	 */
	public static function normalize_model( string $model ): string {
		$clean = sanitize_text_field( wp_unslash( $model ) );
		return in_array( $clean, self::ALLOWED_MODELS, true ) ? $clean : self::DEFAULT_MODEL;
	}

	/**
	 * Composed system prompt: site prompt, tone block, then guardrails.
	 *
	 * @since 0.14.0
	 * @return string
	 */
	public function system_prompt(): string {
		return $this->system_prompt;
	}

	/**
	 * Gateway model id.
	 *
	 * @since 0.14.0
	 * @return string
	 */
	public function model(): string {
		return $this->model;
	}

	/**
	 * Knowledge base grounding, or null when the agent has none.
	 *
	 * @since 0.14.0
	 * @return KnowledgeBase|null
	 */
	public function grounding(): ?KnowledgeBase {
		return $this->grounding;
	}

	/**
	 * Whether a knowledge base is bound to the agent.
	 *
	 * @since 0.14.0
	 * @return bool
	 */
	public function has_grounding(): bool {
		return null !== $this->grounding;
	}

	/**
	 * Whether the composed prompt is longer than the gateway accepts.
	 *
	 * @since 0.14.0
	 * @return bool
	 */
	public function exceeds_prompt_limit(): bool {
		return mb_strlen( $this->system_prompt ) > self::MAX_PROMPT_LENGTH;
	}

	/**
	 * User-facing message for a prompt over the limit.
	 *
	 * @since 0.14.0
	 * @return string
	 */
	public static function prompt_too_long_message(): string {
		return __( 'The system prompt is too long. Try shortening your site prompt or custom tone text.', 'wpe-ai-chatbot' );
	}
}
