<?php
/**
 * Recalculates the totals of every wallet the migration touched: one
 * set-based UPDATE per batch of wallets.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Writers\Wallet_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Wallet_Summary_Step' ) ) {

	class Wallet_Summary_Step extends Abstract_Step {

		public function key() {
			return 'wallet_totals';
		}

		public function label() {
			return __( 'Wallet balances', 'wp-crowdfunding' );
		}

		/** Its records come from the wallet steps. */
		public function count_upfront() {
			return false;
		}

		public function is_derived() {
			return true;
		}

		public function batch_size() {
			return 500;
		}

		public function is_applicable() {
			return Source::has_wallet_data();
		}

		public function tables() {
			return array( Growfund::TABLE_WALLETS );
		}

		public function count_total() {
			return Id_Map::count( Id_Map::WALLET );
		}

		/** Keys are user IDs (the map's source side), walked in order. */
		public function next_ids( $cursor, $limit ) {
			return Db::int_col(
				'SELECT source_id FROM ' . Id_Map::table() . ' WHERE entity = :entity AND source_id > :cursor ORDER BY source_id ASC LIMIT ' . (int) $limit,
				array(
					'entity' => Id_Map::WALLET,
					'cursor' => (int) $cursor,
				)
			);
		}

		public function process( array $ids ) {
			$wallets = Id_Map::targets( Id_Map::WALLET, $ids );
			Wallet_Writer::recalculate( $this->ctx, array_values( $wallets ) );
			$result = new Batch_Result();
			return $result->migrated( count( $wallets ) )->skipped( count( $ids ) - count( $wallets ) );
		}

		public function complete() {
			// The ledger now mirrors WP Crowdfunding exactly. Growfund Pro's one-time
			// sync would add earnings for every backed contribution, including those
			// that never went through a wallet, so it is marked as already done.
			Db::execute(
				'INSERT INTO ' . Db::table( 'options' ) . ' (option_name, option_value, autoload) VALUES (:name, :value, :autoload)
				ON DUPLICATE KEY UPDATE option_value = :value2',
				array(
					'name'     => Growfund::OPTION_WALLET_SYNCED,
					'value'    => '1',
					'autoload' => 'yes',
					'value2'   => '1',
				)
			);
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( Growfund::OPTION_WALLET_SYNCED, 'options' );
		}
	}
}
