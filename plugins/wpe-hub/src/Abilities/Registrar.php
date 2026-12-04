<?php
/**
 * Discovers and registers Power ability classes from Abilities/<Group>/*.php.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\Posts\PostTypes;

/**
 * Class Registrar
 */
final class Registrar {

	/**
	 * PSR-4 prefix for discovered classes.
	 *
	 * @var string
	 */
	const CLASS_PREFIX = 'WPE\\AI\\Power\\Abilities\\';

	/**
	 * Whether register() has already run this request.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Whether register_categories() has already run this request.
	 *
	 * @var bool
	 */
	private static bool $categories_registered = false;

	/**
	 * Reset the registration guards.
	 *
	 * Intended for PHPUnit tearDown only.
	 *
	 * @internal
	 * @return void
	 */
	public static function reset(): void {
		self::$registered            = false;
		self::$categories_registered = false;
		PostTypes::reset();
	}

	/**
	 * Register WordPress ability categories used by the catalog.
	 *
	 * Must be called on wp_abilities_api_categories_init.
	 *
	 * @since 0.17.0
	 *
	 * @return void
	 */
	public static function register_categories(): void {
		if ( self::$categories_registered || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		self::$categories_registered = true;

		self::register_category_once(
			'wordpress-content',
			array(
				'label'       => __( 'WordPress content', 'power' ),
				'description' => __( 'Abilities for reading and managing WordPress content.', 'power' ),
			)
		);
		self::register_category_once(
			'external-apis',
			array(
				'label'       => __( 'External APIs', 'power' ),
				'description' => __( 'Abilities that call third-party services.', 'power' ),
			)
		);
		self::register_category_once(
			'site-administration',
			array(
				'label'       => __( 'Site administration', 'power' ),
				'description' => __( 'Abilities for inspecting and changing how this WordPress site is configured.', 'power' ),
			)
		);
		self::register_category_once(
			'power',
			array(
				'label'       => __( 'WP Engine AI', 'power' ),
				'description' => __( 'WP Engine platform connection operations.', 'power' ),
			)
		);
	}

	/**
	 * Discover and register every enabled AbstractAbility under $directory.
	 *
	 * An ability that throws is logged and skipped so the rest still register.
	 * Mid-upgrade, OPcache or the directory swap can pair a new ability file
	 * with a stale helper class (BEES-1278); that must not fatal wp-admin.
	 *
	 * @since 0.17.0
	 *
	 * @param string|null $directory Catalog root; defaults to this directory.
	 * @return void
	 */
	public static function register( ?string $directory = null ): void {
		if ( self::$registered || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		self::$registered = true;

		foreach ( self::discover( $directory ?? __DIR__ ) as $ability ) {
			try {
				if ( $ability->is_enabled() ) {
					$ability->register();
				}
			} catch ( \Throwable $throwable ) {
				self::log_failure( get_class( $ability ), $throwable );
			}
		}
	}

	/**
	 * Instantiate AbstractAbility subclasses found as <Group>/<Name>.php.
	 *
	 * Helpers and abstract bases in the same folders are skipped.
	 *
	 * @since 0.17.0
	 *
	 * @param string $directory Catalog root to glob.
	 * @return AbstractAbility[]
	 */
	public static function discover( string $directory ): array {
		$files = glob( $directory . '/*/*.php' );
		if ( ! is_array( $files ) ) {
			return array();
		}

		$abilities = array();
		foreach ( $files as $file ) {
			try {
				$ability = self::instantiate( $directory, $file );
			} catch ( \Throwable $throwable ) {
				self::log_failure( basename( $file ), $throwable );
				continue;
			}
			if ( $ability instanceof AbstractAbility ) {
				$abilities[] = $ability;
			}
		}

		return $abilities;
	}

	/**
	 * Log a swallowed registration failure without crashing.
	 *
	 * Goes through AbilityErrorGuard::wrap() (present since 0.17.0) rather
	 * than a newer method, because mid-upgrade this file can run alongside a
	 * stale AbilityErrorGuard; calling a method it lacks would throw again.
	 *
	 * @param string     $ability_id Ability class or file name.
	 * @param \Throwable $throwable  The caught throwable.
	 * @return void
	 */
	private static function log_failure( string $ability_id, \Throwable $throwable ): void {
		$rethrow = static function () use ( $throwable ) {
			throw $throwable;
		};

		AbilityErrorGuard::wrap( $ability_id, $rethrow )();
	}

	/**
	 * Register an ability category unless the slug is already registered.
	 *
	 * @param string               $slug Category slug.
	 * @param array<string, mixed> $args Category args (label, description).
	 * @return void
	 */
	private static function register_category_once( string $slug, array $args ): void {
		if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( $slug ) ) {
			return;
		}

		wp_register_ability_category( $slug, $args );
	}

	/**
	 * Map a globbed file to an AbstractAbility instance, or null.
	 *
	 * @param string $directory Catalog root.
	 * @param string $file      Absolute path of a PHP file.
	 * @return AbstractAbility|null
	 */
	private static function instantiate( string $directory, string $file ): ?AbstractAbility {
		$relative = substr( $file, strlen( rtrim( $directory, '/' ) ) + 1 );
		$class    = self::CLASS_PREFIX . str_replace( array( '/', '.php' ), array( '\\', '' ), $relative );

		if ( ! class_exists( $class ) ) {
			require_once $file;
		}

		if ( ! class_exists( $class ) || ! is_subclass_of( $class, AbstractAbility::class ) ) {
			return null;
		}

		$reflection = new \ReflectionClass( $class );
		if ( ! $reflection->isInstantiable() ) {
			return null;
		}

		return new $class();
	}
}
