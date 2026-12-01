<?php
/**
 * Prevents two batch requests from running at the same time.
 *
 * add_option() inserts the row only when it does not exist yet, which makes it
 * an atomic test-and-set on the options table's unique option_name key.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Lock' ) ) {

	class Lock {

		/** Seconds after which a lock left behind by a crashed request is ignored. */
		const STALE_AFTER = 300;

		/** @var string */
		protected $option;

		/** @var bool */
		protected $held = false;

		/**
		 * @param string $option Option name used as the lock.
		 */
		public function __construct( $option ) {
			$this->option = $option;
		}

		/**
		 * @return bool True when this request now holds the lock.
		 */
		public function acquire() {
			global $wpdb;

			if ( add_option( $this->option, time(), '', 'no' ) ) {
				$this->held = true;
				return true;
			}

			// Read straight from the database: the object cache may be stale.
			$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			if ( $since && ( time() - $since ) < self::STALE_AFTER ) {
				return false;
			}

			// Take over a stale lock, but only if nobody else did in the meantime.
			$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					(string) time(),
					$this->option,
					(string) $since
				)
			);
			wp_cache_delete( $this->option, 'options' );

			$this->held = 1 === (int) $updated;
			return $this->held;
		}

		public function release() {
			if ( $this->held ) {
				delete_option( $this->option );
				$this->held = false;
			}
		}

		public function is_locked() {
			global $wpdb;
			$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $since && ( time() - $since ) < self::STALE_AFTER;
		}
	}
}
