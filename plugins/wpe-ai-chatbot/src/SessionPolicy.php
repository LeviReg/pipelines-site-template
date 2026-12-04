<?php
/**
 * Session policy definition for WPE AI Chatbot browser sessions.
 *
 * Centralizes all session policy constraints, defaults, and validation rules.
 * Consumed by the sanitizer, resolver, admin payload, and UI constraints.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

defined( 'ABSPATH' ) || exit;

/**
 * Class SessionPolicy
 *
 * Provides the authoritative definition of session policy constraints and defaults.
 */
class SessionPolicy {

	/**
	 * Minimum requests per minute.
	 *
	 * @var int
	 */
	const MIN_RPM = 1;

	/**
	 * Maximum requests per minute.
	 *
	 * @var int
	 */
	const MAX_RPM = 60;

	/**
	 * Minimum session lifetime in seconds.
	 *
	 * @var int
	 */
	const MIN_TTL_SECONDS = 60;

	/**
	 * Maximum session lifetime in seconds.
	 *
	 * @var int
	 */
	const MAX_TTL_SECONDS = 600;

	/**
	 * Default logged-in requests per minute.
	 *
	 * @var int
	 */
	const LOGGED_IN_DEFAULT_RPM = 10;

	/**
	 * Default logged-in session lifetime in seconds.
	 *
	 * @var int
	 */
	const LOGGED_IN_DEFAULT_TTL_SECONDS = 600;

	/**
	 * Default anonymous requests per minute.
	 *
	 * @var int
	 */
	const ANONYMOUS_DEFAULT_RPM = 5;

	/**
	 * Default anonymous session lifetime in seconds.
	 *
	 * @var int
	 */
	const ANONYMOUS_DEFAULT_TTL_SECONDS = 300;

	/**
	 * Get the complete session policy definition.
	 *
	 * Returns constraints (min/max) and defaults for each audience.
	 * This is the single source of truth for all session policy configuration.
	 *
	 * @since 0.4.0
	 * @return array{
	 *     constraints: array{
	 *         rpm: array{min: int, max: int},
	 *         ttl_seconds: array{min: int, max: int}
	 *     },
	 *     audiences: array{
	 *         logged_in: array{max_rpm: int, ttl_seconds: int, scopes: string[]},
	 *         anonymous: array{max_rpm: int, ttl_seconds: int, scopes: string[]}
	 *     }
	 * }
	 */
	public static function definition(): array {
		static $cache = null;

		if ( null === $cache ) {
			$cache = array(
				'constraints' => array(
					'rpm'         => array(
						'min' => self::MIN_RPM,
						'max' => self::MAX_RPM,
					),
					'ttl_seconds' => array(
						'min' => self::MIN_TTL_SECONDS,
						'max' => self::MAX_TTL_SECONDS,
					),
				),
				'audiences'   => array(
					SessionAllowance::AUDIENCE_LOGGED_IN => array(
						'max_rpm'     => self::LOGGED_IN_DEFAULT_RPM,
						'ttl_seconds' => self::LOGGED_IN_DEFAULT_TTL_SECONDS,
						'scopes'      => array( SessionAllowance::SCOPE_SESSION_EVENTS ),
					),
					SessionAllowance::AUDIENCE_ANONYMOUS => array(
						'max_rpm'     => self::ANONYMOUS_DEFAULT_RPM,
						'ttl_seconds' => self::ANONYMOUS_DEFAULT_TTL_SECONDS,
						'scopes'      => array( SessionAllowance::SCOPE_SESSION_EVENTS ),
					),
				),
			);
		}

		return $cache;
	}

	/**
	 * Get default values for a specific audience.
	 *
	 * @since 0.4.0
	 * @param string $audience Audience key (logged_in or anonymous).
	 * @return array{max_rpm: int, ttl_seconds: int, scopes: string[]}|null Defaults or null if audience unknown.
	 */
	public static function audience_defaults( string $audience ): ?array {
		$definition = self::definition();
		return $definition['audiences'][ $audience ] ?? null;
	}

	/**
	 * Get constraint ranges for validation.
	 *
	 * @since 0.4.0
	 * @return array{rpm: array{min: int, max: int}, ttl_seconds: array{min: int, max: int}}
	 */
	public static function constraints(): array {
		$definition = self::definition();
		return $definition['constraints'];
	}
}
