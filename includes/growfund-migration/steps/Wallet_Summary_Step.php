<?php
/**
 * Recalculates the totals of every wallet the migration touched.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Wallet;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Wallet_Summary_Step' ) ) {

	class Wallet_Summary_Step extends Abstract_Step {

		public function key() {
			return 'wallet_totals';
		}

		public function label() {
			return __( 'Wallet balances', 'wp-crowdfunding' );
		}

		/** Its records come from the earlier steps of the same run. */
		public function count_upfront() {
			return false;
		}

		public function batch_size() {
			return 100;
		}

		public function is_applicable() {
			return Source::has_wallet_data();
		}

		public function count_total() {
			return Id_Map::count( 'wallet_user', 'wallet' );
		}

		public function fetch_ids( $cursor, $limit ) {
			return Id_Map::target_ids( 'wallet_user', 'wallet', $cursor, $limit );
		}

		public function process( $wallet_id ) {
			Wallet::recalculate( $wallet_id );
			return self::RESULT_MIGRATED;
		}

		public function complete() {
			// The ledger now mirrors WP Crowdfunding exactly. Growfund Pro's one-time
			// sync would add earnings for every backed contribution, including those
			// that never went through a wallet, so mark it as already done — even
			// when Pro is not active yet, so activating it later does not re-sync.
			\Growfund\Supports\Option::update( Growfund::OPTION_WALLET_SYNCED, true );
			return true;
		}
	}
}
