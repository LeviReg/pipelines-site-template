<?php
/**
 * Automatic whole-site reindex after an extractor signature change.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules a whole-site sync when the indexed documents were built with an
 * older {@see ElementSchema::signature()}: a new extractor version, or a site
 * filter that changed which elements are indexed.
 *
 * The start is jittered across {@see ExtractorReindexCron::MAX_DELAY} so a
 * plugin release does not reindex every site at the same moment. Unchanged
 * content is a metadata-only write at the gateway, so most of a reindex costs
 * no embedding.
 *
 * Only extractor changes are handled here. A site URL change also needs its
 * collection metadata refreshed, which stays with the explicit repair in
 * {@see HealthService}.
 *
 * @since 0.4.0
 */
class ExtractorReindexCron {

	/**
	 * Scheduled event hook.
	 *
	 * @var string
	 */
	const HOOK = 'wpe_kb_sync_extractor_reindex';

	/**
	 * Autoloaded option recording the automatic reindex for one extractor
	 * signature: `version` (the signature), `attempts`, and `settled`. Autoloaded because
	 * {@see ExtractorReindexCron::maybe_schedule()} reads it on every request,
	 * and a settled record ends the check there.
	 *
	 * @var string
	 */
	const OPTION = 'wpe_kb_sync_extractor_reindex';

	/**
	 * Upper bound of the random start delay for the first attempt, in
	 * seconds. Each later attempt doubles it, so a gateway incident during a
	 * release cannot use up every attempt within a few hours.
	 *
	 * @var int
	 */
	const MAX_DELAY = 4 * HOUR_IN_SECONDS;

	/**
	 * Lock name for the claim one run takes before it counts an attempt and
	 * starts the sync, so two runs firing together cannot both start one.
	 *
	 * @since 0.5.0
	 *
	 * @var string
	 */
	const CLAIM = 'wpe_kb_sync_extractor_reindex_claim';

	/**
	 * Seconds after which a claim left by a run that died is taken over.
	 *
	 * @since 0.5.0
	 *
	 * @var int
	 */
	const CLAIM_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Seconds to wait before trying again when another sync is in progress.
	 *
	 * @var int
	 */
	const BUSY_DELAY = 15 * MINUTE_IN_SECONDS;

	/**
	 * Automatic reindexes started per extractor signature. A whole-site sync
	 * that keeps finishing without a clean marker (batches given up while the
	 * gateway was unreachable, or more failed posts than can be recorded) does
	 * not reindex the site again and again; the admin still offers the manual
	 * reindex. Posts the gateway rejects do not block the marker.
	 *
	 * @var int
	 */
	const MAX_ATTEMPTS = 3;

	/**
	 * Register scheduling and execution hooks.
	 *
	 * The check runs on `wp_loaded`, after every `init` callback, because the
	 * signature reads the element schema that sites filter on `init`.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_loaded', array( $this, 'maybe_schedule' ) );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Schedule a jittered reindex when the documents are outdated.
	 *
	 * An administrator in wp-admin is waiting for the result, so for them the
	 * first attempt starts now, and a first attempt already queued for later
	 * is moved to now. Other requests keep the random delay that spreads a
	 * release's reindexes out.
	 *
	 * @return void
	 */
	public function maybe_schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( false !== $next ) {
			if ( $this->admin_is_waiting() ) {
				$this->start_queued_first_attempt_now( (int) $next );
			}
			return;
		}

		// Inactive first: most sites never index, and the record and the
		// signature are not needed to know that.
		if ( ! $this->is_active() ) {
			return;
		}

		$record = $this->record();

		if ( $record['settled'] ) {
			return;
		}

		// Not due covers a site URL changed since the last whole-site sync:
		// that signature is settled here and never reindexed automatically,
		// because the explicit repair (POST /health) rebinds the collection,
		// refreshes its metadata and runs the reindex itself.
		if ( ! $this->is_due() || $record['attempts'] >= self::MAX_ATTEMPTS ) {
			$this->save_record( $record['attempts'], true );
			return;
		}

		// The running sync settles the signature when it finishes cleanly.
		if ( Plugin::instance()->sync_state()->current_whole_site_sync_running() ) {
			return;
		}

		// Only the first attempt skips the delay: retries keep their backoff
		// so an incident cannot use up every attempt within minutes.
		$now   = 0 === $record['attempts'] && $this->admin_is_waiting();
		$delay = $now ? 0 : wp_rand( 1, self::MAX_DELAY << $record['attempts'] );

