<?php
/**
 * REST request helpers shared by Power ability classes.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Trait RestProxy
 *
 * Proxies WordPress REST endpoints via rest_do_request().
 */
trait RestProxy {

	/**
	 * Proxy a request to a WordPress REST API endpoint via rest_do_request().
	 *
	 * @param string   $method   HTTP method (GET, POST, PUT, DELETE, PATCH).
	 * @param string   $endpoint REST endpoint path, e.g. '/wp/v2/posts'.
	 * @param array    $input    Request parameters.
	 * @param int|null $item_id  Optional item ID appended to the endpoint path.
	 * @return array|\WP_Error Decoded response data, or WP_Error on failure.
	 */
	protected function execute_rest_request( string $method, string $endpoint, array $input = array(), ?int $item_id = null ) {
		$response = $this->dispatch_rest_request( $method, $endpoint, $input, $item_id );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return $response->get_data();
	}

	/**
	 * Proxy a REST collection GET, keeping the pagination totals WordPress puts
	 * on X-WP-Total / X-WP-TotalPages.
	 *
	 * @param string $endpoint        REST collection path, e.g. '/wp/v2/posts'.
	 * @param array  $input           Query parameters.
	 * @param array  $resolved_params Receives parameters after REST defaults and sanitization.
	 * @return array{items: array, total: int, total_pages: int}|\WP_Error
	 */
	protected function execute_collection_request( string $endpoint, array $input = array(), array &$resolved_params = array() ) {
		$response = $this->dispatch_rest_request( 'GET', $endpoint, $input, null, $resolved_params );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$items = $response->get_data();
		if ( ! is_array( $items ) ) {
			$items = array();
		}

		$headers     = $response->get_headers();
		$item_count  = count( $items );
		$total_pages = 0 === $item_count ? 0 : 1;

		return array(
			'items'       => $items,
			'total'       => $this->rest_header_int( $headers, 'x-wp-total', $item_count ),
			'total_pages' => $this->rest_header_int( $headers, 'x-wp-totalpages', $total_pages ),
		);
	}

	/**
	 * Dispatch a REST request and return the response, or a WP_Error on failure.
	 *
	 * @param string   $method          HTTP method.
	 * @param string   $endpoint        REST endpoint path.
	 * @param array    $input           Request parameters.
	 * @param int|null $item_id         Optional item ID appended to the endpoint path.
	 * @param array    $resolved_params Receives parameters after REST defaults and sanitization.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function dispatch_rest_request( string $method, string $endpoint, array $input, ?int $item_id, array &$resolved_params = array() ) {
		if ( null !== $item_id ) {
			$endpoint .= '/' . $item_id;
		}

		$request = new \WP_REST_Request( $method, $endpoint );

		foreach ( $input as $key => $value ) {
			if ( 'id' === $key && null !== $item_id ) {
				continue;
			}
			$request->set_param( $key, $value );
		}

		$response        = 'GET' === $method ? rest_do_request( $request ) : $this->dispatch_write( $request );
		$resolved_params = $request->get_params();

		// rest_do_request()'s @return is WP_REST_Response, but a rest_pre_dispatch
		// filter may short-circuit with a WP_Error (third-party plugins do this),
		// which would fatal on is_error() below. Guard defensively — PHPStan can't
		// see the filter path, so the matching ignore lives in wordpress/phpstan-base.neon.
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response;
	}

	/**
	 * Dispatch a write, letting UnknownParamGuard refuse it after the route
	 * has matched and before the endpoint runs.
	 *
	 * @param \WP_REST_Request $request The write request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function dispatch_write( \WP_REST_Request $request ) {
		$guard = static function ( $result, $dispatched, $route, $handler ) use ( $request ) {
			unset( $route );
			if ( null !== $result || $dispatched !== $request ) {
				return $result;
			}

			return ( new UnknownParamGuard() )->check( $request->get_params(), $handler, $request->get_method() );
		};

		add_filter( 'rest_dispatch_request', $guard, 10, 4 );
		try {
			return rest_do_request( $request );
		} finally {
			remove_filter( 'rest_dispatch_request', $guard, 10 );
		}
	}

	/**
	 * Read a non-negative integer from a REST response header map.
	 *
	 * @param array  $headers  Header map from WP_REST_Response::get_headers().
	 * @param string $name     Header name (any case).
	 * @param int    $fallback Value when the header is absent or not numeric.
	 * @return int
	 */
	private function rest_header_int( array $headers, string $name, int $fallback ): int {
		$want = strtolower( $name );

		foreach ( $headers as $key => $value ) {
			if ( strtolower( (string) $key ) !== $want ) {
				continue;
			}

			if ( ! is_scalar( $value ) || ! is_numeric( $value ) ) {
				return $fallback;
			}

			return (int) $value;
		}

		return $fallback;
	}
}
