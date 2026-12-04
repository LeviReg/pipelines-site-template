<?php

namespace NitroPack\WordPress\Abilities;

use NitroPack\WordPress\Settings\OptimizationLevel;

defined( 'ABSPATH' ) || exit;

class OptimizationMode extends AbstractGroup {

	/**
	 * Registers the abilities that read and change the optimization mode.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_get_optimization_mode();
		$this->register_set_optimization_mode();
	}

	/**
	 * Registers nitropack/get-optimization-mode, which reads the current and available modes.
	 *
	 * @return void
	 */
	private function register_get_optimization_mode(): void {
		$this->register_ability(
			'nitropack/get-optimization-mode',
			[
				'label' => __( 'Get Optimization Mode', 'nitropack' ),
				'description' => __( 'Read the current NitroPack optimization level. Returns the selected mode and all available modes with descriptions. current_mode is "custom" when settings were changed manually in the NitroPack app; it can only be read, never set with nitropack/set-optimization-mode.', 'nitropack' ),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'current_mode' => [
							'type' => 'string',
							'description' => 'The currently selected optimization mode key (e.g. standard, medium, strong, ludicrous).',
						],
						'available_modes' => [
							'type' => 'object',
							'description' => 'Map of mode keys to their details (human_readable_name, description, is_available).',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_get_optimization_mode' ],
				'meta' => $this->meta( true, false, true ),
			]
		);
	}

	/**
	 * Registers nitropack/set-optimization-mode, which changes the optimization mode.
	 *
	 * @return void
	 */
	private function register_set_optimization_mode(): void {
		$this->register_ability(
			'nitropack/set-optimization-mode',
			[
				'label' => __( 'Set Optimization Mode', 'nitropack' ),
				'description' => __( 'Change the NitroPack optimization level. Always call nitropack/get-optimization-mode first to see available modes. The "custom" mode cannot be set; choosing a preset replaces custom settings. Confirm the change with the user before applying. Changing the mode does not purge the cache: the response has cache_invalidated=false and a recommended_action; after confirming with the user, call nitropack/invalidate-cache to apply the new mode to pages that are already cached. A mode that is not offered on this site or plan is rejected with an HTTP 4xx error (code nitropack_mode_unavailable) and nothing changes.', 'nitropack' ),
				'input_schema' => [
					'type' => 'object',
					'required' => [ 'mode' ],
					'properties' => [
						'mode' => [
							'type' => 'string',
							'description' => 'The optimization mode to set. Only modes listed in available_modes of nitropack/get-optimization-mode can be set; ludicrous_plus is only available on WP Engine one-click installs and does not exist elsewhere.',
							'enum' => [ 'standard', 'medium', 'strong', 'ludicrous', 'ludicrous_plus' ],
						],
					],
					'additionalProperties' => false,
				],
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the mode was changed successfully.',
						],
						'mode' => [
							'type' => 'string',
							'description' => 'The optimization mode after the operation.',
						],
						'previous_mode' => [
							'type' => 'string',
							'description' => 'The optimization mode before the operation.',
						],
						'mode_details' => [
							'type' => 'object',
							'description' => 'Details (human_readable_name, description) of the newly applied mode.',
						],
						'previous_mode_details' => [
							'type' => 'object',
							'description' => 'Details (human_readable_name, description) of the previous mode.',
						],
						'cache_invalidated' => [
							'type' => 'boolean',
							'description' => 'Always false: changing the mode does not invalidate the cache, so pages cached under the previous mode keep being served until they are rebuilt.',
						],
						'recommended_action' => [
							'type' => 'string',
							'description' => 'Present when the mode changed: the follow-up needed to apply the new mode to already-cached pages. Ask the user before doing it.',
						],
						'error' => [
							'type' => 'string',
							'description' => 'Error message if the operation failed.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_set_optimization_mode' ],
				'meta' => $this->meta( false, false, true ),
			]
		);
	}

	/**
	 * Returns the selected optimization mode and the details of every mode.
	 *
	 * @return array{current_mode: string, available_modes: array}
	 */
	public function execute_get_optimization_mode(): array {
		$modes = OptimizationLevel::getInstance()->optimization_modes();

		return [
			'current_mode' => $modes['optimization_selected'] ?? 'unknown',
			'available_modes' => $modes['optimization_options'] ?? [],
		];
	}

	/**
	 * Applies the requested optimization mode if it exists and the plan allows it.
	 *
	 * @param array $input Ability input with the "mode" to apply.
	 * @return array|\WP_Error
	 */
	public function execute_set_optimization_mode( array $input ) {
		$mode = sanitize_text_field( $input['mode'] );

		$modes = OptimizationLevel::getInstance()->optimization_modes();
		$availableModes = $modes['optimization_options'] ?? [];
		$previousMode = $modes['optimization_selected'] ?? 'unknown';

		if ( ! isset( $availableModes[ $mode ] ) ) {
			$error = 'ludicrous_plus' === $mode
				? 'The ludicrous_plus mode is only available on WP Engine one-click installs.'
				: 'Unknown optimization mode.';

			// Not an option on this site: like a schema violation, that is a 400 rather than a 200 with success=false.
			return $this->invalid_input( 'nitropack_mode_unavailable', $error );
		}

		if ( empty( $availableModes[ $mode ]['is_available'] ) ) {
			return new \WP_Error(
				'nitropack_mode_unavailable',
				__( 'This optimization mode is not available on the current plan.', 'nitropack' ),
				[ 'status' => 403 ]
			);
		}

		$nitro = $this->get_sdk();
		if ( is_wp_error( $nitro ) ) {
			return [ 'success' => false, 'mode' => $previousMode, 'error' => $nitro->get_error_message() ];
		}

		try {
			$http = new \NitroPack\HttpClient\HttpClient( $nitro->integrationUrl( 'optimization_preset' ) );
			$http->timeout = 10; // do not hold the request until the PHP time limit when the API is slow
			$http->setHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
			$http->setHeader( self::PLUGIN_HEADER, self::PLUGIN_HEADER_VALUE );
			$http->setPostData( 'optimization_preset=' . $mode );
			$http->fetch( true, 'POST' );
		} catch (\Exception $e) {
			return [ 'success' => false, 'mode' => $previousMode, 'error' => $e->getMessage() ];
		}
		if ( 200 === $http->getStatusCode() ) {
			nitropack_fetch_config();

			$pick = static function ( $details ) {
				return [
					'human_readable_name' => $details['human_readable_name'] ?? '',
					'description' => $details['description'] ?? '',
				];
			};

			return [
				'success' => true,
				'mode' => $mode,
				'previous_mode' => $previousMode,
				'mode_details' => $pick( $availableModes[ $mode ] ),
				'previous_mode_details' => $pick( $availableModes[ $previousMode ] ?? [] ),
				// The dashboard asks for a purge after a mode change; here it is the user's call, so only report it.
				'cache_invalidated' => false,
			] + ( $mode !== $previousMode ? [
				'recommended_action' => 'Call nitropack/invalidate-cache to apply the new optimization mode to pages that are already cached.',
			] : [] );
		}

		$body = json_decode( $http->getBody(), true );
		$error = $body['error_message'] ?? 'Failed to set optimization mode.';
		return [ 'success' => false, 'mode' => $previousMode, 'error' => $error ];
	}
}
