<?php
/**
 * Settings.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin settings, stored in one option.
 */
final class Takpm_Settings {

	const OPTION = 'takpm_settings';

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'delay_minutes'   => 30,
			'warn_minutes'    => 15,
			'silence_hours'   => 6,
			'lookback_days'   => 30,
			'disabled_checks' => array(),
			'digest_enabled'  => 0,
			'digest_email'    => '',
		);
	}

	/**
	 * All settings, merged with the defaults and kept inside their limits.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return self::sanitize( array_merge( self::defaults(), is_array( $saved ) ? $saved : array() ) );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Saves settings (sanitized here), keeping the others.
	 *
	 * @param array $values New values.
	 */
	public static function update( array $values ) {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		update_option( self::OPTION, self::sanitize( array_merge( self::defaults(), $saved, $values ) ), false );
	}

	/**
	 * Keeps every value inside its limits. Used on input and on read, so a value changed in the database by hand
	 * can never break a scan.
	 *
	 * @param array $raw Values.
	 * @return array
	 */
	public static function sanitize( array $raw ) {
		$d = self::defaults();
		$r = array_merge( $d, $raw );

		$out                  = array();
		$out['delay_minutes'] = self::clamp( $r['delay_minutes'], 5, 1440, $d['delay_minutes'] );
		$out['warn_minutes']  = self::clamp( $r['warn_minutes'], 5, 240, $d['warn_minutes'] );
		$out['silence_hours'] = self::clamp( $r['silence_hours'], 1, 72, $d['silence_hours'] );
		// The webhook-silence check looks at the last N hours of orders: the scan window must cover them.
		$out['lookback_days'] = max( self::clamp( $r['lookback_days'], 1, 365, $d['lookback_days'] ), (int) ceil( $out['silence_hours'] / 24 ) );

		$valid                  = Takpm_Checks::core_ids();
		$disabled               = array_map( 'sanitize_key', (array) $r['disabled_checks'] );
		$out['disabled_checks'] = array_values( array_intersect( $valid, $disabled ) );

		$out['digest_enabled'] = empty( $r['digest_enabled'] ) ? 0 : 1;
		$email                 = is_string( $r['digest_email'] ) ? sanitize_email( $r['digest_email'] ) : '';
		$out['digest_email']   = is_email( $email ) ? $email : '';
		// A digest without a valid address cannot be on.
		if ( '' === $out['digest_email'] ) {
			$out['digest_enabled'] = 0;
		}
		return $out;
	}

	/**
	 * Integer inside [min, max]; the default when the value is not a number.
	 *
	 * @param mixed $value   Value.
	 * @param int   $min     Lowest.
	 * @param int   $max     Highest.
	 * @param int   $fallback Default.
	 * @return int
	 */
	private static function clamp( $value, $min, $max, $fallback ) {
		if ( ! is_numeric( $value ) ) {
			return (int) $fallback;
		}
		return (int) max( $min, min( $max, (int) $value ) );
	}

	/**
	 * Whether a check is switched on. Checks added by an add-on are always on here: the add-on owns its switch.
	 *
	 * @param string $check_id Check.
	 * @return bool
	 */
	public static function check_enabled( $check_id ) {
		return ! in_array( $check_id, (array) self::get( 'disabled_checks' ), true );
	}
}
