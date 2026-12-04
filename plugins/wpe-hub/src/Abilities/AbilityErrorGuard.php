<?php
/**
 * Converts ability execution failures into structured WP_Error results.
 *
 * An ability callback that throws used to surface to the agent as whatever the
 * REST layer made of it — in the worst case a PHP fatal rendered as an HTML
 * error page, handed to the model verbatim. This wraps every ability callback
 * so a Throwable becomes a WP_Error carrying one of the gateway's bounded
 * error codes, which the browser seam forwards as the tool_result's
 * `error_code`.
 *
 * Scope: PHP 7+ turns most "fatals" (calling a method on null, type errors,
 * bad argument counts) into a Throwable, so catching Throwable here covers
 * them. Genuinely uncatchable fatals — memory exhaustion, the execution-time
 * limit — never reach a catch block; those are caught on the browser side.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class AbilityErrorGuard
 *
 * Wraps ability execute callbacks so failures return structured errors.
 */
final class AbilityErrorGuard {

	/**
	 * Error code for an ability whose callback threw.
	 *
	 * Mirrors the gateway's `tools.ErrorCodeExecutionFailed`.
	 *
	 * @since 0.17.0
	 * @var string
	 */
	public const CODE_EXECUTION_FAILED = 'execution_failed';

	/**
	 * Error code for a caught PHP Error (as opposed to a thrown Exception).
	 *
	 * Mirrors the gateway's `tools.ErrorCodeWPFatal`.
	 *
	 * @since 0.17.0
	 * @var string
	 */
	public const CODE_WP_FATAL = 'wp_fatal_error';

	/**
	 * Maximum length of the class name reported to the caller.
	 *
	 * @since 0.17.0
	 * @var int
	 */
	private const MAX_CLASS_NAME_LENGTH = 120;

	/**
	 * Wrap an ability execute callback so a Throwable becomes a WP_Error.
	 *
	 * The wrapper is transparent on the success path: whatever the callback
	 * returns — including a WP_Error it produced deliberately — is passed
	 * through untouched.
	 *
	 * @since 0.17.0
	 *
	 * @param string   $ability_id Namespaced ability ID, used for logging only.
	 * @param callable $callback   The ability's execute_callback.
	 * @return callable A callback with the same signature that never throws.
	 */
	public static function wrap( string $ability_id, callable $callback ): callable {
		return static function ( ...$args ) use ( $ability_id, $callback ) {
			try {
				return $callback( ...$args );
			} catch ( \Throwable $throwable ) {
				return self::to_wp_error( $ability_id, $throwable );
			}
		};
	}

	/**
	 * Convert a caught Throwable into a structured WP_Error.
	 *
	 * @since 0.17.0
	 *
	 * @param string     $ability_id Namespaced ability ID.
	 * @param \Throwable $throwable  The caught throwable.
	 * @return \WP_Error The structured error.
	 */
	private static function to_wp_error( string $ability_id, \Throwable $throwable ): \WP_Error {
		$code = $throwable instanceof \Error ? self::CODE_WP_FATAL : self::CODE_EXECUTION_FAILED;

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- No logger is available inside an ability callback; this is the only record of a swallowed failure.
		error_log(
			sprintf(
				'[wpe-ai-hub] ability %1$s failed with %2$s at %3$s:%4$d — %5$s',
				$ability_id,
				get_class( $throwable ),
				$throwable->getFile(),
				$throwable->getLine(),
				$throwable->getMessage()
			)
		);

		return new \WP_Error(
			$code,
			self::client_message( $throwable ),
			array(
				'status'     => 500,
				'error_code' => $code,
				'ability'    => $ability_id,
			)
		);
	}

	/**
	 * Build the client-facing message for a caught Throwable.
	 *
	 * The throwable's own message is deliberately NOT forwarded (PHP-30).
	 *
	 * @since 0.17.0
	 *
	 * @param \Throwable $throwable The caught throwable.
	 * @return string The client-facing message.
	 */
	private static function client_message( \Throwable $throwable ): string {
		if ( $throwable instanceof \Error ) {
			return sprintf(
				/* translators: %s: PHP class name of the error, e.g. TypeError. */
				__( 'The site hit a PHP fatal error (%s) while running this ability, so it did not run. The full error is in the site error log.', 'power' ),
				self::safe_class_name( $throwable )
			);
		}

		return sprintf(
			/* translators: %s: PHP class name of the exception, e.g. RuntimeException. */
			__( 'The ability failed to execute (%s). The full error is in the site error log.', 'power' ),
			self::safe_class_name( $throwable )
		);
	}

	/**
	 * The throwable's class name, reduced to something safe to return.
	 *
	 * @since 0.17.0
	 *
	 * @param \Throwable $throwable The caught throwable.
	 * @return string A class name safe to return to the caller.
	 */
	private static function safe_class_name( \Throwable $throwable ): string {
		$class = get_class( $throwable );

		$anonymous_at = strpos( $class, '@anonymous' );
		if ( false !== $anonymous_at ) {
			return 'class@anonymous';
		}

		if ( strlen( $class ) > self::MAX_CLASS_NAME_LENGTH ) {
			return substr( $class, 0, self::MAX_CLASS_NAME_LENGTH );
		}

		return $class;
	}
}
