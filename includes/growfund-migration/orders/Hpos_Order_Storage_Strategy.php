<?php
/**
 * High-Performance Order Storage: wc_orders, wc_order_addresses,
 * wc_order_operational_data and wc_orders_meta. Each order ID is reserved by a
 * shop_order_placehold post, exactly as WooCommerce does.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Orders;

use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Writers\Meta_Writer;
use WPCF\Growfund_Migration\Writers\Post_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Orders\Hpos_Order_Storage_Strategy' ) ) {

	class Hpos_Order_Storage_Strategy implements Order_Storage_Strategy_Interface {

		const PLACEHOLDER = 'shop_order_placehold';

		public function key() {
			return 'hpos';
		}

		public function load( array $ids, array $meta_keys = array() ) {
			$orders = array();
			if ( ! $ids ) {
				return $orders;
			}
			$list = Db::id_list( $ids );

			$rows = Db::select(
				'SELECT o.*, op.prices_include_tax, op.shipping_tax_amount, op.shipping_total_amount, op.discount_tax_amount, op.discount_total_amount,
					op.date_paid_gmt, op.date_completed_gmt, op.order_key, op.created_via
				FROM ' . Db::table( 'wc_orders' ) . ' o
				LEFT JOIN ' . Db::table( 'wc_order_operational_data' ) . " op ON op.order_id = o.id
				WHERE o.id IN ({$list})"
			);
			foreach ( $rows as $row ) {
				$order                       = new Order_Record();
				$order->id                   = (int) $row->id;
				$order->type                 = (string) $row->type;
				$order->status               = preg_replace( '/^wc-/', '', (string) $row->status );
				$order->parent_id            = (int) $row->parent_order_id;
				$order->currency             = (string) $row->currency;
				$order->prices_include_tax   = (bool) $row->prices_include_tax;
				$order->customer_id          = (int) $row->customer_id;
				$order->payment_method       = (string) $row->payment_method;
				$order->payment_method_title = (string) $row->payment_method_title;
				$order->transaction_id       = (string) $row->transaction_id;
				$order->ip_address           = (string) $row->ip_address;
				$order->user_agent           = (string) $row->user_agent;
				$order->customer_note        = (string) $row->customer_note;
				$order->created_via          = (string) $row->created_via;
				$order->order_key            = (string) $row->order_key;
				$order->date_created_gmt     = $row->date_created_gmt;
				$order->date_updated_gmt     = $row->date_updated_gmt;
				$order->date_paid_gmt        = $row->date_paid_gmt;
				$order->date_completed_gmt   = $row->date_completed_gmt;
				$order->total                = (string) $row->total_amount;
				$order->cart_tax             = (string) $row->tax_amount;
				$order->shipping_total       = (string) $row->shipping_total_amount;
				$order->shipping_tax         = (string) $row->shipping_tax_amount;
				$order->discount_total       = (string) $row->discount_total_amount;
				$order->discount_tax         = (string) $row->discount_tax_amount;
				$order->billing['email']     = (string) $row->billing_email;
				$orders[ $order->id ]        = $order;
			}
			if ( ! $orders ) {
				return $orders;
			}
			$list = Db::id_list( array_keys( $orders ) );

			foreach ( Db::select( 'SELECT * FROM ' . Db::table( 'wc_order_addresses' ) . " WHERE order_id IN ({$list})" ) as $row ) {
				$type = (string) $row->address_type;
				if ( ! in_array( $type, array( 'billing', 'shipping' ), true ) ) {
					continue;
				}
				$address = array();
				foreach ( Order_Record::ADDRESS_FIELDS as $field ) {
					$address[ $field ] = isset( $row->{$field} ) ? (string) $row->{$field} : '';
				}
				$orders[ (int) $row->order_id ]->{$type} = $address;
			}

			if ( $meta_keys ) {
				list( $in, $bindings ) = Db::in_list( $meta_keys, 'k' );
				foreach ( Db::select( 'SELECT order_id, meta_key, meta_value FROM ' . Db::table( 'wc_orders_meta' ) . " WHERE order_id IN ({$list}) AND meta_key IN ({$in}) ORDER BY id ASC", $bindings ) as $row ) {
					$order = $orders[ (int) $row->order_id ];
					if ( ! array_key_exists( (string) $row->meta_key, $order->meta ) ) {
						$order->meta[ (string) $row->meta_key ] = $row->meta_value;
					}
				}
			}
			return $orders;
		}

		public function insert( Context $ctx, array $orders ) {
			if ( ! $orders ) {
				return;
			}

			// 1. Reserve the IDs with placeholder posts.
			$posts = array();
			foreach ( $orders as $key => $order ) {
				$posts[ $key ] = array(
					'post_author'   => 1,
					'post_date'     => Context::to_local( $order->date_created_gmt ),
					'post_date_gmt' => $order->date_created_gmt,
					'post_status'   => 'draft',
					'post_parent'   => (int) $order->parent_id,
					'post_type'     => self::PLACEHOLDER,
					'post_modified'     => $ctx->now_local(),
					'post_modified_gmt' => $ctx->now(),
				);
			}
			$ids = Post_Writer::insert( $ctx, $posts, false );
			foreach ( $ids as $key => $id ) {
				$orders[ $key ]->id = $id;
			}

			// 2. Order rows, addresses, operational data and meta.
			$rows      = array();
			$addresses = array();
			$ops       = array();
			$meta      = array();
			$version   = defined( 'WC_VERSION' ) ? WC_VERSION : '';
			foreach ( $orders as $order ) {
				$rows[] = array(
					$order->id,
					'wc-' . $order->status,
					$order->currency,
					$order->type,
					Order_Items::decimal( $order->cart_tax ),
					Order_Items::decimal( $order->total ),
					(int) $order->customer_id,
					$order->billing( 'email' ),
					$order->date_created_gmt,
					$order->date_updated_gmt,
					(int) $order->parent_id,
					$order->payment_method,
					$order->payment_method_title,
					$order->transaction_id,
					$order->ip_address,
					$order->user_agent,
					$order->customer_note,
				);
				foreach ( array( 'billing', 'shipping' ) as $type ) {
					$address = $order->{$type};
					$row     = array( $order->id, $type );
					foreach ( Order_Record::ADDRESS_FIELDS as $field ) {
						$value = isset( $address[ $field ] ) && '' !== (string) $address[ $field ] ? (string) $address[ $field ] : null;
						$row[] = $value;
					}
					$addresses[] = $row;
				}
				$flag  = $order->recorded ? 1 : 0;
				$ops[] = array(
					$order->id,
					$order->created_via,
					$version,
					$order->prices_include_tax ? 1 : 0,
					$flag,
					0,
					'',
					1,
					$order->order_key,
					$flag,
					$order->date_paid_gmt,
					$order->date_completed_gmt,
					Order_Items::decimal( $order->shipping_tax ),
					Order_Items::decimal( $order->shipping_total ),
					Order_Items::decimal( $order->discount_tax ),
					Order_Items::decimal( $order->discount_total ),
					$flag,
				);
				$meta[] = array( $order->id, '_billing_address_index', $order->address_index( 'billing' ) );
				$meta[] = array( $order->id, '_shipping_address_index', $order->address_index( 'shipping' ) );
				foreach ( $order->write_meta as $pair ) {
					$meta[] = array( $order->id, $pair[0], $pair[1] );
				}
			}

			Db::insert_rows( 'wc_orders', array( 'id', 'status', 'currency', 'type', 'tax_amount', 'total_amount', 'customer_id', 'billing_email', 'date_created_gmt', 'date_updated_gmt', 'parent_order_id', 'payment_method', 'payment_method_title', 'transaction_id', 'ip_address', 'user_agent', 'customer_note' ), $rows );
			Db::insert_rows( 'wc_order_addresses', array_merge( array( 'order_id', 'address_type' ), Order_Record::ADDRESS_FIELDS ), $addresses );
			Db::insert_rows( 'wc_order_operational_data', array( 'order_id', 'created_via', 'woocommerce_version', 'prices_include_tax', 'coupon_usages_are_counted', 'download_permission_granted', 'cart_hash', 'new_order_email_sent', 'order_key', 'order_stock_reduced', 'date_paid_gmt', 'date_completed_gmt', 'shipping_tax_amount', 'shipping_total_amount', 'discount_tax_amount', 'discount_total_amount', 'recorded_sales' ), $ops );
			Meta_Writer::insert( 'wc_orders_meta', $meta );
		}

		public function delete( array $ids ) {
			$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
			if ( ! $ids ) {
				return;
			}
			Db::delete_in( 'wc_orders_meta', 'order_id', $ids );
			Db::delete_in( 'wc_order_addresses', 'order_id', $ids );
			Db::delete_in( 'wc_order_operational_data', 'order_id', $ids );
			Db::delete_in( 'wc_orders', 'id', $ids );
			Db::delete_in( 'posts', 'ID', $ids, 'post_type = :type', array( 'type' => self::PLACEHOLDER ) );
		}

		public function refund_ids( array $ids ) {
			if ( ! $ids ) {
				return array();
			}
			return Db::int_col(
				'SELECT id FROM ' . Db::table( 'wc_orders' ) . ' WHERE type = :type AND parent_order_id IN (' . Db::id_list( $ids ) . ')',
				array( 'type' => Order_Record::TYPE_REFUND )
			);
		}

		public function refund_parents( array $ids ) {
			$out = array();
			foreach ( array_chunk( array_values( array_filter( array_map( 'intval', $ids ) ) ), Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::select(
					'SELECT id, parent_order_id FROM ' . Db::table( 'wc_orders' ) . ' WHERE type = :type AND parent_order_id IN (' . Db::id_list( $chunk ) . ')',
					array( 'type' => Order_Record::TYPE_REFUND )
				) as $row ) {
					$out[ (int) $row->id ] = (int) $row->parent_order_id;
				}
			}
			return $out;
		}

		public function set_refund_parents( array $parents ) {
			if ( ! $parents ) {
				return;
			}
			Db::update_by_key( 'wc_orders', 'id', 'parent_order_id', $parents );
			// The placeholder post of a refund carries the parent too.
			Db::update_by_key( 'posts', 'ID', 'post_parent', $parents );
			\WPCF\Growfund_Migration\Core\Cache::posts( array_keys( $parents ) );
		}

		public function meta_values( array $ids, $key ) {
			$out = array();
			foreach ( array_chunk( $ids, Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::select( 'SELECT order_id, meta_value FROM ' . Db::table( 'wc_orders_meta' ) . ' WHERE meta_key = :key AND order_id IN (' . Db::id_list( $chunk ) . ')', array( 'key' => $key ) ) as $row ) {
					$out[ (int) $row->order_id ] = (string) $row->meta_value;
				}
			}
			return $out;
		}

		public function orders_with_meta( $key, $after, $limit ) {
			$out = array();
			foreach ( Db::select(
				'SELECT order_id, meta_value FROM ' . Db::table( 'wc_orders_meta' ) . ' WHERE meta_key = :key AND order_id > :after ORDER BY order_id ASC LIMIT ' . (int) $limit,
				array(
					'key'   => $key,
					'after' => (int) $after,
				)
			) as $row ) {
				$out[ (int) $row->order_id ] = (string) $row->meta_value;
			}
			return $out;
		}

		public function count_with_meta( $key ) {
			return (int) Db::scalar( 'SELECT COUNT(DISTINCT order_id) FROM ' . Db::table( 'wc_orders_meta' ) . ' WHERE meta_key = :key', array( 'key' => $key ) );
		}
	
		public function statuses( array $ids ) {
			$out = array();
			foreach ( array_chunk( array_values( array_filter( array_map( 'intval', $ids ) ) ), Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::select( 'SELECT id, status FROM ' . Db::table( 'wc_orders' ) . ' WHERE id IN (' . Db::id_list( $chunk ) . ')' ) as $row ) {
					$out[ (int) $row->id ] = preg_replace( '/^wc-/', '', (string) $row->status );
				}
			}
			return $out;
		}

		public function update_status( Context $ctx, array $statuses ) {
			$values = array();
			foreach ( $statuses as $id => $status ) {
				$values[ (int) $id ] = 'wc-' . $status;
			}
			Db::update_by_key( 'wc_orders', 'id', 'status', $values );
			if ( $values ) {
				// A newer update date is how WooCommerce's synchronizer spots the change.
				Db::execute( 'UPDATE ' . Db::table( 'wc_orders' ) . ' SET date_updated_gmt = :now WHERE id IN (' . Db::id_list( array_keys( $values ) ) . ')', array( 'now' => $ctx->now() ) );
			}
		}
	}
}
