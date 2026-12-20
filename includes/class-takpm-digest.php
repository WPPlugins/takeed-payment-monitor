<?php
/**
 * The daily email.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * One plain-text email a day to the address the owner chose (off by default), through wp_mail() and so through the
 * mail setup of the site itself. Nothing is sent when nothing is open.
 */
final class Takpm_Digest {

	const LAST_OPTION = 'takpm_digest_last';

	/**
	 * Findings listed in one email.
	 */
	const MAX_LINES = 25;

	/**
	 * Sends the digest. Returns whether an email was sent.
	 *
	 * @return bool
	 */
	public static function send() {
		if ( ! Takpm_Settings::get( 'digest_enabled' ) ) {
			return false;
		}
		$to = (string) Takpm_Settings::get( 'digest_email' );
		if ( '' === $to ) {
			return false;
		}
		Takpm_Store::wake_snoozed();
		$result = Takpm_Store::query(
			array(
				'state'    => Takpm_Store::OPEN,
				'per_page' => self::MAX_LINES,
			)
		);
		if ( ! $result['total'] ) {
			return false;
		}
		$last = (int) get_option( self::LAST_OPTION, 0 );
		$sent = (bool) wp_mail( $to, self::subject( $result['total'] ), self::body( $result, Takpm_Store::count_new_since( $last ) ) );
		if ( $sent ) {
			update_option( self::LAST_OPTION, Takpm_Clock::now(), false );
		}
		return $sent;
	}

	/**
	 * Subject line.
	 *
	 * @param int $total Open findings.
	 * @return string
	 */
	public static function subject( $total ) {
		/* translators: 1: site name, 2: number of open findings. */
		return sprintf( _n( '[%1$s] Payment Monitor: %2$d order needs a look', '[%1$s] Payment Monitor: %2$d orders need a look', (int) $total, 'takeed-payment-monitor' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), (int) $total );
	}

	/**
	 * Body: one line per finding, the biggest amount first.
	 *
	 * @param array $result Takpm_Store::query() result.
	 * @param int   $fresh    Findings first seen since the last email.
	 * @return string
	 */
	public static function body( array $result, $fresh ) {
		$lines   = array();
		$lines[] = __( 'These WooCommerce orders have a payment that does not match the order status. Nothing was changed: this plugin only reports.', 'takeed-payment-monitor' );
		$lines[] = '';
		if ( $fresh > 0 ) {
			/* translators: %d: number of findings that are new since the last email. */
			$lines[] = sprintf( __( '%d new since the last email.', 'takeed-payment-monitor' ), (int) $fresh );
			$lines[] = '';
		}
		foreach ( $result['rows'] as $row ) {
			$where = $row['order_id'] ? '#' . $row['order_id'] : $row['gateway_title'];
			/* translators: 1: order number or gateway name, 2: gateway, 3: amount with currency, 4: how long ago it started. */
			$lines[] = sprintf( __( '%1$s | %2$s | %3$s | %4$s', 'takeed-payment-monitor' ), $where, $row['gateway_title'], Takpm_Messages::money( $row['amount'], $row['currency'] ), Takpm_Clock::age( $row['since'] ) );
			$lines[] = '  ' . Takpm_Messages::reason( $row );
			$url     = $row['order_id'] ? Takpm_Orders::edit_url( $row['order_id'] ) : '';
			if ( '' !== $url ) {
				$lines[] = '  ' . $url;
			}
		}
		$more = $result['total'] - count( $result['rows'] );
		if ( $more > 0 ) {
			/* translators: %d: number of findings that are not listed. */
			$lines[] = sprintf( __( '... and %d more.', 'takeed-payment-monitor' ), $more );
		}
		$lines[] = '';
		$lines[] = __( 'Inbox:', 'takeed-payment-monitor' ) . ' ' . Takpm_Admin::url();
		return implode( "\n", $lines );
	}
}
