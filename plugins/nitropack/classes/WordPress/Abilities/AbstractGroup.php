<?php

namespace NitroPack\WordPress\Abilities;

use NitroPack\Feature\Logger\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for a set of related abilities.
 *
 * Subclasses declare their abilities in register() by calling register_ability().
 */
abstract class AbstractGroup {
	public const CATEGORY = 'performance';
	public const PLUGIN_HEADER = 'X-NitroPack-Plugin';
	public const PLUGIN_HEADER_VALUE = 'abilities_api';
	/** Marks log entries caused by an ability call, so they can be told apart from the user's own actions. */
	public const LOG_PREFIX = '[AI]';
	private const LOG_INPUT_MAX = 300;

	/**
	 * Registers every ability of the group with the Abilities API.
	 *
	 * @return void
	 */
	abstract public function register(): void;

	/**
	 * Registers an ability with the defaults shared by all NitroPack abilities.
	 *
	 * @param string $name Fully qualified ability name, e.g. "nitropack/purge-cache".
	 * @param array  $args Arguments for wp_register_ability(); they override the defaults.
	 * @return void
	 */
	protected function register_ability( string $name, array $args ): void {
		if ( isset( $args['execute_callback'] ) ) {
			$callback = $args['execute_callback'];
			$readonly = ! empty( $args['meta']['annotations']['readonly'] );
			$args['execute_callback'] = function ( ...$params ) use ( $callback, $name, $readonly ) {
				\NitroPack\SDK\Api\Base::setGlobalHeader( self::PLUGIN_HEADER, self::PLUGIN_HEADER_VALUE );
				// Everything logged while the ability runs (purge, mode change...) is tagged as coming from an agent.
				$previous_context = Logger::set_context( self::LOG_PREFIX );
				try {
					$result = $callback( ...$params );
					$this->log_call( $name, $readonly, $params[0] ?? null, $result );

					return $result;
				} catch ( \Throwable $e ) {
					$this->log_call( $name, $readonly, $params[0] ?? null, $this->failure( $e ) );
					throw $e;
				} finally {
					Logger::set_context( $previous_context );
					\NitroPack\SDK\Api\Base::removeGlobalHeader( self::PLUGIN_HEADER );
				}
			};
		}

		wp_register_ability(
			$name,
			array_merge(
				[
					'category' => self::CATEGORY,
					'input_schema' => [],
					'permission_callback' => [ $this, 'check_manage_options' ],
				],
				$args
			)
		);
	}

	/**
	 * Writes one log entry for an ability call: who ran it, with what input, and how it ended.
	 *
	 * Level: reads are INFO and successful changes NOTICE. A call the caller got wrong (HTTP 4xx) is a NOTICE,
	 * while a failure on our side or at the NitroPack API (HTTP 5xx, success=false, an exception) is an ERROR.
	 * The "[AI]" prefix comes from Logger::set_context() in the wrapper.
	 *
	 * @param string $name     Ability name.
	 * @param bool   $readonly Whether the ability only reads data.
	 * @param mixed  $input    The ability input, if any.
	 * @param mixed  $result   What the ability returned: data or a WP_Error.
	 * @return void
	 */
	private function log_call( string $name, bool $readonly, $input, $result ): void {
		$logger = \NitroPack\WordPress\NitroPack::getInstance()->getLogger();
		$user = wp_get_current_user();
		$details = 'user: ' . ( $user->exists() ? $user->user_login : 'guest' );
		if ( ! empty( $input ) ) {
			$json = (string) wp_json_encode( $input );
			$details .= ', input: ' . ( strlen( $json ) > self::LOG_INPUT_MAX ? substr( $json, 0, self::LOG_INPUT_MAX ) . '...' : $json );
		}

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
			$message = sprintf( '%s rejected [%s, HTTP %d]: %s (%s)', $name, $result->get_error_code(), $status, $result->get_error_message(), $details );
			$status >= 500 ? $logger->error( $message ) : $logger->notice( $message );
		} elseif ( is_array( $result ) && array_key_exists( 'success', $result ) && false === $result['success'] ) {
			$logger->error( sprintf( '%s failed: %s (%s)', $name, $result['error'] ?? 'unknown error', $details ) );
		} elseif ( $readonly ) {
			$logger->info( sprintf( '%s completed (%s)', $name, $details ) );
		} else {
			$logger->notice( sprintf( '%s completed (%s)', $name, $details ) );
		}
	}

	/**
	 * Builds the "meta" argument with behavioural annotations.
	 *
	 * @param bool $readonly    Whether the ability only reads data.
	 * @param bool $destructive Whether the ability deletes data or cache.
	 * @param bool $idempotent  Whether repeating the call with the same input has no further effect.
	 * @return array
	 */
	protected function meta( bool $readonly, bool $destructive, bool $idempotent ): array {
		return [
			'annotations' => [
				'readonly' => $readonly,
				'destructive' => $destructive,
				'idempotent' => $idempotent,
			],
			'show_in_rest' => true,
			// Expose the ability to the MCP adapter's default server (when the adapter plugin is installed).
			'mcp' => [
				'public' => true,
			],
		];
	}

	/**
	 * Returns the NitroPack SDK, or an error if the site is not connected.
	 *
	 * @return \NitroPack\SDK\NitroPack|\WP_Error
	 */
	protected function get_sdk() {
		$nitro = get_nitropack_sdk();
		if ( null === $nitro ) {
			return new \WP_Error( 'nitropack_not_connected', __( 'NitroPack is not connected.', 'nitropack' ) );
		}

		return $nitro;
	}

	/**
	 * Returns the NitroPack API client, or an error if the site is not connected.
	 *
	 * @return \NitroPack\SDK\Api|\WP_Error
	 */
	protected function get_api() {
		$nitro = $this->get_sdk();

		return is_wp_error( $nitro ) ? $nitro : $nitro->getApi();
	}

	/**
	 * Builds a WP_Error for input the caller can fix. Without a "status" the Abilities API reports a WP_Error
	 * as HTTP 500, which agents read as a server failure instead of a problem with what they sent.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message telling the caller what to change.
	 * @return \WP_Error HTTP 400.
	 */
	protected function invalid_input( string $code, string $message ): \WP_Error {
		return new \WP_Error( $code, $message, [ 'status' => 400 ] );
	}

	/**
	 * Wraps an exception from the SDK or API in a WP_Error.
	 *
	 * @param \Throwable $e The caught exception.
	 * @return \WP_Error
	 */
	protected function failure( \Throwable $e ): \WP_Error {
		return new \WP_Error( 'nitropack_request_failed', $e->getMessage() );
	}

	/**
	 * Whether the URL belongs to this site, so abilities cannot make NitroPack fetch or tag foreign hosts.
	 *
	 * @param string $url The URL to check.
	 * @return bool
	 */
	protected function is_site_url( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) && is_string( $home ) && 0 === strcasecmp( $host, $home );
	}

	/**
	 * Permission callback that allows only users who can manage options.
	 *
	 * @return bool
	 */
	public function check_manage_options(): bool {
		return current_user_can( 'manage_options' );
	}
}
