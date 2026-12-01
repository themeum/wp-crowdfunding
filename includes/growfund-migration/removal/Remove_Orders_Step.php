<?php
/**
 * Deletes original WP Crowdfunding orders that have a Growfund copy.
 *
 * The Growfund copies are never touched. Orders that also contain other
 * products are kept (they belong to the shop, not only to WP Crowdfunding).
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Removal;

use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Order_Writer;
use WPCF\Growfund_Migration\Steps\Abstract_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal\Remove_Orders_Step' ) ) {

	class Remove_Orders_Step extends Abstract_Step {

		public function key() {
			return 'orders';
		}

		public function label() {
			return __( 'Original orders', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 20;
		}

		public function uses_transaction() {
			return false;
		}

		public function count_total() {
			return Id_Map::count( 'order', 'wc_order' );
		}

		public function fetch_ids( $cursor, $limit ) {
			return Id_Map::source_ids( 'order', 'wc_order', $cursor, $limit );
		}

		public function process( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return self::RESULT_SKIPPED; // Already gone.
			}
			if ( Order_Writer::CREATED_VIA === $order->get_created_via() ) {
				return self::RESULT_SKIPPED; // Never delete a Growfund copy.
			}

			$copy_id = Id_Map::get( 'order', $order_id, 'wc_order' );
			if ( ! $copy_id || ! wc_get_order( $copy_id ) ) {
				throw new \RuntimeException( esc_html__( 'The Growfund copy of this order is missing, so the original is kept.', 'wp-crowdfunding' ) );
			}

			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$product = $item->get_product();
				if ( $product && 'crowdfunding' !== $product->get_type() ) {
					return self::RESULT_SKIPPED; // Mixed order: keep it.
				}
			}

			foreach ( $order->get_refunds() as $refund ) {
				$refund->delete( true );
			}
			if ( ! $order->delete( true ) ) {
				throw new \RuntimeException( esc_html__( 'WooCommerce could not delete the order.', 'wp-crowdfunding' ) );
			}

			return self::RESULT_MIGRATED;
		}
	}
}
