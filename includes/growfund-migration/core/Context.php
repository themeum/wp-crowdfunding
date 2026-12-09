<?php
/**
 * What the steps of one job share during a request: the job state, the mode,
 * the resolved WooCommerce order storage and a few site values read once.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Orders\Order_Storage_Strategy_Interface;
use WPCF\Growfund_Migration\Orders\Order_Storage_Strategy_Resolver;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Context' ) ) {

	class Context {

		/** @var Job_Store */
		public $job;

		/** @var Order_Storage_Strategy_Interface|null */
		protected $orders;

		/** @var array */
		protected $memo = array();

		public function __construct( Job_Store $job ) {
			$this->job = $job;
		}

		public function mode() {
			return (string) $this->job->get( 'mode' );
		}

		/** Whether this job is a sync run after the migration completed. */
		public function is_sync() {
			return (bool) $this->job->context( 'sync', false );
		}

		public function is_donation_mode() {
			return 'donation' === $this->mode();
		}

		/**
		 * The order storage this job started with. If WooCommerce's storage
		 * setting changed since, the job stops instead of writing to the wrong
		 * tables.
		 *
		 * @return Order_Storage_Strategy_Interface
		 * @throws Migration_Exception When the storage changed or cannot be determined.
		 */
		public function orders() {
			if ( null === $this->orders ) {
				$resolver = new Order_Storage_Strategy_Resolver();
				$strategy = $resolver->resolve();
				$expected = (string) $this->job->context( 'order_storage', '' );
				if ( '' !== $expected && $expected !== $strategy->key() ) {
					throw Migration_Exception::systemic( 'WooCommerce\'s order storage setting changed while the job was running. Switch it back to continue.' );
				}
				$this->orders = $strategy;
			}
			return $this->orders;
		}

		protected function memo( $key, callable $compute ) {
			if ( ! array_key_exists( $key, $this->memo ) ) {
				$this->memo[ $key ] = $compute();
			}
			return $this->memo[ $key ];
		}

		/** Growfund's hidden WooCommerce product (read straight from the options table). */
		public function growfund_product_id() {
			return $this->memo(
				'product',
				function () {
					return (int) Db::scalar(
						'SELECT option_value FROM ' . Db::table( 'options' ) . ' WHERE option_name = :name',
						array( 'name' => Growfund::OPTION_WC_PRODUCT_ID )
					);
				}
			);
		}

		public function default_fund_id() {
			return $this->memo(
				'fund',
				function () {
					return (int) Db::scalar( 'SELECT ID FROM ' . Db::table( Growfund::TABLE_FUNDS ) . ' WHERE is_default = 1 ORDER BY ID ASC LIMIT 1' );
				}
			);
		}

		/** Site home URL, for GUIDs (read straight from the options table). */
		public function home_url() {
			return $this->memo(
				'home',
				function () {
					$home = (string) Db::scalar( 'SELECT option_value FROM ' . Db::table( 'options' ) . " WHERE option_name = 'home'" );
					return rtrim( $home, '/' ) . '/';
				}
			);
		}

		/** usermeta key holding a user's roles on this site. */
		public function caps_key() {
			return Db::wpdb()->get_blog_prefix() . 'capabilities';
		}

		/** Current UTC time, fixed for the request. */
		public function now() {
			return $this->memo(
				'now',
				function () {
					return Db::now();
				}
			);
		}

		/** Current site-local time, fixed for the request. */
		public function now_local() {
			return $this->memo(
				'now_local',
				function () {
					return self::to_local( Db::now() );
				}
			);
		}

		/**
		 * UTC → site local time (same as get_date_from_gmt(), without filters).
		 *
		 * @param string $gmt UTC datetime.
		 * @return string
		 */
		public static function to_local( $gmt ) {
			static $zone = null;
			if ( null === $zone ) {
				$zone = wp_timezone();
			}
			try {
				$date = new \DateTime( (string) $gmt, new \DateTimeZone( 'UTC' ) );
				return $date->setTimezone( $zone )->format( 'Y-m-d H:i:s' );
			} catch ( \Throwable $e ) {
				return (string) $gmt;
			}
		}
	}
}
