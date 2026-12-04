<?php
/**
 * Site Health test for the WordPress salts in wp-config.php.
 *
 * @package WPE\AI\Auth
 */

declare( strict_types = 1 );

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a Site Health test that flags missing or placeholder salt constants.
 *
 * When wp-config.php defines no salts, WordPress keeps working by generating
 * random salts and storing them in the database. Two things break quietly:
 * WP Engine Connect can't encrypt its credentials (the auth lib refuses to
 * derive keys from a DB-stored salt), and a database dump alone carries
 * every salt. Core has no Site Health test for this, so we add one.
 *
 * @since 1.14.0
 */
class SaltHealthCheck {

	/**
	 * Site Health test identifier.
	 */
	const TEST_ID = 'wpe_auth_salts';

	/**
	 * The salt constants wp-config-sample.php defines.
	 *
	 * @var string[]
	 */
	const SALT_CONSTANTS = array(
		'AUTH_KEY',
		'SECURE_AUTH_KEY',
		'LOGGED_IN_KEY',
		'NONCE_KEY',
		'AUTH_SALT',
		'SECURE_AUTH_SALT',
		'LOGGED_IN_SALT',
		'NONCE_SALT',
	);

	/**
	 * Registers the Site Health test.
	 *
	 * @since 1.14.0
	 * @return void
	 */
	public function init_hooks(): void {
		add_filter( 'site_status_tests', array( $this, 'register_test' ) );
	}

	/**
	 * Adds the salts test to the direct Site Health tests.
	 *
	 * @since 1.14.0
	 *
	 * @param mixed $tests Site Health tests, keyed by type.
	 *
	 * @return mixed Tests with the salts test added.
	 */
	public function register_test( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}

		$tests['direct'][ self::TEST_ID ] = array(
			'label' => __( 'WordPress security keys', 'wpe-auth-core' ),
			'test'  => array( $this, 'run_test' ),
		);

		return $tests;
	}

	/**
	 * Lists the salt constants that are missing, blank, or still the placeholder.
	 *
	 * @since 1.14.0
	 *
	 * @return string[] Constant names, in wp-config-sample.php order.
	 */
	public function unusable_constants(): array {
		$unusable = array();

		foreach ( self::SALT_CONSTANTS as $name ) {
			if ( ! Crypto::is_usable_salt( $this->constant_value( $name ) ) ) {
				$unusable[] = $name;
			}
		}

		return $unusable;
	}

	/**
	 * Reads a salt constant's raw value.
	 *
	 * Separate so a test can supply placeholder or blank values without
	 * redefining PHP constants.
	 *
	 * @since 1.14.0
	 *
	 * @param string $name Constant name.
	 *
	 * @return mixed Constant value, or null when undefined.
	 */
	protected function constant_value( string $name ) {
		return defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * Runs the salts test.
	 *
	 * Critical when AUTH_KEY is unusable, because WP Engine Connect can't
	 * work. Recommended when only other salts are missing.
	 *
	 * @since 1.14.0
	 *
	 * @return array<string, mixed> Site Health test result.
	 */
	public function run_test(): array {
		$result = array(
			'label'       => __( 'WordPress security keys are set in wp-config.php', 'wpe-auth-core' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'wpe-auth-core' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Your site defines its own security keys (salts) in wp-config.php. They sign login cookies and let WP Engine Connect encrypt its credentials.', 'wpe-auth-core' ) . '</p>',
			'actions'     => '',
			'test'        => self::TEST_ID,
		);

		$unusable = $this->unusable_constants();

		if ( array() === $unusable ) {
			return $result;
		}

		$auth_key_missing = in_array( 'AUTH_KEY', $unusable, true );

		$result['status'] = $auth_key_missing ? 'critical' : 'recommended';
		$result['label']  = __( 'WordPress security keys are missing from wp-config.php', 'wpe-auth-core' );

		$result['description'] = '<p>' . esc_html(
			sprintf(
				/* translators: %s: comma-separated list of wp-config.php constant names. */
				__( 'These security keys are missing or still set to the sample placeholder: %s. WordPress falls back to keys stored in the database, so anyone with a copy of the database also has the keys.', 'wpe-auth-core' ),
				implode( ', ', $unusable )
			)
		) . '</p>';

		if ( $auth_key_missing ) {
			$result['description'] .= '<p>' . esc_html__( 'WP Engine Connect needs AUTH_KEY to encrypt its credentials, so this site can\'t connect until it is set.', 'wpe-auth-core' ) . '</p>';
		}

		$result['actions'] = sprintf(
			'<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a> %3$s</p>',
			esc_url( 'https://api.wordpress.org/secret-key/1.1/salt/' ),
			esc_html__( 'Generate a fresh set of keys', 'wpe-auth-core' ),
			esc_html__( 'and paste them into wp-config.php, replacing any existing salt lines. Everyone on the site will need to log in again once.', 'wpe-auth-core' )
		);

		return $result;
	}
}
