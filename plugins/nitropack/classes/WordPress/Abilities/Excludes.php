<?php

namespace NitroPack\WordPress\Abilities;

use NitroPack\SDK\ExcludeEntry;

defined( 'ABSPATH' ) || exit;

/**
 * Exclusion rules keep NitroPack from optimizing matching resources.
 *
 * A rule is identified by its pattern, device and resource type; "any" means the rule is not
 * limited by that dimension.
 */
class Excludes extends AbstractGroup {
	private const ANY = 'any';
	private const DEVICES = [ self::ANY, 'desktop', 'tablet', 'mobile' ];
	private const RESOURCE_TYPES = [ self::ANY, 'css', 'js', 'font', 'image' ];

	/**
	 * Registers the abilities that read and manage resource exclusion rules.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_get_excludes();
		$this->register_add_exclude();
		$this->register_remove_exclude();
		$this->register_set_excludes_enabled();
	}

	/**
	 * Registers nitropack/get-excludes, which lists the exclusion rules.
	 *
	 * @return void
	 */
	private function register_get_excludes(): void {
		$this->register_ability(
			'nitropack/get-excludes',
			[
				'label' => __( 'Get Exclusion Rules', 'nitropack' ),
				'description' => __( 'Read the current NitroPack resource exclusion rules (scripts, styles, fonts, images). Each rule keeps resources matching a pattern from being optimized, optionally limited to a device and a resource type. To exclude a page URL, use the excluded URL abilities instead.', 'nitropack' ),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'rules' => [
							'type' => 'array',
							'description' => 'The exclusion rules currently configured for the site.',
							'items' => $this->rule_schema(),
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_get_excludes' ],
				'meta' => $this->meta( true, false, true ),
			]
		);
	}

	/**
	 * Registers nitropack/add-exclude, which adds a resource exclusion rule.
	 *
	 * @return void
	 */
	private function register_add_exclude(): void {
		$this->register_ability(
			'nitropack/add-exclude',
			[
				'label' => __( 'Add Exclusion Rule', 'nitropack' ),
				'description' => __( 'Add a NitroPack resource exclusion rule. resource_type is one of any, css, js, font or image (default any). Do not use it to exclude a page URL; use add-excluded-url for that. Do not use * as the pattern: it matches every resource of the type and is rejected. Existing rules are left untouched. If an identical rule (same pattern, device and resource type) already exists, nothing is changed. The Excludes feature is turned on as well, because its current state cannot be read and rules only take effect while it is on. (add-excluded-url behaves differently: its state can be read, so it does not turn the feature on and instead reports the state.)', 'nitropack' ),
				'input_schema' => $this->selector_schema(),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the rule is present after the operation.',
						],
						'added' => [
							'type' => 'boolean',
							'description' => 'False if an identical rule already existed.',
						],
						'rule' => $this->rule_schema(),
						'enabled' => [
							'type' => 'boolean',
							'description' => 'The Excludes feature state after the operation; always true on success.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_add_exclude' ],
				'meta' => $this->meta( false, false, true ),
			]
		);
	}

	/**
	 * Registers nitropack/remove-exclude, which removes a resource exclusion rule.
	 *
	 * @return void
	 */
	private function register_remove_exclude(): void {
		$this->register_ability(
			'nitropack/remove-exclude',
			[
				'label' => __( 'Remove Exclusion Rule', 'nitropack' ),
				'description' => __( 'Remove a NitroPack exclusion rule identified by its pattern, device and resource type (any, css, js, font or image). Other rules are left untouched. Succeeds with removed=0 if no such rule exists.', 'nitropack' ),
				'input_schema' => $this->selector_schema(),
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [
							'type' => 'boolean',
							'description' => 'Whether the rule is absent after the operation.',
						],
						'removed' => [
							'type' => 'integer',
							'description' => 'Number of rules removed; 0 if the rule did not exist.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_remove_exclude' ],
				'meta' => $this->meta( false, true, true ),
			]
		);
	}

