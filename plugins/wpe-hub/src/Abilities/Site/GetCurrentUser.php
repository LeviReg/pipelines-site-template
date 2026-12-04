<?php
/**
 * Identity of the acting WordPress user for agents.
 *
 * Registers only below WordPress 7.1-beta1: from 7.1 core ships core/get-user-info.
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
 * Class GetCurrentUser
 */
class GetCurrentUser extends AbstractAbility {

	/**
	 * Maximum number of granted capabilities reported.
	 *
	 * @var int
	 */
	const MAX_CAPABILITIES = 50;

	/**
	 * Capabilities that gate Power site abilities, reported in full.
	 *
	 * @var string[]
	 */
	const GATING_CAPABILITIES = array(
		'read',
		'edit_posts',
		'publish_posts',
		'delete_posts',
		'edit_others_posts',
		'edit_pages',
		'publish_pages',
		'delete_pages',
		'moderate_comments',
		'manage_options',
		'view_site_health_checks',
		'activate_plugins',
		'update_plugins',
	);

	/**
	 * {@inheritDoc}
	 */
	public function is_enabled(): bool {
		return Enable::current_user();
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
	 * Register get-current-user.
	 *
	 * @since 0.17.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'get-current-user',
			array(
				'label'               => __( 'Get current user', 'power' ),
				'description'         => sprintf(
					/* translators: %d: maximum number of capabilities the response lists */
					__( 'Return the identity of the WordPress user this request is acting as: user ID, display name, role slugs, and the capabilities granted to them. Use it to answer "who am I?" or "what am I allowed to do here?", and to check permission before attempting an action, instead of assuming. It never returns an email address or any other personal detail. The granted capability list is sorted and capped at %d entries: capabilities_total is the real number and capabilities_truncated is true when entries were dropped. ability_capabilities always reports, in full, every capability that gates this plugin\'s own abilities, each mapped to true or false for this user — read that first.', 'power' ),
					self::MAX_CAPABILITIES
				),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
					'default'              => (object) array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'user_id'                => array( 'type' => 'integer' ),
						'display_name'           => array( 'type' => 'string' ),
						'roles'                  => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'capabilities'           => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'capabilities_total'     => array( 'type' => 'integer' ),
						'capabilities_truncated' => array( 'type' => 'boolean' ),
						'ability_capabilities'   => array( 'type' => 'object' ),
					),
				),
				'execute_callback'    => array( $this, 'get_current_user' ),
				'permission_callback' => 'is_user_logged_in',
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
	 * Build the current-user identity payload.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_current_user() {
		$user = wp_get_current_user();

		if ( 0 === (int) $user->ID ) {
			return new \WP_Error(
				'no_current_user',
				__( 'This request is not acting as a logged-in WordPress user.', 'power' )
			);
		}

		$roles   = array_values( array_map( 'strval', $user->roles ) );
		$granted = $this->granted_capabilities( $user, $roles );
		$total   = count( $granted );

		return array(
			'user_id'                => (int) $user->ID,
			'display_name'           => (string) $user->display_name,
			'roles'                  => $roles,
			'capabilities'           => array_slice( $granted, 0, self::MAX_CAPABILITIES ),
			'capabilities_total'     => $total,
			'capabilities_truncated' => $total > self::MAX_CAPABILITIES,
			'ability_capabilities'   => $this->ability_capabilities(),
		);
	}

	/**
	 * The capabilities granted to a user, sorted and with role names removed.
	 *
	 * @param \WP_User $user  The user to read.
	 * @param string[] $roles The user's role slugs.
	 * @return string[] Granted capability names.
	 */
	private function granted_capabilities( \WP_User $user, array $roles ): array {
		$granted = array();
		foreach ( $user->allcaps as $capability => $has ) {
			if ( $has && ! in_array( (string) $capability, $roles, true ) ) {
				$granted[] = (string) $capability;
			}
		}

		sort( $granted, SORT_STRING );

		return $granted;
	}

	/**
	 * Whether the current user holds each gating capability.
	 *
	 * @return array<string, bool>
	 */
	private function ability_capabilities(): array {
		$capabilities = array();
		foreach ( self::GATING_CAPABILITIES as $capability ) {
			$capabilities[ $capability ] = current_user_can( $capability );
		}

		return $capabilities;
	}
}
