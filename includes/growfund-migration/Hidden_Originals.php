<?php
/**
 * Keeps WooCommerce from listing a contribution twice.
 *
 * A migrated contribution exists as two orders until "Delete old data" runs:
 * the original and its Growfund copy (which carries _wpcf_source_order_id).
 * Order lists, "My account" orders, the REST API and the status counts skip
 * the original while its copy exists. Nothing is changed in the database,
 * and an original can still be opened by its address.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use WPCF\Growfund_Migration\Steps\Contribution_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Hidden_Originals' ) ) {

	class Hidden_Originals {

		const POST_TYPE = 'shop_order';

		public static function register() {
			// High-performance order storage.
			add_filter( 'woocommerce_orders_table_query_clauses', array( self::class, 'hpos_clauses' ), 10, 1 );
			add_filter( 'woocommerce_' . self::POST_TYPE . '_list_table_order_count', array( self::class, 'hpos_count' ), 10, 2 );
			// Orders stored as posts.
			add_filter( 'posts_where', array( self::class, 'posts_where' ), 10, 2 );
			add_filter( 'wp_count_posts', array( self::class, 'posts_count' ), 10, 2 );
			add_filter( 'views_edit-' . self::POST_TYPE, array( self::class, 'posts_views' ) );
		}

		/**
		 * Only while originals can still exist next to their copies.
		 */
		public static function active() {
			static $active = null;
			if ( null === $active ) {
				$active = Migration::has_run() && ! Removal::is_completed();
			}
			return $active;
		}

		/**
		 * Order IDs of originals that have a copy.
		 *
		 * @param string $meta_table Table without prefix: wc_orders_meta or postmeta.
		 */
		protected static function originals_sql( $meta_table ) {
			global $wpdb;
			return 'SELECT CAST(meta_value AS UNSIGNED) FROM ' . $wpdb->prefix . $meta_table . $wpdb->prepare( ' WHERE meta_key = %s', Contribution_Step::SOURCE_ORDER_META );
		}

		/** @param string[] $clauses Query clauses. */
		public static function hpos_clauses( $clauses ) {
			global $wpdb;
			if ( ! self::active() || ! is_array( $clauses ) ) {
				return $clauses;
			}
			$clauses['where'] = ( isset( $clauses['where'] ) ? $clauses['where'] : '' )
				. " AND {$wpdb->prefix}wc_orders.id NOT IN (" . self::originals_sql( 'wc_orders_meta' ) . ')';
			return $clauses;
		}

		/**
		 * Status counts above the order list (high-performance storage).
		 *
		 * @param int      $count    Orders in these statuses.
		 * @param string[] $statuses Statuses (with the wc- prefix).
		 */
		public static function hpos_count( $count, $statuses ) {
			global $wpdb;
			if ( ! self::active() || ! $statuses ) {
				return $count;
			}
			list( $in, $bindings ) = \WPCF\Growfund_Migration\Core\Db::in_list( array_values( (array) $statuses ), 's' );
			$hidden                = (int) \WPCF\Growfund_Migration\Core\Db::scalar(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE type = :type AND status IN ({$in}) AND id IN (" . self::originals_sql( 'wc_orders_meta' ) . ')',
				array_merge( array( 'type' => self::POST_TYPE ), $bindings )
			);
			return max( 0, (int) $count - $hidden );
		}

		/**
		 * @param string    $where WHERE clause.
		 * @param \WP_Query $query Query.
		 */
		public static function posts_where( $where, $query ) {
			global $wpdb;
			if ( ! self::active() || ! $query instanceof \WP_Query ) {
				return $where;
			}
			$types = (array) $query->get( 'post_type' );
			if ( ! in_array( self::POST_TYPE, $types, true ) ) {
				return $where;
			}
			return $where . " AND {$wpdb->posts}.ID NOT IN (" . self::originals_sql( 'postmeta' ) . ')';
		}

		/**
		 * The "Mine" tab above the order list counts the current user's orders with
		 * its own query; take the hidden originals out of it.
		 *
		 * @param string[] $views Links above the list.
		 */
		public static function posts_views( $views ) {
			global $wpdb;
			if ( ! self::active() || ! is_array( $views ) || empty( $views['mine'] ) ) {
				return $views;
			}
			$hidden = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_author = %d AND post_status NOT IN ('trash', 'auto-draft') AND ID IN (",
					self::POST_TYPE,
					get_current_user_id()
				) . self::originals_sql( 'postmeta' ) . ')'
			);
			if ( $hidden > 0 ) {
				$views['mine'] = preg_replace_callback(
					'/(<span class="count">\()([\d.,]+)(\)<\/span>)/',
					function ( $m ) use ( $hidden ) {
						return $m[1] . number_format_i18n( max( 0, (int) preg_replace( '/\D/', '', $m[2] ) - $hidden ) ) . $m[3];
					},
					$views['mine'],
					1
				);
			}
			return $views;
		}

		/**
		 * Status counts of orders stored as posts.
		 *
		 * @param object $counts Counts by status.
		 * @param string $type   Post type.
		 */
		public static function posts_count( $counts, $type ) {
			global $wpdb;
			if ( self::POST_TYPE !== $type || ! self::active() || ! is_object( $counts ) ) {
				return $counts;
			}
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT post_status, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = %s AND ID IN (", self::POST_TYPE ) . self::originals_sql( 'postmeta' ) . ') GROUP BY post_status'
			);
			$counts = clone $counts;
			foreach ( (array) $rows as $row ) {
				if ( isset( $counts->{$row->post_status} ) ) {
					$counts->{$row->post_status} = max( 0, (int) $counts->{$row->post_status} - (int) $row->n );
				}
			}
			return $counts;
		}
	}
}
