<?php

namespace NitroPack\WordPress\Abilities;

use NitroPack\WordPress\Settings\TestMode;

defined( 'ABSPATH' ) || exit;

class SafeMode extends AbstractGroup {

	/**
	 * Registers the abilities that read and toggle safe mode.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_get_safe_mode();
		$this->register_set_safe_mode();
	}

	/**
	 * Registers nitropack/get-safe-mode, which reports whether safe mode is on.
	 *
	 * @return void
	 */
	private function register_get_safe_mode(): void {
		$this->register_ability(
			'nitropack/get-safe-mode',
			[
				'label' => __( 'Get Safe Mode Status', 'nitropack' ),
				'description' => __( 'Check whether NitroPack safe mode (test mode) is currently enabled. When enabled, optimizations are only served to visitors who append ?testnitro to the URL.', 'nitropack' ),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'enabled' => [
							'type' => 'boolean',
							'description' => 'Whether safe mode is currently enabled.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_get_safe_mode' ],
				'meta' => $this->meta( true, false, true ),
			]
		);
	}

	/**
	 * Registers nitropack/set-safe-mode, which turns safe mode on or off.
	 *
	 * @return void
	 */
	private function register_set_safe_mode(): void {
		$this->register_ability(
			'nitropack/set-safe-mode',
			[
				'label' => __( 'Enable or Disable Safe Mode', 'nitropack' ),
				'description' => __( 'Enable or disable NitroPack safe mode (test mode). Useful for agent-led troubleshooting. When enabled, optimizations are only served to visitors who append ?testnitro to the URL.', 'nitropack' ),
				'input_schema' => [
					'type' => 'object',
					'required' => [ 'enabled' ],
					'properties' => [
						'enabled' => [
							'type' => 'boolean',
							'description' => 'Set to true to enable safe mode, false to disable.',
						],
					],
					'additionalProperties' => false,
				],
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the operation completed successfully.',
						],
						'enabled' => [
							'type' => 'boolean',
							'description' => 'The safe mode state after the operation.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_set_safe_mode' ],
				'meta' => $this->meta( false, false, true ),
			]
		);
	}

	/**
	 * Returns whether safe mode is enabled.
	 *
	 * @return array{enabled: bool}
	 */
	public function execute_get_safe_mode(): array {
		return [ 'enabled' => TestMode::getInstance()->is_test_mode_enabled() ];
	}

	/**
	 * Turns safe mode on or off and refreshes the local config.
	 *
	 * @param array $input Ability input with the boolean "enabled".
	 * @return array{success: bool, enabled: bool}
	 */
	public function execute_set_safe_mode( array $input ): array {
		$nitro = get_nitropack_sdk();
		if ( null === $nitro ) {
			return [ 'success' => false, 'enabled' => false ];
		}

		try {
			if ( ! empty( $input['enabled'] ) ) {
				$nitro->enableSafeMode();
			} else {
				$nitro->disableSafeMode();
			}
			nitropack_fetch_config();
			return [ 'success' => true, 'enabled' => (bool) $input['enabled'] ];
		} catch (\Exception $e) {
			return [ 'success' => false, 'enabled' => TestMode::getInstance()->is_test_mode_enabled() ];
		}
	}
}
