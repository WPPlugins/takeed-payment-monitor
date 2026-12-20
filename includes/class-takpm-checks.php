<?php
/**
 * The checks.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions: a snapshot (and a small context) in, findings out. They read nothing from the database
 * themselves and write nothing, so each one is unit-tested alone.
 *
 * Context ($ctx): now (Unix time), delay (minutes), warn (minutes), hold (minutes WooCommerce keeps stock, 0 = it
 * never cancels), source (object with find_by_transaction()).
 */
final class Takpm_Checks {

	const PAID_NOT_PROCESSED = 'paid_not_processed';
	const CANCELLED_CHARGED  = 'cancelled_charged';
	const DUPLICATE_TXN      = 'duplicate_txn';
	const STALE_PENDING      = 'stale_pending';
	const WEBHOOK_SILENCE    = 'webhook_silence';

	/**
	 * Statuses in which an order is "not processed".
	 */
	const UNPAID = array( 'pending', 'on-hold', 'failed', 'cancelled' );

	/**
	 * Seconds a cancelled or failed order may stay charged before it is reported (a refund may be on its way).
	 */
	const CHARGED_GRACE = 300;

	/**
	 * The checks of this plugin.
	 *
	 * @return string[]
	 */
	public static function core_ids() {
		return array( self::PAID_NOT_PROCESSED, self::CANCELLED_CHARGED, self::DUPLICATE_TXN, self::STALE_PENDING, self::WEBHOOK_SILENCE );
	}

	/**
	 * Names of the checks, for the screens. An add-on adds its own through the filter.
	 *
	 * @return array id => label
	 */
	public static function labels() {
		$labels = array(
			self::PAID_NOT_PROCESSED => __( 'Paid but not processed', 'takeed-payment-monitor' ),
			self::CANCELLED_CHARGED  => __( 'Cancelled but charged', 'takeed-payment-monitor' ),
			self::DUPLICATE_TXN      => __( 'Duplicate transaction ID', 'takeed-payment-monitor' ),
			self::STALE_PENDING      => __( 'Pending order about to be cancelled', 'takeed-payment-monitor' ),
			self::WEBHOOK_SILENCE    => __( 'Gateway silence', 'takeed-payment-monitor' ),
		);
		/**
		 * Names of the checks (id => label), so the inbox can list and filter the checks an add-on adds.
		 *
		 * @param array $labels Labels.
		 */
		return (array) apply_filters( 'takpm_check_labels', $labels );
	}

	/**
	 * The per-order checks: id => callable( $snapshot, $ctx ) returning a finding, a list of findings, or null.
	 *
	 * @return array
	 */
	public static function registry() {
		$checks = array(
			self::PAID_NOT_PROCESSED => array( __CLASS__, 'paid_not_processed' ),
			self::CANCELLED_CHARGED  => array( __CLASS__, 'cancelled_charged' ),
			self::DUPLICATE_TXN      => array( __CLASS__, 'duplicate_txn' ),
			self::STALE_PENDING      => array( __CLASS__, 'stale_pending' ),
		);
		/**
		 * The per-order checks. An add-on adds a callable( array $snapshot, array $ctx ) here (for example a
		 * comparison with a gateway's own API). It must be read-only and return null or a finding.
		 *
		 * @param array $checks id => callable.
		 */
		return (array) apply_filters( 'takpm_checks', $checks );
	}

