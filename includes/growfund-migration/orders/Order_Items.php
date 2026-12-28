<?php
/**
 * Order tables WooCommerce uses with both storages: order items and their
 * meta, order notes (comments) and the analytics lookup tables.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Orders;

use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Writers\Meta_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Orders\Order_Items' ) ) {

	class Order_Items {

		/** Analytics/lookup tables keyed by order_id (skipped when missing). */
		const LOOKUP_TABLES = array( 'wc_order_stats', 'wc_order_product_lookup', 'wc_order_tax_lookup', 'wc_order_coupon_lookup' );

		/**
		 * Items of orders, with their meta (first value per key).
		 *
		 * @param int[]    $order_ids Order IDs.
		 * @param string[] $types     Item types.
		 * @return array<int, array<int, array{id: int, name: string, type: string, meta: array}>> Order ID => items (ascending item ID).
		 */
		public static function load( array $order_ids, array $types = array( 'line_item', 'shipping', 'tax' ) ) {
			$out = array();
			if ( ! $order_ids ) {
				return $out;
			}
			list( $in, $bindings ) = Db::in_list( $types, 't' );
			$items                 = array();
			foreach ( Db::select(
				'SELECT order_item_id, order_item_name, order_item_type, order_id FROM ' . Db::table( 'woocommerce_order_items' ) . '
				WHERE order_id IN (' . Db::id_list( $order_ids ) . ") AND order_item_type IN ({$in}) ORDER BY order_item_id ASC",
				$bindings
			) as $row ) {
				$items[ (int) $row->order_item_id ] = array(
					'id'       => (int) $row->order_item_id,
					'order_id' => (int) $row->order_id,
					'name'     => (string) $row->order_item_name,
					'type'     => (string) $row->order_item_type,
					'meta'     => array(),
				);
			}
			foreach ( array_chunk( array_keys( $items ), Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::select( 'SELECT order_item_id, meta_key, meta_value FROM ' . Db::table( 'woocommerce_order_itemmeta' ) . ' WHERE order_item_id IN (' . Db::id_list( $chunk ) . ') ORDER BY meta_id ASC' ) as $row ) {
					$id = (int) $row->order_item_id;
					if ( ! array_key_exists( (string) $row->meta_key, $items[ $id ]['meta'] ) ) {
						$items[ $id ]['meta'][ (string) $row->meta_key ] = $row->meta_value;
					}
				}
			}
			foreach ( $items as $item ) {
				$out[ $item['order_id'] ][] = $item;
			}
			return $out;
		}

		/**
		 * Insert items with their meta.
		 *
		 * @param array $items Lists of {order_id, name, type, meta: [[key, value], ...]}.
		 * @return void
		 */
		public static function insert( array $items ) {
			if ( ! $items ) {
				return;
			}
			$rows    = array();
			$markers = array();
			foreach ( $items as $i => $item ) {
				$marker           = 'wpcf-gf-item-' . bin2hex( random_bytes( 8 ) );
				$markers[ $i ]    = $marker;
				$rows[ $marker ]  = array( $marker, $item['type'], (int) $item['order_id'] );
			}
			$found = Db::insert_with_markers( 'woocommerce_order_items', 'order_item_id', 'order_item_name', array( 'order_item_name', 'order_item_type', 'order_id' ), $rows );

			$names = array();
			$meta  = array();
			foreach ( $items as $i => $item ) {
				$id           = $found[ $markers[ $i ] ];
				$names[ $id ] = (string) $item['name'];
				foreach ( $item['meta'] as $pair ) {
					$meta[] = array( $id, $pair[0], $pair[1] );
				}
			}
			Db::update_by_key( 'woocommerce_order_items', 'order_item_id', 'order_item_name', $names );
			Meta_Writer::insert( 'woocommerce_order_itemmeta', $meta );
		}

		/**
		 * Add order notes (as WC_Order::add_order_note() stores a system note).
		 *
		 * @param Context            $ctx   Context.
		 * @param array<int, string> $notes Order ID => note.
		 * @return void
		 */
		public static function add_notes( Context $ctx, array $notes ) {
			$rows = array();
			foreach ( $notes as $order_id => $content ) {
				$rows[] = array( (int) $order_id, 'WooCommerce', '', '', '', $ctx->now_local(), $ctx->now(), (string) $content, 0, '1', 'WooCommerce', 'order_note', 0, 0 );
			}
			Db::insert_rows( 'comments', array( 'comment_post_ID', 'comment_author', 'comment_author_email', 'comment_author_url', 'comment_author_IP', 'comment_date', 'comment_date_gmt', 'comment_content', 'comment_karma', 'comment_approved', 'comment_agent', 'comment_type', 'comment_parent', 'user_id' ), $rows );
		}

		/**
		 * Delete everything shared tables hold for orders: items and item meta,
		 * notes and their meta, analytics rows.
		 *
		 * @param int[] $order_ids Order IDs.
		 * @return void
		 */
		public static function delete_for_orders( array $order_ids ) {
			if ( ! $order_ids ) {
				return;
			}
			foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $order_ids ) ) ), Db::MAX_ROWS ) as $chunk ) {
				$ids = Db::id_list( $chunk );

				Db::execute(
					'DELETE im FROM ' . Db::table( 'woocommerce_order_itemmeta' ) . ' im INNER JOIN ' . Db::table( 'woocommerce_order_items' ) . " oi ON oi.order_item_id = im.order_item_id WHERE oi.order_id IN ({$ids})"
				);
				Db::execute( 'DELETE FROM ' . Db::table( 'woocommerce_order_items' ) . " WHERE order_id IN ({$ids})" );

				Db::execute(
					'DELETE cm FROM ' . Db::table( 'commentmeta' ) . ' cm INNER JOIN ' . Db::table( 'comments' ) . " c ON c.comment_ID = cm.comment_id WHERE c.comment_post_ID IN ({$ids}) AND c.comment_type = :type",
					array( 'type' => 'order_note' )
				);
				Db::execute( 'DELETE FROM ' . Db::table( 'comments' ) . " WHERE comment_post_ID IN ({$ids}) AND comment_type = :type", array( 'type' => 'order_note' ) );

				foreach ( self::lookup_tables() as $table ) {
					Db::execute( 'DELETE FROM ' . Db::table( $table ) . " WHERE order_id IN ({$ids})" );
				}
				if ( self::has_table( 'woocommerce_downloadable_product_permissions' ) ) {
					Db::execute( 'DELETE FROM ' . Db::table( 'woocommerce_downloadable_product_permissions' ) . " WHERE order_id IN ({$ids})" );
				}
			}
		}

		protected static function lookup_tables() {
			static $tables = null;
			if ( null === $tables ) {
				$tables = array_values( array_filter( self::LOOKUP_TABLES, array( __CLASS__, 'has_table' ) ) );
			}
			return $tables;
		}

		public static function has_table( $table ) {
			static $known = array();
			if ( ! isset( $known[ $table ] ) ) {
				$name            = \Growfund\QueryBuilder::prefix( $table );
				$known[ $table ] = $name === Db::scalar( 'SHOW TABLES LIKE :name', array( 'name' => Db::wpdb()->esc_like( $name ) ) );
			}
			return $known[ $table ];
		}

		/**
		 * WooCommerce-style decimal string ("138", "13.5"), without wc_format_decimal()'s filters.
		 *
		 * @param mixed $value Number.
		 * @return string
		 */
		public static function decimal( $value ) {
			$value = (float) $value;
			$text  = rtrim( rtrim( sprintf( '%.8F', $value ), '0' ), '.' );
			return '' === $text || '-0' === $text ? '0' : $text;
		}

		/**
		 * A random order key (wc_order_ + 13 characters), without filters.
		 *
		 * @return string
		 */
		public static function order_key() {
			$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
			$key   = '';
			for ( $i = 0; $i < 13; $i++ ) {
				$key .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
			}
			return 'wc_order_' . $key;
		}
	}
}
