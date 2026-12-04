<?php
/**
 * Read core WordPress site settings for agents.
 *
 * Registers only where core has no settings read ability, below WordPress 7.2.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Site;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;

/**
 * Class GetSiteSettings
 */
class GetSiteSettings extends AbstractAbility {

	/**
	 * Ability core registers from WordPress 7.2 to read the same settings.
	 *
	 * @var string
	 */
	const CORE_READ_ABILITY = 'core/settings-get';

	/**
	 * {@inheritDoc}
	 *
	 * Checked by name, not version: core registers its ability at the same hook
	 * priority but earlier than any plugin, so the registry already holds it here.
	 */
	public function is_enabled(): bool {
		return Enable::site_settings() && ! wp_has_ability( self::CORE_READ_ABILITY );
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
	 * Register get-site-settings.
	 *
	 * @since 0.26.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'get-site-settings',
			array(
				'label'               => __( 'Get site settings', 'power' ),
				'description'         => __( 'Return the core WordPress site settings: site title, tagline (the "description" key), timezone (empty when the site uses a UTC offset set in wp-admin), date and time format, week start, language, emoticon conversion (use_smilies), default category and post format, posts per page, whether the homepage shows posts or a static page (show_on_front) and which pages those are (page_on_front, page_for_posts), the privacy policy page where WordPress provides it, and the default comment and ping status. Read it before changing a setting, and to check a change afterwards. Titles and taglines come back HTML-escaped. It does not return plugin settings.', 'power' ),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
					'default'              => (object) array(),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'get_site_settings' ),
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
	 * Return the supported settings keyed by REST name.
	 *
	 * @since 0.26.0
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_site_settings() {
		$data = SiteSettingsChecks::settings_from(
			$this->execute_rest_request( 'GET', '/wp/v2/settings' ),
			__( 'The site settings could not be read.', 'power' )
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$settings = array_intersect_key( $data, array_flip( UpdateSiteSettings::KEYS ) );
		foreach ( $settings as $key => $value ) {
			$settings[ $key ] = SiteSettingsChecks::normalise( (string) $key, $value );
		}

		return $settings;
	}
}