	/**
	 * Registers nitropack/set-excludes-enabled, which turns the Excludes feature on or off.
	 *
	 * @return void
	 */
	private function register_set_excludes_enabled(): void {
		$this->register_ability(
			'nitropack/set-excludes-enabled',
			[
				'label' => __( 'Enable or Disable Resource Exclusions', 'nitropack' ),
				'description' => __( 'Turn the NitroPack Excludes feature on or off. Exclusion rules for scripts, styles, fonts and images only take effect while it is on. Enabling it changes site behavior, so confirm with the user first.', 'nitropack' ),
				'input_schema' => [
					'type' => 'object',
					'required' => [ 'enabled' ],
					'properties' => [
						'enabled' => [
							'type' => 'boolean',
							'description' => 'True to enable the Excludes feature, false to disable it.',
						],
					],
					'additionalProperties' => false,
				],
				'output_schema' => [
					'type' => 'object',
					'properties' => [
						'success' => [ 'type' => 'boolean' ],
						'enabled' => [
							'type' => 'boolean',
							'description' => 'The Excludes feature state after the operation.',
						],
					],
					'additionalProperties' => false,
				],
				'execute_callback' => [ $this, 'execute_set_excludes_enabled' ],
				'meta' => $this->meta( false, false, true ),
			]
		);
	}

	/**
	 * Input schema shared by the abilities that target a single rule.
	 *
	 * @return array
	 */
	private function selector_schema(): array {
		return [
			'type' => 'object',
			'required' => [ 'pattern' ],
			'properties' => [
				'pattern' => [
					'type' => 'string',
					'minLength' => 1,
					'description' => 'URL or resource pattern the rule matches, e.g. */wp-content/plugins/foo/script.js.',
				],
				'device' => [
					'type' => 'string',
					'enum' => self::DEVICES,
					'default' => self::ANY,
					'description' => 'Limit the rule to a device. Defaults to any.',
				],
				'resource_type' => [
					'type' => 'string',
					'enum' => self::RESOURCE_TYPES,
					'default' => self::ANY,
					'description' => 'Limit the rule to a resource type. Defaults to any.',
				],
			],
			'additionalProperties' => false,
		];
	}

