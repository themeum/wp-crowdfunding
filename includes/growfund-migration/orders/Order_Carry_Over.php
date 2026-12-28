<?php
/**
 * What an original order owns that must outlive it: its refunds and its notes.
 *
 * Run by the removal right before the originals are deleted. Refunds are
 * handed to the Growfund copy of the order (so WooCommerce still shows the
 * refunded amount and the refund history), with their line items pointing at
 * the copy's items. Notes move over with their dates and authors.
 *
 * Safe to run again after a crash: what already moved is not found a second
 * time.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Orders;

use WPCF\Growfund_Migration\Core\Cache;
use WPCF\Growfund_Migration\Core\Db;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Orders\Order_Carry_Over' ) ) {

	class Order_Carry_Over {

		/**
		 * @param Order_Storage_Strategy_Interface $storage Order storage.
		 * @param array<int, int>                  $copies  Original order ID => its Growfund copy's order ID.
		 * @return void
		 */
		public static function run( Order_Storage_Strategy_Interface $storage, array $copies ) {
			$copies = array_filter( array_map( 'intval', $copies ) );
			if ( ! $copies ) {
				return;
			}
			self::move_refunds( $storage, $copies );
			self::move_notes( $copies );
		}

		/**
		 * Refunds change parent; their items follow the copy's items.
		 */
		protected static function move_refunds( Order_Storage_Strategy_Interface $storage, array $copies ) {
			$refunds = $storage->refund_parents( array_keys( $copies ) );
			if ( ! $refunds ) {
				return;
			}

			$source_items = Order_Items::load( array_keys( $copies ), array( 'line_item', 'shipping', 'tax' ) );
			$copy_items   = Order_Items::load( array_values( $copies ), array( 'line_item', 'shipping', 'tax' ) );
			$refund_items = Order_Items::load( array_keys( $refunds ), array( 'line_item', 'shipping', 'tax' ) );

			// Original item ID => the copy's item ID. The copy has one line item;
			// its shipping and tax lines were copied in the original's order.
			$map = array();
			foreach ( $copies as $source_id => $copy_id ) {
				$by_type = array();
				foreach ( isset( $copy_items[ $copy_id ] ) ? $copy_items[ $copy_id ] : array() as $item ) {
					$by_type[ $item['type'] ][] = $item;
				}
				$seen = array();
				foreach ( isset( $source_items[ $source_id ] ) ? $source_items[ $source_id ] : array() as $item ) {
					$type = $item['type'];
					$n    = isset( $seen[ $type ] ) ? $seen[ $type ] : 0;
					if ( 'line_item' === $type ) {
						$n = 0;
					}
					if ( isset( $by_type[ $type ][ $n ] ) ) {
						$map[ $item['id'] ] = $by_type[ $type ][ $n ];
					}
					$seen[ $type ] = $n + 1;
				}
			}

			foreach ( $refunds as $refund_id => $source_id ) {
				foreach ( isset( $refund_items[ $refund_id ] ) ? $refund_items[ $refund_id ] : array() as $item ) {
					$old = isset( $item['meta']['_refunded_item_id'] ) ? (int) $item['meta']['_refunded_item_id'] : 0;
					if ( ! $old || ! isset( $map[ $old ] ) ) {
						continue;
					}
					$target = $map[ $old ];
					Db::execute(
						'UPDATE ' . Db::table( 'woocommerce_order_itemmeta' ) . ' SET meta_value = :value WHERE order_item_id = :item AND meta_key = :key',
						array(
							'value' => (string) $target['id'],
							'item'  => $item['id'],
							'key'   => '_refunded_item_id',
						)
					);
					if ( 'line_item' === $item['type'] && isset( $target['meta']['_product_id'] ) ) {
						Db::execute(
							'UPDATE ' . Db::table( 'woocommerce_order_itemmeta' ) . ' SET meta_value = :value WHERE order_item_id = :item AND meta_key = :key',
							array(
								'value' => (string) $target['meta']['_product_id'],
								'item'  => $item['id'],
								'key'   => '_product_id',
							)
						);
					}
				}
			}

			$parents = array();
			foreach ( $refunds as $refund_id => $source_id ) {
				$parents[ $refund_id ] = (int) $copies[ $source_id ];
			}
			$storage->set_refund_parents( $parents );

			// Analytics lists a refund under its parent order.
			if ( Order_Items::has_table( 'wc_order_stats' ) ) {
				Db::update_by_key( 'wc_order_stats', 'order_id', 'parent_id', $parents );
			}
		}

		/**
		 * Order notes (comments) change post: from the original to the copy.
		 */
		protected static function move_notes( array $copies ) {
			foreach ( array_chunk( $copies, Db::MAX_ROWS, true ) as $chunk ) {
				$cases    = array();
				$bindings = array( 'type' => 'order_note' );
				$i        = 0;
				foreach ( $chunk as $source_id => $copy_id ) {
					$bindings[ 's' . $i ] = (int) $source_id;
					$bindings[ 'c' . $i ] = (int) $copy_id;
					$cases[]              = "WHEN :s{$i} THEN :c{$i}";
					++$i;
				}
				Db::execute(
					'UPDATE ' . Db::table( 'comments' ) . ' SET comment_post_ID = CASE comment_post_ID ' . implode( ' ', $cases ) . ' ELSE comment_post_ID END WHERE comment_type = :type AND comment_post_ID IN (' . Db::id_list( array_keys( $chunk ) ) . ')',
					$bindings
				);
			}
			Cache::comments();
		}
	}
}
