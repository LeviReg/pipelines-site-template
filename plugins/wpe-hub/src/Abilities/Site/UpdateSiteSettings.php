<?php
/**
 * Change core WordPress site settings for agents.
 *
 * A thin wrapper over core's /wp/v2/settings endpoint. Values core silently
 * ignores are reported as not applied.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power\Abilities\Site;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Power\Abilities\AbilityErrorGuard;
use WPE\AI\Power\Abilities\AbstractAbility;
use WPE\AI\Power\Abilities\Audience;
use WPE\AI\Power\Abilities\Enable;
use WPE\AI\Power\Abilities\UnknownParamGuard;

/**
 * Class UpdateSiteSettings
 */
class UpdateSiteSettings extends AbstractAbility {

	/**
	 * REST names of the settings both site settings abilities handle.
	 *
	 * Static so the list does not depend on when core registers its settings:
	 * on WordPress 7.0 and 7.1 that happens only on rest_api_init.
	 *
	 * @since 0.26.0
	 *
	 * @var string[]
	 */
	const KEYS = array(
		'title',
		'description',
		'timezone',
		'date_format',
		'time_format',
		'start_of_week',
		'language',
		'use_smilies',
		'default_category',
		'default_post_format',
		'posts_per_page',
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'page_for_privacy_policy',
		'default_ping_status',
		'default_comment_status',
	);

	/**
	 * Core error codes that mean the request was rejected before anything was saved.
	 *
	 * @var string[]
	 */
	const UNSAVED_ERROR_CODES = array( 'rest_invalid_param', 'rest_missing_callback_param', UnknownParamGuard::ERROR_CODE, 'rest_forbidden' );

	/**
	 * {@inheritDoc}
	 */
	public function is_enabled(): bool {
		return Enable::site_settings();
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
	 * Register update-site-settings.
	 *
	 * @since 0.26.0
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_power_ability(
			'update-site-settings',
			array(
				'label'               => __( 'Update site settings', 'power' ),
				'description'         => __( 'Change core WordPress site settings: site title, tagline (the "description" key), timezone, date and time format, week start, language, emoticon conversion (use_smilies), default category and post format, posts per page, the homepage and posts page, privacy policy page, and the default comment and ping status. Send only the settings to change, each under its own name. A refused request saves nothing; otherwise read each result. To show a static homepage set show_on_front to "page" and page_on_front to a published page ID from list-pages; page_for_posts is the page that lists posts, and 0 clears either. The WordPress Address (url), admin email, permalinks, search engine visibility, logo, icon and plugin settings cannot be changed here. WordPress silently ignores some bad values, such as an unknown timezone or an uninstalled language, so read each result: status is changed, unchanged or not_applied, with the previous and current value. Titles and taglines come back HTML-escaped.', 'power' ),
				'category'            => $this->category(),
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => $this->input_properties(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'changed_count'     => array( 'type' => 'integer' ),
						'unchanged_count'   => array( 'type' => 'integer' ),
						'not_applied_count' => array( 'type' => 'integer' ),
						'results'           => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'setting'   => array( 'type' => 'string' ),
									'status'    => array(
										'type' => 'string',
										'enum' => array( 'changed', 'unchanged', 'not_applied' ),
									),
									'requested' => array( 'type' => array( 'string', 'integer', 'boolean', 'null' ) ),
									'previous'  => array( 'type' => array( 'string', 'integer', 'boolean', 'null' ) ),
									'current'   => array( 'type' => array( 'string', 'integer', 'boolean', 'null' ) ),
								),
							),
						),
						'message'           => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'update_settings' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Validate and save the requested settings.
	 *
	 * @since 0.26.0
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function update_settings( $input ) {
		$settings = (array) $input;

		$refusal = SiteSettingsChecks::refuse_unsupported( $settings );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$before = SiteSettingsChecks::settings_from(
			$this->execute_rest_request( 'GET', '/wp/v2/settings' ),
			__( 'The current site settings could not be read. Nothing was saved.', 'power' )
		);
		if ( is_wp_error( $before ) ) {
			return $before;
		}

		$refusal = SiteSettingsChecks::refuse_unavailable( $settings, $before )
			?? SiteSettingsChecks::refuse_bad_pages( $settings, $before )
			?? SiteSettingsChecks::refuse_bad_privacy_page( $settings, $before )
			?? SiteSettingsChecks::refuse_bad_category( $settings, $before );
		if ( null !== $refusal ) {
			return $refusal;
		}

		return $this->save( $settings, $before );
	}

	/**
	 * Save the settings in one request and report what happened to each.
	 *
	 * @param array<string, mixed> $settings Validated settings.
	 * @param array<string, mixed> $before   Settings the site reported before the write.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function save( array $settings, array $before ) {
		$payload = $settings;
		if ( isset( $payload['language'] ) && 'en_US' === $payload['language'] ) {
			$payload['language'] = '';
		}

		try {
			/**
			 * A rest_pre_dispatch filter can return any data, so it is not always an array.
			 *
			 * @var mixed $after
			 */
			$after = $this->execute_rest_request( 'POST', '/wp/v2/settings', $payload );
		} catch ( \Throwable $throwable ) {
			// The guard logs the throw; its "did not run" text is wrong here because
			// earlier keys may already be saved.
			$logged = AbilityErrorGuard::wrap(
				'wp-engine-ai/update-site-settings',
				static function () use ( $throwable ) {
					throw $throwable;
				}
			)();

			return $this->after_failed_write(
				new \WP_Error(
					is_wp_error( $logged ) ? $logged->get_error_code() : 'execution_failed',
					__( 'WordPress hit an error while saving the settings. The full error is in the site error log.', 'power' ),
					array( 'status' => 500 )
				)
			);
		}
		if ( is_wp_error( $after ) ) {
			return $this->after_failed_write( $after );
		}
		if ( ! is_array( $after ) ) {
			return new \WP_Error(
				'settings_unreadable',
				__( 'The settings were saved, but WordPress did not return them, so the result cannot be checked. Read them to confirm.', 'power' ),
				array( 'status' => 500 )
			);
		}

