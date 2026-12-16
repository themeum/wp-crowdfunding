<?php
/**
 * Removal: WP Crowdfunding Pro wallet deposit and withdrawal posts, with
 * their meta, but only those the migration (or the last sync) went through:
 * IDs up to the cursor its wallet steps stopped at. Anything created later is
 * kept until a sync brings it over.
 *
 * A withdrawal marked paid since it was migrated is approved in Growfund
 * first, so no status change is lost.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Removal;

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Migration;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Sync\Status_Sync;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal\Remove_Wallet_Posts_Step' ) ) {

	class Remove_Wallet_Posts_Step extends Abstract_Step {

		public function key() {
			return 'wallet_posts';
		}

		public function label() {
			return __( 'Wallet deposits & withdrawals', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 500;
		}

		public function tables() {
			return array( 'posts', 'postmeta' );
		}

		/**
		 * Highest migrated ID per wallet post type.
		 *
		 * @return array{deposit: int, withdraw: int}
		 */
		public static function limits() {
			$cursors = Migration::cursors();
			return array(
				'deposit'  => isset( $cursors['wallet_deposits'] ) ? (int) $cursors['wallet_deposits'] : 0,
				'withdraw' => isset( $cursors['wallet_withdrawals'] ) ? (int) $cursors['wallet_withdrawals'] : 0,
			);
		}

		/**
		 * @return array{0: string, 1: array} WHERE clause and bindings.
		 */
		protected static function where() {
			$limits = self::limits();
			return array(
				'( ( post_type = :t1 AND ID <= :l1 ) OR ( post_type = :t2 AND ID <= :l2 ) )',
				array(
					't1' => Source::DEPOSIT_POST_TYPE,
					'l1' => $limits['deposit'],
					't2' => Source::WITHDRAW_POST_TYPE,
					'l2' => $limits['withdraw'],
				),
			);
		}

		public static function count_removable() {
			list( $where, $bindings ) = self::where();
			return (int) Db::scalar( 'SELECT COUNT(*) FROM ' . Db::table( 'posts' ) . " WHERE {$where}", $bindings );
		}

		public function count_total() {
			return self::count_removable();
		}

		public function next_ids( $cursor, $limit ) {
			list( $where, $bindings ) = self::where();
			$bindings['cursor']       = (int) $cursor;
			return Db::int_col( 'SELECT ID FROM ' . Db::table( 'posts' ) . " WHERE {$where} AND ID > :cursor ORDER BY ID ASC LIMIT " . (int) $limit, $bindings );
		}

		public function process( array $ids ) {
			$result = new Batch_Result();

			list( $where, $bindings ) = self::where();
			$ids                      = Db::int_col( 'SELECT ID FROM ' . Db::table( 'posts' ) . ' WHERE ID IN (' . Db::id_list( $ids ) . ") AND {$where}", $bindings );
			if ( ! $ids ) {
				return $result;
			}
			Status_Sync::withdrawals( $this->ctx, $ids );

			Db::delete_in( 'postmeta', 'post_id', $ids );
			$deleted = Db::delete_in( 'posts', 'ID', $ids );
			return $result->migrated( $deleted )->skipped( count( $ids ) - $deleted );
		}
	}
}
