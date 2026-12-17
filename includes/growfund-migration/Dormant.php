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

		public static function boot() {
			require_once WPCF_DIR_PATH . 'includes/growfund-migration/Loader.php';

			// After Growfund has booted, as the screen and the removal use its classes.
			add_action( 'plugins_loaded', array( self::class, 'load' ), Loader::PRIORITY );
		}

		public static function load() {
			Loader::load();

			require_once WPCF_DIR_PATH . 'includes/Initial_Setup.php';
			require_once WPCF_DIR_PATH . 'includes/MigrateIntoGrowfund.php';
			new \WPCF\MigrateIntoGrowfund();
		}
	}
}
