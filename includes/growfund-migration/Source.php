<?php
/**
 * Read-only queries against the original WP Crowdfunding data.
 *
 * Every listing is keyset-paginated on an indexed column (ID > cursor ORDER BY
 * ID LIMIT n), never OFFSET. Crowdfunding products are identified by their
 * product_type term ("crowdfunding"), whose term_taxonomy_id is read once and
 * then matched through the term_relationships primary key.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use WPCF\Growfund_Migration\Core\Db;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Source' ) ) {

	class Source {

		const DEPOSIT_POST_TYPE  = 'wpneo_deposit';
		const WITHDRAW_POST_TYPE = 'wpneo_withdraw';

		/** Meta of a crowdfunding product the migration reads. */
		const CAMPAIGN_META = array( '_product_image_gallery', '_thumbnail_id', 'wpneo_funding_video', '_nf_duration_start', '_nf_duration_end', 'wpneo_funding_minimum_price', 'wpneo_funding_maximum_price', '_nf_location', 'wpneo_show_contributor_table', '_nf_funding_goal', 'wpcf_predefined_pledge_amount', 'wpneo_reward', 'wpneo_campaign_updates', 'wpneo_campaign_end_method' );

		/** @var int|null */
		protected static $tt = null;

		/**
		 * term_taxonomy_id of the "crowdfunding" product type (0 when missing).
		 *
		 * @return int
		 */
		public static function crowdfunding_tt() {
			if ( null === self::$tt ) {
				self::$tt = (int) Db::scalar(
					'SELECT tt.term_taxonomy_id FROM ' . Db::table( 'term_taxonomy' ) . ' tt INNER JOIN ' . Db::table( 'terms' ) . ' t ON t.term_id = tt.term_id
					WHERE tt.taxonomy = :tax AND t.slug = :slug LIMIT 1',
					array(
						'tax'  => 'product_type',
						'slug' => 'crowdfunding',
					)
				);
			}
			return self::$tt;
		}

		/* ---------- Campaigns ---------- */

		protected static function campaign_from() {
			return Db::table( 'posts' ) . ' p INNER JOIN ' . Db::table( 'term_relationships' ) . ' tr ON tr.object_id = p.ID AND tr.term_taxonomy_id = :tt
				WHERE p.post_type = :type AND p.post_status <> :auto';
		}

		protected static function campaign_bindings() {
			return array(
				'tt'   => self::crowdfunding_tt(),
				'type' => 'product',
				'auto' => 'auto-draft',
			);
		}

		public static function campaign_ids( $cursor, $limit ) {
			return Db::int_col(
				'SELECT p.ID FROM ' . self::campaign_from() . ' AND p.ID > :cursor ORDER BY p.ID ASC LIMIT ' . (int) $limit,
				array_merge( self::campaign_bindings(), array( 'cursor' => (int) $cursor ) )
			);
		}

		/**
		 * @param int $after Count only products with a higher ID.
		 */
		public static function count_campaigns( $after = 0 ) {
			return (int) Db::scalar( 'SELECT COUNT(DISTINCT p.ID) FROM ' . self::campaign_from() . ' AND p.ID > :after', array_merge( self::campaign_bindings(), array( 'after' => (int) $after ) ) );
		}

		/**
		 * Crowdfunding products among $ids (any status: orders of trashed
		 * campaigns still belong to them).
		 *
		 * @param int[] $ids Product IDs.
		 * @return array<int, true>
		 */
		public static function crowdfunding_products( array $ids ) {
			$out = array();
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
			foreach ( array_chunk( $ids, Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::int_col( 'SELECT object_id FROM ' . Db::table( 'term_relationships' ) . ' WHERE term_taxonomy_id = :tt AND object_id IN (' . Db::id_list( $chunk ) . ')', array( 'tt' => self::crowdfunding_tt() ) ) as $id ) {
					$out[ $id ] = true;
				}
			}
			return $out;
		}

		/**
		 * Post rows of a batch of products.
		 *
		 * @param int[] $ids Product IDs.
		 * @return object[] ID => row.
		 */
		public static function posts( array $ids ) {
			$out = array();
			if ( ! $ids ) {
				return $out;
			}
			foreach ( Db::select( 'SELECT * FROM ' . Db::table( 'posts' ) . ' WHERE ID IN (' . Db::id_list( $ids ) . ')' ) as $row ) {
				$out[ (int) $row->ID ] = $row;
			}
			return $out;
		}

		/**
		 * First value of each wanted meta key, for a batch of posts.
		 *
		 * @param int[]    $ids  Post IDs.
		 * @param string[] $keys Meta keys.
		 * @return array<int, array<string, string>>
		 */
		public static function post_meta( array $ids, array $keys ) {
			$out = array();
			if ( ! $ids || ! $keys ) {
				return $out;
			}
			list( $in, $bindings ) = Db::in_list( $keys, 'k' );
			foreach ( array_chunk( $ids, Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::select( 'SELECT post_id, meta_key, meta_value FROM ' . Db::table( 'postmeta' ) . ' WHERE post_id IN (' . Db::id_list( $chunk ) . ") AND meta_key IN ({$in}) ORDER BY meta_id ASC", $bindings ) as $row ) {
					$id = (int) $row->post_id;
					if ( ! isset( $out[ $id ][ (string) $row->meta_key ] ) ) {
						$out[ $id ][ (string) $row->meta_key ] = (string) $row->meta_value;
					}
				}
			}
			return $out;
		}

		/* ---------- Orders ---------- */

		protected static function order_from() {
			return Db::table( 'woocommerce_order_items' ) . ' oi
				INNER JOIN ' . Db::table( 'woocommerce_order_itemmeta' ) . ' im ON im.order_item_id = oi.order_item_id AND im.meta_key = :pkey
				INNER JOIN ' . Db::table( 'term_relationships' ) . ' tr ON tr.object_id = CAST(im.meta_value AS UNSIGNED) AND tr.term_taxonomy_id = :tt
				WHERE oi.order_item_type = :itype
				AND NOT EXISTS (SELECT 1 FROM ' . Db::table( 'posts' ) . ' rp WHERE rp.ID = oi.order_id AND rp.post_type = :rtype1)'
				. ( self::has_table( 'wc_orders' ) ? ' AND NOT EXISTS (SELECT 1 FROM ' . Db::table( 'wc_orders' ) . ' ro WHERE ro.id = oi.order_id AND ro.type = :rtype2)' : '' );
		}

		/**
		 * Whether a table exists. Needs no Growfund, which is not active yet when
		 * the migration screen is first shown.
		 *
		 * @param string $table Table without prefix.
		 */
		protected static function has_table( $table ) {
			global $wpdb;
			static $known = array();
			if ( ! isset( $known[ $table ] ) ) {
				$name            = $wpdb->prefix . $table;
				$known[ $table ] = $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
			}
			return $known[ $table ];
		}

		/**
		 * Refunds also carry the product in their line items. They are not
		 * contributions: leaving them out keeps a refund made after the
		 * migration from counting as new data to bring over.
		 */
		protected static function order_bindings() {
			$bindings = array(
				'pkey'   => '_product_id',
				'tt'     => self::crowdfunding_tt(),
				'itype'  => 'line_item',
				'rtype1' => 'shop_order_refund',
			);
			if ( self::has_table( 'wc_orders' ) ) {
				$bindings['rtype2'] = 'shop_order_refund';
			}
			return $bindings;
		}

		/**
		 * IDs of orders (and refunds, filtered out when loaded) with a
		 * crowdfunding line item. Order items exist in both order storages.
		 */
		public static function order_ids( $cursor, $limit ) {
			return Db::int_col(
				'SELECT DISTINCT oi.order_id FROM ' . self::order_from() . ' AND oi.order_id > :cursor ORDER BY oi.order_id ASC LIMIT ' . (int) $limit,
				array_merge( self::order_bindings(), array( 'cursor' => (int) $cursor ) )
			);
		}

		/**
		 * @param int $after Count only orders with a higher ID.
		 */
		public static function count_orders( $after = 0 ) {
			return (int) Db::scalar( 'SELECT COUNT(DISTINCT oi.order_id) FROM ' . self::order_from() . ' AND oi.order_id > :after', array_merge( self::order_bindings(), array( 'after' => (int) $after ) ) );
		}

		/**
		 * Orders still in "Processing" (paid, not yet completed) with a crowdfunding
		 * line item, and what they add up to. WP Crowdfunding counted only completed
		 * orders as raised; Growfund counts these too.
		 *
		 * @param bool $hpos Whether order statuses are in wc_orders (otherwise in posts).
		 * @return array{orders: int, amount: float}
		 */
		public static function processing_orders( $hpos ) {
			global $wpdb;
			$none = array(
				'orders' => 0,
				'amount' => 0.0,
			);
			// Plain $wpdb: the migration screen runs before Growfund is active.
			$tt = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT tt.term_taxonomy_id FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND t.slug = %s LIMIT 1",
					'product_type',
					'crowdfunding'
				)
			);
			if ( ! $tt ) {
				return $none;
			}
			$p      = $wpdb->prefix;
			$status = $hpos
				? "{$p}wc_orders o ON o.id = oi.order_id AND o.status = %s"
				: "{$wpdb->posts} o ON o.ID = oi.order_id AND o.post_status = %s";
			$row    = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT oi.order_id) AS orders, COALESCE(SUM(CAST(lt.meta_value AS DECIMAL(20,6))), 0) AS amount FROM {$p}woocommerce_order_items oi
					INNER JOIN {$p}woocommerce_order_itemmeta im ON im.order_item_id = oi.order_item_id AND im.meta_key = %s
					INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = CAST(im.meta_value AS UNSIGNED) AND tr.term_taxonomy_id = %d
					INNER JOIN {$status}
					LEFT JOIN {$p}woocommerce_order_itemmeta lt ON lt.order_item_id = oi.order_item_id AND lt.meta_key = %s
					WHERE oi.order_item_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names only.
					'_product_id',
					$tt,
					'wc-processing',
					'_line_total',
					'line_item'
				)
			);
			return $row ? array(
				'orders' => (int) $row->orders,
				'amount' => (float) $row->amount,
			) : $none;
		}

		/* ---------- Comments ---------- */

		protected static function comment_from() {
			return Db::table( 'comments' ) . ' c
				INNER JOIN ' . Db::table( 'term_relationships' ) . " tr ON tr.object_id = c.comment_post_ID AND tr.term_taxonomy_id = :tt
				WHERE c.comment_type IN (:t1, :t2, :t3) AND c.comment_approved IN (:a0, :a1)";
		}

		protected static function comment_bindings() {
			return array(
				'tt' => self::crowdfunding_tt(),
				't1' => '',
				't2' => 'comment',
				't3' => 'review',
				'a0' => '0',
				'a1' => '1',
			);
		}

		public static function comment_ids( $cursor, $limit ) {
			return Db::int_col(
				'SELECT c.comment_ID FROM ' . self::comment_from() . ' AND c.comment_ID > :cursor ORDER BY c.comment_ID ASC LIMIT ' . (int) $limit,
				array_merge( self::comment_bindings(), array( 'cursor' => (int) $cursor ) )
			);
		}

		/**
		 * @param int $after Count only comments with a higher ID.
		 */
		public static function count_comments( $after = 0 ) {
			return (int) Db::scalar( 'SELECT COUNT(*) FROM ' . self::comment_from() . ' AND c.comment_ID > :after', array_merge( self::comment_bindings(), array( 'after' => (int) $after ) ) );
		}

		/* ---------- Bookmarks ---------- */

		/**
		 * loved_campaign_ids rows after $cursor.
		 *
		 * @return object[] {umeta_id, user_id, meta_value}
		 */
		public static function bookmark_rows( $cursor, $limit ) {
			return Db::select(
				'SELECT umeta_id, user_id, meta_value FROM ' . Db::table( 'usermeta' ) . ' WHERE meta_key = :key AND umeta_id > :cursor ORDER BY umeta_id ASC LIMIT ' . (int) $limit,
				array(
					'key'    => 'loved_campaign_ids',
					'cursor' => (int) $cursor,
				)
			);
		}

		public static function bookmark_row_ids( $cursor, $limit ) {
			return array_map(
				function ( $row ) {
					return (int) $row->umeta_id;
				},
				self::bookmark_rows( $cursor, $limit )
			);
		}

		/* ---------- Wallet (WP Crowdfunding Pro) ---------- */

		public static function wallet_post_ids( $post_type, $cursor, $limit ) {
			return Db::int_col(
				'SELECT ID FROM ' . Db::table( 'posts' ) . ' WHERE post_type = :type AND ID > :cursor ORDER BY ID ASC LIMIT ' . (int) $limit,
				array(
					'type'   => (string) $post_type,
					'cursor' => (int) $cursor,
				)
			);
		}

		/**
		 * @param string $post_type Wallet post type.
		 * @param int    $after     Count only posts with a higher ID.
		 * @param int    $up_to     Count only posts up to this ID (0: no limit).
		 */
		public static function count_wallet_posts( $post_type, $after = 0, $up_to = 0 ) {
			static $counts = array();
			$key = $post_type . ':' . (int) $after . ':' . (int) $up_to;
			if ( ! isset( $counts[ $key ] ) ) {
				$counts[ $key ] = (int) Db::scalar(
					'SELECT COUNT(*) FROM ' . Db::table( 'posts' ) . ' WHERE post_type = :type AND ID > :after' . ( $up_to ? ' AND ID <= :upto' : '' ),
					array_merge(
						array(
							'type'  => (string) $post_type,
							'after' => (int) $after,
						),
						$up_to ? array( 'upto' => (int) $up_to ) : array()
					)
				);
			}
			return $counts[ $key ];
		}

		public static function has_wallet_data() {
			return self::count_wallet_posts( self::DEPOSIT_POST_TYPE ) > 0 || self::count_wallet_posts( self::WITHDRAW_POST_TYPE ) > 0;
		}

		/* ---------- Values ---------- */

		/**
		 * Decode a JSON meta value into an array.
		 *
		 * @param mixed $value Meta value.
		 * @return array
		 */
		public static function json( $value ) {
			if ( is_array( $value ) ) {
				return $value;
			}
			if ( ! is_string( $value ) || '' === $value ) {
				return array();
			}
			$decoded = json_decode( $value, true );
			if ( null === $decoded ) {
				$decoded = json_decode( stripslashes( $value ), true );
			}
			return is_array( $decoded ) ? $decoded : array();
		}

		/**
		 * A campaign's rewards (wpneo_reward), indexed from 0.
		 *
		 * @param string $raw Raw meta value.
		 * @return array
		 */
		public static function rewards( $raw ) {
			return array_values( array_filter( self::json( $raw ), 'is_array' ) );
		}

		/**
		 * Which reward of a campaign an order selected. The order stores a copy of
		 * the reward (wpneo_selected_reward), not its index, so it is matched on
		 * amount, then description.
		 *
		 * @param array $rewards  Campaign rewards.
		 * @param array $selected Reward stored on the order.
		 * @return int|null Reward index.
		 */
		public static function reward_index( array $rewards, array $selected ) {
			if ( empty( $selected ) || ! isset( $selected['wpneo_rewards_pladge_amount'] ) ) {
				return null;
			}
			$amount     = Growfund::cents( $selected['wpneo_rewards_pladge_amount'] );
			$candidates = array();
			foreach ( $rewards as $index => $reward ) {
				if ( Growfund::cents( isset( $reward['wpneo_rewards_pladge_amount'] ) ? $reward['wpneo_rewards_pladge_amount'] : 0 ) === $amount ) {
					$candidates[] = $index;
				}
			}
			if ( count( $candidates ) > 1 && isset( $selected['wpneo_rewards_description'] ) ) {
				foreach ( $candidates as $index ) {
					if ( isset( $rewards[ $index ]['wpneo_rewards_description'] ) && $rewards[ $index ]['wpneo_rewards_description'] === $selected['wpneo_rewards_description'] ) {
						return $index;
					}
				}
			}
			return $candidates ? $candidates[0] : null;
		}
	}
}
