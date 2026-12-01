<?php
/**
 * Stops every email while a migration batch runs.
 *
 * Creating orders, refunds, users and posts fires hooks that WooCommerce,
 * Growfund and other plugins use to send emails. Customers must not be
 * notified about migrated records, so mail is switched off for the duration
 * of a batch request only.
 *
 * WooCommerce usage tracking is switched off as well: on stores that opted
 * in, every migrated order's status change was reported to WooCommerce.com as
 * an admin edit (one HTTP request, ~0.1s, per order).
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Mail_Guard' ) ) {

	class Mail_Guard {

		/** @var bool */
		protected static $active = false;

		/** @var string[] */
		protected static $wc_email_filters = array();

		public static function enable() {
			if ( self::$active ) {
				return;
			}
			self::$active = true;

			// Short-circuits wp_mail() for everybody (WordPress 5.7+).
			add_filter( 'pre_wp_mail', array( __CLASS__, 'block' ), PHP_INT_MAX );
			// Never defer WooCommerce emails to the end of the request.
			add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );
			// WooCommerce decides whether to defer before the migration starts, so
			// emails may still be queued. They are sent at shutdown, after disable()
			// has run, so this filter is never removed: nothing queued during a
			// migration request is sent.
			add_filter( 'woocommerce_allow_send_queued_transactional_email', '__return_false', PHP_INT_MAX );
			// Make every WooCommerce email report itself as disabled.
			add_filter( 'woocommerce_email_enabled_new_order', '__return_false', PHP_INT_MAX );
			// WooCommerce Tracks (WC_Site_Tracking::is_tracking_enabled()).
			add_filter( 'woocommerce_apply_user_tracking', '__return_false', PHP_INT_MAX );
			add_filter( 'woocommerce_apply_tracking', '__return_false', PHP_INT_MAX );

			if ( function_exists( 'WC' ) && WC() ) {
				$mailer = WC()->mailer();
				foreach ( (array) $mailer->get_emails() as $email ) {
					if ( ! empty( $email->id ) ) {
						$hook                     = 'woocommerce_email_enabled_' . $email->id;
						self::$wc_email_filters[] = $hook;
						add_filter( $hook, '__return_false', PHP_INT_MAX );
					}
				}
			}
		}

		public static function disable() {
			if ( ! self::$active ) {
				return;
			}
			remove_filter( 'pre_wp_mail', array( __CLASS__, 'block' ), PHP_INT_MAX );
			remove_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );
			remove_filter( 'woocommerce_email_enabled_new_order', '__return_false', PHP_INT_MAX );
			remove_filter( 'woocommerce_apply_user_tracking', '__return_false', PHP_INT_MAX );
			remove_filter( 'woocommerce_apply_tracking', '__return_false', PHP_INT_MAX );
			foreach ( self::$wc_email_filters as $hook ) {
				remove_filter( $hook, '__return_false', PHP_INT_MAX );
			}
			self::$wc_email_filters = array();
			self::$active           = false;
		}

		/**
		 * pre_wp_mail callback: a non-null value makes wp_mail() return it
		 * without sending.
		 *
		 * @return bool
		 */
		public static function block() {
			return false;
		}
	}
}
