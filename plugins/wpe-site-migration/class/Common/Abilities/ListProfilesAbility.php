<?php

namespace DeliciousBrains\WPMDB\Common\Abilities;

use DeliciousBrains\WPMDB\Common\Plugin\Assets;

/**
 * Lists a summary of each saved migration profile.
 */
class ListProfilesAbility extends AbstractAbility {

	/**
	 * @var Assets
	 */
	private $assets;

	/**
	 * @param Assets $assets
	 */
	public function __construct( Assets $assets ) {
		$this->assets = $assets;
	}

	/**
	 * @inheritDoc
	 */
	public function get_name() {
		return 'list-profiles';
	}

	/**
	 * @inheritDoc
	 */
	public function get_label() {
		return __( 'List migration profiles', 'wp-migrate-db' );
	}

	/**
	 * @inheritDoc
	 */
	public function get_description() {
		return __(
			'Lists saved migration profiles, most recent first. Use it to find a saved profile and see when it last ran.',
			'wp-migrate-db'
		);
	}

	/**
	 * @inheritDoc
	 */
	public function get_output_schema() {
		return [
			'type'                 => 'object',
			'properties'           => [
				'profiles' => [
					'type'        => 'array',
					'description' => __( 'Saved profiles, most recently run first.', 'wp-migrate-db' ),
					'items'       => [
						'type'                 => 'object',
						'properties'           => [
							'id'             => [
								'type'        => 'integer',
								'description' => __( 'Numeric ID of the saved profile. This is the primary way to refer to a profile, including when starting a migration from it. This is an index into a list, rather than a number unique to the profile. Profiles at given IDs can be overwritten in some cases, so always use a fresh listing when looking up a profile, rather than remembering it long term.', 'wp-migrate-db' ),
							],
							'guid'           => [
								'type'        => 'string',
								'description' => __( 'Unique identifier (UUID) of the profile, generated when it is saved and never reused. Use it to rename, delete or overwrite the profile, or to tell whether a profile is still the same one after the list changes.', 'wp-migrate-db' ),
							],
							'name'           => [ 'type' => 'string' ],
							'intent'         => [
								'type'        => [ 'string', 'null' ],
								'description' => __( 'Type of migration the profile runs, such as push, pull or savefile. Null if the profile cannot be read.', 'wp-migrate-db' ),
							],
							'last_migration' => [
								'type'        => [ 'string', 'null' ],
								'description' => __( 'ISO 8601 UTC timestamp of the last migration run from the profile, or null if it has never run.', 'wp-migrate-db' ),
							],
						],
						'additionalProperties' => false,
					],
				],
			],
			'required'             => [ 'profiles' ],
			'additionalProperties' => false,
		];
	}

	/**
	 * @inheritDoc
	 */
	public function get_annotations() {
		return [
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		];
	}

	/**
	 * List saved profiles without their settings or connection details.
	 *
	 * @param array|null $input
	 *
	 * @return array
	 */
	public function execute( $input = null ) {
		return [ 'profiles' => $this->assets->get_saved_migration_profiles() ];
	}
}
