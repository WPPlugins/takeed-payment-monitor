<?php
/**
 * Clock and date helpers.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every timestamp of the plugin is a Unix time (UTC). The table stores UTC dates. Only the screens convert to the
 * site time zone.
 */
final class Takpm_Clock {

	/**
	 * Clock override for tests (Unix time), null for the real time.
	 *
	 * @var int|null
	 */
	public static $now = null;

	/**
	 * Current Unix time.
	 *
	 * @return int
	 */
	public static function now() {
		return null === self::$now ? time() : (int) self::$now;
	}

	/**
	 * A UTC date for the table.
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	public static function mysql( $ts ) {
		return gmdate( 'Y-m-d H:i:s', (int) $ts );
	}

	/**
	 * Unix time of a UTC table date (0 for the empty date).
	 *
	 * @param string $date Date as stored.
	 * @return int
	 */
	public static function from_mysql( $date ) {
		$ts = strtotime( (string) $date . ' UTC' );
		return false === $ts ? 0 : max( 0, (int) $ts );
	}

	/**
	 * Date and time in the site time zone, in the site format.
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	public static function display( $ts ) {
		if ( (int) $ts <= 0 ) {
			return '';
		}
		return wp_date( 'Y-m-d H:i', (int) $ts );
	}

	/**
	 * How long ago, as text ("35 mins").
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	public static function age( $ts ) {
		if ( (int) $ts <= 0 ) {
			return '';
		}
		return human_time_diff( (int) $ts, self::now() );
	}
}
