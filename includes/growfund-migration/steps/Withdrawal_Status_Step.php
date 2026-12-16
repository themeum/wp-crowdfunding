<?php
/**
 * Sync run only: withdrawal requests marked paid in WP Crowdfunding after
 * they were migrated → approved in Growfund, with the wallet transactions
 * Growfund Pro writes when it approves one.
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
use WPCF\Growfund_Migration\Sync\Status_Sync;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Withdrawal_Status_Step' ) ) {

	class Withdrawal_Status_Step extends Abstract_Step {

		public function key() {
			return 'withdrawal_status';
		}

		public function label() {
			return __( 'Withdrawal status changes', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 300;
		}

		public function is_applicable() {
			return $this->ctx->is_sync() && Source::count_wallet_posts( Source::WITHDRAW_POST_TYPE ) > 0;
		}

		public function count_upfront() {
			return false;
		}

		public function rerun_on_sync() {
			return true;
		}

		public function tables() {
			return array( Growfund::TABLE_WITHDRAWAL_REQUESTS, Growfund::TABLE_WALLET_TRANSACTIONS, Growfund::TABLE_WALLETS );
		}

		public function count_total() {
			return Id_Map::count( Id_Map::WITHDRAWAL );
		}

		public function next_ids( $cursor, $limit ) {
			return Db::int_col(
				'SELECT source_id FROM ' . Id_Map::table() . ' WHERE entity = :entity AND source_id > :cursor ORDER BY source_id ASC LIMIT ' . (int) $limit,
				array(
					'entity' => Id_Map::WITHDRAWAL,
					'cursor' => (int) $cursor,
				)
			);
		}

		public function process( array $ids ) {
			$result  = new Batch_Result();
			$updated = Status_Sync::withdrawals( $this->ctx, $ids );
			return $result->migrated( $updated )->skipped( count( $ids ) - $updated );
		}

		public function verification() {
			$progress = $this->ctx->job->step( $this->key() );
			return array(
				'label'    => $this->label(),
				'source'   => (int) $progress['total'],
				'migrated' => (int) $progress['migrated'],
				'skipped'  => (int) $progress['skipped'],
			);
		}
	}
}
