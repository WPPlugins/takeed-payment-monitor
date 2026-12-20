<?php
/**
 * The findings table: the only data this plugin writes.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * One row per finding, in {prefix}takpm_findings. The plugin never writes anywhere else (no order, no status, no
 * stock, no refund).
 *
 * A finding has a stable key ("check:order id", or "check:gateway" for a gateway-wide check), so the same finding is
 * never created twice. "active" says whether the condition was still true at the last scan.
 *
 * States: open -> dismissed | snoozed (7 days) | resolved (by the user). When the condition disappears the finding
 * is resolved automatically (resolved_by = auto, active = 0). If the same condition comes back later it is a new
 * episode: the finding is open again. A finding resolved by the user stays resolved while the condition stays the
 * same; it opens again when what is wrong changes (its fingerprint) or after it cleared and came back.
 */
final class Takpm_Store {

	const TABLE             = 'takpm_findings';
	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'takpm_db_version';

	const OPEN      = 'open';
	const DISMISSED = 'dismissed';
	const SNOOZED   = 'snoozed';
	const RESOLVED  = 'resolved';

	const SNOOZE_DAYS = 7;
	const PAGE_SIZE   = 50;

	const EMPTY_DATE = '1970-01-01 00:00:00';

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Creates or updates the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			finding_key varchar(100) NOT NULL DEFAULT '',
			check_id varchar(40) NOT NULL DEFAULT '',
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			gateway varchar(100) NOT NULL DEFAULT '',
			gateway_title varchar(190) NOT NULL DEFAULT '',
			amount decimal(19,4) NOT NULL DEFAULT 0,
			currency varchar(10) NOT NULL DEFAULT '',
			reason varchar(40) NOT NULL DEFAULT '',
			context text NOT NULL,
			fingerprint char(32) NOT NULL DEFAULT '',
			state varchar(10) NOT NULL DEFAULT 'open',
			active tinyint(1) NOT NULL DEFAULT 1,
			since_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			first_seen datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			last_seen datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			snooze_until datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			resolved_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			resolved_by varchar(10) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY finding_key (finding_key),
			KEY state_amount (state,amount),
			KEY order_id (order_id),
			KEY check_id (check_id)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * The stable key of a finding.
	 *
	 * @param string $check_id Check.
	 * @param int    $order_id Order, 0 for a gateway-wide finding.
	 * @param string $gateway  Gateway.
	 * @return string
	 */
	public static function key( $check_id, $order_id, $gateway = '' ) {
		return $check_id . ':' . ( $order_id ? (int) $order_id : $gateway );
	}

	/**
	 * Brings the findings of one order in line with what the checks found now. Returns what changed.
	 *
	 * @param int   $order_id Order.
	 * @param array $found    Normalized findings of this order (may be empty).
	 * @return array created, reopened, resolved counts.
	 */
	public static function reconcile_order( $order_id, array $found ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d', self::table(), (int) $order_id ), ARRAY_A );
		return self::apply( self::by_key( $rows ), $found );
	}

	/**
	 * Same for the findings of one check that belong to no order (a gateway-wide check).
	 *
	 * @param string $check_id Check.
	 * @param array  $found    Normalized findings of this check.
	 * @return array
	 */
	public static function reconcile_check( $check_id, array $found ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE check_id = %s AND order_id = 0', self::table(), $check_id ), ARRAY_A );
		return self::apply( self::by_key( $rows ), $found );
	}

