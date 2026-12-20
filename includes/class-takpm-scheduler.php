<?php
/**
 * Background jobs through Action Scheduler (part of WooCommerce).
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * The recurring scan (every 15 minutes), its follow-up batches, and the daily digest.
 */
final class Takpm_Scheduler {

	const GROUP  = 'takpm';
	const SCAN   = 'takpm_scan_start';
	const BATCH  = 'takpm_scan_batch';
	const DIGEST = 'takpm_digest';

	const INTERVAL_OPTION = 'takpm_scan_interval';

	/**
	 * Seconds between two scans.
	 */
	const DEFAULT_INTERVAL = 900;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::SCAN, array( 'Takpm_Scanner', 'start' ) );
		add_action( self::BATCH, array( 'Takpm_Scanner', 'run_batch' ) );
		add_action( self::DIGEST, array( 'Takpm_Digest', 'send' ) );
		if ( did_action( 'action_scheduler_init' ) ) {
			self::ensure();
		} else {
			add_action( 'action_scheduler_init', array( __CLASS__, 'ensure' ) );
		}
	}

	/**
	 * Seconds between two scans. An add-on may change it (not below one minute).
	 *
	 * @return int
	 */
	public static function interval() {
		/**
		 * Seconds between two scans: 900 (15 minutes) by default.
		 *
		 * @param int $seconds Seconds.
		 */
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'takpm_scan_interval', self::DEFAULT_INTERVAL ) );
	}

	/**
	 * Makes sure the recurring scan exists with the right interval, and the digest matches its setting.
	 */
	public static function ensure() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		$interval = self::interval();
		if ( (int) get_option( self::INTERVAL_OPTION, 0 ) !== $interval && function_exists( 'as_unschedule_all_actions' ) ) {
			// The interval changed (an add-on, or an update): schedule the scan again.
			as_unschedule_all_actions( self::SCAN, array(), self::GROUP );
		}
		if ( ! as_has_scheduled_action( self::SCAN, array(), self::GROUP ) ) {
			as_schedule_recurring_action( Takpm_Clock::now() + MINUTE_IN_SECONDS, $interval, self::SCAN, array(), self::GROUP );
		}
		update_option( self::INTERVAL_OPTION, $interval, false );
		self::sync_digest();
	}

	/**
	 * Schedules the next batch of a run that is not finished (once).
	 *
	 * @param int $when Unix time.
	 */
	public static function schedule_batch( $when ) {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::BATCH, array(), self::GROUP ) ) {
			as_schedule_single_action( max( Takpm_Clock::now(), (int) $when ), self::BATCH, array(), self::GROUP );
		}
	}

	/**
	 * "Scan now": a scan as soon as Action Scheduler can run it.
	 */
	public static function scan_now() {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::SCAN, array( 'manual' ), self::GROUP );
		} elseif ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( Takpm_Clock::now(), self::SCAN, array( 'manual' ), self::GROUP );
		}
	}

	/**
	 * The daily digest exists only while it is switched on and has an address.
	 */
	public static function sync_digest() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		$on = (bool) Takpm_Settings::get( 'digest_enabled' ) && '' !== (string) Takpm_Settings::get( 'digest_email' );
		if ( ! $on ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::DIGEST, array(), self::GROUP );
			}
			return;
		}
		if ( ! as_has_scheduled_action( self::DIGEST, array(), self::GROUP ) ) {
			as_schedule_recurring_action( self::next_morning(), DAY_IN_SECONDS, self::DIGEST, array(), self::GROUP );
		}
	}

	/**
	 * The next 08:00 in the site time zone.
	 *
	 * @return int Unix time.
	 */
	public static function next_morning() {
		$now  = Takpm_Clock::now();
		$when = new DateTimeImmutable( '@' . $now );
		$when = $when->setTimezone( wp_timezone() )->setTime( 8, 0, 0 );
		if ( $when->getTimestamp() <= $now ) {
			$when = $when->modify( '+1 day' );
		}
		return $when->getTimestamp();
	}

	/**
	 * Next scan (Unix time), 0 when none is scheduled.
	 *
	 * @return int
	 */
	public static function next_scan() {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return 0;
		}
		$next = as_next_scheduled_action( self::SCAN, array(), self::GROUP );
		return true === $next ? Takpm_Clock::now() : (int) $next;
	}

	/**
	 * Removes every scheduled action of the plugin.
	 */
	public static function unschedule_all() {
		foreach ( array( self::SCAN, self::BATCH, self::DIGEST ) as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, array(), self::GROUP );
			}
			wp_clear_scheduled_hook( $hook );
		}
		delete_option( self::INTERVAL_OPTION );
	}
}
