<?php
/**
 * Refuses a REST write carrying a field the endpoint would silently ignore.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class UnknownParamGuard
 *
 * @since 0.21.0
 */
final class UnknownParamGuard {

	/**
	 * Error code returned when a write names a field the endpoint does not apply.
	 *
	 * @since 0.21.0
	 */
	const ERROR_CODE = 'unknown_fields';

	/**
	 * REST global parameters, which are not route args.
	 *
	 * @since 0.21.0
	 *
	 * @var string[]
	 */
	private const GLOBAL_PARAMS = array( '_fields', '_embed', '_method', '_envelope', '_jsonp' );

	/**
	 * Methods whose endpoints write the controller's item schema fields.
	 *
	 * @since 0.21.0
	 *
	 * @var string[]
	 */
	private const ITEM_WRITE_METHODS = array( 'POST', 'PUT', 'PATCH' );

	/**
	 * Check a matched write request's parameters against the fields its endpoint applies.
	 *
	 * @since 0.21.0
	 *
	 * @param array<string, mixed> $params  Request parameters.
	 * @param array<string, mixed> $handler Matched REST route handler.
	 * @param string               $method  Request method.
	 * @return \WP_Error|null The refusal, or null when every field would be applied.
	 */
	public function check( array $params, array $handler, string $method ): ?\WP_Error {
		$fields       = $this->writable_fields( $handler, $method );
		$meta_keys    = $this->meta_keys( $fields );
		$unknown      = $this->unknown_fields( $params, $fields );
		$unknown_meta = null === $meta_keys ? array() : $this->unknown_meta( $params['meta'] ?? null, $meta_keys );

		if ( array() === $unknown && array() === $unknown_meta ) {
			return null;
		}

		$rejected = array_merge( $unknown, $unknown_meta );

		return new \WP_Error(
			self::ERROR_CODE,
			sprintf(
				/* translators: %s: comma-separated rejected field names */
				__( 'Nothing was saved: this endpoint does not accept %s. Remove these fields, or move each value under a field this endpoint accepts.', 'power' ),
				implode( ', ', $rejected )
			),
			array(
				'status' => 400,
				'fields' => $rejected,
			)
		);
	}

	/**
	 * Fields the matched endpoint applies on write, keyed by name.
	 *
	 * @param array<string, mixed> $handler Matched REST route handler.
	 * @param string               $method  Request method.
	 * @return array<string, mixed>
	 */
	private function writable_fields( array $handler, string $method ): array {
		$fields     = is_array( $handler['args'] ?? null ) ? $handler['args'] : array();
		$controller = is_array( $handler['callback'] ?? null ) ? ( $handler['callback'][0] ?? null ) : null;
		if ( ! $controller instanceof \WP_REST_Controller || ! in_array( $method, self::ITEM_WRITE_METHODS, true ) ) {
			return $fields;
		}

		// ACF registers its REST field during dispatch, after the route args were built.
		$schema = $controller->get_item_schema();
		foreach ( (array) ( $schema['properties'] ?? array() ) as $name => $property ) {
			if ( ! isset( $fields[ $name ] ) && empty( $property['readonly'] ) ) {
				$fields[ $name ] = $property;
			}
		}

		return $fields;
	}

	/**
	 * Top-level parameters the endpoint does not apply.
	 *
	 * @param array<string, mixed> $params Request parameters.
	 * @param array<string, mixed> $fields Fields the endpoint applies.
	 * @return string[]
	 */
	private function unknown_fields( array $params, array $fields ): array {
		$unknown = array();
		foreach ( array_keys( $params ) as $key ) {
			$key = (string) $key;
			if ( ! in_array( $key, self::GLOBAL_PARAMS, true ) && ! array_key_exists( $key, $fields ) ) {
				$unknown[] = $key;
			}
		}

		return $unknown;
	}

	/**
	 * Meta keys in the request that are not registered for the endpoint.
	 *
	 * @param mixed    $meta      The `meta` parameter, if any.
	 * @param string[] $meta_keys Registered meta keys.
	 * @return string[] Rejected keys, prefixed with `meta.`.
	 */
	private function unknown_meta( $meta, array $meta_keys ): array {
		if ( ! is_array( $meta ) ) {
			return array();
		}

		$unknown = array();
		foreach ( array_keys( $meta ) as $key ) {
			if ( ! in_array( (string) $key, $meta_keys, true ) ) {
				$unknown[] = 'meta.' . $key;
			}
		}

		return $unknown;
	}

	/**
	 * Registered meta keys the endpoint applies, or null when it takes no meta.
	 *
	 * @param array<string, mixed> $fields Fields the endpoint applies.
	 * @return string[]|null
	 */
	private function meta_keys( array $fields ): ?array {
		if ( ! isset( $fields['meta']['properties'] ) ) {
			return null;
		}

		return array_map( 'strval', array_keys( (array) $fields['meta']['properties'] ) );
	}
}
