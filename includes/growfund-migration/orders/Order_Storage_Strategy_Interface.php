<?php
/**
 * Storage-specific order SQL. Everything that differs between WooCommerce's
 * legacy (posts) storage and High-Performance Order Storage lives behind this
 * interface; the steps never branch on the storage themselves.
 *
 * Tables shared by both storages (order items, item meta, order notes,
 * analytics) are handled once, in Order_Items.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Orders;

use WPCF\Growfund_Migration\Core\Context;

defined( 'ABSPATH' ) || exit;

if ( ! interface_exists( '\WPCF\Growfund_Migration\Orders\Order_Storage_Strategy_Interface' ) ) {

	interface Order_Storage_Strategy_Interface {

		/**
		 * Storage fingerprint: hpos, legacy, hpos+sync or legacy+sync.
		 *
		 * @return string
		 */
		public function key();

		/**
		 * Load orders (core fields, addresses, totals and the given meta keys)
		 * in a fixed number of queries.
		 *
		 * @param int[]    $ids       Order IDs.
		 * @param string[] $meta_keys Extra meta keys to read.
		 * @return Order_Record[] ID => order, for the ones that exist.
		 */
		public function load( array $ids, array $meta_keys = array() );

		/**
		 * Insert new orders (core rows, addresses, operational data, meta) and
		 * set each record's id.
		 *
		 * @param Context        $ctx    Context.
		 * @param Order_Record[] $orders Orders (keys are kept).
		 * @return void
		 */
		public function insert( Context $ctx, array $orders );

		/**
		 * Delete orders' storage-specific rows (both copies when sync is on).
		 * Shared tables are cleaned by Order_Items.
		 *
		 * @param int[] $ids Order IDs.
		 * @return void
		 */
		public function delete( array $ids );

		/**
		 * IDs of refunds whose parent is one of $ids.
		 *
		 * @param int[] $ids Order IDs.
		 * @return int[]
		 */
		public function refund_ids( array $ids );

		/**
		 * Refunds whose parent is one of $ids.
		 *
		 * @param int[] $ids Order IDs.
		 * @return array<int, int> Refund ID => parent order ID.
		 */
		public function refund_parents( array $ids );

		/**
		 * Give refunds a new parent order (both copies when sync is on).
		 *
		 * @param array<int, int> $parents Refund ID => new parent order ID.
		 * @return void
		 */
		public function set_refund_parents( array $parents );

		/**
		 * Orders among $ids that have meta $key, with its value.
		 *
		 * @param int[]  $ids Order IDs.
		 * @param string $key Meta key.
		 * @return array<int, string>
		 */
		public function meta_values( array $ids, $key );

		/**
		 * Order IDs (> $after, ascending) that have meta $key, with the value.
		 * Used to walk the migrated copies by their source order.
		 *
		 * @param string $key   Meta key.
		 * @param int    $after Cursor (order ID).
		 * @param int    $limit Batch size.
		 * @return array<int, string> Order ID => meta value.
		 */
		public function orders_with_meta( $key, $after, $limit );

		/**
		 * Number of orders having meta $key.
		 *
		 * @param string $key Meta key.
		 * @return int
		 */
		public function count_with_meta( $key );
	
		/**
		 * Current status (without the wc- prefix) of orders.
		 *
		 * @param int[] $ids Order IDs.
		 * @return array<int, string> ID => status, for existing orders.
		 */
		public function statuses( array $ids );

		/**
		 * Set the status of orders, with SQL only (no order hooks or emails).
		 *
		 * @param Context              $ctx      Context.
		 * @param array<int, string>   $statuses Order ID => status without the wc- prefix.
		 * @return void
		 */
		public function update_status( Context $ctx, array $statuses );
	}
}
