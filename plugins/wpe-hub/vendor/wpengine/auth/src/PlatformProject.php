<?php
/**
 * Chooses the project a platform import binds the site to.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Project decisions for Platform::import().
 *
 * @since 1.16.0
 */
class PlatformProject {

	/**
	 * Gateway error code for a project that is not in the token's account.
	 *
	 * @var string
	 */
	const INVALID_PROJECT_ERROR = 'invalid_project';

	/**
	 * The project to send when registering.
	 *
	 * The same client re-registering sends none, so the gateway keeps the
	 * site's binding (which an admin may have changed in Console). A new client
	 * sends the stored project explicitly: the gateway only carries a binding
	 * over to a new client for the same site in the same account, so relying on
	 * that would leave a copied or cross-account site unbound. A site with no
	 * stored project gets the account's default.
	 *
	 * @param string $token       Access token for the platform client.
	 * @param bool   $same_client Whether the stored registration is this client.
	 *
	 * @return array{id: string, name: string}|WP_Error
	 */
	public static function for_import( string $token, bool $same_client ) {
		$stored = array(
			'id'   => (string) get_option( 'wpe_auth_project_id', '' ),
			'name' => (string) get_option( 'wpe_auth_project_name', '' ),
		);

		if ( '' === $stored['id'] ) {
			return self::default_project( $token );
		}

		return $same_client
			? array(
				'id'   => '',
				'name' => '',
			)
			: $stored;
	}

	/**
	 * Whether a registration failed because the gateway rejected the project.
	 *
	 * @param WP_Error $error Registration failure.
	 *
	 * @return bool
	 */
	public static function is_rejected( WP_Error $error ): bool {
		$data = $error->get_error_data();

		return is_array( $data )
			&& 400 === ( $data['status_code'] ?? null )
			&& self::INVALID_PROJECT_ERROR === ( $data['error'] ?? null );
	}

	/**
	 * The account's default project, created when the account has none, as
	 * the interactive connect does.
	 *
	 * @param string $token Access token for the platform client.
	 *
	 * @return array{id: string, name: string}|WP_Error
	 */
	public static function default_project( string $token ) {
		$client  = Core::instance()->client();
		$gateway = Core::gateway_url();
		$listed  = $client->list_projects( $gateway, $token );

		if ( is_wp_error( $listed ) ) {
			return $listed;
		}

		$project = ProjectPicker::default_project( self::rows( $listed ) );

		if ( null === $project ) {
			$created = $client->create_project( $gateway, $token, ProjectPicker::DEFAULT_PROJECT_NAME );

			if ( is_wp_error( $created ) ) {
				// A duplicate-name 400 means a concurrent request created it first.
				$listed  = $client->list_projects( $gateway, $token );
				$project = is_wp_error( $listed ) ? null : ProjectPicker::default_project( self::rows( $listed ) );

				if ( null === $project ) {
					return $created;
				}
			} else {
				$project = $created;
			}
		}

		$id = isset( $project['id'] ) && is_string( $project['id'] ) ? $project['id'] : '';

		if ( '' === $id ) {
			return new WP_Error( 'wpe_auth_platform_project_missing_id', __( 'The default project has no ID.', 'wpe-auth-core' ) );
		}

		return array(
			'id'   => $id,
			'name' => isset( $project['name'] ) ? (string) $project['name'] : '',
		);
	}

	/**
	 * Project rows from a list_projects() response.
	 *
	 * @param mixed $listed Decoded list_projects() response.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( $listed ): array {
		return is_array( $listed ) && isset( $listed['projects'] ) && is_array( $listed['projects'] ) ? $listed['projects'] : array();
	}
}
