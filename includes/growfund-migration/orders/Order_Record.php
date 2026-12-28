<?php
/**
 * A WooCommerce order as plain data, independent of the storage it was read
 * from or will be written to.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Orders;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Orders\Order_Record' ) ) {

	class Order_Record {

		const TYPE_ORDER  = 'shop_order';
		const TYPE_REFUND = 'shop_order_refund';

		const ADDRESS_FIELDS = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone' );

		/** @var int */
		public $id = 0;

		/** @var string */
		public $type = self::TYPE_ORDER;

		/** @var string Status without the "wc-" prefix. */
		public $status = '';

		/** @var int */
		public $parent_id = 0;

		public $currency             = '';
		public $prices_include_tax   = false;
		public $customer_id          = 0;
		public $payment_method       = '';
		public $payment_method_title = '';
		public $transaction_id       = '';
		public $ip_address           = '';
		public $user_agent           = '';
		public $customer_note        = '';
		public $created_via          = '';
		public $order_key            = '';

		/** @var string|null UTC datetimes. */
		public $date_created_gmt   = null;
		public $date_updated_gmt   = null;
		public $date_paid_gmt      = null;
		public $date_completed_gmt = null;

		/** @var string Decimal strings. */
		public $total          = '0';
		public $cart_tax       = '0';
		public $shipping_total = '0';
		public $shipping_tax   = '0';
		public $discount_total = '0';
		public $discount_tax   = '0';

		/** @var array<string, string> Keys of ADDRESS_FIELDS. */
		public $billing = array();

		/** @var array<string, string> */
		public $shipping = array();

		/** @var array<string, string> Read: selected meta key => first value. */
		public $meta = array();

		/** @var array<int, array{0: string, 1: mixed}> Write: extra meta rows. */
		public $write_meta = array();

		/** @var bool Write: sales, stock and coupon usage count as already recorded. */
		public $recorded = false;

		/**
		 * WooCommerce's address index meta (WC_Order::get_address() joined by spaces).
		 *
		 * @param string $type billing|shipping.
		 * @return string
		 */
		public function address_index( $type ) {
			$address = 'billing' === $type ? $this->billing : $this->shipping;
			$fields  = 'billing' === $type ? self::ADDRESS_FIELDS : array_diff( self::ADDRESS_FIELDS, array( 'email' ) );
			$parts   = array();
			foreach ( $fields as $field ) {
				$parts[] = isset( $address[ $field ] ) ? (string) $address[ $field ] : '';
			}
			return implode( ' ', $parts );
		}

		public function billing( $field ) {
			return isset( $this->billing[ $field ] ) ? (string) $this->billing[ $field ] : '';
		}

		public function shipping( $field ) {
			return isset( $this->shipping[ $field ] ) ? (string) $this->shipping[ $field ] : '';
		}

		public function meta( $key ) {
			return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
		}
	}
}
