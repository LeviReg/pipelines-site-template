<?php
/**
 * Frontend widget controller for WPE AI Chatbot.
 *
 * Reads the Vite manifest, inlines the stub chunk into the page footer,
 * and localizes window.__wpeAiChatbot for the stub to consume.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WpeAuthCoreUrlValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Class Frontend
 *
 * Manages frontend asset loading and widget rendering for WPE AI Chatbot.
 */
class Frontend {

	/**
	 * Option key for widget configuration stored in wp_options.
	 *
	 * Holds the custom FAB icon SVG set by an admin. Contributes to the widget config
	 * transient cache. Plugin registers an update_option_{key} hook so any
	 * write to this option automatically invalidates the transient via reset_cache().
	 *
	 * @var string
	 */
	const OPTION_WIDGET_CONFIG = 'wpe_ai_chatbot_widget_config';

	/**
	 * Path to the Vite manifest, relative to the plugin directory.
	 *
	 * @var string
	 */
	const MANIFEST_RELATIVE_PATH = 'widget/dist/manifest.json';

	/**
	 * Manifest key for the stub entry point.
	 *
	 * @var string
	 */
	const MANIFEST_KEY_STUB = 'src/stub/stub.ts';

	/**
	 * Manifest key for the embedded entry point used by the block renderer.
	 *
	 * @var string
	 */
	const MANIFEST_KEY_EMBEDDED = 'src/embedded/embedded.ts';

	/**
	 * WP_Footer hook priority: runs after theme and plugin output so the widget is last in <body>.
	 *
	 * @var int
	 */
	const FOOTER_PRIORITY = 100;

	/**
	 * Transient key for the cached admin-controlled widget appearance config.
	 *
	 * Caches the output of get_widget_appearance_config() + fabIcon for TRANSIENT_TTL
	 * seconds. Invalidated by Settings::handle_save(). Does not include
	 * displayName, which is user-specific and always computed live.
	 *
	 * @var string
	 */
	const TRANSIENT_WIDGET_CONFIG = 'wpe_ai_chatbot_widget_cfg';

	/**
	 * TTL for the widget config transient (1 hour).
	 *
	 * @var int
	 */
	const TRANSIENT_TTL = HOUR_IN_SECONDS;

	/**
	 * WP_Kses allowlist for sanitizing a custom FAB SVG icon.
	 *
	 * Permits only structural and presentational SVG elements; blocks event
	 * handlers, <script>, <use>, and style attributes with arbitrary CSS.
	 *
	 * @var array<string, array<string, bool>>
	 */
	const SVG_ALLOWLIST = array(
		'svg'            => array(
			'xmlns'        => true,
			'viewbox'      => true,
			'width'        => true,
			'height'       => true,
			'fill'         => true,
			'stroke'       => true,
			'stroke-width' => true,
			'aria-hidden'  => true,
			'role'         => true,
			'id'           => true,
			'opacity'      => true,
			'style'        => true,
		),
		'path'           => array(
			'd'               => true,
			'fill'            => true,
			'fill-rule'       => true,
			'fill-opacity'    => true,
			'clip-rule'       => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'stroke-linecap'  => true,
			'stroke-linejoin' => true,
			'stroke-opacity'  => true,
			'opacity'         => true,
			'transform'       => true,
			'id'              => true,
			'style'           => true,
		),
		'circle'         => array(
			'cx'             => true,
			'cy'             => true,
			'r'              => true,
			'fill'           => true,
			'fill-opacity'   => true,
			'stroke'         => true,
			'stroke-width'   => true,
			'stroke-opacity' => true,
			'opacity'        => true,
			'transform'      => true,
			'id'             => true,
			'style'          => true,
		),
		'rect'           => array(
			'x'              => true,
			'y'              => true,
			'width'          => true,
			'height'         => true,
			'rx'             => true,
			'fill'           => true,
			'fill-opacity'   => true,
			'stroke'         => true,
			'stroke-opacity' => true,
			'opacity'        => true,
			'transform'      => true,
			'id'             => true,
			'style'          => true,
		),
		'g'              => array(
			'fill'           => true,
			'fill-opacity'   => true,
			'stroke'         => true,
			'stroke-opacity' => true,
			'opacity'        => true,
			'transform'      => true,
			'id'             => true,
			'style'          => true,
		),
		'polygon'        => array(
			'points'         => true,
			'fill'           => true,
			'fill-opacity'   => true,
			'stroke'         => true,
			'stroke-opacity' => true,
			'opacity'        => true,
			'transform'      => true,
			'id'             => true,
			'style'          => true,
		),
		'defs'           => array(
			'id' => true,
		),
		'lineargradient' => array(
			'id'                => true,
			'x1'                => true,
			'y1'                => true,
			'x2'                => true,
			'y2'                => true,
			'gradientunits'     => true,
			'gradienttransform' => true,
		),
		'radialgradient' => array(
			'id'            => true,
			'cx'            => true,
			'cy'            => true,
			'r'             => true,
			'fx'            => true,
			'fy'            => true,
			'gradientunits' => true,
		),
		'stop'           => array(
			'offset'       => true,
			'stop-color'   => true,
			'stop-opacity' => true,
			'style'        => true,
		),
		'title'          => array(),
	);

