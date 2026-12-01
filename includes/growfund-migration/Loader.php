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

			$files = array(
				'Growfund.php',
				'State.php',
				'Lock.php',
				'Id_Map.php',
				'Db.php',
				'Mail_Guard.php',
				'Count_Cache.php',
				'Source.php',
				'Users.php',
				'Wallet.php',
				'Order_Writer.php',
				'Runner.php',
				'Environment.php',
				'steps/Abstract_Step.php',
				'steps/Campaign_Step.php',
				'steps/Comment_Step.php',
				'steps/Contribution_Step.php',
				'steps/Contributor_Step.php',
				'steps/Bookmark_Step.php',
				'steps/Wallet_Deposit_Step.php',
				'steps/Wallet_Withdrawal_Step.php',
				'steps/Wallet_Summary_Step.php',
				'removal/Remove_Orders_Step.php',
				'removal/Remove_Wallet_Posts_Step.php',
				'removal/Remove_Products_Step.php',
				'removal/Remove_User_Meta_Step.php',
				'removal/Remove_Settings_Step.php',
				'Migration.php',
				'Mode_Lock.php',
				'Removal.php',
				'Migration_Controller.php',
				'EraseCrowdfundingData.php',
			);

			foreach ( $files as $file ) {
				require_once $dir . $file;
			}

			// These extend Growfund's base DTO, so they can only be loaded once
			// Growfund is (the migration never runs without it).
			if ( Growfund::is_loaded() ) {
				foreach ( array( 'Wallet_DTO', 'Wallet_Transaction_DTO', 'Withdrawal_Request_DTO', 'Withdrawal_Item_DTO', 'Campaign_Platform_Fee_DTO', 'Bookmark_DTO' ) as $dto ) {
					require_once $dir . 'dto/' . $dto . '.php';
				}
			}

			// Applies everywhere (Growfund saves settings through its REST API too).
			Mode_Lock::register();

			if ( is_admin() ) {
				new Migration_Controller();
				new EraseCrowdfundingData();
			}
		}
	}
}