	/**
	 * Output schema of a single exclusion rule.
	 *
	 * @return array
	 */
	private function rule_schema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'pattern' => [ 'type' => 'string' ],
				'device' => [ 'type' => 'string' ],
				'resource_type' => [ 'type' => 'string' ],
				'operation' => [
					'type' => 'object',
					'description' => 'Raw operation flags of the rule as stored by NitroPack.',
				],
			],
		];
	}

	/**
	 * Returns all exclusion rules configured for the site.
	 *
	 * @return array{rules: array[]}|\WP_Error
	 */
	public function execute_get_excludes() {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		try {
			$entries = $api->getExcludes();
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		return [ 'rules' => array_map( [ $this, 'format_rule' ], $entries ) ];
	}

	/**
	 * Appends an exclusion rule unless an identical one already exists, then turns Excludes on.
	 *
	 * @param array $input Ability input with "pattern" and optional "device" and "resource_type".
	 * @return array|\WP_Error
	 */
	public function execute_add_exclude( array $input ) {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$selector = $this->parse_selector( $input );
		if ( is_wp_error( $selector ) ) {
			return $selector;
		}

		try {
			$entries = $api->getExcludes();
			$rule = null;

			foreach ( $entries as $entry ) {
				if ( $this->matches( $entry, $selector ) ) {
					$rule = $entry;
					break;
				}
			}

			$added = null === $rule;
			if ( $added ) {
				$rule = new ExcludeEntry();
				$rule->string = $selector['pattern'];
				$rule->device = self::ANY === $selector['device'] ? null : $selector['device'];
				$rule->resourceType = self::ANY === $selector['resource_type'] ? null : $selector['resource_type']; // phpcs:ignore
				$rule->operation->all = true;

				$entries[] = $rule;
				$api->setExcludes( $entries );
			}

			// The API cannot report whether Excludes is on, so make sure the rule applies.
			$api->enableExcludes();
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		return [ 'success' => true, 'added' => $added, 'rule' => $this->format_rule( $rule ), 'enabled' => true ];
	}

	/**
	 * Removes the exclusion rules matching the pattern, device and resource type.
	 *
	 * @param array $input Ability input with "pattern" and optional "device" and "resource_type".
	 * @return array{success: bool, removed: int}|\WP_Error
	 */
	public function execute_remove_exclude( array $input ) {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$selector = $this->parse_selector( $input );
		if ( is_wp_error( $selector ) ) {
			return $selector;
		}

		try {
			$entries = $api->getExcludes();
			$remaining = array_values(
				array_filter(
					$entries,
					function ( $entry ) use ( $selector ) {
						return ! $this->matches( $entry, $selector );
					}
				)
			);
			$removed = count( $entries ) - count( $remaining );

			if ( $removed > 0 ) {
				$api->setExcludes( $remaining );
			}
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		return [ 'success' => true, 'removed' => $removed ];
	}

	/**
	 * Turns the Excludes feature on or off.
	 *
	 * @param array $input Ability input with the boolean "enabled".
	 * @return array{success: bool, enabled: bool}|\WP_Error
	 */
	public function execute_set_excludes_enabled( array $input ) {
		$api = $this->get_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$enabled = (bool) $input['enabled'];

		try {
			$enabled ? $api->enableExcludes() : $api->disableExcludes();
		} catch (\Exception $e) {
			return $this->failure( $e );
		}

		return [ 'success' => true, 'enabled' => $enabled ];
	}

	/**
	 * Normalizes the rule selector from the input, defaulting device and resource type to "any".
	 *
	 * @param array $input Ability input with "pattern" and optional "device" and "resource_type".
	 * @return array{pattern: string, device: string, resource_type: string}|\WP_Error
	 */
	private function parse_selector( array $input ) {
		$pattern = trim( sanitize_text_field( $input['pattern'] ?? '' ), " \n\r\t\v\x00" );
		if ( '' === $pattern ) {
			return $this->invalid_input( 'nitropack_invalid_pattern', __( 'The pattern must not be empty.', 'nitropack' ) );
		}

		if ( '*' === $pattern ) {
			return $this->invalid_input( 'nitropack_invalid_pattern', __( 'A bare wildcard would exclude every resource of this type from optimization. Use nitropack/set-excludes-enabled with enabled=false to turn all exclusions off, or give a more specific pattern.', 'nitropack' ) );
		}

		return [
			'pattern' => $pattern,
			'device' => $input['device'] ?? self::ANY,
			'resource_type' => $input['resource_type'] ?? self::ANY,
		];
	}

	/**
	 * Whether the rule has exactly the pattern, device and resource type of the selector.
	 *
	 * @param ExcludeEntry $entry    The stored rule.
	 * @param array        $selector Selector returned by parse_selector().
	 * @return bool
	 */
	private function matches( ExcludeEntry $entry, array $selector ): bool {
		return (string) $entry->string === $selector['pattern']
			&& $this->or_any( $entry->device ) === $selector['device']
			&& $this->or_any( $entry->resourceType ) === $selector['resource_type']; // phpcs:ignore
	}

	/**
	 * Converts a stored rule into the ability's output format.
	 *
	 * @param ExcludeEntry $entry The stored rule.
	 * @return array
	 */
	private function format_rule( ExcludeEntry $entry ): array {
		return [
			'pattern' => (string) $entry->string,
			'device' => $this->or_any( $entry->device ),
			'resource_type' => $this->or_any( $entry->resourceType ), // phpcs:ignore
			'operation' => (array) $entry->operation,
		];
	}

	/**
	 * The API stores an unrestricted dimension as null or an empty string.
	 *
	 * @param string|null $value The stored device or resource type.
	 * @return string The value, or "any" if it is empty.
	 */
	private function or_any( $value ): string {
		return empty( $value ) ? self::ANY : (string) $value;
	}
}
