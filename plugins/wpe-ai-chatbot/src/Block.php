<?php
/**
 * Registers the "AI Chatbot — Embedded Block" Gutenberg block.
 *
 * The block renders the chatbot widget inline on the frontend when the
 * "Embedded Block" layout is active in the AI Chatbot settings. When a
 * different layout is selected the block outputs nothing on the frontend,
 * and the editor shows a descriptive placeholder so authors understand the
 * block is present but inactive.
 *
 * @package WPE\AI\Chatbot
 * @since 0.7.0
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Handles registration and server-side rendering of the embedded chatbot block.
 */
class Block {

	/**
	 * Frontend instance injected by Plugin. Null on admin-only requests.
	 *
	 * @var Frontend|null
	 */
	private ?Frontend $frontend;

	/**
	 * Constructs the block with an optional Frontend dependency.
	 *
	 * @param Frontend|null $frontend Shared frontend instance.
	 */
	public function __construct( ?Frontend $frontend ) {
		$this->frontend = $frontend;
	}

	/**
	 * Registers the block type with WordPress.
	 *
	 * @since 0.7.0
	 * @return void
	 */
	public function register(): void {
		add_filter( 'block_categories_all', array( $this, 'register_category' ) );

		wp_register_script(
			'wpe-ai-chatbot-embedded-block-editor',
			WPE_AI_CHATBOT_PLUGIN_URL . 'blocks/embedded-chatbot/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-i18n' ),
			WPE_AI_CHATBOT_VERSION,
			false
		);

		if ( is_admin() ) {
			wp_localize_script(
				'wpe-ai-chatbot-embedded-block-editor',
				'wpeAiChatbotBlockEditor',
				array(
					'currentLayout' => $this->get_current_layout(),
					'settingsUrl'   => admin_url( 'admin.php?page=power-chatbot' ),
				)
			);
		}

		register_block_type(
			WPE_AI_CHATBOT_PLUGIN_DIR . 'blocks/embedded-chatbot',
			array(
				'editor_script'   => 'wpe-ai-chatbot-embedded-block-editor',
				'render_callback' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * Returns the stored default_layout value, normalised to a valid option.
	 *
	 * @since 0.7.0
	 * @return string One of 'floating', 'side_panel', or 'embedded_block'.
	 */
	private function get_current_layout(): string {
		$s      = Settings::get_settings();
		$layout = sanitize_key( (string) ( $s['default_layout'] ?? '' ) );
		return in_array( $layout, Settings::ALLOWED_LAYOUTS, true ) ? $layout : 'floating';
	}

	/**
	 * Adds the "WP Engine AI" block category to the editor if it is not already present.
	 *
	 * @since 0.7.0
	 * @param array<int,array<string,mixed>> $categories Existing block categories.
	 * @return array<int,array<string,mixed>> Modified list.
	 */
	public function register_category( array $categories ): array {
		foreach ( $categories as $category ) {
			if ( 'power' === ( $category['slug'] ?? '' ) ) {
				return $categories;
			}
		}

		return array_merge(
			array(
				array(
					'slug'  => 'power',
					'title' => __( 'WP Engine AI', 'wpe-ai-chatbot' ),
					'icon'  => null,
				),
			),
			$categories
		);
	}

	/**
	 * Server-side render callback for the embedded chatbot block.
	 *
	 * @since 0.7.0
	 * @param array<string,mixed> $attributes Block attributes (unused).
	 * @param string              $content    Inner blocks content (unused for this block).
	 * @return string Rendered HTML.
	 */
	public function render( array $attributes, string $content ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- block API requires both parameters
		unset( $attributes, $content );
		$appearance = WidgetConfig::get_widget_appearance_config();
		$layout     = $appearance['defaultLayout'] ?? '';

		if ( 'embedded_block' !== $layout ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview check, no action taken.
		if ( isset( $_GET['wpe_ai_chatbot_preview'] ) && current_user_can( Plugin::required_capability() ) ) {
			return '';
		}

		if ( null === $this->frontend ) {
			return '';
		}

		if ( ! $this->frontend->can_display_for_current_request() ) {
			return '';
		}

		if ( ! $this->frontend->enqueue_embedded_assets() ) {
			return '';
		}

		return '<div id="wpe-ai-chatbot-embedded-container" class="wpe-ai-chatbot-embedded-block"></div>';
	}
}
