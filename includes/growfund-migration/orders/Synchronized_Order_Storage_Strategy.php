<?php
/**
 * WooCommerce compatibility mode (HPOS ↔ posts synchronization on).
 *
 * Reads and writes use the authoritative storage only, so a logical order is
 * never read twice. New orders are then pending sync, and WooCommerce's own
 * DataSynchronizer copies them to the other storage (an HPOS order whose
 * placeholder post is not a full shop_order post, or a posts order missing
 * from wc_orders, is exactly what it looks for). Deletes remove both copies.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Orders;

use WPCF\Growfund_Migration\Core\Context;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Orders\Synchronized_Order_Storage_Strategy' ) ) {

	class Synchronized_Order_Storage_Strategy implements Order_Storage_Strategy_Interface {

		/** @var Order_Storage_Strategy_Interface */
		protected $primary;

		/** @var Order_Storage_Strategy_Interface */
		protected $secondary;

		public function __construct( Order_Storage_Strategy_Interface $primary, Order_Storage_Strategy_Interface $secondary ) {
			$this->primary   = $primary;
			$this->secondary = $secondary;
		}

		public function key() {
			return $this->primary->key() . '+sync';
		}

		public function load( array $ids, array $meta_keys = array() ) {
			return $this->primary->load( $ids, $meta_keys );
		}

		public function insert( Context $ctx, array $orders ) {
			$this->primary->insert( $ctx, $orders );
		}

		public function delete( array $ids ) {
			// The HPOS copy first: its placeholder delete only matches placeholder
			// posts, so it never touches the legacy copy's shop_order post.
			if ( $this->primary instanceof Hpos_Order_Storage_Strategy ) {
				$this->primary->delete( $ids );
				$this->secondary->delete( $ids );
			} else {
				$this->secondary->delete( $ids );
				$this->primary->delete( $ids );
			}
		}

		public function refund_ids( array $ids ) {
			return array_values( array_unique( array_merge( $this->primary->refund_ids( $ids ), $this->secondary->refund_ids( $ids ) ) ) );
		}

		public function refund_parents( array $ids ) {
			return $this->primary->refund_parents( $ids ) + $this->secondary->refund_parents( $ids );
		}

		public function set_refund_parents( array $parents ) {
			$this->primary->set_refund_parents( $parents );
			$this->secondary->set_refund_parents( $parents );
		}

		public function meta_values( array $ids, $key ) {
			return $this->primary->meta_values( $ids, $key );
		}

		public function orders_with_meta( $key, $after, $limit ) {
			return $this->primary->orders_with_meta( $key, $after, $limit );
		}

		public function count_with_meta( $key ) {
			return $this->primary->count_with_meta( $key );
		}
	
		public function statuses( array $ids ) {
			return $this->primary->statuses( $ids );
		}

		/** The authoritative storage only; WooCommerce syncs the other copy. */
		public function update_status( Context $ctx, array $statuses ) {
			$this->primary->update_status( $ctx, $statuses );
		}
	}
}
