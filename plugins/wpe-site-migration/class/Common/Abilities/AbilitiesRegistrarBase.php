<?php

namespace DeliciousBrains\WPMDB\Common\Abilities;

use DeliciousBrains\WPMDB\Common\BackgroundMigration\BackgroundMigrationManager;
use DeliciousBrains\WPMDB\Common\Error\ErrorLog;
use DeliciousBrains\WPMDB\Common\Http\WPMDBRestAPIServer;
use DeliciousBrains\WPMDB\Common\Migration\MigrationHelper;
use DeliciousBrains\WPMDB\Common\Plugin\Assets;
use DeliciousBrains\WPMDB\WPMDBDI;
use WP_Error;

/**
 * Registers the plugin's abilities when the WordPress Abilities API is available.
 *
 * Each plugin extends this with its own category label and description, and
 * the abilities it supports. They are registered under a category named
 * after the plugin's slug.
 */
abstract class AbilitiesRegistrarBase {

	/**
	 * Abilities keyed by name without the category namespace.
	 *
	 * Built on first use, so requests that never touch the Abilities API do not create them.
	 *
	 * @var array<string, AbstractAbility>|null
	 */
	private $abilities;

	/**
	 * Abilities to be registered, keyed by name without the category namespace.
	 *
	 * @return array<string, AbstractAbility>
	 */
	public function get_abilities() {
		if ( null === $this->abilities ) {
			$this->abilities = [];

			foreach ( $this->create_abilities() as $ability ) {
				$this->abilities[ $ability->get_name() ] = $ability;
			}
		}

		return $this->abilities;
	}

	/**
	 * Create the abilities this plugin supports.
	 *
	 * These are the abilities every plugin supports. Plugins that support
	 * more add theirs to this list.
	 *
	 * @return AbstractAbility[]
	 */
	protected function create_abilities() {
		$container = WPMDBDI::getInstance();

		return [
			new GetDiagnosticInfoAbility( $container->get( ErrorLog::class ) ),
			new GetErrorLogAbility( $container->get( MigrationHelper::class ), $container->get( ErrorLog::class ) ),
			new ListProfilesAbility( $container->get( Assets::class ) ),
			new GetMigrationStatusAbility( $container->get( BackgroundMigrationManager::class ) ),
		];
	}

	/**
	 * Hook category and ability registration.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_supported() ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', [ $this, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ $this, 'register_abilities' ] );
	}

	/**
	 * Whether abilities should be registered.
	 *
	 * @return bool
	 */
	public function is_supported() {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_register_ability_category' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Category, and the namespace of every ability name, for the running plugin.
	 *
	 * @return string
	 */
	public function get_category() {
		return WPMDB_CORE_SLUG;
	}

	/**
	 * Human readable label for the plugin's ability category.
	 *
	 * @return string
	 */
	abstract public function get_category_label();

	/**
	 * Description of the plugin's ability category.
	 *
	 * @return string
	 */
	abstract public function get_category_description();

	/**
	 * Register the ability category.
	 *
	 * @return void
	 */
	public function register_category() {
		if ( ! $this->is_supported() ) {
			return;
		}

		wp_register_ability_category(
			$this->get_category(),
			[
				'label'       => $this->get_category_label(),
				'description' => $this->get_category_description(),
			]
		);
	}

	/**
	 * Register each added ability.
	 *
	 * @return void
	 */
	public function register_abilities() {
		if ( ! $this->is_supported() ) {
			return;
		}

		foreach ( $this->get_abilities() as $ability ) {
			$meta = [
				'public'       => true,
				'show_in_rest' => true,
			];

			$annotations = $ability->get_annotations();
			if ( ! empty( $annotations ) ) {
				$meta['annotations'] = $annotations;
			}

			wp_register_ability(
				$this->get_ability_name( $ability ),
				[
					'label'               => $ability->get_label(),
					'description'         => $ability->get_description(),
					'category'            => $this->get_category(),
					'input_schema'        => $ability->get_input_schema(),
					'output_schema'       => $ability->get_output_schema(),
					'execute_callback'    => [ $ability, 'execute' ],
					'permission_callback' => [ $this, 'permission_callback' ],
					'meta'                => $meta,
				]
			);
		}
	}

	/**
	 * Full ability name including the category namespace.
	 *
	 * @param AbstractAbility $ability
	 *
	 * @return string
	 */
	public function get_ability_name( AbstractAbility $ability ) {
		return $this->get_category() . '/' . $ability->get_name();
	}

	/**
	 * Same capability as the plugin's REST routes.
	 *
	 * @return true|WP_Error
	 */
	public function permission_callback() {
		$container = WPMDBDI::getInstance();
		$rest_api_server = $container->get( WPMDBRestAPIServer::class );

		return $rest_api_server->permission_callback();
	}
}
