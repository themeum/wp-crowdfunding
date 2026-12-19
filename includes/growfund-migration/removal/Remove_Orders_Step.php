<?php
/**
 * Deletes original WP Crowdfunding orders that have a Growfund copy, with
 * their items and analytics rows. Their refunds and notes are handed to the
 * Growfund copy first (see Order_Carry_Over).
 *
 * Walks the Growfund copies (orders carrying _wpcf_source_order_id) in ID
 * order, so it needs no ID map. The copies are never touched. Orders that also
 * contain other products are kept (they belong to the shop).
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Removal;

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Orders\Order_Carry_Over;
use WPCF\Growfund_Migration\Orders\Order_Items;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Steps\Contribution_Step;
use WPCF\Growfund_Migration\Sync\Status_Sync;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal\Remove_Orders_Step' ) ) {

	class Remove_Orders_Step extends Abstract_Step {

		/** @var array<int, string> Copy ID => source order ID, for the current batch. */
		protected $batch = array();

		public function key() {
			return 'orders';
		}

		public function label() {
			return __( 'Original orders', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 200;
		}

		public function tables() {
			return array( 'posts', 'postmeta', 'wc_orders', 'wc_orders_meta', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'comments' );
		}

		public function count_total() {
			return $this->ctx->orders()->count_with_meta( Contribution_Step::SOURCE_ORDER_META );
		}

		/** Keys are the Growfund copies' order IDs. */
		public function next_ids( $cursor, $limit ) {
			$this->batch = $this->ctx->orders()->orders_with_meta( Contribution_Step::SOURCE_ORDER_META, $cursor, $limit );
			return array_keys( $this->batch );
		}

		public function process( array $ids ) {
			$result  = new Batch_Result();
			$storage = $this->ctx->orders();
			$batch   = array_intersect_key( $this->batch, array_flip( $ids ) );
			if ( count( $batch ) !== count( $ids ) ) {
				$batch = $storage->meta_values( $ids, Contribution_Step::SOURCE_ORDER_META );
			}

			$sources = array();
			foreach ( $batch as $source_id ) {
				$sources[] = (int) $source_id;
			}
			$orders = $storage->load( $sources );
			$items  = Order_Items::load( array_keys( $orders ), array( 'line_item' ) );

			$products = array();
			foreach ( $items as $order_items ) {
				foreach ( $order_items as $item ) {
					if ( ! empty( $item['meta']['_product_id'] ) ) {
						$products[] = (int) $item['meta']['_product_id'];
					}
				}
			}
			$crowdfunding = Source::crowdfunding_products( $products );
			$existing     = $this->existing_products( $products );

			$delete = array();
			foreach ( $ids as $copy_id ) {
				$source_id = isset( $batch[ $copy_id ] ) ? (int) $batch[ $copy_id ] : 0;
				$order     = isset( $orders[ $source_id ] ) ? $orders[ $source_id ] : null;
				if ( ! $order || Contribution_Step::CREATED_VIA === $order->created_via ) {
					$result->skipped(); // Already gone, or a Growfund copy: never deleted.
					continue;
				}
				$mixed = false;
				foreach ( isset( $items[ $source_id ] ) ? $items[ $source_id ] : array() as $item ) {
					$pid = isset( $item['meta']['_product_id'] ) ? (int) $item['meta']['_product_id'] : 0;
					if ( $pid && isset( $existing[ $pid ] ) && ! isset( $crowdfunding[ $pid ] ) ) {
						$mixed = true;
						break;
					}
				}
				if ( $mixed ) {
					$result->skipped(); // Also contains other products: kept.
					continue;
				}
				$delete[] = $source_id;
			}

			if ( $delete ) {
				// A status changed since the order was migrated (paid, refunded...)
				// goes to its Growfund copy before the original is gone.
				Status_Sync::orders( $this->ctx, $delete );
				// Refunds and notes belong to the order's history: they move to the
				// Growfund copy instead of going with the original.
				$copies = array();
				foreach ( $ids as $copy_id ) {
					$source_id = isset( $batch[ $copy_id ] ) ? (int) $batch[ $copy_id ] : 0;
					if ( in_array( $source_id, $delete, true ) ) {
						$copies[ $source_id ] = (int) $copy_id;
					}
				}
				Order_Carry_Over::run( $storage, $copies );
				Order_Items::delete_for_orders( $delete );
				$storage->delete( $delete );
				$result->migrated( count( $delete ) );
			}
			return $result;
		}

		protected function existing_products( array $ids ) {
			$ids = array_values( array_unique( array_filter( $ids ) ) );
			$out = array();
			if ( $ids ) {
				foreach ( \WPCF\Growfund_Migration\Core\Db::int_col( 'SELECT ID FROM ' . \WPCF\Growfund_Migration\Core\Db::table( 'posts' ) . ' WHERE ID IN (' . \WPCF\Growfund_Migration\Core\Db::id_list( $ids ) . ')' ) as $id ) {
					$out[ $id ] = true;
				}
			}
			return $out;
		}
	}
}
