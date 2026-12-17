<?php

namespace DeliciousBrains\WPMDB\Common\Abilities;

/**
 * Base class for a single ability registered with the WordPress Abilities API.
 *
 * Abilities only describe themselves and run. The registrar adds the
 * plugin's category namespace, permission check, and REST exposure.
 */
abstract class AbstractAbility {

	/**
	 * Ability name without the category namespace, e.g. "get-error-log".
	 *
	 * @return string
	 */
	abstract public function get_name();

	/**
	 * Human readable label.
	 *
	 * @return string
	 */
	abstract public function get_label();

	/**
	 * Description of what the ability does, written for an agent choosing which ability to call.
	 *
	 * @return string
	 */
	abstract public function get_description();

	/**
	 * JSON Schema for the ability's output.
	 *
	 * @return array
	 */
	abstract public function get_output_schema();

	/**
	 * Run the ability.
	 *
	 * @param array|null $input Input matching the input schema.
	 *
	 * @return mixed|\WP_Error
	 */
	abstract public function execute( $input = null );

	/**
	 * JSON Schema for the ability's input. Defaults to no input.
	 *
	 * The Abilities API only accepts a call without input when there is no
	 * schema, or the schema has a default. Abilities whose properties are all
	 * optional should declare 'default' => [].
	 *
	 * @return array
	 */
	public function get_input_schema() {
		return [];
	}

	/**
	 * Behaviour hints for the Abilities API: readonly, destructive, and idempotent.
	 *
	 * Read-only abilities run over GET; others run over POST, or DELETE when
	 * destructive and idempotent.
	 *
	 * @return array<string, bool>
	 */
	public function get_annotations() {
		return [];
	}
}
