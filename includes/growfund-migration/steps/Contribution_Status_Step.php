<?php
/**
 * Sync run only: orders whose status changed in WooCommerce after they were
 * migrated (paid, completed, refunded, cancelled later) → the same status on
 * their Growfund order and contribution.
 *
 * Walks the contribution map; per batch, two status reads and a few bulk
 * updates.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Sync\Status_Sync;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Contribution_Status_Step' ) ) {

	class Contribution_Status_Step extends Abstract_Step {

		public function key() {
			return 'contribution_status';
		}

		public function label() {
			return __( 'Order status changes', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 500;
		}

		public function is_applicable() {
			return $this->ctx->is_sync();
		}

		public function count_upfront() {
			return false;
		}

		public function rerun_on_sync() {
			return true;
		}

		public function tables() {
			return array( 'wc_orders', 'posts', 'growfund_pledges', 'growfund_donations' );
		}

		public function count_total() {
			return Id_Map::count( Id_Map::CONTRIBUTION );
		}

		public function next_ids( $cursor, $limit ) {
			return Db::int_col(
				'SELECT source_id FROM ' . Id_Map::table() . ' WHERE entity = :entity AND source_sub = 0 AND source_id > :cursor ORDER BY source_id ASC LIMIT ' . (int) $limit,
				array(
					'entity' => Id_Map::CONTRIBUTION,
					'cursor' => (int) $cursor,
				)
			);
		}

		public function process( array $ids ) {
			$result  = new Batch_Result();
			$updated = Status_Sync::orders( $this->ctx, $ids );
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
