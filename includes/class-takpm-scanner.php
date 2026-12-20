<?php
/**
 * The scan.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Looks at the orders of the last days, 200 at a time, and keeps the findings table in line with them.
 *
 * A run is resumable: its position (phase, offset, cursor) is saved after every batch, so a batch that dies, or a
 * run that needs several batches, simply continues. Phases: "recent" (orders created in the scan window, oldest id
 * first), "unseen" (orders outside the window that still have an active finding, so that they can resolve), and
 * "silence" (the per-gateway check, once at the end).
 *
 * The scan only reads orders. It writes the findings table and its own state option, nothing else.
 */
final class Takpm_Scanner {

	const STATE_OPTION = 'takpm_scan';

	/**
	 * Orders per batch (the most; the filter can only lower it).
	 */
	const BATCH = 200;

	/**
	 * A running scan that did not move for this long (seconds) is considered dead and starts again.
	 */
	const STALE = 1800;

	/**
	 * A batch holds its lock this long (seconds), so that two workers never run the same batch.
	 */
	const LOCK = 300;

	/**
	 * Order source override for tests.
	 *
	 * @var object|null
	 */
	public static $source = null;

	/**
	 * Where orders come from.
	 *
	 * @return Takpm_Orders
	 */
	public static function source() {
		return null === self::$source ? new Takpm_Orders() : self::$source;
	}

