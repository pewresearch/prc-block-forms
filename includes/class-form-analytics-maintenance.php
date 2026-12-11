<?php
/**
 * Daily upkeep for form funnel analytics.
 *
 * @package PRC\Platform\Block_Forms
 */

namespace PRC\Platform\Block_Forms;

/**
 * Schedules one recurring Action Scheduler job that deletes counters older
 * than the retention window and copies each form's 30-day completion rate to
 * post meta, so the All Forms list reads a meta value instead of running a
 * report per row.
 *
 * @package PRC\Platform\Block_Forms
 */
class Form_Analytics_Maintenance {
	/**
	 * Action Scheduler hook fired by the recurring job.
	 */
	const HOOK = 'prc_form_analytics_maintenance';

	/**
	 * Action Scheduler group.
	 */
	const ACTION_GROUP = 'prc-block-forms';

	/**
	 * Transient that remembers this site has its Action Scheduler tables.
	 */
	const TABLES_READY_TRANSIENT = 'prc_form_analytics_as_tables';

	/**
	 * Post meta holding a form's completion rate over the last 30 days.
	 */
	const META_COMPLETION_RATE = '_prc_form_completion_rate_30d';

	/**
	 * Days the list column and its meta cover.
	 */
	const RATE_WINDOW_DAYS = 30;

	/**
	 * Months of counters kept.
	 */
	const DEFAULT_RETENTION_MONTHS = 13;

	/**
	 * Local (site timezone) hour of day the job runs at.
	 */
	const RUN_HOUR = 5;

	/**
	 * Constructor.
	 *
	 * @param \PRC\Platform\Block_Forms\Loader $loader The loader.
	 */
	public function __construct( $loader ) {
		$loader->add_action( 'init', $this, 'maybe_schedule' );
		$loader->add_action( self::HOOK, $this, 'run' );
		$loader->add_action( 'before_delete_post', $this, 'delete_form_counters', 10, 2 );
	}

	/**
	 * Drop a form's counters when the form is deleted for good.
	 *
	 * @hook before_delete_post
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public function delete_form_counters( $post_id, $post = null ) {
		if ( ! $post instanceof \WP_Post || Forms::POST_TYPE !== $post->post_type ) {
			return;
		}

		( new Form_Analytics_Repository() )->delete_form( $post_id );
	}

	/**
	 * Schedule the recurring job when it is missing.
	 *
	 * Runs on each site's `init`, so on multisite every site gets its own job
	 * for its own table.
	 *
	 * @hook init
	 */
	public function maybe_schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		// Public page loads never need to schedule, and the daily job only has to exist once an editor or cron has run.
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}

		if ( ! $this->has_action_scheduler_tables() || as_has_scheduled_action( self::HOOK, array(), self::ACTION_GROUP ) ) {
			return;
		}

		// Two parallel requests can both see no action, so Action Scheduler must refuse the second one.
		as_schedule_recurring_action(
			self::get_first_run_timestamp(),
			DAY_IN_SECONDS,
			self::HOOK,
			array(),
			self::ACTION_GROUP,
			true
		);
	}

	/**
	 * Whether this site has its Action Scheduler tables.
	 *
	 * A subsite can lack them. Querying then raises a database error on every
	 * request, so the job is skipped there. A positive answer is cached for an hour.
	 *
	 * @return bool
	 */
	private function has_action_scheduler_tables() {
		global $wpdb;

		if ( get_transient( self::TABLES_READY_TRANSIENT ) ) {
			return true;
		}

		$tables = array( $wpdb->actionscheduler_actions ?? '', $wpdb->actionscheduler_groups ?? '' );
		foreach ( $tables as $table ) {
			if ( '' === $table || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				return false;
			}
		}

		set_transient( self::TABLES_READY_TRANSIENT, 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Purge old counters and refresh the completion-rate meta.
	 *
	 * @hook prc_form_analytics_maintenance
	 */
	public function run() {
		$repository = new Form_Analytics_Repository();

		/**
		 * Filter the months of form funnel counters to keep.
		 *
		 * @param int $months Default 13.
		 */
		$months = max( 1, (int) apply_filters( 'prc_form_analytics_retention_months', self::DEFAULT_RETENTION_MONTHS ) );
		$repository->purge_before( gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -' . $months . ' months' ) ) );

		$this->sync_completion_rates( $repository->get_completion_rates( self::RATE_WINDOW_DAYS ) );
	}

	/**
	 * Write each form's completion rate to post meta, and clear the meta on
	 * forms that no longer have a rate.
	 *
	 * @param array<int, float> $rates Form post ID => completion rate.
	 */
	public function sync_completion_rates( array $rates ) {
		$page = 1;
		do {
			$form_ids = get_posts(
				array(
					'post_type'              => Forms::POST_TYPE,
					'post_status'            => 'any',
					'posts_per_page'         => 100,
					'paged'                  => $page,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			foreach ( $form_ids as $form_id ) {
				if ( isset( $rates[ $form_id ] ) ) {
					update_post_meta( $form_id, self::META_COMPLETION_RATE, $rates[ $form_id ] );
				} else {
					delete_post_meta( $form_id, self::META_COMPLETION_RATE );
				}
			}

			$is_full_page = 100 === count( $form_ids );
			++$page;
		} while ( $is_full_page );
	}

	/**
	 * The next occurrence of the run hour in the site timezone, as a Unix timestamp.
	 *
	 * @return int
	 */
	private static function get_first_run_timestamp() {
		$now       = new \DateTimeImmutable( 'now', wp_timezone() );
		$first_run = $now->setTime( self::RUN_HOUR, 0, 0 );

		if ( $first_run <= $now ) {
			$first_run = $first_run->modify( '+1 day' );
		}

		return $first_run->getTimestamp();
	}
}
