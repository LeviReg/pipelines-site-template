<?php
/**
 * Where a Power ability is advertised.
 *
 * Registration is always global (the WordPress Abilities API). This value
 * object records the three surfaces Power actually controls: REST discovery,
 * MCP, and which Power products attach the ability as an agent tool.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class Audience
 */
final class Audience {

	/**
	 * Sentinel meaning every Power agent product may attach the ability.
	 *
	 * @var string
	 */
	const PLUGIN_ALL = '*';

	/**
	 * Deploy slug for WP Engine AI Coworker.
	 *
	 * @var string
	 */
	const PLUGIN_COWORKER = 'power-coworker';

	/**
	 * Deploy slug for WP Engine AI Chatbot.
	 *
	 * @var string
	 */
	const PLUGIN_CHATBOT = 'power-chatbot';

	/**
	 * Whether the ability is listed on the Abilities REST API.
	 *
	 * @var bool
	 */
	private bool $wordpress_rest;

	/**
	 * Whether the ability is advertised to MCP clients.
	 *
	 * @var bool
	 */
	private bool $mcp;

	/**
	 * Power plugin deploy slugs that may attach this ability, or PLUGIN_ALL.
	 *
	 * @var string[]
	 */
	private array $plugins;

	/**
	 * Constructor.
	 *
	 * @param bool     $wordpress_rest REST discovery.
	 * @param bool     $mcp            MCP advertisement.
	 * @param string[] $plugins        Consumer plugin slugs.
	 */
	private function __construct( bool $wordpress_rest, bool $mcp, array $plugins ) {
		$this->wordpress_rest = $wordpress_rest;
		$this->mcp            = $mcp;
		$this->plugins        = $plugins;
	}

	/**
	 * Shared site abilities: REST on, MCP off, every Power agent product.
	 *
	 * @since 0.17.0
	 *
	 * @return self
	 */
	public static function site(): self {
		return new self( true, false, array( self::PLUGIN_ALL ) );
	}

	/**
	 * Coworker-only agent tools that still need REST discovery.
	 *
	 * @since 0.17.0
	 *
	 * @return self
	 */
	public static function coworker_only(): self {
		return new self( true, false, array( self::PLUGIN_COWORKER ) );
	}

	/**
	 * Abilities advertised to external MCP clients as well as REST.
	 *
	 * @since 0.17.0
	 *
	 * @return self
	 */
	public static function mcp_public(): self {
		return new self( true, true, array( self::PLUGIN_ALL ) );
	}

	/**
	 * Whether the ability is listed on the Abilities REST API.
	 *
	 * @since 0.17.0
	 *
	 * @return bool
	 */
	public function wordpress_rest(): bool {
		return $this->wordpress_rest;
	}

	/**
	 * Whether the ability is advertised to MCP clients.
	 *
	 * @since 0.17.0
	 *
	 * @return bool
	 */
	public function mcp(): bool {
		return $this->mcp;
	}

	/**
	 * Power plugin deploy slugs that may attach this ability.
	 *
	 * @since 0.17.0
	 *
	 * @return string[]
	 */
	public function plugins(): array {
		return $this->plugins;
	}

	/**
	 * Whether a Power product may attach this ability as an agent tool.
	 *
	 * @since 0.17.0
	 *
	 * @param string $plugin_slug Deploy slug, e.g. power-coworker.
	 * @return bool
	 */
	public function allows_plugin( string $plugin_slug ): bool {
		if ( in_array( self::PLUGIN_ALL, $this->plugins, true ) ) {
			return true;
		}

		return in_array( $plugin_slug, $this->plugins, true );
	}
}
