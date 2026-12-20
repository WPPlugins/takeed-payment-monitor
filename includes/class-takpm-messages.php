<?php
/**
 * Texts of the findings.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * A finding stores a reason code and a few facts, never a sentence. The sentence is built when it is shown, in the
 * language of the screen (or of the email), so a store can change language without losing history.
 */
final class Takpm_Messages {

	/**
	 * The sentence for a finding row (decoded by Takpm_Store).
	 *
	 * @param array $row Finding.
	 * @return string Plain text, to be escaped on output.
	 */
	public static function reason( array $row ) {
		$c = isset( $row['context'] ) && is_array( $row['context'] ) ? $row['context'] : array();
		switch ( $row['reason'] ) {
			case Takpm_Checks::PAID_NOT_PROCESSED:
				$status = self::status_name( isset( $c['status'] ) ? $c['status'] : '' );
				if ( ! empty( $c['txn'] ) ) {
					/* translators: 1: gateway transaction ID, 2: order status name (for example "Pending payment"). */
					$text = sprintf( __( 'Gateway transaction %1$s exists, but the order is still "%2$s".', 'takeed-payment-monitor' ), $c['txn'], $status );
				} else {
					/* translators: %s: order status name (for example "Pending payment"). */
					$text = sprintf( __( 'The order has a paid date, but its status is still "%s".', 'takeed-payment-monitor' ), $status );
				}
				break;
			case Takpm_Checks::CANCELLED_CHARGED:
				/* translators: 1: order status name ("Cancelled" or "Failed"), 2: gateway transaction ID. */
				$text = sprintf( __( 'The order is "%1$s", but gateway transaction %2$s exists and no refund is recorded.', 'takeed-payment-monitor' ), self::status_name( isset( $c['status'] ) ? $c['status'] : '' ), isset( $c['txn'] ) ? $c['txn'] : '' );
				break;
			case Takpm_Checks::DUPLICATE_TXN:
				$orders = isset( $c['orders'] ) ? array_map( 'absint', (array) $c['orders'] ) : array();
				/* translators: 1: gateway transaction ID, 2: order numbers, separated by commas. */
				$text = sprintf( __( 'Transaction %1$s is also on order(s) %2$s.', 'takeed-payment-monitor' ), isset( $c['txn'] ) ? $c['txn'] : '', '#' . implode( ', #', $orders ) );
				break;
			case Takpm_Checks::STALE_PENDING:
				$left = isset( $c['cancel_at'] ) ? (int) ceil( ( (int) $c['cancel_at'] - Takpm_Clock::now() ) / MINUTE_IN_SECONDS ) : 0;
				if ( $left > 0 ) {
					/* translators: %d: minutes left. */
					$text = sprintf( _n( 'Unpaid order: WooCommerce cancels it in about %d minute.', 'Unpaid order: WooCommerce cancels it in about %d minutes.', $left, 'takeed-payment-monitor' ), $left );
				} else {
					$text = __( 'Unpaid order: WooCommerce is about to cancel it (its hold time is over).', 'takeed-payment-monitor' );
				}
				break;
			case Takpm_Checks::WEBHOOK_SILENCE:
				$hours   = isset( $c['hours'] ) ? (int) $c['hours'] : 0;
				$created = isset( $c['created'] ) ? (int) $c['created'] : 0;
				/* translators: 1: number of hours, 2: number of orders created through this gateway, 3: payments that are usual in this time. */
				$text = sprintf( __( 'No payment completed in the last %1$d hours, although %2$d orders were placed (about %3$d payments are usual in this time).', 'takeed-payment-monitor' ), $hours, $created, isset( $c['expected'] ) ? (int) $c['expected'] : 0 );
				break;
			default:
				/* translators: %s: reason code of a finding added by another plugin. */
				$text = sprintf( __( 'Finding: %s', 'takeed-payment-monitor' ), $row['reason'] );
		}
		/**
		 * The sentence of a finding. An add-on gives its own reasons a text here.
		 *
		 * @param string $text Text.
		 * @param array  $row  Finding.
		 */
		return (string) apply_filters( 'takpm_reason_message', $text, $row );
	}

	/**
	 * Name of an order status ("Pending payment"), or the slug when WooCommerce does not know it.
	 *
	 * @param string $status Slug without the "wc-" prefix.
	 * @return string
	 */
	public static function status_name( $status ) {
		$status = (string) $status;
		return function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $status ) : $status;
	}

	/**
	 * Label of a state of the inbox.
	 *
	 * @return array state => label
	 */
	public static function states() {
		return array(
			Takpm_Store::OPEN      => __( 'Open', 'takeed-payment-monitor' ),
			Takpm_Store::SNOOZED   => __( 'Snoozed', 'takeed-payment-monitor' ),
			Takpm_Store::DISMISSED => __( 'Dismissed', 'takeed-payment-monitor' ),
			Takpm_Store::RESOLVED  => __( 'Resolved', 'takeed-payment-monitor' ),
		);
	}

	/**
	 * An amount with its currency, as plain text.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function money( $amount, $currency ) {
		return number_format_i18n( (float) $amount, 2 ) . ( '' !== $currency ? ' ' . $currency : '' );
	}
}
