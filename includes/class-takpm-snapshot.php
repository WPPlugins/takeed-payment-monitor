<?php
/**
 * A plain-array view of an order.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * The checks never touch an order object: they read this array. It is built with the WooCommerce order API only
 * (no SQL, no post meta), so it is the same on classic (posts) and on HPOS order storage. All times are Unix times,
 * which are independent of the site time zone.
 */
final class Takpm_Snapshot {

	/**
	 * Builds the snapshot of an order. Read-only.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function from_order( $order ) {
		$created  = $order->get_date_created();
		$paid     = $order->get_date_paid();
		$modified = $order->get_date_modified();
		$total    = (float) $order->get_total();
		$created  = $created ? (int) $created->getTimestamp() : 0;
		$modified = $modified ? (int) $modified->getTimestamp() : $created;

		$snap = array(
			'id'            => (int) $order->get_id(),
			'status'        => sanitize_key( str_replace( 'wc-', '', (string) $order->get_status() ) ),
			'gateway'       => sanitize_key( (string) $order->get_payment_method() ),
			'gateway_title' => sanitize_text_field( (string) $order->get_payment_method_title() ),
			'total'         => $total,
			'currency'      => sanitize_text_field( (string) $order->get_currency() ),
			'txn'           => trim( (string) $order->get_transaction_id() ),
			'created'       => $created,
			'paid'          => $paid ? (int) $paid->getTimestamp() : 0,
			'modified'      => $modified,
			'refunded'      => max( 0.0, (float) $order->get_total_refunded() ),
			'created_via'   => sanitize_key( (string) $order->get_created_via() ),
		);
		/**
		 * The money that was really paid on this order. WooCommerce has no partial payment of its own: the whole
		 * total counts as paid, unless an add-on (a deposit or an instalment plugin) says otherwise here.
		 *
		 * @param float    $paid_amount Amount paid, the order total by default.
		 * @param WC_Order $order       Order.
		 * @param array    $snap        The snapshot so far.
		 */
		$snap['paid_amount'] = max( 0.0, (float) apply_filters( 'takpm_paid_amount', $total, $order, $snap ) );

		/**
		 * Adjusts the snapshot before the checks read it.
		 *
		 * @param array    $snap  Snapshot.
		 * @param WC_Order $order Order.
		 */
		$filtered = apply_filters( 'takpm_snapshot', $snap, $order );
		return is_array( $filtered ) ? array_merge( $snap, $filtered ) : $snap;
	}
}
