<?php
/**
 * What is left of WP Crowdfunding once a site is on Growfund.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Dormant' ) ) {

	/**
	 * With the migration finished and Growfund active, the plugin behaves as if it were switched off:
	 * no menus, shortcodes, templates or product type, so Growfund's handling of old links applies.
	 * Only the "Delete old data" screen and the requests behind it remain. Switching Growfund off
	 * brings the whole plugin back.
	 */
	class Dormant {

		public static function should_run() {
			return get_option( 'wpcf_growfund_migration_completed_at' )
				&& is_plugin_active( 'growfund/growfund.php' )
				&& ( is_plugin_active( 'woocommerce/woocommerce.php' ) || is_plugin_active_for_network( 'woocommerce/woocommerce.php' ) );
		}

		const PRO = 'wp-crowdfunding-pro/wp-crowdfunding-pro.php';

		/** Set once Pro has been switched off here, so the result screen can say so after a reload. */
		const PRO_OPTION = 'wpcf_growfund_pro_retired';

		/**
		 * WP Crowdfunding Pro builds on this plugin, which no longer loads. Left active (or switched
		 * on again later) it calls wpcf_function() and takes the whole site down. So it is switched
		 * off here, and for the rest of this request, as Pro is loaded after this plugin, a stand-in
		 * answers so that Pro's own start-up does not fail.
		 */
		public static function retire_pro() {
			if ( ! is_plugin_active( self::PRO ) ) {
				return;
			}
			deactivate_plugins( self::PRO, true );
			update_option( self::PRO_OPTION, 1, false );
			set_transient( 'wpcf_pro_retired', 1, HOUR_IN_SECONDS );

			if ( ! function_exists( 'wpcf_function' ) ) {
				require_once WPCF_DIR_PATH . 'includes/growfund-migration/dormant-function.php';
			}
		}

		public static function boot() {
			self::retire_pro();
			require_once WPCF_DIR_PATH . 'includes/growfund-migration/Loader.php';

			// After Growfund has booted, as the screen and the removal use its classes.
			add_action( 'plugins_loaded', array( self::class, 'load' ), Loader::PRIORITY );
			add_action( 'admin_notices', array( self::class, 'pro_notice' ) );
		}

		public static function pro_notice() {
			if ( ! get_transient( 'wpcf_pro_retired' ) || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			delete_transient( 'wpcf_pro_retired' );
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'WP Crowdfunding Pro was switched off. This site now runs on Growfund, which replaces it.', 'wp-crowdfunding' ) . '</p></div>';
		}

		public static function load() {
			Loader::load();

			require_once WPCF_DIR_PATH . 'includes/Initial_Setup.php';
			require_once WPCF_DIR_PATH . 'includes/MigrateIntoGrowfund.php';
			new \WPCF\MigrateIntoGrowfund();
		}
	}

	/** Answers nothing, so code that calls wpcf_function() while this plugin is quiet gets null, not an error. */
	class Dormant_Functions {
		public function __call( $name, $arguments ) {
			return null;
		}
	}
}
