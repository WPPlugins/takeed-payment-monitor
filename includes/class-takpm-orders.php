<?php
/**
 * Reads orders from WooCommerce (read-only).
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every query goes through wc_get_orders() and the order getters, so it works on HPOS and on posts storage. No
 * method here writes anything.
 */
class Takpm_Orders {

	/**
	 * Statuses that are scanned: every registered order status except the checkout draft.
	 *
	 * @return string[] With the "wc-" prefix, as wc_get_orders() wants them.
	 */
	public function statuses() {
		$all = array_keys( wc_get_order_statuses() );
		$all = array_values( array_diff( $all, array( 'wc-checkout-draft' ) ) );
		return (array) apply_filters( 'takpm_scanned_statuses', $all );
	}

	/**
	 * Ids of the orders created since $since, oldest id first. The same $since gives the same order, so
	 * $offset is a safe cursor: new orders only join at the end.
	 *
	 * @param int $since  Unix time.
	 * @param int $offset How many to skip.
	 * @param int $limit  How many.
	 * @return int[]
	 */
	public function recent_ids( $since, $offset, $limit ) {
		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => $this->statuses(),
				'date_created' => '>=' . (int) $since,
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'limit'        => (int) $limit,
				'offset'       => (int) $offset,
				'return'       => 'ids',
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Snapshot of one order, or null when it does not exist (deleted) or is not a shop order.
	 *
	 * @param int $id Order id.
	 * @return array|null
	 */
	public function snapshot( $id ) {
		$order = wc_get_order( (int) $id );
		if ( ! $order || ! ( $order instanceof WC_Order ) ) {
			return null;
		}
		return Takpm_Snapshot::from_order( $order );
	}

	/**
	 * The other orders that carry the same gateway transaction ID.
	 *
	 * @param string $txn        Transaction ID.
	 * @param int    $exclude_id Order not to return.
	 * @return array[] Snapshots.
	 */
	public function find_by_transaction( $txn, $exclude_id ) {
		$ids = wc_get_orders(
			array(
				'type'           => 'shop_order',
				'status'         => $this->statuses(),
				'transaction_id' => (string) $txn,
				'limit'          => 11, // Up to 10 others, and the order itself (it is left out below).
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'return'         => 'ids',
			)
		);
		$out = array();
		foreach ( (array) $ids as $id ) {
			$snap = (int) $id === (int) $exclude_id ? null : $this->snapshot( (int) $id );
			// Belt and braces: a store that ignores the query argument must not give false duplicates.
			if ( $snap && $snap['txn'] === (string) $txn ) {
				$out[] = $snap;
			}
		}
		return $out;
	}

	/**
	 * Minutes WooCommerce keeps stock for an unpaid order before it cancels it. 0: WooCommerce never cancels
	 * unpaid orders on this store (stock management off, or no hold time).
	 *
	 * @return int
	 */
	public function hold_minutes() {
		if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) ) {
			return 0;
		}
		return max( 0, (int) get_option( 'woocommerce_hold_stock_minutes', 60 ) );
	}

	/**
	 * Gateways to look at for the silence check: every enabled gateway of the store.
	 *
	 * @return string[] Gateway ids.
	 */
	public function gateway_ids() {
		$ids = array();
		if ( function_exists( 'WC' ) && WC() && method_exists( WC(), 'payment_gateways' ) ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
				if ( isset( $gateway->enabled ) && 'yes' === $gateway->enabled ) {
					$ids[] = sanitize_key( (string) $id );
				}
			}
		}
		return $ids;
	}

	/**
	 * Numbers for the silence check of one gateway.
	 *
	 * @param string $gateway       Gateway id.
	 * @param int    $now           Unix time.
	 * @param int    $hours         Length of the window, in hours.
	 * @param int    $baseline_days Days before the window that tell what is usual.
	 * @return array
	 */
	public function gateway_stats( $gateway, $now, $hours, $baseline_days ) {
		$window_start   = $now - $hours * HOUR_IN_SECONDS;
		$baseline_start = $window_start - $baseline_days * DAY_IN_SECONDS;
		$count          = function ( array $extra ) use ( $gateway ) {
			$res = wc_get_orders(
				array_merge(
					array(
						'type'           => 'shop_order',
						'status'         => $this->statuses(),
						'payment_method' => $gateway,
						'limit'          => 1,
						'paginate'       => true,
						'return'         => 'ids',
					),
					$extra
				)
			);
			return is_object( $res ) && isset( $res->total ) ? (int) $res->total : 0;
		};
		$unpaid         = (array) apply_filters( 'takpm_unpaid_statuses', Takpm_Checks::UNPAID );
		$pending        = wc_get_orders(
			array(
				'type'           => 'shop_order',
				'status'         => array_map(
					static function ( $s ) {
						return 'wc-' . $s;
					},
					$unpaid
				),
				'payment_method' => $gateway,
				'date_created'   => '>=' . $window_start,
				'limit'          => 100,
				'return'         => 'ids',
			)
		);
		$amount         = 0.0;
		$currency       = '';
		$title          = '';
		foreach ( (array) $pending as $id ) {
			$snap = $this->snapshot( (int) $id );
			if ( $snap && 0 === $snap['paid'] ) {
				$amount  += $snap['total'];
				$currency = '' === $currency ? $snap['currency'] : $currency;
				$title    = '' === $title ? $snap['gateway_title'] : $title;
			}
		}
		return array(
			'gateway'       => $gateway,
			'title'         => $title,
			'hours'         => (int) $hours,
			'baseline_days' => (int) $baseline_days,
			'created'       => $count( array( 'date_created' => '>=' . $window_start ) ),
			'paid'          => $count( array( 'date_paid' => '>=' . $window_start ) ),
			'baseline_paid' => $count( array( 'date_paid' => $baseline_start . '...' . ( $window_start - 1 ) ) ),
			'unpaid_amount' => $amount,
			'currency'      => $currency,
			'since'         => $window_start,
		);
	}

	/**
	 * The order screen address.
	 *
	 * @param int $id Order id.
	 * @return string Empty when the order no longer exists.
	 */
	public static function edit_url( $id ) {
		$order = wc_get_order( (int) $id );
		return $order ? (string) $order->get_edit_order_url() : '';
	}
}
