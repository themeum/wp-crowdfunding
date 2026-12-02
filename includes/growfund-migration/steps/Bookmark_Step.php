<?php
/**
 * Loved campaigns (user meta loved_campaign_ids) → Growfund bookmarks.
 *
 * The step walks the usermeta rows; each row (one user's list) is one unit:
 * migrated when its bookmarks were written, skipped when it has none to
 * migrate (no such user, no crowdfunding products), failed when a loved
 * campaign is not in Growfund yet. Per batch: the rows, one user existence
 * query, one campaign map query and one bulk INSERT (the (campaign_id,
 * user_id) unique key makes it idempotent, so the step can run again).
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
use WPCF\Growfund_Migration\Writers\User_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Bookmark_Step' ) ) {

	class Bookmark_Step extends Abstract_Step {

		public function key() {
			return 'bookmarks';
		}

		public function label() {
			return __( 'Bookmarks', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 500;
		}

		public function tables() {
			return array( Growfund::TABLE_BOOKMARKS );
		}

		/** Lists change in place, and inserting is idempotent: a sync goes through every row. */
		public function rerun_on_sync() {
			return true;
		}

		/** Counted when reached: one indexed COUNT, no row is decoded. */
		public function count_upfront() {
			return false;
		}

		/** loved_campaign_ids rows (one per user). */
		public function count_total() {
			return (int) Db::scalar(
				'SELECT COUNT(*) FROM ' . Db::table( 'usermeta' ) . ' WHERE meta_key = :key',
				array( 'key' => 'loved_campaign_ids' )
			);
		}

		public function next_ids( $cursor, $limit ) {
			return Source::bookmark_row_ids( $cursor, $limit );
		}

		/**
		 * Crowdfunding products loved by existing users.
		 *
		 * @param object[] $rows        usermeta rows.
		 * @param bool     $only_mapped Keep only products that have a Growfund campaign.
		 * @return array<int, int[]> umeta_id => product IDs.
		 */
		protected function pairs( array $rows, $only_mapped ) {
			$users    = array();
			$products = array();
			$lists    = array();
			foreach ( $rows as $row ) {
				$list = array_values( array_unique( array_filter( array_map( 'absint', Source::json( $row->meta_value ) ) ) ) );
				$lists[ (int) $row->umeta_id ] = array(
					'user'     => (int) $row->user_id,
					'products' => $list,
				);
				$users[]  = (int) $row->user_id;
				$products = array_merge( $products, $list );
			}
			$existing     = User_Writer::existing( $users );
			$crowdfunding = Source::crowdfunding_products( $products );

			$out = array();
			foreach ( $lists as $umeta_id => $entry ) {
				if ( ! isset( $existing[ $entry['user'] ] ) ) {
					$out[ $umeta_id ] = array();
					continue;
				}
				$out[ $umeta_id ] = array_values(
					array_filter(
						$entry['products'],
						function ( $product_id ) use ( $crowdfunding ) {
							return isset( $crowdfunding[ $product_id ] );
						}
					)
				);
			}
			return $out;
		}

		public function process( array $ids ) {
			$result = new Batch_Result();
			$rows   = Db::select(
				'SELECT umeta_id, user_id, meta_value FROM ' . Db::table( 'usermeta' ) . ' WHERE umeta_id IN (' . Db::id_list( $ids ) . ') AND meta_key = :key',
				array( 'key' => 'loved_campaign_ids' )
			);
			// Rows deleted since they were listed.
			$result->skipped( count( $ids ) - count( $rows ) );
			if ( ! $rows ) {
				return $result;
			}
			$users = array();
			foreach ( $rows as $row ) {
				$users[ (int) $row->umeta_id ] = (int) $row->user_id;
			}

			$pairs    = $this->pairs( $rows, true );
			$products = array();
			foreach ( $pairs as $list ) {
				$products = array_merge( $products, $list );
			}
			$campaigns = Id_Map::targets( Id_Map::CAMPAIGN, $products );

			$insert = array();
			$now    = $this->ctx->now();
			foreach ( $pairs as $umeta_id => $list ) {
				if ( ! $list ) {
					$result->skipped(); // No such user, or no crowdfunding products.
					continue;
				}
				// A loved campaign that exists but is not in Growfund (its migration
				// failed): the whole list waits for Retry, so nothing is lost.
				foreach ( $list as $product_id ) {
					if ( ! isset( $campaigns[ $product_id ] ) ) {
						/* translators: %d: product ID */
						$result->fail( $umeta_id, sprintf( __( 'Campaign #%d has not been migrated yet.', 'wp-crowdfunding' ), $product_id ) );
						continue 2;
					}
				}
				foreach ( $list as $product_id ) {
					$insert[ $campaigns[ $product_id ] . ':' . $users[ $umeta_id ] ] = array( $campaigns[ $product_id ], $users[ $umeta_id ], $now );
				}
				$result->migrated();
			}
			// Already bookmarked in Growfund (or a retried batch): kept as is.
			Db::insert_rows( Growfund::TABLE_BOOKMARKS, array( 'campaign_id', 'user_id', 'created_at' ), array_values( $insert ), true );
			return $result;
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