	/**
	 * Runs every switched-on check on a snapshot.
	 *
	 * @param array $snap Snapshot.
	 * @param array $ctx  Context.
	 * @return array Normalized findings.
	 */
	public static function evaluate( array $snap, array $ctx ) {
		$out      = array();
		$disabled = isset( $ctx['disabled'] ) ? (array) $ctx['disabled'] : array();
		foreach ( self::registry() as $id => $callback ) {
			if ( in_array( $id, $disabled, true ) || ! is_callable( $callback ) ) {
				continue;
			}
			$result = call_user_func( $callback, $snap, $ctx );
			if ( ! is_array( $result ) || ! $result ) {
				continue;
			}
			// One finding, or a list of them.
			$list = isset( $result['reason'] ) ? array( $result ) : $result;
			foreach ( $list as $finding ) {
				$n = self::normalize( $finding, $id, $snap, $ctx );
				if ( $n ) {
					$out[ $n['key'] ] = $n;
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Makes a finding complete and safe to store. Returns null when it is unusable.
	 *
	 * @param mixed  $f        Finding as a check returned it.
	 * @param string $check_id Check that returned it.
	 * @param array  $snap     Snapshot (empty for a gateway-wide finding).
	 * @param array  $ctx      Context.
	 * @return array|null
	 */
	public static function normalize( $f, $check_id, array $snap, array $ctx ) {
		if ( ! is_array( $f ) || empty( $f['reason'] ) ) {
			return null;
		}
		$order_id = isset( $f['order_id'] ) ? (int) $f['order_id'] : ( isset( $snap['id'] ) ? (int) $snap['id'] : 0 );
		$gateway  = sanitize_key( isset( $f['gateway'] ) ? (string) $f['gateway'] : ( isset( $snap['gateway'] ) ? (string) $snap['gateway'] : '' ) );
		$check    = sanitize_key( isset( $f['check'] ) ? (string) $f['check'] : (string) $check_id );
		if ( '' === $check || ( ! $order_id && '' === $gateway ) ) {
			return null;
		}
		$amount = isset( $f['amount'] ) ? (float) $f['amount'] : ( isset( $snap['paid_amount'] ) ? self::at_risk( $snap ) : 0.0 );
		$title  = isset( $f['gateway_title'] ) ? (string) $f['gateway_title'] : ( isset( $snap['gateway_title'] ) ? (string) $snap['gateway_title'] : '' );
		$since  = isset( $f['since'] ) ? (int) $f['since'] : ( isset( $ctx['now'] ) ? (int) $ctx['now'] : Takpm_Clock::now() );
		$reason = sanitize_key( (string) $f['reason'] );
		$amount = max( 0.0, $amount );
		return array(
			'key'           => Takpm_Store::key( $check, $order_id, $gateway ),
			'check'         => $check,
			'order_id'      => $order_id,
			'gateway'       => $gateway,
			'gateway_title' => sanitize_text_field( '' !== $title ? $title : $gateway ),
			'amount'        => $amount,
			'currency'      => sanitize_text_field( isset( $f['currency'] ) ? (string) $f['currency'] : ( isset( $snap['currency'] ) ? (string) $snap['currency'] : '' ) ),
			'reason'        => $reason,
			'context'       => isset( $f['context'] ) && is_array( $f['context'] ) ? $f['context'] : array(),
			'since'         => max( 0, $since ),
			// What identifies "what is wrong": a finding the user closed opens again only when this changes.
			'fingerprint'   => md5( (string) wp_json_encode( array( $reason, round( $amount, 2 ), isset( $f['fp'] ) ? $f['fp'] : '' ) ) ),
		);
	}

	/**
	 * The money still at risk on an order: what was paid, minus what was refunded.
	 *
	 * @param array $snap Snapshot.
	 * @return float
	 */
	public static function at_risk( array $snap ) {
		return max( 0.0, (float) $snap['paid_amount'] - (float) $snap['refunded'] );
	}

	/**
	 * The moment the order last changed (the best "since" of a wrong status).
	 *
	 * @param array $snap Snapshot.
	 * @return int
	 */
	private static function since( array $snap ) {
		return $snap['modified'] > 0 ? $snap['modified'] : $snap['created'];
	}

	/**
	 * Check 1: there is proof of a payment (a gateway transaction ID or a paid date), but the order is still
	 * pending, on hold, failed or cancelled, for more than N minutes.
	 *
	 * A cancelled or failed order that has a transaction ID and no refund is reported by check 2 instead, so one
	 * order never shows twice for the same problem.
	 *
	 * @param array $snap Snapshot.
	 * @param array $ctx  Context.
	 * @return array|null
	 */
	public static function paid_not_processed( array $snap, array $ctx ) {
		$unpaid = (array) apply_filters( 'takpm_unpaid_statuses', self::UNPAID );
		if ( ! in_array( $snap['status'], $unpaid, true ) ) {
			return null;
		}
		if ( '' === $snap['txn'] && $snap['paid'] <= 0 ) {
			return null;
		}
		if ( in_array( $snap['status'], array( 'cancelled', 'failed' ), true ) && '' !== $snap['txn'] && $snap['refunded'] <= 0 ) {
			return null;
		}
		$amount = self::at_risk( $snap );
		if ( $amount <= 0 ) {
			return null; // Free order, or the money was given back.
		}
		$since = self::since( $snap );
		if ( $ctx['now'] - $since <= (int) $ctx['delay'] * MINUTE_IN_SECONDS ) {
			return null;
		}
		return array(
			'reason'  => self::PAID_NOT_PROCESSED,
			'amount'  => $amount,
			'since'   => $since,
			'context' => array(
				'status' => $snap['status'],
				'txn'    => $snap['txn'],
				'paid'   => $snap['paid'] > 0,
			),
			'fp'      => array( $snap['status'], $snap['txn'] ),
		);
	}

	/**
	 * Check 2: the order is cancelled or failed, a gateway transaction ID exists, and no refund is recorded.
	 *
	 * @param array $snap Snapshot.
	 * @param array $ctx  Context.
	 * @return array|null
	 */
	public static function cancelled_charged( array $snap, array $ctx ) {
		if ( ! in_array( $snap['status'], array( 'cancelled', 'failed' ), true ) ) {
			return null;
		}
		if ( '' === $snap['txn'] || $snap['refunded'] > 0 ) {
			return null;
		}
		$amount = self::at_risk( $snap );
		if ( $amount <= 0 ) {
			return null;
		}
		$since = self::since( $snap );
		$grace = (int) apply_filters( 'takpm_cancelled_charged_grace', self::CHARGED_GRACE );
		if ( $ctx['now'] - $since <= $grace ) {
			return null;
		}
		return array(
			'reason'  => self::CANCELLED_CHARGED,
			'amount'  => $amount,
			'since'   => $since,
			'context' => array(
				'status' => $snap['status'],
				'txn'    => $snap['txn'],
			),
			'fp'      => array( $snap['status'], $snap['txn'] ),
		);
	}

	/**
	 * Check 3: the same transaction ID is on two or more orders.
	 *
	 * @param array $snap Snapshot.
	 * @param array $ctx  Context.
	 * @return array|null
	 */
	public static function duplicate_txn( array $snap, array $ctx ) {
		if ( '' === $snap['txn'] || empty( $ctx['source'] ) ) {
			return null;
		}
		/**
		 * Lets a store ignore a transaction ID that is legitimately shared (for example a reference that a
		 * subscription plugin copies to renewal orders).
		 *
		 * @param bool   $ignore Whether to ignore it.
		 * @param string $txn    Transaction ID.
		 * @param array  $snap   Snapshot.
		 */
		if ( apply_filters( 'takpm_ignore_transaction_id', false, $snap['txn'], $snap ) ) {
			return null;
		}
		$others = $ctx['source']->find_by_transaction( $snap['txn'], $snap['id'] );
		if ( ! $others ) {
			return null;
		}
		$ids   = array( $snap['id'] );
		$since = $snap['created'];
		foreach ( $others as $other ) {
			$ids[] = (int) $other['id'];
			$since = max( $since, (int) $other['created'] );
		}
		sort( $ids );
		$others_ids = array_values( array_diff( $ids, array( $snap['id'] ) ) );
		return array(
			'reason'  => self::DUPLICATE_TXN,
			'amount'  => self::at_risk( $snap ),
			'since'   => $since,
			'context' => array(
				'txn'    => $snap['txn'],
				'orders' => $others_ids,
			),
			'fp'      => $ids,
		);
	}

	/**
	 * Check 4: an unpaid pending order is close to the time WooCommerce cancels it (the "hold stock" time).
	 * WooCommerce cancels a pending order created at checkout when it was last modified more than that time ago,
	 * and only when stock management is on.
	 *
	 * @param array $snap Snapshot.
	 * @param array $ctx  Context.
	 * @return array|null
	 */
	public static function stale_pending( array $snap, array $ctx ) {
		if ( 'pending' !== $snap['status'] || (int) $ctx['hold'] < 1 ) {
			return null;
		}
		// WooCommerce only cancels orders created by the classic checkout or the block checkout (Store API).
		if ( ! in_array( $snap['created_via'], array( 'checkout', 'store-api' ), true ) ) {
			return null;
		}
		$since     = self::since( $snap );
		$cancel_at = $since + (int) $ctx['hold'] * MINUTE_IN_SECONDS;
		$warn_from = $cancel_at - (int) $ctx['warn'] * MINUTE_IN_SECONDS;
		if ( $ctx['now'] < $warn_from ) {
			return null;
		}
		return array(
			'reason'  => self::STALE_PENDING,
			'amount'  => $snap['total'],
			'since'   => $since,
			'context' => array(
				'cancel_at' => $cancel_at,
				'hold'      => (int) $ctx['hold'],
			),
			'fp'      => '',
		);
	}

	/**
	 * Check 5: a gateway received orders in the last X hours but completed no payment, when payments were usual.
	 *
	 * Usual = the payments completed in the baseline days before the window would give at least
	 * $min_expected payments in a window of this length. Not a snapshot check: it runs once per scan, per gateway.
	 *
	 * @param array $stats Numbers of one gateway (Takpm_Orders::gateway_stats()).
	 * @return array|null
	 */
	public static function webhook_silence( array $stats ) {
		$offline = (array) apply_filters( 'takpm_offline_gateways', array( 'cod', 'bacs', 'cheque' ) );
		if ( '' === $stats['gateway'] || in_array( $stats['gateway'], $offline, true ) ) {
			return null;
		}
		$min_orders   = (int) apply_filters( 'takpm_silence_min_orders', 3 );
		$min_expected = (float) apply_filters( 'takpm_silence_min_expected', 2 );
		if ( $stats['paid'] > 0 || $stats['created'] < $min_orders ) {
			return null;
		}
		$expected = $stats['baseline_paid'] * ( $stats['hours'] / ( $stats['baseline_days'] * 24 ) );
		if ( $expected < $min_expected ) {
			return null;
		}
		return array(
			'reason'        => self::WEBHOOK_SILENCE,
			'check'         => self::WEBHOOK_SILENCE,
			'order_id'      => 0,
			'gateway'       => $stats['gateway'],
			'gateway_title' => '' !== $stats['title'] ? $stats['title'] : $stats['gateway'],
			'amount'        => $stats['unpaid_amount'],
			'currency'      => $stats['currency'],
			'since'         => $stats['since'],
			'context'       => array(
				'hours'    => $stats['hours'],
				'created'  => $stats['created'],
				'expected' => (int) round( $expected ),
			),
			'fp'            => '',
		);
	}
}
