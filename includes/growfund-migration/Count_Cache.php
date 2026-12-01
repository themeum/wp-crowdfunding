<?php
/**
 * Caches the counts of WP Crowdfunding source data for a day.
 *
 * Counting the source (all campaigns, orders, comments, bookmarks and wallet
 * records, and looking them up in the ID map) is too heavy to repeat on every
 * page load and status poll, so the results are kept in transients:
 *  - they expire after one day, which picks up changes made outside the
 *    migration (orders deleted by hand, data imported, ...);
 *  - they are flushed whenever the migration or removal itself changes the
 *    data (every batch, and when a run starts), so its own results show at once.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Count_Cache' ) ) {

	class Count_Cache {

		const PREFIX = 'wpcf_gf_count_';
		const TTL    = DAY_IN_SECONDS;

		/** Every key this cache manages (flush() deletes them all). */
		const KEYS = array( 'migration_live', 'removal_remaining', 'wallet_deposit', 'wallet_withdraw' );

		/**
		 * The cached value of $key, computing and storing it when missing or expired.
		 *
		 * @param string   $key     One of self::KEYS.
		 * @param callable $compute Produces the value.
		 * @return mixed
		 */
		public static function remember( $key, callable $compute ) {
			$cached = get_transient( self::PREFIX . $key );
			// Wrapped, so a cached 0 or empty array is not mistaken for a miss.
			if ( is_array( $cached ) && array_key_exists( 'value', $cached ) ) {
				return $cached['value'];
			}

			$value = $compute();
			set_transient( self::PREFIX . $key, array( 'value' => $value ), self::TTL );
			return $value;
		}

		/**
		 * Forget every cached count (the data has just changed).
		 *
		 * @return void
		 */
		public static function flush() {
			foreach ( self::KEYS as $key ) {
				delete_transient( self::PREFIX . $key );
			}
		}
	}
}