	/**
	 * SVG-specific CSS properties to allow inside style="" attributes.
	 *
	 * WordPress's safecss_filter_attr() only knows HTML CSS properties, so these
	 * SVG presentation properties must be added temporarily via the safe_style_css
	 * filter before wp_kses() runs, then removed immediately after.
	 *
	 * @var string[]
	 */
	const SVG_STYLE_PROPERTIES = array(
		'fill',
		'fill-opacity',
		'fill-rule',
		'stroke',
		'stroke-width',
		'stroke-linecap',
		'stroke-linejoin',
		'stroke-opacity',
		'stop-color',
		'stop-opacity',
		'clip-rule',
		'opacity',
	);

	/**
	 * Sanitizes an SVG string for use as the FAB icon.
	 *
	 * Runs wp_kses() against SVG_ALLOWLIST to strip disallowed tags and
	 * attributes. SVG presentation properties (fill, stroke, etc.) are added
	 * temporarily to the safe_style_css allowlist so that inline style=""
	 * attributes are preserved through WordPress's CSS sanitizer, then removed
	 * after the kses pass. A second regex pass strips url() and expression()
	 * from any remaining style values to block external resource loading.
	 *
	 * @since 0.2.0
	 * @param string $svg Raw SVG string.
	 * @return string Sanitized SVG string.
	 */
	public static function sanitize_svg( string $svg ): string {
		// Temporarily allow SVG CSS properties so safecss_filter_attr() does not
		// strip them from style="" attributes during the wp_kses() pass.
		$allow_svg_props = static function ( array $props ): array {
			return array_merge( $props, self::SVG_STYLE_PROPERTIES );
		};

		add_filter( 'safe_style_css', $allow_svg_props );
		$clean = wp_kses( $svg, self::SVG_ALLOWLIST );
		remove_filter( 'safe_style_css', $allow_svg_props );

		// After wp_kses, attribute values are double-quoted. Strip url() and
		// expression() from style values to block external resource loading.
		return (string) preg_replace_callback(
			'/\bstyle="([^"]*)"/i',
			static function ( array $m ): string {
				$safe = (string) preg_replace( '/\b(?:url|expression)\s*\([^)]*\)/i', 'none', $m[1] );
				return 'style="' . $safe . '"';
			},
			$clean
		);
	}

	/**
	 * Layout value injected by maybe_override_config_layout() for the current request.
	 *
	 * Stored here so apply_config_layout_override() can read it without a closure.
	 *
	 * @since 0.5.0
	 * @var string
	 */
	private string $layout_override = '';

	/**
	 * Process-level cache for the decoded Vite manifest.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $manifest_cache = null;

	/**
	 * Process-level cache for JS file content, keyed by filename.
	 *
	 * @var array<string, string>
	 */
	private static array $file_cache = array();

	/**
	 * Resets all process-level caches and deletes the widget config transient.
	 *
	 * Call in tearDown() for PHP-53 test isolation, and whenever the admin-controlled
	 * appearance config changes (e.g. after handle_save()).
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public static function reset_cache(): void {
		self::$manifest_cache = null;
		self::$file_cache     = array();
		self::delete_widget_config_transients();
	}

	/**
	 * Transient key for the cached widget appearance config.
	 *
	 * @since 0.10.0
	 * @return string
	 */
	public static function widget_config_transient_key(): string {
		return self::TRANSIENT_WIDGET_CONFIG;
	}

	/**
	 * Deletes the widget config transient.
	 *
	 * @return void
	 */
	private static function delete_widget_config_transients(): void {
		delete_transient( self::TRANSIENT_WIDGET_CONFIG );
	}

	/**
	 * Constructor. Registers WordPress frontend hooks.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {
		add_action( 'wp_footer', array( $this, 'render_widget' ), self::FOOTER_PRIORITY );

		// Hide admin bar in preview iframe.
		if ( isset( $_GET['wpe_ai_chatbot_preview'] ) && current_user_can( Plugin::required_capability() ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preview mode check, no action taken.
			add_filter( 'show_admin_bar', '__return_false' );
		}
	}

	/**
	 * Validates that a manifest filename contains only safe characters.
	 *
	 * Triggers a notice and returns false when the filename contains characters
	 * outside the allowed set (word characters, dots, hyphens).
	 *
	 * @since 0.1.0
	 * @param string $filename The filename from the Vite manifest.
	 * @param string $label    Human-readable label used in the error message (e.g. "app", "stub").
	 * @return bool True when the filename is safe, false otherwise.
	 */
	private function validate_manifest_filename( string $filename, string $label ): bool {
		if ( preg_match( '/^[\w.\-]+$/', $filename ) ) {
			return true;
		}

		wp_trigger_error(
			__CLASS__,
			sprintf( 'WPE AI Chatbot: %s filename contains unsafe characters (filename: %s).', $label, $filename ),
			E_USER_NOTICE
		);
		return false;
	}

	/**
	 * Returns true when the widget is being rendered in the admin preview iframe.
	 *
	 * Preview mode bypasses audience and page visibility checks so admins always
	 * see the widget regardless of current targeting configuration.
	 *
	 * @since 0.2.0
	 * @return bool
	 */
	private function is_preview_mode(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only mode check, no state mutation.
		return isset( $_GET['wpe_ai_chatbot_preview'] ) && current_user_can( Plugin::required_capability() );
	}