	/**
	 * State of the scan, with defaults.
	 *
	 * @return array
	 */
	public static function state() {
		$saved = get_option( self::STATE_OPTION, array() );
		return array_merge(
			array(
				'status'   => 'idle',
				'phase'    => 'recent',
				'since'    => 0,
				'offset'   => 0,
				'cursor'   => 0,
				'started'  => 0,
				'updated'  => 0,
				'lock'     => 0,
				'scanned'  => 0,
				'created'  => 0,
				'reopened' => 0,
				'resolved' => 0,
				'gateways' => array(),
				'last'     => array(),
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * Saves the state.
	 *
	 * @param array $state State.
	 */
	private static function save( array $state ) {
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * The recurring action: begins a scan, unless one is under way (then it only makes sure that its next batch is
	 * scheduled). The first batch runs right here.
	 */
	public static function start() {
		$state = self::state();
		$now   = Takpm_Clock::now();
		if ( 'running' === $state['status'] && $now - (int) $state['updated'] < self::STALE ) {
			Takpm_Scheduler::schedule_batch( $now );
			return;
		}
		$settings = Takpm_Settings::all();
		$state    = array_merge(
			$state,
			array(
				'status'   => 'running',
				'phase'    => 'recent',
				'since'    => $now - $settings['lookback_days'] * DAY_IN_SECONDS,
				'offset'   => 0,
				'cursor'   => 0,
				'started'  => $now,
				'updated'  => $now,
				'lock'     => 0,
				'scanned'  => 0,
				'created'  => 0,
				'reopened' => 0,
				'resolved' => 0,
				'gateways' => array(),
			)
		);
		self::save( $state );
		Takpm_Store::wake_snoozed();
		self::run_batch();
	}

	/**
	 * One batch: at most 200 orders. Schedules the next one, or finishes the run.
	 *
	 * @return int Orders looked at.
	 */
	public static function run_batch() {
		$state = self::state();
		$now   = Takpm_Clock::now();
		if ( 'running' !== $state['status'] || (int) $state['lock'] > $now ) {
			return 0;
		}
		$state['lock'] = $now + self::LOCK;
		self::save( $state );

		$source   = self::source();
		$settings = Takpm_Settings::all();
		$ctx      = array(
			'now'      => $now,
			'delay'    => $settings['delay_minutes'],
			'warn'     => $settings['warn_minutes'],
			'hold'     => $source->hold_minutes(),
			'source'   => $source,
			'disabled' => $settings['disabled_checks'],
		);
		$batch    = max( 1, min( self::BATCH, (int) apply_filters( 'takpm_scan_batch_size', self::BATCH ) ) );
		$budget   = $batch;

		if ( 'recent' === $state['phase'] ) {
			$want            = $budget;
			$ids             = $source->recent_ids( (int) $state['since'], (int) $state['offset'], $want );
			$state['offset'] = (int) $state['offset'] + count( $ids );
			self::process( $ids, $ctx, $state );
			$budget -= count( $ids );
			if ( count( $ids ) < $want ) {
				$state['phase'] = 'unseen';
			}
		}
		if ( 'unseen' === $state['phase'] && $budget > 0 ) {
			$want = $budget;
			$ids  = Takpm_Store::unseen_order_ids( (int) $state['started'], (int) $state['cursor'], $want );
			if ( $ids ) {
				$state['cursor'] = max( $ids );
			}
			self::process( $ids, $ctx, $state );
			$budget -= count( $ids );
			if ( count( $ids ) < $want ) {
				$state['phase'] = 'silence';
			}
		}
		$looked = $batch - $budget;

		$state['updated'] = $now;
		$state['lock']    = 0;
		if ( 'silence' === $state['phase'] && $budget > 0 ) {
			self::silence( $ctx, $state );
			self::finish( $state );
			return $looked;
		}
		self::save( $state );
		Takpm_Scheduler::schedule_batch( $now );
		return $looked;
	}

	/**
	 * Checks orders and updates their findings.
	 *
	 * @param int[]|array $ids   Order ids.
	 * @param array       $ctx   Context.
	 * @param array       $state State (updated in place).
	 */
	private static function process( $ids, array $ctx, array &$state ) {
		$source       = $ctx['source'];
		$silence_from = $ctx['now'] - (int) Takpm_Settings::get( 'silence_hours' ) * HOUR_IN_SECONDS;
		foreach ( $ids as $id ) {
			$snap  = $source->snapshot( (int) $id );
			$found = array();
			if ( null !== $snap ) {
				$found = Takpm_Checks::evaluate( $snap, $ctx );
				if ( '' !== $snap['gateway'] && $snap['created'] >= $silence_from ) {
					$state['gateways'][ $snap['gateway'] ] = 1;
				}
			}
			$stats = Takpm_Store::reconcile_order( (int) $id, $found );
			++$state['scanned'];
			$state['created']  += $stats['created'];
			$state['reopened'] += $stats['reopened'];
			$state['resolved'] += $stats['resolved'];
		}
	}

	/**
	 * Check 5, once per run: every gateway that got orders in the window.
	 *
	 * @param array $ctx   Context.
	 * @param array $state State (updated in place).
	 */
	private static function silence( array $ctx, array &$state ) {
		$found = array();
		if ( Takpm_Settings::check_enabled( Takpm_Checks::WEBHOOK_SILENCE ) ) {
			$hours    = (int) Takpm_Settings::get( 'silence_hours' );
			$baseline = max( 1, (int) apply_filters( 'takpm_silence_baseline_days', 7 ) );
			$gateways = array_unique( array_merge( array_keys( $state['gateways'] ), $ctx['source']->gateway_ids() ) );
			foreach ( $gateways as $gateway ) {
				$stats   = $ctx['source']->gateway_stats( (string) $gateway, $ctx['now'], $hours, $baseline );
				$finding = Takpm_Checks::webhook_silence( $stats );
				$n       = $finding ? Takpm_Checks::normalize( $finding, Takpm_Checks::WEBHOOK_SILENCE, array(), $ctx ) : null;
				if ( $n ) {
					$found[] = $n;
				}
			}
		}
		$stats              = Takpm_Store::reconcile_check( Takpm_Checks::WEBHOOK_SILENCE, $found );
		$state['created']  += $stats['created'];
		$state['reopened'] += $stats['reopened'];
		$state['resolved'] += $stats['resolved'];
	}

	/**
	 * End of a run.
	 *
	 * @param array $state State.
	 */
	private static function finish( array $state ) {
		$last              = array(
			'started'  => (int) $state['started'],
			'finished' => Takpm_Clock::now(),
			'scanned'  => (int) $state['scanned'],
			'created'  => (int) $state['created'],
			'reopened' => (int) $state['reopened'],
			'resolved' => (int) $state['resolved'],
		);
		$state['status']   = 'idle';
		$state['phase']    = 'recent';
		$state['gateways'] = array();
		$state['last']     = $last;
		self::save( $state );
		Takpm_Store::purge();
		/**
		 * A scan is complete.
		 *
		 * @param array $last started, finished, scanned, created, reopened, resolved.
		 */
		do_action( 'takpm_scan_completed', $last );
	}
}
