<?php
/**
 * Loved campaigns (user meta loved_campaign_ids) → Growfund bookmarks.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use Growfund\Constants\Tables;
use WPCF\Growfund_Migration\Db;
use WPCF\Growfund_Migration\DTO\Bookmark_DTO;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Source;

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
			return 100;
		}

		/**
		 * Loved campaigns in WP Crowdfunding: distinct (user, crowdfunding
		 * product) pairs of existing users. This is the unit the step counts;
		 * it walks one usermeta row (one user's list) at a time.
		 */
		public function count_total() {
			$total = 0;
			$this->each_row(
				function ( $row ) use ( &$total ) {
					$total += count( $this->loved_products( $row ) );
				}
			);
			return $total;
		}

		/**
		 * Call $callback for every loved_campaign_ids row, read in chunks
		 * (one query per chunk, not one per row; memory stays flat).
		 *
		 * @param callable $callback Receives the row {umeta_id, user_id, meta_value}.
		 * @return void
		 */
		protected function each_row( callable $callback ) {
			$cursor = 0;
			do {
				$rows = Source::bookmark_rows( $cursor, 500 );
				foreach ( $rows as $row ) {
					$callback( $row );
					$cursor = (int) $row->umeta_id;
				}
			} while ( count( $rows ) === 500 );
		}

		/**
		 * In bookmarks: each usermeta row (one user's list) holds several.
		 */
		public function live_counts( $cursor, array $failed_ids ) {
			$failed_ids = array_map( 'intval', $failed_ids );
			$total      = 0;
			$processed  = 0;
			$migrated   = 0;
			$failed     = 0;

			$this->each_row(
				function ( $row ) use ( $cursor, $failed_ids, &$total, &$processed, &$migrated, &$failed ) {
					$umeta_id = (int) $row->umeta_id;
					$products = $this->loved_products( $row );
					$units    = count( $products );
					$total   += $units;
					if ( ! $units || $umeta_id > (int) $cursor ) {
						return;
					}
					$processed += $units;
					if ( in_array( $umeta_id, $failed_ids, true ) ) {
						$failed += $units;
						return;
					}
					$keys = array();
					foreach ( $products as $product_id ) {
						$keys[] = (int) $row->user_id . ':' . $product_id;
					}
					$migrated += count( Id_Map::get_many( 'bookmark', $keys, 'bookmark' ) );
				}
			);

			return self::counts_from( $total, $processed, $migrated, $failed );
		}

		public function fetch_ids( $cursor, $limit ) {
			return Source::bookmark_meta_ids( $cursor, $limit );
		}

		public function count_migrated() {
			return Id_Map::count( 'bookmark', 'bookmark' );
		}

		/**
		 * One user's loved crowdfunding products (one bookmark each).
		 *
		 * @param object|null $row usermeta row {user_id, meta_value}.
		 * @return int[] Product IDs; empty when the user no longer exists.
		 */
		protected function loved_products( $row ) {
			static $campaign_products = null;
			if ( null === $campaign_products ) {
				$campaign_products = array_flip( Source::campaign_ids( 0, PHP_INT_MAX ) );
			}
			if ( ! $row || ! get_userdata( (int) $row->user_id ) ) {
				return array();
			}
			return array_values(
				array_filter(
					array_unique( array_map( 'absint', Source::json( $row->meta_value ) ) ),
					function ( $product_id ) use ( $campaign_products ) {
						return isset( $campaign_products[ $product_id ] );
					}
				)
			);
		}

		/**
		 * @return array{migrated?: int, skipped?: int} Bookmarks migrated/skipped.
		 */
		public function process( $umeta_id ) {
			$row         = Source::bookmark_meta( $umeta_id );
			$product_ids = $this->loved_products( $row );
			if ( ! $product_ids ) {
				return array(); // Nothing to migrate, and nothing counted.
			}

			// Product ID => Growfund campaign ID, for the migrated ones.
			$campaigns = Id_Map::get_many( 'campaign', $product_ids, 'campaign' );
			$user_id   = (int) $row->user_id;

			foreach ( $campaigns as $product_id => $campaign_id ) {
				$existing = Growfund::query()->table( Tables::BOOKMARKS )
					->select( array( 'ID' ) )
					->where( 'user_id', $user_id )
					->where( 'campaign_id', (int) $campaign_id )
					->first();

				// Already bookmarked (a retry, or bookmarked in Growfund since): map it as is.
				$bookmark_id = $existing ? (int) $existing->ID : Db::insert(
					Tables::BOOKMARKS,
					Bookmark_DTO::from_array(
						array(
							'user_id'     => $user_id,
							'campaign_id' => (int) $campaign_id,
							'created_at'  => Growfund::now(),
						)
					)
				);

				Id_Map::add( 'bookmark', $user_id . ':' . $product_id, 'bookmark', $bookmark_id );
			}

			return array(
				self::RESULT_MIGRATED => count( $campaigns ),
				// Loved campaigns whose campaign did not make it into Growfund.
				self::RESULT_SKIPPED  => count( $product_ids ) - count( $campaigns ),
			);
		}
	}
}
