<?php
/**
 * Loads the WP Crowdfunding → Growfund migration.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Loader' ) ) {

	class Loader {

		/**
		 * plugins_loaded priority. Growfund boots at the default priority (10),
		 * so loading later guarantees its classes (QueryBuilder, services, DTOs)
		 * are available to the migration.
		 */
		const PRIORITY = 20;

		/** @var bool */
		protected static $loaded = false;

		public static function load() {
			if ( self::$loaded ) {
				return;
			}
			self::$loaded = true;

			$dir = __DIR__ . '/';

			// Always: cheap classes the admin notice, settings tab and mode lock use.
			foreach ( array( 'Growfund.php', 'Mode_Lock.php', 'Migration.php', 'Removal.php', 'Rollback.php', 'Environment.php', 'Source.php', 'Hidden_Originals.php', 'Migration_Controller.php', 'EraseCrowdfundingData.php' ) as $file ) {
				require_once $dir . $file;
			}

			// The engine: plain classes, they only touch Growfund's classes when
			// they run (and the migration never runs without Growfund).
			$engine = array(
				'core/Migration_Exception.php',
				'core/Lease_Lost_Exception.php',
				'core/Db.php',
				'core/Schema.php',
				'core/Job_Store.php',
				'core/Id_Map.php',
				'core/Batch_Result.php',
				'core/Cache.php',
				'core/Context.php',
				'core/Abstract_Step.php',
				'core/Runner.php',
				'core/Map_Rebuilder.php',
				'writers/Meta_Writer.php',
				'writers/Post_Writer.php',
				'writers/Term_Writer.php',
				'writers/User_Writer.php',
				'writers/Wallet_Writer.php',
				'orders/Order_Record.php',
				'orders/Order_Storage_Strategy_Interface.php',
				'orders/Order_Items.php',
				'orders/Order_Carry_Over.php',
				'orders/Hpos_Order_Storage_Strategy.php',
				'orders/Legacy_Order_Storage_Strategy.php',
				'orders/Synchronized_Order_Storage_Strategy.php',
				'orders/Order_Storage_Strategy_Resolver.php',
				'sync/Status_Sync.php',
				'steps/Campaign_Step.php',
				'steps/Comment_Step.php',
				'steps/Contribution_Step.php',
				'steps/Contribution_Status_Step.php',
				'steps/Contributor_Step.php',
				'steps/Profile_Step.php',
				'steps/Bookmark_Step.php',
				'steps/Wallet_Deposit_Step.php',
				'steps/Wallet_Withdrawal_Step.php',
				'steps/Withdrawal_Status_Step.php',
				'steps/Wallet_Summary_Step.php',
				'removal/Remove_Orders_Step.php',
				'removal/Remove_Wallet_Posts_Step.php',
				'removal/Remove_Products_Step.php',
				'removal/Remove_User_Meta_Step.php',
				'removal/Remove_Settings_Step.php',
			);
			foreach ( $engine as $file ) {
				require_once $dir . $file;
			}

			// Extends Growfund's base DTO, so it can only be loaded once Growfund is.
			if ( Growfund::is_loaded() ) {
				require_once $dir . 'dto/Campaign_Platform_Fee_DTO.php';
			}

			// Applies everywhere (Growfund saves settings through its REST API too).
			Mode_Lock::register();

			// A migrated order is listed once: the original stays out of WooCommerce's lists until it is deleted.
			if ( Growfund::is_loaded() ) {
				Hidden_Originals::register();
			}

			if ( is_admin() ) {
				new Migration_Controller();
				new EraseCrowdfundingData();
			}
		}
	}
}
