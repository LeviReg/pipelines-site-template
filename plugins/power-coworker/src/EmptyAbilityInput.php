<?php
/**
 * Lets a GET or DELETE ability run with no arguments.
 *
 * @package Power_Coworker
 */

declare( strict_types=1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies an empty input to ability runs that arrive over GET or DELETE with
 * none, when the ability's input schema is an object that requires nothing.
 *
 * Coworker runs server abilities from the browser through the Abilities API
 * REST runner. Read-only abilities go over GET and destructive idempotent ones
 * over DELETE, with the input in the query string. An empty input object adds
 * no query parameter, so core reads the input as null and rejects it with
 * "input is not of type object" before the ability runs. Power guards its own
 * abilities with a schema default; third-party abilities (Yoast, WPCode, ...)
 * have none. This fills the same gap for every ability, on the run route only,
 * and only when the call would otherwise fail, so the input still goes
 * through core validation and the ability's permission check.
 *
 * @since 0.16.0
 */
final class EmptyAbilityInput {

	/**
	 * The Abilities API run route, matching core's registered pattern.
	 *
	 * @var string
	 */
	private const RUN_ROUTE = '#^/wp-abilities/v1/abilities/(?P<name>[a-zA-Z0-9\-\/]+?)/run$#';

	/**
	 * Hook into REST dispatch.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_request_before_callbacks', array( $this, 'fill' ), 10, 3 );
	}

	/**
	 * Set `input` to an empty object on a qualifying ability run.
	 *
	 * Hooked to `rest_request_before_callbacks`, which runs after the route is
	 * matched and before the permission and run callbacks read the input.
	 *
	 * @param mixed            $response Response so far; anything but null is left alone.
	 * @param mixed            $handler  Matched route handler (unused).
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed The response, unchanged.
	 */
	public function fill( $response, $handler, \WP_REST_Request $request ) {
		unset( $handler );

		if ( null !== $response ) {
			return $response;
		}

		if ( ! in_array( $request->get_method(), array( 'GET', 'DELETE' ), true ) ) {
			return $response;
		}

		if ( 1 !== preg_match( self::RUN_ROUTE, $request->get_route(), $matches ) ) {
			return $response;
		}

		$query = $request->get_query_params();
		if ( isset( $query['input'] ) ) {
			return $response;
		}

		if ( ! $this->accepts_empty_input( $matches['name'] ) ) {
			return $response;
		}

		$query['input'] = array();
		$request->set_query_params( $query );

		return $response;
	}

	/**
	 * Whether an ability's input schema is an object that requires nothing and
	 * declares no default of its own (core applies a declared default itself).
	 *
	 * @param string $name Ability name.
	 * @return bool
	 */
	private function accepts_empty_input( string $name ): bool {
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $name ) ) {
			return false;
		}

		$ability = wp_get_ability( $name );
		if ( ! $ability instanceof \WP_Ability ) {
			return false;
		}

		$schema = $ability->get_input_schema();

		return 'object' === ( $schema['type'] ?? '' )
			&& empty( $schema['required'] )
			&& ! array_key_exists( 'default', $schema );
	}
}
