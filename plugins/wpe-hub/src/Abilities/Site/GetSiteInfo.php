<?php
/**
 * Read-only WordPress environment context for agents.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Site;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Plugins\InstalledPlugins;

/**
 * Class GetSiteInfo
 */
class GetSiteInfo extends AbstractAbility {

	/**
	 * {@inheritDoc}
	 */
	public function is_enabled(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function category(): string {
		return 'site-administration';
	}

	/**
	 * {@inheritDoc}
	 */
	public function audience(): Audience {
		return Audience::site();
	}

	/**
	 * Register get-site-info.
	 *
	 * @since 0.17.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'get-site-info',
			array(
				'label'               => __( 'Get site info', 'power' ),
				'description'         => __( 'Return read-only information about this WordPress site: WordPress and PHP versions, whether it is multisite, the active theme, the active plugins, and published item counts per public post type. Use it to understand the environment before making recommendations.', 'power' ),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
					'default'              => (object) array(),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'get_site_info' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Build the site-info payload.
	 *
	 * @return array<string, mixed>
	 */
	public function get_site_info(): array {
		$theme = wp_get_theme();

		return array(
			'wordpress_version'        => get_bloginfo( 'version' ),
			'php_version'              => PHP_VERSION,
			'is_multisite'             => is_multisite(),
			'home_url'                 => home_url(),
			'language'                 => get_bloginfo( 'language' ),
			'active_theme'             => array(
				'name'    => $theme->get( 'Name' ),
				'version' => $theme->get( 'Version' ),
			),
			'active_plugins'           => ( new InstalledPlugins() )->active_names(),
			'published_content_counts' => $this->published_content_counts(),
		);
	}

	/**
	 * Number of published items of each public post type.
	 *
	 * @return array<string, int>
	 */
	private function published_content_counts(): array {
		$counts = array();
		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $type ) {
			$totals          = wp_count_posts( $type );
			$counts[ $type ] = isset( $totals->publish ) ? (int) $totals->publish : 0;
		}

		return $counts;
	}
}
