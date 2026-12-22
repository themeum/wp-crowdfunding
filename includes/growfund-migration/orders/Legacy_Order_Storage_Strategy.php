<?php
/**
 * Legacy order storage: shop_order / shop_order_refund posts and post meta,
 * with WooCommerce's CPT data store field mapping.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Orders;

use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Writers\Meta_Writer;
use WPCF\Growfund_Migration\Writers\Post_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Orders\Legacy_Order_Storage_Strategy' ) ) {

	class Legacy_Order_Storage_Strategy implements Order_Storage_Strategy_Interface {

		/** Order properties stored in post meta. */
		const CORE_META = array( '_order_currency', '_prices_include_tax', '_customer_user', '_payment_method', '_payment_method_title', '_transaction_id', '_customer_ip_address', '_customer_user_agent', '_order_total', '_order_tax', '_order_shipping', '_order_shipping_tax', '_cart_discount', '_cart_discount_tax', '_date_paid', '_paid_date', '_date_completed', '_completed_date', '_order_key', '_created_via' );

		public function key() {
			return 'legacy';
		}

		protected static function address_keys() {
			$keys = array();
			foreach ( Order_Record::ADDRESS_FIELDS as $field ) {
				$keys[] = '_billing_' . $field;
				$keys[] = '_shipping_' . $field;
			}
			return $keys;
		}

		public function load( array $ids, array $meta_keys = array() ) {
			$orders = array();
			if ( ! $ids ) {
				return $orders;
			}
			list( $in, $bindings ) = Db::in_list( array( Order_Record::TYPE_ORDER, Order_Record::TYPE_REFUND ), 't' );
			$rows                  = Db::select(
				'SELECT ID, post_type, post_status, post_parent, post_date_gmt, post_modified_gmt, post_excerpt FROM ' . Db::table( 'posts' ) . '
				WHERE ID IN (' . Db::id_list( $ids ) . ") AND post_type IN ({$in})",
				$bindings
			);
			foreach ( $rows as $row ) {
				$order                   = new Order_Record();
				$order->id               = (int) $row->ID;
				$order->type             = (string) $row->post_type;
				$order->status           = preg_replace( '/^wc-/', '', (string) $row->post_status );
				$order->parent_id        = (int) $row->post_parent;
				$order->date_created_gmt = $row->post_date_gmt;
				$order->date_updated_gmt = $row->post_modified_gmt;
				$order->customer_note    = (string) $row->post_excerpt;
				$orders[ $order->id ]    = $order;
			}
			if ( ! $orders ) {
				return $orders;
			}

			$keys                  = array_values( array_unique( array_merge( self::CORE_META, self::address_keys(), $meta_keys ) ) );
			list( $in, $bindings ) = Db::in_list( $keys, 'k' );
			$meta                  = array();
			foreach ( Db::select( 'SELECT post_id, meta_key, meta_value FROM ' . Db::table( 'postmeta' ) . ' WHERE post_id IN (' . Db::id_list( array_keys( $orders ) ) . ") AND meta_key IN ({$in}) ORDER BY meta_id ASC", $bindings ) as $row ) {
				$id = (int) $row->post_id;
				if ( ! isset( $meta[ $id ][ (string) $row->meta_key ] ) ) {
					$meta[ $id ][ (string) $row->meta_key ] = (string) $row->meta_value;
				}
			}

			foreach ( $orders as $id => $order ) {
				$m                           = isset( $meta[ $id ] ) ? $meta[ $id ] : array();
				$get                         = function ( $key ) use ( $m ) {
					return isset( $m[ $key ] ) ? $m[ $key ] : '';
				};
				$order->currency             = $get( '_order_currency' );
				$order->prices_include_tax   = 'yes' === $get( '_prices_include_tax' );
				$order->customer_id          = (int) $get( '_customer_user' );
				$order->payment_method       = $get( '_payment_method' );
				$order->payment_method_title = $get( '_payment_method_title' );
				$order->transaction_id       = $get( '_transaction_id' );
				$order->ip_address           = $get( '_customer_ip_address' );
				$order->user_agent           = $get( '_customer_user_agent' );
				$order->total                = '' !== $get( '_order_total' ) ? $get( '_order_total' ) : '0';
				$order->cart_tax             = '' !== $get( '_order_tax' ) ? $get( '_order_tax' ) : '0';
				$order->shipping_total       = '' !== $get( '_order_shipping' ) ? $get( '_order_shipping' ) : '0';
				$order->shipping_tax         = '' !== $get( '_order_shipping_tax' ) ? $get( '_order_shipping_tax' ) : '0';
				$order->discount_total       = '' !== $get( '_cart_discount' ) ? $get( '_cart_discount' ) : '0';
				$order->discount_tax         = '' !== $get( '_cart_discount_tax' ) ? $get( '_cart_discount_tax' ) : '0';
				$order->order_key            = $get( '_order_key' );
				$order->created_via          = $get( '_created_via' );
				$order->date_paid_gmt        = self::timestamp_gmt( $get( '_date_paid' ), $get( '_paid_date' ) );
				$order->date_completed_gmt   = self::timestamp_gmt( $get( '_date_completed' ), $get( '_completed_date' ) );
				foreach ( Order_Record::ADDRESS_FIELDS as $field ) {
					$order->billing[ $field ]  = $get( '_billing_' . $field );
					$order->shipping[ $field ] = $get( '_shipping_' . $field );
				}
				foreach ( $meta_keys as $key ) {
					if ( isset( $m[ $key ] ) ) {
						$order->meta[ $key ] = $m[ $key ];
					}
				}
			}
			return $orders;
		}

		/**
		 * WooCommerce stores paid/completed dates as a UTC timestamp (newer) or a
		 * site-local datetime (older).
		 */
		protected static function timestamp_gmt( $timestamp, $local ) {
			if ( is_numeric( $timestamp ) && (int) $timestamp > 0 ) {
				return gmdate( 'Y-m-d H:i:s', (int) $timestamp );
			}
			if ( '' !== (string) $local && strtotime( $local ) ) {
				return get_gmt_from_date( $local );
			}
			return null;
		}

		public function insert( Context $ctx, array $orders ) {
			if ( ! $orders ) {
				return;
			}
			$posts = array();
			foreach ( $orders as $key => $order ) {
				$local         = Context::to_local( $order->date_created_gmt );
				$posts[ $key ] = array(
					'post_author'       => 1,
					'post_date'         => $local,
					'post_date_gmt'     => $order->date_created_gmt,
					'post_title'        => 'Order &ndash; ' . gmdate( 'F j, Y @ h:i A', strtotime( $local ) ),
					'post_excerpt'      => $order->customer_note,
					'post_status'       => 'wc-' . $order->status,
					'comment_status'    => 'closed',
					'ping_status'       => 'closed',
					'post_password'     => $order->order_key,
					'post_parent'       => (int) $order->parent_id,
					'post_type'         => $order->type,
					'post_modified'     => $ctx->now_local(),
					'post_modified_gmt' => $ctx->now(),
				);
			}
			$ids = Post_Writer::insert( $ctx, $posts );

			$version = defined( 'WC_VERSION' ) ? WC_VERSION : '';
			$meta    = array();
			foreach ( $orders as $key => $order ) {
				$order->id = $ids[ $key ];
				$id        = $order->id;
				$recorded  = $order->recorded ? 'yes' : 'no';

				$meta[] = array( $id, '_order_key', $order->order_key );
				$meta[] = array( $id, '_customer_user', (int) $order->customer_id );
				$meta[] = array( $id, '_payment_method', $order->payment_method );
				$meta[] = array( $id, '_payment_method_title', $order->payment_method_title );
				$meta[] = array( $id, '_transaction_id', $order->transaction_id );
				$meta[] = array( $id, '_customer_ip_address', $order->ip_address );
				$meta[] = array( $id, '_customer_user_agent', $order->user_agent );
				$meta[] = array( $id, '_created_via', $order->created_via );
				$meta[] = array( $id, '_cart_hash', '' );
				$meta[] = array( $id, '_order_currency', $order->currency );
				$meta[] = array( $id, '_cart_discount', Order_Items::decimal( $order->discount_total ) );
				$meta[] = array( $id, '_cart_discount_tax', Order_Items::decimal( $order->discount_tax ) );
				$meta[] = array( $id, '_order_shipping', Order_Items::decimal( $order->shipping_total ) );
				$meta[] = array( $id, '_order_shipping_tax', Order_Items::decimal( $order->shipping_tax ) );
				$meta[] = array( $id, '_order_tax', Order_Items::decimal( $order->cart_tax ) );
				$meta[] = array( $id, '_order_total', Order_Items::decimal( $order->total ) );
				$meta[] = array( $id, '_order_version', $version );
				$meta[] = array( $id, '_prices_include_tax', $order->prices_include_tax ? 'yes' : 'no' );
				$meta[] = array( $id, '_recorded_sales', $recorded );
				$meta[] = array( $id, '_recorded_coupon_usage_counts', $recorded );
				$meta[] = array( $id, '_order_stock_reduced', $recorded );
				$meta[] = array( $id, '_download_permissions_granted', 'no' );
				$meta[] = array( $id, '_new_order_email_sent', 'true' );
				if ( $order->date_paid_gmt ) {
					$meta[] = array( $id, '_date_paid', (string) strtotime( $order->date_paid_gmt . ' UTC' ) );
					$meta[] = array( $id, '_paid_date', Context::to_local( $order->date_paid_gmt ) );
				}
				if ( $order->date_completed_gmt ) {
					$meta[] = array( $id, '_date_completed', (string) strtotime( $order->date_completed_gmt . ' UTC' ) );
					$meta[] = array( $id, '_completed_date', Context::to_local( $order->date_completed_gmt ) );
				}
				foreach ( Order_Record::ADDRESS_FIELDS as $field ) {
					$meta[] = array( $id, '_billing_' . $field, $order->billing( $field ) );
					if ( 'email' !== $field ) {
						$meta[] = array( $id, '_shipping_' . $field, $order->shipping( $field ) );
					}
				}
				$meta[] = array( $id, '_billing_address_index', $order->address_index( 'billing' ) );
				$meta[] = array( $id, '_shipping_address_index', $order->address_index( 'shipping' ) );
				foreach ( $order->write_meta as $pair ) {
					$meta[] = array( $id, $pair[0], $pair[1] );
				}
			}
			Meta_Writer::insert( 'postmeta', $meta );
		}

		public function delete( array $ids ) {
			$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
			if ( ! $ids ) {
				return;
			}
			list( $in, $bindings ) = Db::in_list( array( Order_Record::TYPE_ORDER, Order_Record::TYPE_REFUND ), 't' );
			Db::delete_in( 'postmeta', 'post_id', $ids );
			Db::delete_in( 'posts', 'ID', $ids, "post_type IN ({$in})", $bindings );
		}

		public function refund_ids( array $ids ) {
			if ( ! $ids ) {
				return array();
			}
			return Db::int_col(
				'SELECT ID FROM ' . Db::table( 'posts' ) . ' WHERE post_type = :type AND post_parent IN (' . Db::id_list( $ids ) . ')',
				array( 'type' => Order_Record::TYPE_REFUND )
			);
		}

		public function refund_parents( array $ids ) {
			$out = array();
			foreach ( array_chunk( array_values( array_filter( array_map( 'intval', $ids ) ) ), Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::select(
					'SELECT ID, post_parent FROM ' . Db::table( 'posts' ) . ' WHERE post_type = :type AND post_parent IN (' . Db::id_list( $chunk ) . ')',
					array( 'type' => Order_Record::TYPE_REFUND )
				) as $row ) {
					$out[ (int) $row->ID ] = (int) $row->post_parent;
				}
			}
			return $out;
		}

		public function set_refund_parents( array $parents ) {
			if ( ! $parents ) {
				return;
			}
			Db::update_by_key( 'posts', 'ID', 'post_parent', $parents );
			\WPCF\Growfund_Migration\Core\Cache::posts( array_keys( $parents ) );
		}

		public function meta_values( array $ids, $key ) {
			$out = array();
			foreach ( array_chunk( $ids, Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::select( 'SELECT post_id, meta_value FROM ' . Db::table( 'postmeta' ) . ' WHERE meta_key = :key AND post_id IN (' . Db::id_list( $chunk ) . ')', array( 'key' => $key ) ) as $row ) {
					$out[ (int) $row->post_id ] = (string) $row->meta_value;
				}
			}
			return $out;
		}

		public function orders_with_meta( $key, $after, $limit ) {
			$out = array();
			foreach ( Db::select(
				'SELECT pm.post_id, pm.meta_value FROM ' . Db::table( 'postmeta' ) . ' pm INNER JOIN ' . Db::table( 'posts' ) . ' p ON p.ID = pm.post_id AND p.post_type = :type
				WHERE pm.meta_key = :key AND pm.post_id > :after ORDER BY pm.post_id ASC LIMIT ' . (int) $limit,
				array(
					'type'  => Order_Record::TYPE_ORDER,
					'key'   => $key,
					'after' => (int) $after,
				)
			) as $row ) {
				$out[ (int) $row->post_id ] = (string) $row->meta_value;
			}
			return $out;
		}

		public function count_with_meta( $key ) {
			return (int) Db::scalar(
				'SELECT COUNT(DISTINCT pm.post_id) FROM ' . Db::table( 'postmeta' ) . ' pm INNER JOIN ' . Db::table( 'posts' ) . ' p ON p.ID = pm.post_id AND p.post_type = :type WHERE pm.meta_key = :key',
				array(
					'type' => Order_Record::TYPE_ORDER,
					'key'  => $key,
				)
			);
		}
	
		public function statuses( array $ids ) {
			$out = array();
			foreach ( array_chunk( array_values( array_filter( array_map( 'intval', $ids ) ) ), Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::select(
					'SELECT ID, post_status FROM ' . Db::table( 'posts' ) . ' WHERE ID IN (' . Db::id_list( $chunk ) . ') AND post_type = :type',
					array( 'type' => Order_Record::TYPE_ORDER )
				) as $row ) {
					$out[ (int) $row->ID ] = preg_replace( '/^wc-/', '', (string) $row->post_status );
				}
			}
			return $out;
		}

		public function update_status( Context $ctx, array $statuses ) {
			$values = array();
			foreach ( $statuses as $id => $status ) {
				$values[ (int) $id ] = 'wc-' . $status;
			}
			Db::update_by_key( 'posts', 'ID', 'post_status', $values );
			if ( $values ) {
				Db::execute(
					'UPDATE ' . Db::table( 'posts' ) . ' SET post_modified = :local, post_modified_gmt = :now WHERE ID IN (' . Db::id_list( array_keys( $values ) ) . ')',
					array(
						'local' => $ctx->now_local(),
						'now'   => $ctx->now(),
					)
				);
				\WPCF\Growfund_Migration\Core\Cache::posts( array_keys( $values ) );
			}
		}
	}
}