		$results = array();
		$counts  = array(
			'changed'     => 0,
			'unchanged'   => 0,
			'not_applied' => 0,
		);
		foreach ( $settings as $key => $requested ) {
			$key       = (string) $key;
			$requested = SiteSettingsChecks::normalise( $key, $requested );
			$previous  = SiteSettingsChecks::normalise( $key, $before[ $key ] ?? null );
			$current   = SiteSettingsChecks::normalise( $key, $after[ $key ] ?? null );
			$status    = $this->classify( $previous, $requested, $current );

			++$counts[ $status ];
			$results[] = array(
				'setting'   => $key,
				'status'    => $status,
				'requested' => $requested,
				'previous'  => $previous,
				'current'   => $current,
			);
		}

		return array(
			'changed_count'     => $counts['changed'],
			'unchanged_count'   => $counts['unchanged'],
			'not_applied_count' => $counts['not_applied'],
			'results'           => $results,
			'message'           => $this->summary( $counts, $results ),
		);
	}

	/**
	 * Warn on a failed write that may have come after some keys were saved.
	 *
	 * @param \WP_Error $error The write error.
	 * @return \WP_Error
	 */
	private function after_failed_write( \WP_Error $error ): \WP_Error {
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		if ( $status < 500 && in_array( $error->get_error_code(), self::UNSAVED_ERROR_CODES, true ) ) {
			return $error;
		}

		return new \WP_Error(
			$error->get_error_code(),
			sprintf(
				/* translators: %s: error message from WordPress */
				__( '%s Some settings in this request may have been saved; read them again before retrying.', 'power' ),
				$error->get_error_message()
			),
			$data
		);
	}

	/**
	 * Compare what was asked with what was stored before and after.
	 *
	 * @param mixed $previous  Value before the write.
	 * @param mixed $requested Value asked for.
	 * @param mixed $current   Value after the write.
	 * @return string One of changed, unchanged or not_applied.
	 */
	private function classify( $previous, $requested, $current ): string {
		if ( $this->same_setting( $previous, $requested ) ) {
			return 'unchanged';
		}

		return $this->same_setting( $current, $previous ) ? 'not_applied' : 'changed';
	}

	/**
	 * Whether two setting values match once HTML escaping and digit strings are undone.
	 *
	 * @param mixed $left  One value.
	 * @param mixed $right The other value.
	 * @return bool
	 */
	private function same_setting( $left, $right ): bool {
		if ( is_int( $left ) || is_int( $right ) ) {
			return (int) $left === (int) $right;
		}

		return html_entity_decode( (string) $left, ENT_QUOTES ) === html_entity_decode( (string) $right, ENT_QUOTES );
	}

	/**
	 * One-sentence summary of a save for the agent.
	 *
	 * @param array<string, int>               $counts  Results per status.
	 * @param array<int, array<string, mixed>> $results Per-setting results.
	 * @return string
	 */
	private function summary( array $counts, array $results ): string {
		$message = sprintf(
			/* translators: 1: changed count, 2: unchanged count */
			__( '%1$d changed, %2$d already had that value.', 'power' ),
			$counts['changed'],
			$counts['unchanged']
		);

		if ( 0 === $counts['not_applied'] ) {
			return $message;
		}

		$names = array();
		foreach ( $results as $row ) {
			if ( 'not_applied' === $row['status'] ) {
				$names[] = $row['setting'];
			}
		}

		return sprintf(
			/* translators: 1: changed count, 2: unchanged count, 3: comma-separated setting names */
			__( '%1$d changed, %2$d already had that value. WordPress kept the old value for %3$s. Retrying the same value will not help; use a different value or change it in wp-admin.', 'power' ),
			$counts['changed'],
			$counts['unchanged'],
			implode( ', ', $names )
		);
	}

	/**
	 * Typed input properties, keyed by REST name in KEYS order.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function input_properties(): array {
		return array(
			'title'                   => array(
				'type'        => 'string',
				'description' => __( 'Site title.', 'power' ),
			),
			'description'             => array(
				'type'        => 'string',
				'description' => __( 'Site tagline.', 'power' ),
			),
			'timezone'                => array(
				'type'        => 'string',
				'minLength'   => 1,
				'description' => __( 'Timezone as an IANA name such as Europe/Warsaw, or UTC. UTC offsets such as UTC+2 are not supported. Etc/GMT names are valid, but their sign is inverted: Etc/GMT+2 is UTC-2.', 'power' ),
			),
			'date_format'             => array(
				'type'        => 'string',
				'minLength'   => 1,
				'description' => __( 'PHP date format, for example "F j, Y".', 'power' ),
			),
			'time_format'             => array(
				'type'        => 'string',
				'minLength'   => 1,
				'description' => __( 'PHP time format, for example "g:i a".', 'power' ),
			),
			'start_of_week'           => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'maximum'     => 6,
				'description' => __( 'First day of the week: 0 is Sunday, 1 is Monday, up to 6 for Saturday.', 'power' ),
			),
			'language'                => array(
				'type'        => 'string',
				'description' => __( 'Site language locale such as de_DE. English (United States) is en_US. A language that is not installed is not applied.', 'power' ),
			),
			'use_smilies'             => array(
				'type'        => 'boolean',
				'description' => __( 'Convert emoticons such as :) to images.', 'power' ),
			),
			'default_category'        => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'ID of an existing category that new posts get when none is chosen.', 'power' ),
			),
			'default_post_format'     => array(
				'type'        => 'string',
				// Core lists "standard" too, but stores the standard format as "0".
				'enum'        => array_merge( array( '0' ), array_values( array_diff( get_post_format_slugs(), array( 'standard' ) ) ) ),
				'description' => __( 'Default post format. "0" is the standard format.', 'power' ),
			),
			'posts_per_page'          => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'Blog pages show at most this many posts.', 'power' ),
			),
			'show_on_front'           => array(
				'type'        => 'string',
				'enum'        => array( 'posts', 'page' ),
				'description' => __( '"posts" shows the latest posts on the homepage; "page" shows the static page in page_on_front.', 'power' ),
			),
			'page_on_front'           => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => __( 'ID of the published page used as the static homepage. 0 clears it. Page IDs come from list-pages.', 'power' ),
			),
			'page_for_posts'          => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => __( 'ID of the published page that lists posts. 0 clears it. Page IDs come from list-pages.', 'power' ),
			),
			'page_for_privacy_policy' => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => __( 'ID of the published or draft page used as the privacy policy page. 0 clears it. Available on WordPress 7.2 and later. Changing it needs a user who manages privacy settings (a network administrator on multisite); otherwise the whole request is refused.', 'power' ),
			),
			'default_ping_status'     => array(
				'type'        => 'string',
				'enum'        => array( 'open', 'closed' ),
				'description' => __( 'Whether new posts accept pingbacks and trackbacks by default.', 'power' ),
			),
			'default_comment_status'  => array(
				'type'        => 'string',
				'enum'        => array( 'open', 'closed' ),
				'description' => __( 'Whether new posts accept comments by default.', 'power' ),
			),
		);
	}
}