		Debug::log(
			'extractor_reindex.schedule',
			array(
				'attempts' => $record['attempts'],
				'now'      => $now,
			)
		);
		wp_schedule_single_event( time() + $delay, self::HOOK );
	}

	/**
	 * Move a first attempt queued for later to now, unless a sync is already
	 * in progress (the event then waits for it anyway).
	 *
	 * @param int $next Timestamp of the queued event.
	 *
	 * @return void
	 */
	private function start_queued_first_attempt_now( int $next ): void {
		if ( $next <= time() || ! $this->is_active() ) {
			return;
		}

		$record = $this->record();
		if ( $record['settled'] || 0 !== $record['attempts'] ) {
			return;
		}

		if ( Status::STATE_IN_PROGRESS === Plugin::instance()->sync_state()->get()['status'] ) {
			return;
		}

		Debug::log( 'extractor_reindex.start_now' );
		wp_unschedule_event( $next, self::HOOK );
		wp_schedule_single_event( time(), self::HOOK );
	}

	/**
	 * Whether an administrator is loading a wp-admin page, rather than a
	 * visitor, an API client, or WP-Cron.
	 *
	 * @return bool
	 */
	private function admin_is_waiting(): bool {
		return is_admin() && ! wp_doing_cron() && current_user_can( 'manage_options' );
	}

	/**
	 * Start the whole-site sync, unless another sync is running.
	 *
	 * @return void
	 */
	public function run(): void {
		if ( ! $this->is_active() || ! $this->is_due() ) {
			return;
		}

		// Core's upgrader lock is an atomic insert into the options table, so
		// of two runs firing together only one counts an attempt and starts
		// the sync; the other finds that sync running once it gets the claim.
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		if ( ! \WP_Upgrader::create_lock( self::CLAIM, self::CLAIM_TTL ) ) {
			Debug::log( 'extractor_reindex.claimed' );
			return;
		}

		try {
			// What this request read before the claim can be stale: another
			// run may have counted an attempt and started the sync since.
			$this->forget_cached_state();
			if ( $this->is_due() ) {
				$this->start();
			}
		} finally {
			\WP_Upgrader::release_lock( self::CLAIM );
		}
	}

	/**
	 * Drop this request's cached copies of the sync state and the attempt
	 * record, so the next read sees what other requests wrote. The record is
	 * autoloaded, so it lives in `alloptions`, or in `notoptions` when it did
	 * not exist yet; the sync state is cached under its own key.
	 *
	 * @return void
	 */
	private function forget_cached_state(): void {
		foreach ( array( SyncState::OPTION, self::OPTION, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
	}

	/**
	 * Count the attempt and start the whole-site sync, unless another sync is
	 * running or the signature is settled. Runs under the claim.
	 *
	 * @return void
	 */
	private function start(): void {
		$state = Plugin::instance()->sync_state();

		if ( $state->current_whole_site_sync_running() ) {
			return;
		}

		// Never replace a sync in progress, such as posts being added after a
		// settings change. Wait for it to finish instead.
		if ( Status::STATE_IN_PROGRESS === $state->get()['status'] ) {
			Debug::log( 'extractor_reindex.busy' );
			wp_schedule_single_event( time() + self::BUSY_DELAY, self::HOOK );
			return;
		}

		// Two requests can each queue an event, so the cap is enforced here
		// as well as when scheduling.
		$record = $this->record();
		if ( $record['settled'] ) {
			return;
		}
		if ( $record['attempts'] >= self::MAX_ATTEMPTS ) {
			$this->save_record( $record['attempts'], true );
			return;
		}

		$attempts = $record['attempts'] + 1;
		$this->save_record( $attempts, false );

		Debug::log( 'extractor_reindex.start', array( 'attempts' => $attempts ) );
		do_action( 'wpe/ai/knowledgebase/trigger_index', true );
	}

	/**
	 * Whether a collection is bound, indexing is enabled, and the site is
	 * connected. The binding is checked first: {@see CollectionReconcileCron}
	 * already reads it on every request, so it costs no extra query.
	 *
	 * @return bool
	 */
	private function is_active(): bool {
		$plugin = Plugin::instance();

		return '' !== $plugin->collections()->collection_id()
			&& $plugin->is_enabled()
			&& function_exists( 'wpe_auth_is_connected' ) && wpe_auth_is_connected();
	}

	/**
	 * Whether the documents are outdated and the site URL still matches the
	 * last whole-site sync.
	 *
	 * @return bool
	 */
	private function is_due(): bool {
		$plugin    = Plugin::instance();
		$state     = $plugin->sync_state();
		$last_hash = $state->last_full_sync_site_hash();

		return $state->extractor_reindex_needed()
			&& ( '' === $last_hash || hash_equals( $last_hash, $plugin->collections()->current_site_hash() ) );
	}

	/**
	 * Read the record for the current extractor signature.
	 *
	 * @return array{attempts: int, settled: bool} Record, empty for an earlier signature.
	 */
	private function record(): array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) || ( $stored['version'] ?? '' ) !== ElementSchema::signature() ) {
			return array(
				'attempts' => 0,
				'settled'  => false,
			);
		}

		return array(
			'attempts' => (int) ( $stored['attempts'] ?? 0 ),
			'settled'  => ! empty( $stored['settled'] ),
		);
	}

	/**
	 * Persist the record for the current extractor signature.
	 *
	 * @param int  $attempts Automatic reindexes started.
	 * @param bool $settled  Whether no further check is needed for this signature.
	 *
	 * @return void
	 */
	private function save_record( int $attempts, bool $settled ): void {
		update_option(
			self::OPTION,
			array(
				'version'  => ElementSchema::signature(),
				'attempts' => $attempts,
				'settled'  => $settled,
			),
			true
		);
	}
}
