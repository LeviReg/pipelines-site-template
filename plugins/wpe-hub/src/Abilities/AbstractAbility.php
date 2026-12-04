<?php
/**
 * Base class for a single Power-owned WordPress ability.
 *
 * One class registers one named ability (or a runtime-defined family of IDs,
 * e.g. list-posts / list-pages). Discovery is by glob: only subclasses of this
 * class under Abilities/<Group>/ are instantiated.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class AbstractAbility
 */
abstract class AbstractAbility {

	use RestProxy;

	/**
	 * Canonical namespace for Power-owned abilities.
	 *
	 * @var string
	 */
	public const NAMESPACE = 'wp-engine-ai';

	/**
	 * Register this ability (and any runtime-defined variants) with WordPress.
	 *
	 * @since 0.17.0
	 *
	 * @return void
	 */
	abstract public function register(): void;

	/**
	 * Whether this ability should register on the current site.
	 *
	 * @since 0.17.0
	 *
	 * @return bool
	 */
	abstract public function is_enabled(): bool;

	/**
	 * WordPress ability category slug (e.g. wordpress-content).
	 *
	 * @since 0.17.0
	 *
	 * @return string
	 */
	abstract public function category(): string;

	/**
	 * Surfaces this ability is advertised on.
	 *
	 * @since 0.17.0
	 *
	 * @return Audience
	 */
	abstract public function audience(): Audience;

	/**
	 * Whether the WordPress Abilities API is available (WordPress 7.0+).
	 *
	 * @since 0.17.0
	 *
	 * @return bool
	 */
	protected function is_abilities_api_available(): bool {
		return function_exists( 'wp_register_ability' );
	}

	/**
	 * Whether the current WordPress version is below the given version string.
	 *
	 * @since 0.17.0
	 *
	 * @param string $version Version string to compare against, e.g. '7.2-alpha'.
	 * @return bool True when the running WordPress is older than $version.
	 */
	protected function is_wp_below( string $version ): bool {
		return version_compare( get_bloginfo( 'version' ), $version, '<' );
	}

	/**
	 * Register a canonical `wp-engine-ai/{slug}` ability.
	 *
	 * @since 0.17.0
	 *
	 * @param string $slug Ability slug without namespace (e.g. list-posts).
	 * @param array  $args wp_register_ability() arguments.
	 * @return void
	 */
	protected function register_power_ability( string $slug, array $args ): void {
		if ( ! $this->is_abilities_api_available() ) {
			return;
		}

		$canonical_id = self::NAMESPACE . '/' . $slug;
		$args         = $this->prepare_args( $args );
		$raw          = $args['execute_callback'] ?? null;
		$raw          = is_callable( $raw ) ? $raw : null;

		wp_register_ability( $canonical_id, $this->with_wrapped_execute( $canonical_id, $args, $raw ) );
	}

	/**
	 * Apply audience meta and empty-input schema defaults.
	 *
	 * @param array $args Ability registration args.
	 * @return array
	 */
	private function prepare_args( array $args ): array {
		$args = $this->with_audience_meta( $args );
		if ( isset( $args['input_schema'] ) && is_array( $args['input_schema'] ) ) {
			$args['input_schema'] = $this->allow_empty_input( $args['input_schema'] );
		}

		return $args;
	}

	/**
	 * Wrap the execute callback for a specific ability ID.
	 *
	 * @param string        $ability_id Namespaced ability ID.
	 * @param array         $args       Registration args.
	 * @param callable|null $raw Unwrapped execute callback.
	 * @return array
	 */
	private function with_wrapped_execute( string $ability_id, array $args, ?callable $raw ): array {
		if ( is_callable( $raw ) ) {
			$args['execute_callback'] = AbilityErrorGuard::wrap( $ability_id, $raw );
		}

		return $args;
	}

	/**
	 * Merge Audience flags onto ability meta.
	 *
	 * @param array $args Ability registration args.
	 * @return array
	 */
	private function with_audience_meta( array $args ): array {
		$audience = $this->audience();
		$meta     = isset( $args['meta'] ) && is_array( $args['meta'] ) ? $args['meta'] : array();

		$meta['show_in_rest'] = $audience->wordpress_rest();
		$mcp                  = isset( $meta['mcp'] ) && is_array( $meta['mcp'] ) ? $meta['mcp'] : array();
		$mcp['public']        = $audience->mcp();
		$meta['mcp']          = $mcp;

		$power            = isset( $meta['power'] ) && is_array( $meta['power'] ) ? $meta['power'] : array();
		$power['plugins'] = $audience->plugins();
		$meta['power']    = $power;
		$args['meta']     = $meta;

		return $args;
	}

	/**
	 * Let an input schema that requires nothing accept an empty input.
	 *
	 * An ability whose schema lists nothing in `required` may be called with no
	 * arguments. The Abilities API runs readonly/idempotent abilities over GET
	 * with no `input` query parameter, which arrives as null; core then fails
	 * "input is not of type object". An empty-object default makes core coerce
	 * null to `{}` first. `properties` is left as a PHP array: core indexes it
	 * as one while validating, and fatals on an object. The `{}` providers need
	 * is applied where the catalog is serialised, in WPE\AI\Auth\AbilityCatalog.
	 *
	 * @since 0.17.0
	 *
	 * @param array<string, mixed> $schema Ability input schema.
	 * @return array<string, mixed> The schema, guarded when it requires nothing.
	 */
	private function allow_empty_input( array $schema ): array {
		if ( 'object' !== ( $schema['type'] ?? '' ) || ! empty( $schema['required'] ) ) {
			return $schema;
		}

		if ( ! array_key_exists( 'default', $schema ) ) {
			$schema['default'] = (object) array();
		}

		return $schema;
	}
}
