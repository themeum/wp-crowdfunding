<?php
/**
 * Bulk metadata rows for postmeta, usermeta, commentmeta, wc_orders_meta and
 * woocommerce_order_itemmeta, stored exactly as WordPress stores them
 * (maybe_serialize(): arrays serialized, true → '1', false → '', null → NULL),
 * without the meta API and its hooks.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Writers;

use WPCF\Growfund_Migration\Core\Db;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Writers\Meta_Writer' ) ) {

	class Meta_Writer {

		/** Meta table (without prefix) => object ID column. */
		const TABLES = array(
			'postmeta'                   => 'post_id',
			'usermeta'                   => 'user_id',
			'commentmeta'                => 'comment_id',
			'wc_orders_meta'             => 'order_id',
			'woocommerce_order_itemmeta' => 'order_item_id',
		);

		/**
		 * @param string $table Meta table without prefix (a key of self::TABLES).
		 * @param array  $rows  Lists of [object_id, meta_key, meta_value].
		 * @return void
		 */
		public static function insert( $table, array $rows ) {
			if ( ! $rows ) {
				return;
			}
			if ( ! isset( self::TABLES[ $table ] ) ) {
				throw new \InvalidArgumentException( 'Unknown meta table.' );
			}
			$values = array();
			foreach ( $rows as $row ) {
				$values[] = array( (int) $row[0], (string) $row[1], self::value( $row[2] ) );
			}
			Db::insert_rows( $table, array( self::TABLES[ $table ], 'meta_key', 'meta_value' ), $values );
		}

		/**
		 * A value as WordPress would store it.
		 *
		 * @param mixed $value Value.
		 * @return string|null
		 */
		public static function value( $value ) {
			if ( null === $value ) {
				return null;
			}
			if ( false === $value ) {
				return '';
			}
			if ( true === $value ) {
				return '1';
			}
			$value = maybe_serialize( $value );
			return is_scalar( $value ) ? (string) $value : '';
		}

		/**
		 * Whether a stored value counts as empty for "fill only if empty"
		 * ('' / null / false / empty array once unserialized).
		 *
		 * @param string|null $stored Raw meta_value.
		 * @return bool
		 */
		public static function is_empty( $stored ) {
			if ( null === $stored || '' === $stored ) {
				return true;
			}
			$value = maybe_unserialize( $stored );
			return '' === $value || null === $value || false === $value || array() === $value;
		}
	}
}
