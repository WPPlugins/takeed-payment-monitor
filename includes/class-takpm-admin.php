<?php
/**
 * The screens: WooCommerce > Payment Monitor.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Inbox and settings. Every form is a POST to admin-post.php with a nonce, and needs manage_woocommerce. The
 * buttons on a finding (Dismiss, Snooze 7 days, Mark resolved, Reopen) change the plugin's own table only; no
 * button changes an order.
 */
final class Takpm_Admin {

	const PAGE = 'takpm-monitor';
	const CAP  = 'manage_woocommerce';

	/**
	 * Form actions handled through admin-post.php.
	 */
	const ACTIONS = array( 'dismiss', 'snooze', 'resolve', 'reopen', 'scan_now', 'save_settings' );

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_takpm_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( TAKPM_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu entry under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Payment Monitor', 'takeed-payment-monitor' ), __( 'Payment Monitor', 'takeed-payment-monitor' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * "Inbox" link in the plugins list.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Inbox', 'takeed-payment-monitor' ) . '</a>' );
		return $links;
	}

	/**
	 * Address of a tab.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args More query arguments.
	 * @return string
	 */
	public static function url( $tab = 'inbox', array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::PAGE,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Style, only on the plugin page.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'takpm-admin', plugins_url( 'assets/css/admin.css', TAKPM_FILE ), array(), TAKPM_VERSION );
	}

	/**
	 * Tabs: slug => label.
	 *
	 * @return array
	 */
	public static function tabs() {
		$tabs = array(
			'inbox'    => __( 'Inbox', 'takeed-payment-monitor' ),
			'settings' => __( 'Settings', 'takeed-payment-monitor' ),
		);
		/**
		 * Tabs of the screen. An add-on adds a slug => label and draws it on the action takpm_render_tab_{slug}.
		 *
		 * @param array $tabs Tabs.
		 */
		return (array) apply_filters( 'takpm_admin_tabs', $tabs );
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to see this page.', 'takeed-payment-monitor' ), '', array( 'response' => 403 ) );
		}
		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the tab to display.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'inbox';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'inbox';
		}
		echo '<div class="wrap takpm-wrap"><h1>' . esc_html__( 'Payment Monitor', 'takeed-payment-monitor' ) . '</h1>';
		self::notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $key ) ), $key === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		if ( 'inbox' === $tab ) {
			self::tab_inbox();
		} elseif ( 'settings' === $tab ) {
			self::tab_settings();
		} else {
			do_action( 'takpm_render_tab_' . $tab );
		}
		echo '</div>';
	}

	/**
	 * Messages shown after an action.
	 *
	 * @return array code => text
	 */
	private static function messages() {
		return array(
			'dismissed'   => __( 'Finding dismissed.', 'takeed-payment-monitor' ),
			'snoozed'     => __( 'Finding snoozed for 7 days.', 'takeed-payment-monitor' ),
			'resolved'    => __( 'Finding marked as resolved.', 'takeed-payment-monitor' ),
			'reopened'    => __( 'Finding is open again.', 'takeed-payment-monitor' ),
			'no_change'   => __( 'Nothing to change: the finding is not in the state this action needs.', 'takeed-payment-monitor' ),
			'scan_queued' => __( 'A scan was queued. It starts within a minute; reload this page to see the result.', 'takeed-payment-monitor' ),
			'saved'       => __( 'Settings saved.', 'takeed-payment-monitor' ),
		);
	}

	/**
	 * The notice after an action.
	 */
	private static function notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects which fixed message to display.
		$code     = isset( $_GET['takpm_msg'] ) ? sanitize_key( wp_unslash( $_GET['takpm_msg'] ) ) : '';
		$messages = self::messages();
		if ( '' === $code || ! isset( $messages[ $code ] ) ) {
			return;
		}
		printf( '<div class="notice %s is-dismissible takpm-notice"><p>%s</p></div>', 'no_change' === $code ? 'notice-warning' : 'notice-success', esc_html( $messages[ $code ] ) );
	}

	/**
	 * Current inbox filters, read from the address.
	 *
	 * @return array state, gateway, check, page
	 */
	public static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filters only choose which rows to display.
		$state   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : Takpm_Store::OPEN;
		$gateway = isset( $_GET['gateway'] ) ? sanitize_key( wp_unslash( $_GET['gateway'] ) ) : '';
		$check   = isset( $_GET['check'] ) ? sanitize_key( wp_unslash( $_GET['check'] ) ) : '';
		$page    = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'all' === $state ) {
			$state = '';
		} elseif ( ! isset( Takpm_Messages::states()[ $state ] ) ) {
			$state = Takpm_Store::OPEN;
		}
		return array(
			'state'   => $state,
			'gateway' => $gateway,
			'check'   => isset( Takpm_Checks::labels()[ $check ] ) ? $check : '',
			'page'    => $page,
		);
	}

	/**
	 * Tab: the inbox.
	 */
	private static function tab_inbox() {
		Takpm_Store::wake_snoozed();
		$f       = self::filters();
		$result  = Takpm_Store::query( $f );
		$summary = Takpm_Store::summary();
		self::status_box( $summary );
		do_action( 'takpm_inbox_after_summary' );
		self::filter_form( $f );

		if ( ! $result['rows'] ) {
			echo '<p class="takpm-empty">' . esc_html( Takpm_Store::OPEN === $f['state'] && ! $summary['open'] ? __( 'No findings. Every order that was checked has a payment that matches its status.', 'takeed-payment-monitor' ) : __( 'No findings match these filters.', 'takeed-payment-monitor' ) ) . '</p>';
			return;
		}
		echo '<table class="widefat striped takpm-table"><thead><tr>';
		foreach ( array( __( 'Order', 'takeed-payment-monitor' ), __( 'Gateway', 'takeed-payment-monitor' ), __( 'Money at risk', 'takeed-payment-monitor' ), __( 'Check', 'takeed-payment-monitor' ), __( 'Reason', 'takeed-payment-monitor' ), __( 'Age', 'takeed-payment-monitor' ), __( 'Status', 'takeed-payment-monitor' ), __( 'Actions', 'takeed-payment-monitor' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$labels = Takpm_Checks::labels();
		$states = Takpm_Messages::states();
		foreach ( $result['rows'] as $row ) {
			self::row( $row, $labels, $states );
		}
		echo '</tbody></table>';
		self::pager( $f, $result['total'] );
	}

	/**
	 * Scan status, totals and the "Scan now" button.
	 *
	 * @param array $summary Takpm_Store::summary().
	 */
	private static function status_box( array $summary ) {
		$state = Takpm_Scanner::state();
		echo '<div class="takpm-status"><dl>';
		echo '<dt>' . esc_html__( 'Open findings', 'takeed-payment-monitor' ) . '</dt><dd class="takpm-open-count">' . esc_html( number_format_i18n( $summary['open'] ) ) . '</dd>';
		$risk = array();
		foreach ( $summary['by_currency'] as $currency => $amount ) {
			$risk[] = Takpm_Messages::money( $amount, '-' === $currency ? '' : $currency );
		}
		echo '<dt>' . esc_html__( 'Money at risk', 'takeed-payment-monitor' ) . '</dt><dd class="takpm-risk">' . esc_html( $risk ? implode( ' · ', $risk ) : '0' ) . '</dd>';
		if ( 'running' === $state['status'] ) {
			echo '<dt>' . esc_html__( 'Scan', 'takeed-payment-monitor' ) . '</dt><dd class="takpm-scan-state">' . esc_html__( 'A scan is running.', 'takeed-payment-monitor' ) . '</dd>';
		} elseif ( ! empty( $state['last'] ) ) {
			/* translators: 1: how long ago the last scan finished, 2: number of orders it looked at. */
			$text = sprintf( __( '%1$s ago, %2$d orders checked', 'takeed-payment-monitor' ), Takpm_Clock::age( $state['last']['finished'] ), (int) $state['last']['scanned'] );
			echo '<dt>' . esc_html__( 'Last scan', 'takeed-payment-monitor' ) . '</dt><dd class="takpm-scan-state">' . esc_html( $text ) . '</dd>';
		} else {
			echo '<dt>' . esc_html__( 'Last scan', 'takeed-payment-monitor' ) . '</dt><dd class="takpm-scan-state">' . esc_html__( 'No scan yet. The first one starts within a few minutes.', 'takeed-payment-monitor' ) . '</dd>';
		}
		$next = Takpm_Scheduler::next_scan();
		if ( $next ) {
			echo '<dt>' . esc_html__( 'Next scan', 'takeed-payment-monitor' ) . '</dt><dd>' . esc_html( Takpm_Clock::display( $next ) ) . '</dd>';
		}
		echo '</dl>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'takpm_scan_now' );
		echo '<input type="hidden" name="action" value="takpm_scan_now" />';
		submit_button( __( 'Scan now', 'takeed-payment-monitor' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	/**
	 * Filters: gateway, check, status.
	 *
	 * @param array $f Current filters.
	 */
	private static function filter_form( array $f ) {
		echo '<form method="get" class="takpm-filters">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '" /><input type="hidden" name="tab" value="inbox" />';
		echo '<label>' . esc_html__( 'Gateway', 'takeed-payment-monitor' ) . ' <select name="gateway"><option value="">' . esc_html__( 'All gateways', 'takeed-payment-monitor' ) . '</option>';
		foreach ( Takpm_Store::gateways() as $id => $title ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $id ), selected( $f['gateway'], $id, false ), esc_html( $title ) );
		}
		echo '</select></label> ';
		echo '<label>' . esc_html__( 'Check', 'takeed-payment-monitor' ) . ' <select name="check"><option value="">' . esc_html__( 'All checks', 'takeed-payment-monitor' ) . '</option>';
		foreach ( Takpm_Checks::labels() as $id => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $id ), selected( $f['check'], $id, false ), esc_html( $label ) );
		}
		echo '</select></label> ';
		echo '<label>' . esc_html__( 'Status', 'takeed-payment-monitor' ) . ' <select name="status">';
		$current = '' === $f['state'] ? 'all' : $f['state'];
		foreach ( array_merge( Takpm_Messages::states(), array( 'all' => __( 'All', 'takeed-payment-monitor' ) ) ) as $id => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $id ), selected( $current, $id, false ), esc_html( $label ) );
		}
		echo '</select></label> ';
		submit_button( __( 'Filter', 'takeed-payment-monitor' ), 'secondary', '', false );
		echo '</form>';
	}

	/**
	 * One row of the inbox.
	 *
	 * @param array $row    Finding.
	 * @param array $labels Check labels.
	 * @param array $states State labels.
	 */
	private static function row( array $row, array $labels, array $states ) {
		echo '<tr class="takpm-row takpm-state-' . esc_attr( $row['state'] ) . '" data-finding="' . esc_attr( $row['id'] ) . '">';
		echo '<td class="takpm-order">';
		if ( $row['order_id'] ) {
			$url = Takpm_Orders::edit_url( $row['order_id'] );
			if ( '' !== $url ) {
				echo '<a href="' . esc_url( $url ) . '">#' . esc_html( $row['order_id'] ) . '</a>';
			} else {
				echo esc_html( '#' . $row['order_id'] . ' ' ) . '<em>' . esc_html__( '(deleted)', 'takeed-payment-monitor' ) . '</em>';
			}
		} else {
			echo '&mdash;';
		}
		echo '</td>';
		echo '<td>' . esc_html( $row['gateway_title'] ) . '</td>';
		echo '<td class="takpm-amount">' . esc_html( Takpm_Messages::money( $row['amount'], $row['currency'] ) ) . '</td>';
		echo '<td>' . esc_html( isset( $labels[ $row['check_id'] ] ) ? $labels[ $row['check_id'] ] : $row['check_id'] ) . '</td>';
		echo '<td>' . esc_html( Takpm_Messages::reason( $row ) ) . '</td>';
		echo '<td title="' . esc_attr( Takpm_Clock::display( $row['since'] ) ) . '">' . esc_html( Takpm_Clock::age( $row['since'] ) ) . '</td>';
		echo '<td>' . esc_html( isset( $states[ $row['state'] ] ) ? $states[ $row['state'] ] : $row['state'] );
		if ( Takpm_Store::SNOOZED === $row['state'] ) {
			echo '<br /><small>' . esc_html( Takpm_Clock::display( $row['snooze_ts'] ) ) . '</small>';
		}
		echo '</td><td class="takpm-actions">';
		if ( Takpm_Store::OPEN === $row['state'] ) {
			self::action_form( 'dismiss', $row['id'], __( 'Dismiss', 'takeed-payment-monitor' ) );
			self::action_form( 'snooze', $row['id'], __( 'Snooze 7 days', 'takeed-payment-monitor' ) );
			self::action_form( 'resolve', $row['id'], __( 'Mark resolved', 'takeed-payment-monitor' ) );
		} else {
			if ( Takpm_Store::RESOLVED !== $row['state'] ) {
				self::action_form( 'resolve', $row['id'], __( 'Mark resolved', 'takeed-payment-monitor' ) );
			}
			if ( $row['active'] ) {
				self::action_form( 'reopen', $row['id'], __( 'Reopen', 'takeed-payment-monitor' ) );
			}
		}
		echo '</td></tr>';
	}

	/**
	 * A one-button form for an action on a finding.
	 *
	 * @param string $kind  dismiss, snooze, resolve or reopen.
	 * @param int    $id    Finding id.
	 * @param string $label Button text.
	 */
	private static function action_form( $kind, $id, $label ) {
		echo '<form method="post" class="takpm-inline" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'takpm_' . $kind );
		echo '<input type="hidden" name="action" value="takpm_' . esc_attr( $kind ) . '" /><input type="hidden" name="id" value="' . esc_attr( $id ) . '" />';
		echo '<button type="submit" class="button button-small takpm-' . esc_attr( $kind ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/**
	 * Previous / next links.
	 *
	 * @param array $f     Filters.
	 * @param int   $total Findings that match.
	 */
	private static function pager( array $f, $total ) {
		$pages = (int) ceil( $total / Takpm_Store::PAGE_SIZE );
		if ( $pages < 2 ) {
			return;
		}
		$args = array(
			'status'  => '' === $f['state'] ? 'all' : $f['state'],
			'gateway' => $f['gateway'],
			'check'   => $f['check'],
		);
		echo '<p class="takpm-pager">';
		/* translators: 1: current page, 2: number of pages. */
		echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'takeed-payment-monitor' ), $f['page'], $pages ) ) . ' ';
		if ( $f['page'] > 1 ) {
			echo '<a class="button" href="' . esc_url( self::url( 'inbox', $args + array( 'paged' => $f['page'] - 1 ) ) ) . '">' . esc_html__( 'Previous', 'takeed-payment-monitor' ) . '</a> ';
		}
		if ( $f['page'] < $pages ) {
			echo '<a class="button" href="' . esc_url( self::url( 'inbox', $args + array( 'paged' => $f['page'] + 1 ) ) ) . '">' . esc_html__( 'Next', 'takeed-payment-monitor' ) . '</a>';
		}
		echo '</p>';
	}

	/**
	 * Tab: settings.
	 */
	private static function tab_settings() {
		$s = Takpm_Settings::all();
		echo '<form method="post" class="takpm-settings" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'takpm_save_settings' );
		echo '<input type="hidden" name="action" value="takpm_save_settings" />';
		echo '<h2>' . esc_html__( 'Checks', 'takeed-payment-monitor' ) . '</h2><p class="description">' . esc_html__( 'Every check only reads your orders. Untick a check to stop it; its open findings then close by themselves.', 'takeed-payment-monitor' ) . '</p><ul class="takpm-checks">';
		foreach ( Takpm_Checks::labels() as $id => $label ) {
			if ( ! in_array( $id, Takpm_Checks::core_ids(), true ) ) {
				continue; // An add-on switches its own checks.
			}
			printf( '<li><label><input type="checkbox" name="takpm_checks[]" value="%s"%s /> %s</label></li>', esc_attr( $id ), checked( ! in_array( $id, $s['disabled_checks'], true ), true, false ), esc_html( $label ) );
		}
		echo '</ul><table class="form-table" role="presentation"><tbody>';
		self::number_row( 'takpm_delay_minutes', __( 'Paid but not processed: wait', 'takeed-payment-monitor' ), $s['delay_minutes'], 5, 1440, __( 'minutes before an order with a payment proof and a wrong status is reported (default 30).', 'takeed-payment-monitor' ) );
		self::number_row( 'takpm_warn_minutes', __( 'Pending orders: warn', 'takeed-payment-monitor' ), $s['warn_minutes'], 5, 240, __( 'minutes before WooCommerce cancels an unpaid order (its "Hold stock" time, default 15).', 'takeed-payment-monitor' ) );
		self::number_row( 'takpm_silence_hours', __( 'Gateway silence: window', 'takeed-payment-monitor' ), $s['silence_hours'], 1, 72, __( 'hours without any completed payment on a gateway that usually has some (default 6).', 'takeed-payment-monitor' ) );
		self::number_row( 'takpm_lookback_days', __( 'Orders to scan', 'takeed-payment-monitor' ), $s['lookback_days'], 1, 365, __( 'days back (default 30).', 'takeed-payment-monitor' ) );
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Daily email', 'takeed-payment-monitor' ) . '</h2><table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'Send a daily summary', 'takeed-payment-monitor' ) . '</th><td>';
		printf( '<label><input type="checkbox" name="takpm_digest_enabled" value="1"%s /> %s</label><br />', checked( (bool) $s['digest_enabled'], true, false ), esc_html__( 'Email the open findings once a day (around 8:00, only when there are some).', 'takeed-payment-monitor' ) );
		printf( '<input type="email" dir="ltr" class="regular-text" name="takpm_digest_email" value="%s" placeholder="name@example.com" />', esc_attr( $s['digest_email'] ) );
		echo '<p class="description">' . esc_html__( 'Sent with your site mail (wp_mail). Off by default.', 'takeed-payment-monitor' ) . '</p></td></tr></tbody></table>';
		do_action( 'takpm_settings_after_form' );
		submit_button( __( 'Save settings', 'takeed-payment-monitor' ) );
		echo '</form>';
	}

	/**
	 * A row with a number input.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param int    $value Value.
	 * @param int    $min   Lowest.
	 * @param int    $max   Highest.
	 * @param string $help  Text after the field.
	 */
	private static function number_row( $name, $label, $value, $min, $max, $help ) {
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="number" id="%1$s" name="%1$s" value="%3$d" min="%4$d" max="%5$d" class="small-text" /> %6$s</td></tr>',
			esc_attr( $name ),
			esc_html( $label ),
			(int) $value,
			(int) $min,
			(int) $max,
			esc_html( $help )
		);
	}

	// ------------------------------------------------------------------ handlers

	/**
	 * Every handler starts here: the capability, then the nonce.
	 *
	 * @param string $nonce_action Nonce action.
	 */
	private static function guard( $nonce_action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'takeed-payment-monitor' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce_action );
	}

	/**
	 * Back to the screen the form came from, with a message.
	 *
	 * @param string $code Message code.
	 */
	private static function back( $code ) {
		$ref = wp_get_referer();
		$url = $ref ? remove_query_arg( 'takpm_msg', $ref ) : self::url();
		wp_safe_redirect( add_query_arg( 'takpm_msg', $code, $url ) );
		exit;
	}

	/**
	 * Dismiss, snooze, resolve, reopen.
	 *
	 * @param string $kind Action.
	 */
	private static function finding_action( $kind ) {
		self::guard( 'takpm_' . $kind );
		$done = array(
			'dismiss' => 'dismissed',
			'snooze'  => 'snoozed',
			'resolve' => 'resolved',
			'reopen'  => 'reopened',
		);
		$id   = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$ok   = $id && Takpm_Store::transition( $id, $kind );
		self::back( $ok ? $done[ $kind ] : 'no_change' );
	}

	/**
	 * Dismiss.
	 */
	public static function handle_dismiss() {
		self::finding_action( 'dismiss' );
	}

	/**
	 * Snooze 7 days.
	 */
	public static function handle_snooze() {
		self::finding_action( 'snooze' );
	}

	/**
	 * Mark resolved.
	 */
	public static function handle_resolve() {
		self::finding_action( 'resolve' );
	}

	/**
	 * Reopen.
	 */
	public static function handle_reopen() {
		self::finding_action( 'reopen' );
	}

	/**
	 * Scan now.
	 */
	public static function handle_scan_now() {
		self::guard( 'takpm_scan_now' );
		Takpm_Scheduler::scan_now();
		self::back( 'scan_queued' );
	}

	/**
	 * Save the settings.
	 */
	public static function handle_save_settings() {
		self::guard( 'takpm_save_settings' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$enabled = isset( $_POST['takpm_checks'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['takpm_checks'] ) ) : array();
		Takpm_Settings::update(
			array(
				'delay_minutes'   => isset( $_POST['takpm_delay_minutes'] ) ? absint( wp_unslash( $_POST['takpm_delay_minutes'] ) ) : 0,
				'warn_minutes'    => isset( $_POST['takpm_warn_minutes'] ) ? absint( wp_unslash( $_POST['takpm_warn_minutes'] ) ) : 0,
				'silence_hours'   => isset( $_POST['takpm_silence_hours'] ) ? absint( wp_unslash( $_POST['takpm_silence_hours'] ) ) : 0,
				'lookback_days'   => isset( $_POST['takpm_lookback_days'] ) ? absint( wp_unslash( $_POST['takpm_lookback_days'] ) ) : 0,
				'disabled_checks' => array_values( array_diff( Takpm_Checks::core_ids(), $enabled ) ),
				'digest_enabled'  => ! empty( $_POST['takpm_digest_enabled'] ) ? 1 : 0,
				'digest_email'    => isset( $_POST['takpm_digest_email'] ) ? sanitize_email( wp_unslash( $_POST['takpm_digest_email'] ) ) : '',
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		Takpm_Scheduler::sync_digest();
		self::back( 'saved' );
	}
}