	/**
	 * Rows indexed by finding key.
	 *
	 * @param array $rows Rows.
	 * @return array
	 */
	private static function by_key( $rows ) {
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['finding_key'] ] = $row;
		}
		return $out;
	}

	/**
	 * The state machine.
	 *
	 * @param array $existing Current rows by key.
	 * @param array $found    Findings found now.
	 * @return array
	 */
	private static function apply( array $existing, array $found ) {
		global $wpdb;
		$now   = Takpm_Clock::now();
		$stats = array(
			'created'  => 0,
			'reopened' => 0,
			'resolved' => 0,
		);
		foreach ( $found as $f ) {
			$key  = $f['key'];
			$row  = isset( $existing[ $key ] ) ? $existing[ $key ] : null;
			$data = array(
				'check_id'      => $f['check'],
				'order_id'      => (int) $f['order_id'],
				'gateway'       => $f['gateway'],
				'gateway_title' => $f['gateway_title'],
				'amount'        => self::decimal( $f['amount'] ),
				'currency'      => $f['currency'],
				'reason'        => $f['reason'],
				'context'       => (string) wp_json_encode( $f['context'] ),
				'fingerprint'   => $f['fingerprint'],
				'since_at'      => Takpm_Clock::mysql( $f['since'] ),
				'last_seen'     => Takpm_Clock::mysql( $now ),
				'active'        => 1,
			);
			if ( null === $row ) {
				$data += array(
					'finding_key' => $key,
					'state'       => self::OPEN,
					'first_seen'  => Takpm_Clock::mysql( $now ),
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table.
				$wpdb->insert( self::table(), $data );
				++$stats['created'];
				do_action( 'takpm_finding_created', self::get( (int) $wpdb->insert_id ) );
			} elseif ( 0 === (int) $row['active'] ) {
				// The condition had cleared and is back: a new episode.
				$data += self::reopen_columns( $now ) + array( 'first_seen' => Takpm_Clock::mysql( $now ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
				$wpdb->update( self::table(), $data, array( 'id' => (int) $row['id'] ) );
				++$stats['reopened'];
				do_action( 'takpm_finding_created', self::get( (int) $row['id'] ) );
			} else {
				$reopen = false;
				if ( self::RESOLVED === $row['state'] && $row['fingerprint'] !== $f['fingerprint'] ) {
					$reopen = true; // The user closed it, but what is wrong is not what it was.
				} elseif ( self::SNOOZED === $row['state'] && Takpm_Clock::from_mysql( $row['snooze_until'] ) <= $now ) {
					$reopen = true; // The snooze is over.
				}
				if ( $reopen ) {
					$data += self::reopen_columns( $now );
					++$stats['reopened'];
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
				$wpdb->update( self::table(), $data, array( 'id' => (int) $row['id'] ) );
				if ( $reopen ) {
					do_action( 'takpm_finding_created', self::get( (int) $row['id'] ) );
				}
			}
			unset( $existing[ $key ] );
		}
		// What is no longer true.
		foreach ( $existing as $row ) {
			if ( 0 === (int) $row['active'] ) {
				continue;
			}
			$data = array( 'active' => 0 );
			if ( self::RESOLVED !== $row['state'] ) {
				$data += array(
					'state'       => self::RESOLVED,
					'resolved_by' => 'auto',
					'resolved_at' => Takpm_Clock::mysql( $now ),
				);
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
			$wpdb->update( self::table(), $data, array( 'id' => (int) $row['id'] ) );
			++$stats['resolved'];
			do_action( 'takpm_finding_resolved', self::get( (int) $row['id'] ), 'auto' );
		}
		return $stats;
	}

	/**
	 * Columns that make a finding open again.
	 *
	 * @param int $now Unix time.
	 * @return array
	 */
	private static function reopen_columns( $now ) {
		unset( $now );
		return array(
			'state'        => self::OPEN,
			'snooze_until' => self::EMPTY_DATE,
			'resolved_at'  => self::EMPTY_DATE,
			'resolved_by'  => '',
		);
	}

	/**
	 * A decimal for the table.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private static function decimal( $amount ) {
		return number_format( (float) $amount, 4, '.', '' );
	}

	/**
	 * Row decoded for the screens: context as an array, dates as Unix times.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function decode( array $row ) {
		$ctx                = json_decode( (string) $row['context'], true );
		$row['context']     = is_array( $ctx ) ? $ctx : array();
		$row['id']          = (int) $row['id'];
		$row['order_id']    = (int) $row['order_id'];
		$row['amount']      = (float) $row['amount'];
		$row['active']      = (int) $row['active'];
		$row['since']       = Takpm_Clock::from_mysql( $row['since_at'] );
		$row['first']       = Takpm_Clock::from_mysql( $row['first_seen'] );
		$row['last']        = Takpm_Clock::from_mysql( $row['last_seen'] );
		$row['snooze_ts']   = Takpm_Clock::from_mysql( $row['snooze_until'] );
		$row['resolved_ts'] = Takpm_Clock::from_mysql( $row['resolved_at'] );
		return $row;
	}

	/**
	 * One finding by id, or null.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), (int) $id ), ARRAY_A );
		return $rows ? self::decode( $rows[0] ) : null;
	}

	/**
	 * Snoozed findings whose 7 days are over are open again.
	 */
	public static function wake_snoozed() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s, snooze_until = %s WHERE state = %s AND snooze_until <= %s', self::table(), self::OPEN, self::EMPTY_DATE, self::SNOOZED, Takpm_Clock::mysql( Takpm_Clock::now() ) ) );
	}

	/**
	 * Findings for the inbox, most money at risk first.
	 *
	 * @param array $args state ('' = all), gateway, check, page, per_page.
	 * @return array rows (decoded) and total.
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$args   = array_merge(
			array(
				'state'    => self::OPEN,
				'gateway'  => '',
				'check'    => '',
				'page'     => 1,
				'per_page' => self::PAGE_SIZE,
			),
			$args
		);
		$per    = max( 1, min( 200, (int) $args['per_page'] ) );
		$offset = max( 0, ( (int) $args['page'] - 1 ) * $per );
		$state  = (string) $args['state'];
		$gate   = (string) $args['gateway'];
		$check  = (string) $args['check'];
		// One fixed statement: an empty filter matches everything.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ( %s = '' OR state = %s ) AND ( %s = '' OR gateway = %s ) AND ( %s = '' OR check_id = %s )", self::table(), $state, $state, $gate, $gate, $check, $check ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ( %s = '' OR state = %s ) AND ( %s = '' OR gateway = %s ) AND ( %s = '' OR check_id = %s ) ORDER BY amount DESC, since_at ASC, id ASC LIMIT %d OFFSET %d", self::table(), $state, $state, $gate, $gate, $check, $check, $per, $offset ), ARRAY_A );
		return array(
			'rows'  => array_map( array( __CLASS__, 'decode' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Open findings and the money at risk per currency.
	 *
	 * @return array count, by_currency (currency => amount), snoozed, dismissed.
	 */
	public static function summary() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT state, COUNT(*) AS n FROM %i WHERE state IN (%s, %s, %s) GROUP BY state', self::table(), self::OPEN, self::SNOOZED, self::DISMISSED ), ARRAY_A );
		$out  = array(
			'open'        => 0,
			'snoozed'     => 0,
			'dismissed'   => 0,
			'by_currency' => array(),
		);
		foreach ( (array) $rows as $r ) {
			$out[ $r['state'] ] += (int) $r['n'];
		}
		// The money of one order counts once, even when two checks report it (the biggest amount); a finding
		// without an order (a silent gateway) counts on its own.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$money = $wpdb->get_results( $wpdb->prepare( 'SELECT currency, SUM(amount) AS total FROM ( SELECT currency, MAX(amount) AS amount FROM %i WHERE state = %s GROUP BY currency, CASE WHEN order_id = 0 THEN 0 - id ELSE order_id END ) AS per_order GROUP BY currency', self::table(), self::OPEN ), ARRAY_A );
		foreach ( (array) $money as $r ) {
			$cur                        = '' === $r['currency'] ? '-' : $r['currency'];
			$out['by_currency'][ $cur ] = ( isset( $out['by_currency'][ $cur ] ) ? $out['by_currency'][ $cur ] : 0 ) + (float) $r['total'];
		}
		arsort( $out['by_currency'] );
		return $out;
	}

	/**
	 * Gateways that have findings, for the filter: id => title.
	 *
	 * @return array
	 */
	public static function gateways() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT gateway, MAX(gateway_title) AS title FROM %i WHERE gateway <> '' GROUP BY gateway ORDER BY gateway", self::table() ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['gateway'] ] = '' !== $r['title'] ? $r['title'] : $r['gateway'];
		}
		return $out;
	}

	/**
	 * Order ids that still have an active finding but were not looked at since $before (outside the scan window, or
	 * deleted), in id order after $after_id.
	 *
	 * @param int $before   Unix time.
	 * @param int $after_id Only ids above this one.
	 * @param int $limit    How many.
	 * @return int[]
	 */
	public static function unseen_order_ids( $before, $after_id, $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT order_id FROM %i WHERE active = 1 AND order_id > %d AND last_seen < %s ORDER BY order_id ASC LIMIT %d', self::table(), (int) $after_id, Takpm_Clock::mysql( $before ), (int) $limit ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * What the user can do with a finding. Only this table is touched.
	 *
	 * @param int    $id     Finding.
	 * @param string $action dismiss, snooze, resolve or reopen.
	 * @return bool Whether the action applied.
	 */
	public static function transition( $id, $action ) {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row ) {
			return false;
		}
		$now  = Takpm_Clock::now();
		$data = null;
		switch ( $action ) {
			case 'dismiss':
				if ( in_array( $row['state'], array( self::OPEN, self::SNOOZED ), true ) ) {
					$data = array(
						'state'        => self::DISMISSED,
						'snooze_until' => self::EMPTY_DATE,
					);
				}
				break;
			case 'snooze':
				if ( self::OPEN === $row['state'] ) {
					$data = array(
						'state'        => self::SNOOZED,
						'snooze_until' => Takpm_Clock::mysql( $now + self::SNOOZE_DAYS * DAY_IN_SECONDS ),
					);
				}
				break;
			case 'resolve':
				if ( in_array( $row['state'], array( self::OPEN, self::SNOOZED, self::DISMISSED ), true ) ) {
					$data = array(
						'state'        => self::RESOLVED,
						'resolved_by'  => 'user',
						'resolved_at'  => Takpm_Clock::mysql( $now ),
						'snooze_until' => self::EMPTY_DATE,
					);
				}
				break;
			case 'reopen':
				// Only while the condition is still true: a cleared finding is history.
				if ( 1 === $row['active'] && self::OPEN !== $row['state'] ) {
					$data = self::reopen_columns( $now );
				}
				break;
		}
		if ( null === $data ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
		if ( 'resolve' === $action ) {
			do_action( 'takpm_finding_resolved', self::get( (int) $id ), 'user' );
		}
		return true;
	}

	/**
	 * Number of open findings first seen after a time (for the digest).
	 *
	 * @param int $since Unix time.
	 * @return int
	 */
	public static function count_new_since( $since ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = %s AND first_seen > %s', self::table(), self::OPEN, Takpm_Clock::mysql( $since ) ) );
	}

	/**
	 * Removes findings that were resolved a long time ago.
	 *
	 * @return int Rows removed.
	 */
	public static function purge() {
		global $wpdb;
		$days = (int) apply_filters( 'takpm_keep_resolved_days', 60 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE state = %s AND active = 0 AND resolved_at < %s', self::table(), self::RESOLVED, Takpm_Clock::mysql( Takpm_Clock::now() - max( 1, $days ) * DAY_IN_SECONDS ) ) );
	}
}