	/**
	 * Returns the effective layout, overriding the saved value with a preview_layout
	 * query parameter when in preview mode. This lets the admin panel pass the
	 * dropdown's current (unsaved) value so the iframe reflects it before saving.
	 *
	 * @since 0.5.0
	 * @param string $saved_layout Layout from the persisted widget appearance config.
	 * @return string Resolved layout string.
	 */
	private function resolve_preview_layout( string $saved_layout ): string {
		if ( ! $this->is_preview_mode() ) {
			return $saved_layout;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- preview-only read, no state change.
		$raw = sanitize_key( wp_unslash( (string) ( $_GET['preview_layout'] ?? '' ) ) );
		return in_array( $raw, Settings::ALLOWED_LAYOUTS, true ) ? $raw : $saved_layout;
	}

	/**
	 * Registers a one-time filter so the widget config JSON (window.__wpeAiChatbot)
	 * reflects $layout instead of whatever the DB holds. Only called in preview mode
	 * when the admin dropdown's unsaved value differs from the persisted one.
	 *
	 * Not called in production: in production the resolved layout always equals the
	 * DB value, so no override is needed and no filter is registered.
	 *
	 * @since 0.5.0
	 * @param string $layout Resolved layout string.
	 * @return void
	 */
	private function maybe_override_config_layout( string $layout ): void {
		if ( ! $this->is_preview_mode() ) {
			return;
		}
		$this->layout_override = $layout;
		add_filter( 'wpe_ai_chatbot_widget_config', array( $this, 'apply_config_layout_override' ) );
	}

	/**
	 * Filter callback: overrides defaultLayout in the widget config with the resolved preview layout.
	 *
	 * Self-removes after the first invocation so it cannot fire again if
	 * apply_filters('wpe_ai_chatbot_widget_config', ...) is called a second time
	 * in the same request (e.g. by a third-party plugin or test).
	 *
	 * @since 0.5.0
	 * @param array<string, mixed> $config Widget config array.
	 * @return array<string, mixed> Config with defaultLayout replaced.
	 */
	public function apply_config_layout_override( array $config ): array {
		remove_filter( 'wpe_ai_chatbot_widget_config', array( $this, 'apply_config_layout_override' ) );
		$config['defaultLayout'] = $this->layout_override;
		return $config;
	}

	/**
	 * Returns true when the current page satisfies the configured visibility rules.
	 *
	 * Mode 'all' always returns true. Mode 'include' returns true only when the
	 * current URL/post-type matches at least one rule. Mode 'exclude' returns
	 * false when matched.
	 *
	 * @since 0.2.0
	 * @return bool
	 */
	private function is_page_allowed(): bool {
		$mode = (string) Settings::get( 'visibility_mode' );
		if ( 'all' === $mode ) {
			return true;
		}
		$rules = Settings::get( 'visibility_rules' );
		if ( ! is_array( $rules ) || array() === $rules ) {
			// No rules configured: fail closed for include mode (nothing matches),
			// fail open for exclude mode (nothing to exclude).
			return 'exclude' === $mode;
		}
		$matched = $this->matches_any_rule( $rules );
		return 'include' === $mode ? $matched : ! $matched;
	}

	/**
	 * Returns true when the current request matches at least one visibility rule.
	 *
	 * Supported rule types:
	 *   url_exact  — exact match on the URL path, or full URL.
	 *   url_prefix — path starts with the rule value.
	 *   post_type  — current WordPress post type equals the rule value.
	 *
	 * @since 0.2.0
	 * @param array<mixed> $rules Sanitized rule objects from settings.
	 * @return bool
	 */
	private function matches_any_rule( array $rules ): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- REQUEST_URI is used as an exact-match representation; path is sanitized below and home_url() supplies the trusted authority.
		$raw_uri   = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '/';
		$path      = sanitize_text_field( (string) wp_parse_url( $raw_uri, PHP_URL_PATH ) );
		$full_url  = home_url( $raw_uri );
		$post_type = (string) get_post_type();

		foreach ( $rules as $rule ) {
			if ( $this->matches_rule( $rule, $path, $full_url, $post_type ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns true when one visibility rule matches the current request.
	 *
	 * @since 0.11.1
	 * @param mixed  $rule Sanitized visibility rule.
	 * @param string $path Current request path.
	 * @param string $full_url Current request URL.
	 * @param string $post_type Current WordPress post type.
	 * @return bool
	 */
	private function matches_rule( $rule, string $path, string $full_url, string $post_type ): bool {
		if ( ! is_array( $rule ) ) {
			return false;
		}

		$type  = (string) ( $rule['type'] ?? '' );
		$value = (string) ( $rule['value'] ?? '' );
		if ( '' === $value ) {
			return false;
		}
		if ( 'url_exact' === $type ) {
			return $this->matches_exact_url( $value, $path, $full_url );
		}
		if ( 'url_prefix' === $type ) {
			return 0 === strpos( $path, $value );
		}
		return 'post_type' === $type && '' !== $post_type && $value === $post_type;
	}

	/**
	 * Matches a path-only rule or an absolute URL rule against the current request.
	 *
	 * @since 0.11.1
	 * @param string $rule_value Configured URL rule.
	 * @param string $path Current request path.
	 * @param string $full_url Current request URL.
	 * @return bool
	 */
	private function matches_exact_url( string $rule_value, string $path, string $full_url ): bool {
		$parsed_rule = wp_parse_url( $rule_value );
		if ( is_array( $parsed_rule ) && isset( $parsed_rule['scheme'], $parsed_rule['host'] ) ) {
			return $this->normalize_absolute_url( $rule_value ) === $this->normalize_absolute_url( $full_url );
		}

		return $rule_value === $path;
	}

	/**
	 * Normalizes only case-insensitive URL components for exact comparison.
	 *
	 * Path, query, and trailing slash remain byte-sensitive.
	 *
	 * @since 0.11.1
	 * @param string $url Absolute URL.
	 * @return string
	 */
	private function normalize_absolute_url( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return $url;
		}

		$authority = strtolower( (string) $parts['scheme'] ) . '://' . strtolower( (string) $parts['host'] );
		if ( isset( $parts['port'] ) ) {
			$authority .= ':' . (int) $parts['port'];
		}

		$normalized = $authority . (string) ( $parts['path'] ?? '' );
		if ( isset( $parts['query'] ) ) {
			$normalized .= '?' . $parts['query'];
		}

		return $normalized;
	}

	/**
	 * Outputs the localized config and inlined stub script in the page footer.
	 *
	 * Reads the Vite manifest to locate the inlined entry chunk. Emits a
	 * window.__wpeAiChatbot assignment followed by the raw stub JS. Fails
	 * gracefully — logs a notice and emits nothing — when dist/ is not built.
	 * Skips rendering entirely when audience or page/URL targeting rules exclude
	 * the current request (unless the request is a preview from an admin).
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function render_widget(): void {
		if ( ! $this->can_display_for_current_request() ) {
			return;
		}

		$appearance = WidgetConfig::get_widget_appearance_config();
		$layout     = $this->resolve_preview_layout( $appearance['defaultLayout'] ?? '' );

		// Ensure the widget config JSON reflects the resolved layout so the stub
		// JS initialises with the correct isEmbedded / FAB state even when the
		// saved DB value differs from the current preview dropdown selection.
		$this->maybe_override_config_layout( $layout );

		if ( $this->should_skip_for_embedded_layout( $layout ) ) {
			return;
		}

		$manifest = $this->read_manifest();
		if ( null === $manifest ) {
			return;
		}

		$entry = $this->resolve_entry_point( $layout, $manifest );

		$entry_filename = $entry['filename'];
		$entry_label    = $entry['label'];

		if ( ! is_string( $entry_filename ) ) {
			wp_trigger_error(
				__CLASS__,
				'WPE AI Chatbot: manifest is missing entry — rebuild widget/dist.',
				E_USER_NOTICE
			);
			return;
		}

		if ( ! $this->validate_manifest_filename( $entry_filename, $entry_label ) ) {
			return;
		}

		$entry_content = $this->read_stub( $entry_filename );
		if ( null === $entry_content ) {
			return;
		}

		$this->emit_localized_config();
		$this->emit_stub( $entry_content );
	}

	/**
	 * Returns true when the chatbot should be rendered for the current request.
	 * Shared gate for the footer widget and the embedded block — bypasses all
	 * checks in preview mode (so admins see the chatbot regardless of
	 * audience/page settings), otherwise checks chatbot_enabled, audience
	 * targeting, and page targeting.
	 *
	 * @since 0.5.0
	 * @return bool
	 */
	public function can_display_for_current_request(): bool {
		if ( $this->is_preview_mode() ) {
			return true;
		}
		return ChatEligibility::is_allowed()
			&& $this->is_page_allowed();
	}

	/**
	 * Handles the embedded_block layout check inside render_widget(). Extracted
	 * to keep render_widget() within the cognitive-complexity limit.
	 *
	 * Returns true (caller should return immediately) when:
	 *   - Layout is embedded_block and not in preview — block handles rendering.
	 *   - Layout is embedded_block and in preview — outputs simulated page wrapper
	 *     and returns false so render_widget() continues to emit scripts.
	 *
	 * @since 0.5.0
	 * @param string $layout Resolved defaultLayout value.
	 * @return bool True when render_widget() should abort, false to continue.
	 */
	private function should_skip_for_embedded_layout( string $layout ): bool {
		if ( 'embedded_block' !== $layout ) {
			return false;
		}

		if ( ! $this->is_preview_mode() ) {
			// Block handles rendering on the real page — skip footer widget.
			return true;
		}

		// Preview mode: emit the container in wp_footer, then move it before the
		// theme footer via inline JS so it appears between header and footer
		// regardless of theme type (classic or block/FSE).
		$this->emit_embedded_preview_wrapper();

		return false; // Continue so render_widget() emits the scripts.
	}

	/**
	 * Outputs the embedded-block preview wrapper HTML and repositioning script.
	 *
	 * Separated from should_skip_for_embedded_layout() to keep the predicate
	 * free of side effects and to ensure the inline script goes through
	 * wp_get_inline_script_tag() for CSP nonce support.
	 *
	 * @since 0.5.0
	 * @return void
	 */
	private function emit_embedded_preview_wrapper(): void {
		echo '<div id="wpe-ai-chatbot-embedded-preview-wrapper" style="max-width:800px;margin:16px auto;padding:0 20px;font-family:sans-serif;box-sizing:border-box;">';
		echo '<h2 style="margin:0 0 12px;font-size:22px;color:#1f2426;">'
			. esc_html__( 'Page with AI Chatbot block', 'wpe-ai-chatbot' ) . '</h2>';
		// Fallback height fits typical preview iframes; JS below sizes to leftover viewport.
		echo '<div id="wpe-ai-chatbot-embedded-container" style="height:min(500px,calc(100vh - 120px));border-radius:8px;overflow:hidden;"></div>';
		echo '</div>';

		$reposition_js = '(function(){'
			. 'var w=document.getElementById("wpe-ai-chatbot-embedded-preview-wrapper");'
			. 'if(!w)return;'
			. 'var h=document.querySelector("body>header,.wp-site-blocks>header,[data-wp-key=header],.wp-block-template-part:first-child");'
			. 'if(h&&h.parentNode){h.parentNode.insertBefore(w,h.nextSibling);}'
			. 'var c=document.getElementById("wpe-ai-chatbot-embedded-container");'
			. 'if(!c)return;'
			. 'function size(){c.style.height=Math.max(240,Math.floor(window.innerHeight-c.getBoundingClientRect().top-16))+"px";}'
			. 'size();'
			. 'window.addEventListener("resize",size);'
			. '})();';

		echo wp_get_inline_script_tag( $reposition_js ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_inline_script_tag produces safe, CSP-nonce-tagged output.
	}

	/**
	 * Returns the manifest key and label for the JS entry point to inline.
	 *
	 * In preview mode with embedded_block layout, returns the embedded entry
	 * point; otherwise returns the stub entry point.
	 *
	 * @since 0.5.0
	 * @param string               $layout   Resolved layout string.
	 * @param array<string, mixed> $manifest Decoded Vite manifest.
	 * @return array{filename: string|null, label: string}
	 */
	private function resolve_entry_point( string $layout, array $manifest ): array {
		if ( $this->is_preview_mode() && 'embedded_block' === $layout ) {
			return array(
				'filename' => $manifest[ self::MANIFEST_KEY_EMBEDDED ]['file'] ?? null,
				'label'    => 'embedded',
			);
		}

		return array(
			'filename' => $manifest[ self::MANIFEST_KEY_STUB ]['file'] ?? null,
			'label'    => 'stub',
		);
	}

	/**
	 * Enqueues the embedded entry point scripts for the block renderer.
	 *
	 * Reads the manifest, validates and inlines the embedded JS chunk, and
	 * registers the config + entry scripts via the WordPress script API.
	 *
	 * @since 0.5.0
	 * @return bool True when all assets were successfully enqueued.
	 */
	public function enqueue_embedded_assets(): bool {
		// Guard against double invocation — wp_add_inline_script appends on
		// repeated calls, doubling the inlined JS payload.
		if ( wp_script_is( 'wpe-ai-chatbot-embedded-config', 'registered' ) ) {
			return true;
		}

		$manifest = $this->read_manifest();
		if ( null === $manifest ) {
			return false;
		}

		$embedded_filename = $manifest[ self::MANIFEST_KEY_EMBEDDED ]['file'] ?? null;

		if ( ! is_string( $embedded_filename ) ) {
			return false;
		}

		if ( ! $this->validate_manifest_filename( $embedded_filename, 'embedded' ) ) {
			return false;
		}

		$embedded_content = $this->read_stub( $embedded_filename );
		if ( null === $embedded_content ) {
			return false;
		}

		$config_js = $this->build_global_config_js();
		if ( null === $config_js ) {
			return false;
		}

		wp_register_script( 'wpe-ai-chatbot-embedded-config', false, array(), WPE_AI_CHATBOT_VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script( 'wpe-ai-chatbot-embedded-config', $config_js );
		wp_enqueue_script( 'wpe-ai-chatbot-embedded-config' );

		wp_register_script( 'wpe-ai-chatbot-embedded-entry', false, array( 'wpe-ai-chatbot-embedded-config' ), WPE_AI_CHATBOT_VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script( 'wpe-ai-chatbot-embedded-entry', $embedded_content );
		wp_enqueue_script( 'wpe-ai-chatbot-embedded-entry' );

		return true;
	}

	/**
	 * Rewrites a same-origin URL to a host-relative one.
	 *
	 * WordPress builds every URL from the registered site URL, so an install
	 * also served from a second hostname (a reverse proxy, say) emits asset and
	 * REST URLs pointing back at the registered host. The widget's own
	 * same-origin check then refuses to boot, and the REST calls would be
	 * cross-origin — losing cookies and failing CORS preflight. Emitting the
	 * path alone lets the browser resolve each URL against whichever host
	 * served the page, which on the canonical host is the same URL as before.
	 *
	 * A URL on a different origin than the site (a CDN, or a REST API moved to
	 * another domain) is returned untouched: making it relative would point it
	 * at the wrong server.
	 *
	 * Both registered addresses count as the site's own. An install that gives
	 * WordPress its own domain serves the page from `home_url()` while building
	 * asset URLs from `site_url()`, so anchoring on one of them alone would
	 * relativize half the URLs and leave the other half absolute.
	 *
	 * @since 0.13.0
	 * @param string $url Absolute URL to rewrite.
	 * @return string Host-relative URL, or the input unchanged when it is not same-origin with the site.
	 */
	private static function to_host_relative( string $url ): string {
		if ( '' === $url ) {
			return $url;
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return $url;
		}

		if ( ! self::is_site_origin( $parts, site_url() ) && ! self::is_site_origin( $parts, home_url() ) ) {
			return $url;
		}

		// A path-less URL with a query (`https://host?x=1`) has no slash for
		// wp_make_link_relative() to anchor on, so the query would be swallowed
		// with the host. Insert the slash the browser already implies.
		$for_relative = preg_replace( '~^((?:https?:)?//[^/?#]+)(?=[?#])~i', '$1/', $url );
		$relative     = wp_make_link_relative( is_string( $for_relative ) ? $for_relative : $url );
		if ( '' === $relative ) {
			return '/';
		}

		return $relative;
	}

	/**
	 * Reports whether parsed URL parts share an origin with one of the site's addresses.
	 *
	 * @since 0.13.0
	 * @param array<string,mixed> $parts    Output of wp_parse_url() for the URL being rewritten.
	 * @param string              $site_url One of the site's registered addresses.
	 * @return bool True when scheme, host and effective port all match.
	 */
	private static function is_site_origin( array $parts, string $site_url ): bool {
		$site_parts = wp_parse_url( $site_url );

		if ( ! is_array( $site_parts ) || ! isset( $site_parts['host'] ) ) {
			return false;
		}

		$scheme      = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$site_scheme = strtolower( (string) ( $site_parts['scheme'] ?? '' ) );

		return strtolower( (string) $parts['host'] ) === strtolower( (string) $site_parts['host'] )
			&& $scheme === $site_scheme
			&& self::effective_port( $scheme, $parts ) === self::effective_port( $site_scheme, $site_parts );
	}

	/**
	 * Returns the port that decides a URL's origin, or null when it is the default.
	 *
	 * A browser treats `https://example.com` and `https://example.com:443` as the
	 * same origin. The two URLs compared here are built independently — the
	 * `WP_PLUGIN_URL` / `WP_CONTENT_URL` constants and the `plugin_dir_url`,
	 * `rest_url` and `site_url` filters can each set one — so one may spell out
	 * the default port while the other omits it. Folding both to null keeps the
	 * comparison in to_host_relative() matching what the browser does.
	 *
	 * @since 0.13.0
	 * @param string              $scheme Lowercased scheme.
	 * @param array<string,mixed> $parts  Output of wp_parse_url().
	 * @return int|null Port, or null when absent or the default for the scheme.
	 */
	private static function effective_port( string $scheme, array $parts ): ?int {
		if ( ! isset( $parts['port'] ) ) {
			return null;
		}

		$port = (int) $parts['port'];

		if ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) {
			return null;
		}

		return $port;
	}

	/**
	 * Builds the window.__wpeAiChatbot assignment string used by enqueue_embedded_assets() and emit_localized_config().
	 *
	 * @since 0.5.0
	 * @return string|null Raw JS assignment string, or null when JSON encoding fails.
	 */
	private function build_global_config_js(): ?string {
		$global = array(
			'chatbotNonce'     => wp_create_nonce( Session::NONCE_ACTION ),
			'wpRestNonce'      => wp_create_nonce( 'wp_rest' ),
			'ajaxUrl'          => self::to_host_relative( admin_url( 'admin-ajax.php' ) ),
			'gatewayUrl'       => $this->get_gateway_url(),
			'chatbotRestUrl'   => self::to_host_relative( rest_url( 'wpe-ai-chatbot/v1' ) ),
			'preview'          => $this->is_preview_mode(),
			'assetManifestUrl' => self::to_host_relative( WPE_AI_CHATBOT_PLUGIN_URL . 'widget/dist/assets.json' ),
			'stubLabels'       => array(
				'openAiChatbot'          => 'Open AI Chatbot',
				'skipToAiChatbot'        => 'Skip to AI Chatbot',
				'aiAssistantResponses'   => 'AI assistant responses',
				'loadFailure'            => 'Something went wrong loading chat. Please try again.',
				'retryLoadingAiChatbot'  => 'Retry loading AI Chatbot',
				'dismissProactiveBubble' => 'Dismiss',
			),
			'config'           => $this->get_widget_config(),
		);

		$json = wp_json_encode( $global, JSON_HEX_TAG | JSON_HEX_AMP );
		return false === $json ? null : 'window.__wpeAiChatbot=' . $json . ';';
	}

	/**
	 * Reads and decodes widget/dist/manifest.json.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed>|null Decoded manifest, or null on any failure.
	 */
	private function read_manifest(): ?array {
		if ( null !== self::$manifest_cache ) {
			return self::$manifest_cache;
		}

		$path = WPE_AI_CHATBOT_PLUGIN_DIR . self::MANIFEST_RELATIVE_PATH;

		if ( ! file_exists( $path ) ) {
			wp_trigger_error(
				__CLASS__,
				'WPE AI Chatbot: widget/dist/manifest.json not found — run the widget build.',
				E_USER_NOTICE
			);
			return null;
		}

		$json = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local build artifact, not a remote URL.
		if ( false === $json ) {
			wp_trigger_error(
				__CLASS__,
				'WPE AI Chatbot: could not read widget/dist/manifest.json.',
				E_USER_NOTICE
			);
			return null;
		}

		$manifest = json_decode( $json, true );
		if ( ! is_array( $manifest ) ) {
			wp_trigger_error(
				__CLASS__,
				'WPE AI Chatbot: widget/dist/manifest.json is not valid JSON.',
				E_USER_NOTICE
			);
			return null;
		}

		self::$manifest_cache = $manifest;
		return $manifest;
	}

	/**
	 * Reads the stub chunk from widget/dist/.
	 *
	 * @since 0.1.0
	 * @param string $filename Stub filename from the manifest (e.g. stub.m7JlJPIx.js).
	 * @return string|null Raw stub JS, or null on failure.
	 */
	private function read_stub( string $filename ): ?string {
		if ( isset( self::$file_cache[ $filename ] ) ) {
			return self::$file_cache[ $filename ];
		}

		$path = WPE_AI_CHATBOT_PLUGIN_DIR . 'widget/dist/' . $filename;

		if ( ! file_exists( $path ) ) {
			wp_trigger_error(
				__CLASS__,
				sprintf( 'WPE AI Chatbot: stub file not found in widget/dist/ — rebuild may be incomplete (filename: %s).', $filename ),
				E_USER_NOTICE
			);
			return null;
		}

		$real = realpath( $path );
		$base = realpath( WPE_AI_CHATBOT_PLUGIN_DIR . 'widget/dist/' );

		if ( false === $real || false === $base || 0 !== strpos( $real, $base . DIRECTORY_SEPARATOR ) ) {
			wp_trigger_error(
				__CLASS__,
				sprintf( 'WPE AI Chatbot: stub path escapes widget/dist/ — check manifest (filename: %s).', $filename ),
				E_USER_NOTICE
			);
			return null;
		}

		$content = file_get_contents( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local build artifact, not a remote URL.

		if ( false === $content ) {
			wp_trigger_error(
				__CLASS__,
				sprintf( 'WPE AI Chatbot: could not read stub file widget/dist/%s.', $filename ),
				E_USER_NOTICE
			);
			return null;
		}

		self::$file_cache[ $filename ] = $content;
		return $content;
	}

	/**
	 * Emits the window.__wpeAiChatbot assignment script block.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	private function emit_localized_config(): void {
		$js = $this->build_global_config_js();
		if ( null === $js ) {
			wp_trigger_error(
				__CLASS__,
				'WPE AI Chatbot: failed to JSON-encode widget config.',
				E_USER_NOTICE
			);
			return;
		}

		echo wp_get_inline_script_tag( $js ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_inline_script_tag produces safe, CSP-nonce-tagged output.
	}

	/**
	 * Returns the AI gateway base URL for the browser's direct session calls.
	 *
	 * In local development, PHP and the browser reach the gateway at different
	 * hostnames (Docker-internal vs. localhost). `wpe_ai_gateway_public_url`
	 * overrides the browser-facing URL when set; otherwise falls back to
	 * POWER_AI_GATEWAY_URL so production deployments need no extra config.
	 *
	 * Security note: `wpe_ai_gateway_public_url` is intended for local development
	 * only (set via Docker Compose). Production sites rely solely on the
	 * server-controlled POWER_AI_GATEWAY_URL constant, which the browser cannot
	 * override. Any value stored in the option is validated by
	 * WpeAuthCoreUrlValidator when the auth library is loaded; otherwise the
	 * option is ignored and POWER_AI_GATEWAY_URL is used.
	 *
	 * @since 0.1.0
	 * @return string Gateway base URL (e.g. https://gateway.wpengine.com).
	 */
	private function get_gateway_url(): string {
		$public = (string) get_option( 'wpe_ai_gateway_public_url', '' );

		if ( '' !== $public && class_exists( 'WpeAuthCoreUrlValidator' ) ) {
			$validated = WpeAuthCoreUrlValidator::validate( $public, 'gateway' );
			if ( ! is_wp_error( $validated ) ) {
				return untrailingslashit( (string) $validated );
			}
			wp_trigger_error(
				__METHOD__,
				sprintf(
					'wpe_ai_chatbot: wpe_ai_gateway_public_url contains an invalid gateway URL; falling back to POWER_AI_GATEWAY_URL. Validation error: %s',
					$validated->get_error_message()
				),
				E_USER_WARNING
			);
		}

		if ( defined( 'POWER_AI_GATEWAY_URL' ) && is_string( POWER_AI_GATEWAY_URL ) && '' !== POWER_AI_GATEWAY_URL ) {
			return untrailingslashit( POWER_AI_GATEWAY_URL );
		}

		return '';
	}

	/**
	 * Emits the inlined stub script block.
	 *
	 * @since 0.1.0
	 * @param string $stub_content Raw contents of the stub JS file.
	 * @return void
	 */
	private function emit_stub( string $stub_content ): void {
		echo wp_get_inline_script_tag( $stub_content ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- build artifact produced by this plugin's own Vite build, not user input.
	}

	/**
	 * Builds the widget config array for JSON injection.
	 *
	 * The admin-controlled portion (appearance + fabIcon) is served from a transient
	 * cache. displayName is always computed live because it is per-visitor.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed> Sanitized widget configuration.
	 */
	private function get_widget_config(): array {
		$config                   = $this->get_cached_widget_appearance();
		$config['welcomeMessage'] = WidgetConfig::resolve_welcome_message(
			Settings::get_settings()
		);
		$config['displayName']    = is_user_logged_in()
			? sanitize_text_field( wp_get_current_user()->display_name )
			: '';

		$jed_data = $this->load_jed_locale_data();
		if ( null !== $jed_data ) {
			$config['i18nData'] = $jed_data;
		}

		$page_context = PageContextBuilder::build();
		if ( null !== $page_context ) {
			$retrieval_slugs                = KbIndexing::retrieval_slugs_from( Settings::get_settings() );
			$page_context['url_filterable'] = in_array( $page_context['content_type'], $retrieval_slugs, true );
			$config['pageContext']          = $page_context;
		}

		$filtered = apply_filters( 'wpe_ai_chatbot_widget_config', $config );
		return is_array( $filtered ) ? $filtered : $config;
	}

	/**
	 * Loads JED-format locale data for the active locale from the languages/ directory.
	 *
	 * Returns null when running outside WordPress (determine_locale() unavailable),
	 * when the locale string is malformed, or when no translation file exists (e.g.
	 * all English locales). English is the zero-cost default: __() returns its first
	 * argument natively when no locale data is registered.
	 *
	 * @since 0.3.0
	 * @return array<string, mixed>|null Decoded JED data, or null when unavailable.
	 */
	private function load_jed_locale_data(): ?array {
		if ( ! function_exists( 'determine_locale' ) ) {
			return null;
		}
		$locale = determine_locale();
		if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $locale ) ) {
			return null;
		}
		$jed_files = $this->resolve_jed_locale_files( $locale );
		if ( array() === $jed_files ) {
			return null;
		}

		$merged = array();
		foreach ( $jed_files as $jed_file ) {
			$jed_raw = file_get_contents( $jed_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local locale file, not a remote URL.
			if ( false === $jed_raw ) {
				continue;
			}
			$jed_data = json_decode( $jed_raw, true );
			if ( ! is_array( $jed_data ) ) {
				continue;
			}
			$normalized = $this->normalize_jed_locale_data( $jed_data );
			if ( null === $normalized ) {
				continue;
			}
			$merged = array_merge( $merged, $normalized );
		}

		return array() !== $merged ? $merged : null;
	}

	/**
	 * Resolves JED files for a locale, preferring site-level overrides.
	 *
	 * Supports flat `wpe-ai-chatbot-{locale}.json` and hashed Loco / wp i18n
	 * files such as `wpe-ai-chatbot-{locale}-{md5}.json`.
	 *
	 * @param string $locale Active locale slug.
	 * @return list<string> Readable absolute paths.
	 */
	private function resolve_jed_locale_files( string $locale ): array {
		$basename    = 'wpe-ai-chatbot-' . $locale;
		$directories = array(
			WP_LANG_DIR . '/plugins/',
			WPE_AI_CHATBOT_PLUGIN_DIR . 'languages/',
		);

		foreach ( $directories as $directory ) {
			$files = array();
			$exact = $directory . $basename . '.json';
			if ( is_readable( $exact ) ) {
				$files[] = $exact;
			}

			$hashed = glob( $directory . $basename . '-*.json' );
			if ( is_array( $hashed ) ) {
				foreach ( $hashed as $path ) {
					if ( is_readable( $path ) ) {
						$files[] = $path;
					}
				}
			}

			if ( array() !== $files ) {
				return array_values( array_unique( $files ) );
			}
		}

		return array();
	}

	/**
	 * Normalizes decoded JED JSON to the flat locale-data shape setLocaleData() expects.
	 *
	 * @param array<string, mixed> $jed_data Decoded JSON payload.
	 * @return array<string, mixed>|null Flat locale data, or null when unrecognized.
	 */
	private function normalize_jed_locale_data( array $jed_data ): ?array {
		$domain = 'wpe-ai-chatbot';

		if ( isset( $jed_data['locale_data'][ $domain ] ) && is_array( $jed_data['locale_data'][ $domain ] ) ) {
			return $jed_data['locale_data'][ $domain ];
		}

		if ( isset( $jed_data['locale_data']['messages'] ) && is_array( $jed_data['locale_data']['messages'] ) ) {
			return $jed_data['locale_data']['messages'];
		}

		if ( isset( $jed_data[''] ) || $this->contains_jed_translation_entries( $jed_data ) ) {
			return $jed_data;
		}

		return null;
	}

	/**
	 * Detects flat JED payloads that omit the metadata "" entry.
	 *
	 * @param array<string, mixed> $jed_data Decoded JSON payload.
	 */
	private function contains_jed_translation_entries( array $jed_data ): bool {
		foreach ( $jed_data as $key => $value ) {
			if ( '' !== $key && is_array( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the admin-controlled appearance config, served from a transient cache.
	 *
	 * Caches WidgetConfig::get_widget_appearance_config() plus the fabIcon
	 * from OPTION_WIDGET_CONFIG. The cache is invalidated by reset_cache(), which
	 * Settings::handle_save() calls after persisting new settings.
	 *
	 * @since 0.1.0
	 * @return array<string, mixed> Admin-controlled appearance config.
	 */
	private function get_cached_widget_appearance(): array {
		$cached = get_transient( self::TRANSIENT_WIDGET_CONFIG );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$raw = get_option( self::OPTION_WIDGET_CONFIG, array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$config = WidgetConfig::get_widget_appearance_config();
		unset( $config['welcomeMessage'] );
		$config['fabIcon'] = self::sanitize_svg( $raw['fab_icon'] ?? '' );

		set_transient( self::TRANSIENT_WIDGET_CONFIG, $config, self::TRANSIENT_TTL );
		return $config;
	}
}
