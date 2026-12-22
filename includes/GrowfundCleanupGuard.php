<?php

namespace WPCF;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPCF\GrowfundCleanupGuard' ) ) {
	/**
	 * Extra protection for the requests that permanently delete the original data after a migration.
	 * Runs before the migration's own handlers (which check the nonce and the confirmation word),
	 * so it holds however a request is made.
	 */
	class GrowfundCleanupGuard {

		const LOG_OPTION = 'wpcf_gf_cleanup_log';

		public function __construct() {
			add_action( 'wp_ajax_wpcf_gf_removal_start', array( $this, 'guard_start' ), 1 );
			add_action( 'wp_ajax_wpcf_gf_removal_batch', array( $this, 'guard_permission' ), 1 );
			// Going back deletes orders too.
			add_action( 'wp_ajax_wpcf_gf_rollback_start', array( $this, 'guard_permission' ), 1 );
			add_action( 'wp_ajax_wpcf_gf_rollback_batch', array( $this, 'guard_permission' ), 1 );
			add_action( 'wp_ajax_wpcf_gf_deactivate_crowdfunding', array( $this, 'guard_permission' ), 1 );
		}

		/** Only someone who could delete each of these things by hand may delete them in bulk. */
		public static function allowed() {
			foreach ( array( 'manage_options', 'delete_others_shop_orders', 'delete_others_products', 'delete_users' ) as $capability ) {
				if ( ! current_user_can( $capability ) ) {
					return false;
				}
			}
			return true;
		}

		public function guard_permission() {
			if ( ! self::allowed() ) {
				wp_send_json_error( array( 'message' => __( 'Only a full administrator can do this.', 'wp-crowdfunding' ) ), 403 );
			}
		}

		/** Keep a record of who asked for the deletion, and when. */
		public function guard_start() {
			$this->guard_permission();
			check_ajax_referer( 'wpcf_growfund_migration', 'nonce' );

			$user  = wp_get_current_user();
			$log   = (array) get_option( self::LOG_OPTION, array() );
			$log[] = array(
				'user'  => $user->ID,
				'login' => $user->user_login,
				'time'  => time(),
			);
			update_option( self::LOG_OPTION, array_slice( $log, -20 ), false );
		}
	}
}
