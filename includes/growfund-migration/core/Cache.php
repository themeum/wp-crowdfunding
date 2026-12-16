<?php
/**
 * Narrow object-cache invalidation for rows the migration changed with SQL.
 *
 * Direct SQL bypasses the cache invalidation done by clean_post_cache() and
 * friends, but those functions fire hooks. Instead, only the cache entries of
 * existing objects whose rows changed are deleted, and the "last_changed"
 * markers that key WordPress' query caches are bumped. wp_cache_* calls fire
 * no hooks. Newly inserted rows have no cache entries to invalidate.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Cache' ) ) {

	class Cache {

		/** @var array<string, array<int, true>> Group => IDs to delete. */
		protected static $pending = array();

		/** @var array<string, true> Query cache groups to bump. */
		protected static $bump = array();

		/**
		 * Existing posts whose row or meta changed.
		 */
		public static function posts( array $ids ) {
			self::queue( array( 'posts', 'post_meta' ), $ids );
			self::$bump['posts'] = true;
		}

		/** New posts were inserted: queries over posts must not be served stale. */
		public static function new_posts() {
			self::$bump['posts'] = true;
		}

		public static function users( array $ids ) {
			self::queue( array( 'user_meta' ), $ids );
			self::$bump['users'] = true;
		}

		public static function comments() {
			self::$bump['comment'] = true;
		}

		public static function terms( array $term_ids ) {
			self::queue( array( 'terms' ), $term_ids );
			self::$bump['terms'] = true;
		}

		protected static function queue( array $groups, array $ids ) {
			foreach ( $groups as $group ) {
				foreach ( $ids as $id ) {
					self::$pending[ $group ][ (int) $id ] = true;
				}
			}
		}

		/**
		 * Apply after the batch has been committed.
		 */
		public static function flush() {
			foreach ( self::$pending as $group => $ids ) {
				foreach ( array_keys( $ids ) as $id ) {
					wp_cache_delete( $id, $group );
				}
			}
			$now = microtime();
			foreach ( array_keys( self::$bump ) as $group ) {
				wp_cache_set( 'last_changed', $now, $group );
			}
			self::$pending = array();
			self::$bump    = array();
		}

		/** Forget queued work (the batch was rolled back). */
		public static function discard() {
			self::$pending = array();
			self::$bump    = array();
		}
	}
}
