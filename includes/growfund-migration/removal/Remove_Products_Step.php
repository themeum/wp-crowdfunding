<?php
/**
 * Deletes crowdfunding products that have a Growfund campaign, with their
 * meta, term links, reviews, revisions and WooCommerce lookup rows.
 *
 * Media is kept (the campaigns use the same attachments): attachments of a
 * deleted product are detached, as wp_delete_post() does.
 *
 * Which products have a campaign is read from the ID map (kept since the
 * migration, or rebuilt from the campaigns' _wpcf_source_id meta when the
 * removal starts; see Map_Rebuilder). Products without one are kept.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Removal;

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Cache;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Source;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal\Remove_Products_Step' ) ) {

	class Remove_Products_Step extends Abstract_Step {

		public function key() {
			return 'products';
		}

		public function label() {
			return __( 'Crowdfunding products', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 200;
		}

		public function tables() {
			return array( 'posts', 'postmeta', 'term_relationships', 'comments', 'commentmeta' );
		}

		public function count_total() {
			return Source::count_campaigns();
		}

		public function next_ids( $cursor, $limit ) {
			return Source::campaign_ids( $cursor, $limit );
		}

		public function process( array $ids ) {
			$result    = new Batch_Result();
			$campaigns = Id_Map::targets( Id_Map::CAMPAIGN, $ids );
			$delete    = array();
			foreach ( $ids as $id ) {
				if ( isset( $campaigns[ $id ] ) ) {
					$delete[] = $id;
				} else {
					$result->skipped(); // No Growfund campaign: the product is kept.
				}
			}
			if ( ! $delete ) {
				return $result;
			}

			$posts = Db::table( 'posts' );
			$list  = Db::id_list( $delete );

			// Variations and revisions go with the product.
			$children = Db::int_col(
				"SELECT ID FROM {$posts} WHERE post_parent IN ({$list}) AND post_type IN (:t1, :t2)",
				array(
					't1' => 'product_variation',
					't2' => 'revision',
				)
			);
			$all = array_merge( $delete, $children );

			// Attachments stay (campaigns use them), detached from the product.
			Db::execute( "UPDATE {$posts} SET post_parent = 0 WHERE post_parent IN ({$list}) AND post_type = :type", array( 'type' => 'attachment' ) );

			Db::execute(
				'DELETE cm FROM ' . Db::table( 'commentmeta' ) . ' cm INNER JOIN ' . Db::table( 'comments' ) . " c ON c.comment_ID = cm.comment_id WHERE c.comment_post_ID IN ({$list})"
			);
			Db::delete_in( 'comments', 'comment_post_ID', $delete );

			// Term links; the affected terms are recounted when the step completes.
			Db::delete_in( 'term_relationships', 'object_id', $all );
			foreach ( array( 'wc_product_meta_lookup', 'wc_product_attributes_lookup' ) as $lookup ) {
				if ( \WPCF\Growfund_Migration\Orders\Order_Items::has_table( $lookup ) ) {
					Db::delete_in( $lookup, 'wc_product_attributes_lookup' === $lookup ? 'product_or_parent_id' : 'product_id', $all );
				}
			}
			Db::delete_in( 'postmeta', 'post_id', $all );
			Db::delete_in( 'posts', 'ID', $all );

			Cache::posts( $all );
			return $result->migrated( count( $delete ) );
		}

		/**
		 * Recount the product taxonomies the deleted products used.
		 */
		public function complete() {
			$tt = Db::table( 'term_taxonomy' );
			Db::execute(
				"UPDATE {$tt} tt SET tt.count = ( SELECT COUNT(*) FROM " . Db::table( 'term_relationships' ) . " tr WHERE tr.term_taxonomy_id = tt.term_taxonomy_id )
				WHERE tt.taxonomy IN (:t1, :t2, :t3, :t4)",
				array(
					't1' => 'product_cat',
					't2' => 'product_tag',
					't3' => 'product_type',
					't4' => 'product_visibility',
				)
			);
			Cache::terms( array() );
		}
	}
}
