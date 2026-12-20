<?php
/**
 * Plugin bootstrap.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Activation, deactivation and hook registration.
 */
final class Takpm_Plugin {

	/**
	 * Activation: the findings table.
	 */
	public static function activate() {
		Takpm_Store::install();
	}

	/**
	 * Deactivation: no background action is left behind. The findings table keeps its rows for a later activation.
	 */
	public static function deactivate() {
		Takpm_Scheduler::unschedule_all();
	}

	/**
	 * Boots the plugin when WooCommerce is there.
	 */
	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		if ( get_option( Takpm_Store::DB_VERSION_OPTION ) !== Takpm_Store::DB_VERSION ) {
			Takpm_Store::install();
		}
		Takpm_Scheduler::init();
		Takpm_Admin::init();
	}
}
