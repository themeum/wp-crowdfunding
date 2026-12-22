<?php
/**
 * Picks the order storage strategy from WooCommerce's configuration.
 *
 *  - The authoritative storage comes from OrderUtil::custom_orders_table_usage_is_enabled()
 *    (WooCommerce 7.1+); WooCommerce versions without it only have posts storage.
 *    The existence of the HPOS tables alone is never taken as "HPOS is on":
 *    they exist on many sites that still use posts.
 *  - Compatibility mode (sync) comes from WooCommerce's DataSynchronizer, with
 *    the woocommerce_custom_orders_table_data_sync_enabled option as fallback.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Orders;

use WPCF\Growfund_Migration\Core\Migration_Exception;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Orders\Order_Storage_Strategy_Resolver' ) ) {

	class Order_Storage_Strategy_Resolver {

		const HPOS_TABLES = array( 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data' );

		/**
		 * @return Order_Storage_Strategy_Interface
		 * @throws Migration_Exception When the storage cannot be determined.
		 */
		public function resolve() {
			$env = $this->environment();
			if ( $env['error'] ) {
				throw Migration_Exception::systemic( $env['error'] );
			}
			$primary = $env['hpos'] ? new Hpos_Order_Storage_Strategy() : new Legacy_Order_Storage_Strategy();
			if ( $env['sync'] ) {
				$secondary = $env['hpos'] ? new Legacy_Order_Storage_Strategy() : new Hpos_Order_Storage_Strategy();
				return new Synchronized_Order_Storage_Strategy( $primary, $secondary );
			}
			return $primary;
		}

		/**
		 * @return array{hpos: bool, sync: bool, error: string, label: string}
		 */
		public function environment() {
			$env = array(
				'hpos'  => false,
				'sync'  => false,
				'error' => '',
				'label' => '',
			);

			if ( ! class_exists( 'WooCommerce' ) || ! defined( 'WC_VERSION' ) ) {
				$env['error'] = __( 'WooCommerce must be active to read and write orders.', 'wp-crowdfunding' );
				return $env;
			}

			$util = '\Automattic\WooCommerce\Utilities\OrderUtil';
			$api  = class_exists( $util ) && method_exists( $util, 'custom_orders_table_usage_is_enabled' );
			if ( $api ) {
				try {
					$env['hpos'] = (bool) call_user_func( array( $util, 'custom_orders_table_usage_is_enabled' ) );
				} catch ( \Throwable $e ) {
					$env['error'] = __( 'WooCommerce could not report its order storage.', 'wp-crowdfunding' );
					return $env;
				}
			}

			$tables = $this->hpos_tables_exist();
			if ( $env['hpos'] && ! $tables ) {
				$env['error'] = __( 'WooCommerce uses High-Performance Order Storage, but its tables are missing.', 'wp-crowdfunding' );
				return $env;
			}

			// Sync only matters when both storages exist.
			if ( $api && $tables ) {
				$env['sync'] = $this->sync_enabled();
			}

			$env['label'] = ( $env['hpos'] ? __( 'High-Performance Order Storage (HPOS)', 'wp-crowdfunding' ) : __( 'WordPress posts storage', 'wp-crowdfunding' ) )
				. ( $env['sync'] ? ' + ' . __( 'compatibility mode (sync)', 'wp-crowdfunding' ) : '' );

			return $env;
		}

		protected function hpos_tables_exist() {
			foreach ( self::HPOS_TABLES as $table ) {
				if ( ! Order_Items::has_table( $table ) ) {
					return false;
				}
			}
			return true;
		}

		protected function sync_enabled() {
			$class = '\Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer';
			if ( function_exists( 'wc_get_container' ) && class_exists( $class ) ) {
				try {
					$sync = wc_get_container()->get( $class );
					if ( is_object( $sync ) && method_exists( $sync, 'data_sync_is_enabled' ) ) {
						return (bool) $sync->data_sync_is_enabled();
					}
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
			return 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' );
		}
	}
}
