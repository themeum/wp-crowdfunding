<?php
/**
 * Read-only queries against the original WP Crowdfunding data, built with
 * Growfund's QueryBuilder.
 *
 * Nothing here writes. Orders are located through the WooCommerce order item
 * tables, which every WooCommerce version uses with both order storages
 * (posts and HPOS), and are then loaded through the WooCommerce order API.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use Growfund\Constants\WC;
use Growfund\Constants\WP;
use Growfund\QueryBuilder;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Source' ) ) {

	class Source {

		const DEPOSIT_POST_TYPE  = 'wpneo_deposit';
		const WITHDRAW_POST_TYPE = 'wpneo_withdraw';

		/**
		 * Crowdfunding products (any status but auto-draft), as in Growfund's
		 * CampaignMigrationService::get_all_campaign_query().
		 *
		 * @return QueryBuilder
		 */
		protected static function campaigns_query() {
			return Growfund::query()->table( WP::POSTS_TABLE . ' as p' )
				->inner_join( 'term_relationships as tr', 'p.ID', 'tr.object_id' )
				->inner_join( 'term_taxonomy as tt', 'tr.term_taxonomy_id', 'tt.term_taxonomy_id' )
				->inner_join( 'terms as t', 'tt.term_id', 't.term_id' )
				->where( 'p.post_type', 'product' )
				->where( 'p.post_status', '<>', 'auto-draft' )
				->where( 'tt.taxonomy', 'product_type' )
				->where( 't.slug', 'crowdfunding' );
		}

		/**
		 * "{column} IN (crowdfunding product IDs)" as a raw WHERE condition.
		 * Products of any status count, so orders and comments of trashed
		 * campaigns are still found.
		 *
		 * @param QueryBuilder $query  Query to add the condition to.
		 * @param string       $column Column (or expression) holding a product ID.
		 * @return QueryBuilder
		 */
		protected static function where_campaign( QueryBuilder $query, $column ) {
			$tr = QueryBuilder::prefix( 'term_relationships' );
			$tt = QueryBuilder::prefix( 'term_taxonomy' );
			$t  = QueryBuilder::prefix( 'terms' );

			return $query->where_raw(
				"{$column} IN (
					SELECT wpcf_tr.object_id FROM `{$tr}` wpcf_tr
					INNER JOIN `{$tt}` wpcf_tt ON wpcf_tt.term_taxonomy_id = wpcf_tr.term_taxonomy_id AND wpcf_tt.taxonomy = :wpcf_taxonomy
					INNER JOIN `{$t}` wpcf_t ON wpcf_t.term_id = wpcf_tt.term_id AND wpcf_t.slug = :wpcf_product_type
				)",
				array(
					'wpcf_taxonomy'     => 'product_type',
					'wpcf_product_type' => 'crowdfunding',
				)
			);
		}

		/**
		 * Pluck an integer column from QueryBuilder results.
		 *
		 * @param object[] $rows   Rows.
		 * @param string   $column Column.
		 * @return int[]
		 */
		protected static function ids( $rows, $column ) {
			return array_map(
				function ( $row ) use ( $column ) {
					return (int) $row->{$column};
				},
				(array) $rows
			);
		}

		/**
		 * Crowdfunding product IDs after $cursor, ascending.
		 */
		public static function campaign_ids( $cursor, $limit ) {
			$rows = self::campaigns_query()
				->select( array( 'p.ID' ) )
				->where( 'p.ID', '>', (int) $cursor )
				->order_by( 'p.ID', 'ASC' )
				->limit( (int) $limit )
				->get();
			return self::ids( $rows, 'ID' );
		}

		public static function count_campaigns() {
			return self::campaigns_query()->count( 'DISTINCT p.ID' );
		}

		/**
		 * Order IDs containing a crowdfunding product line item.
		 * Refund records carry line items too; they are filtered out when loaded.
		 *
		 * @return QueryBuilder
		 */
		protected static function orders_query() {
			$query = Growfund::query()->table( WC::ORDER_ITEM . ' as oi' )
				->inner_join( WC::ORDER_ITEM_META . ' as im', 'im.order_item_id', 'oi.order_item_id' )
				->where( 'oi.order_item_type', 'line_item' )
				->where( 'im.meta_key', '_product_id' );
			return self::where_campaign( $query, 'CAST(im.meta_value AS UNSIGNED)' );
		}

		public static function order_ids( $cursor, $limit ) {
			$rows = self::orders_query()
				->select( array( 'DISTINCT oi.order_id' ) )
				->where( 'oi.order_id', '>', (int) $cursor )
				->order_by( 'oi.order_id', 'ASC' )
				->limit( (int) $limit )
				->get();
			return self::ids( $rows, 'order_id' );
		}

		public static function count_orders() {
			return self::orders_query()->count( 'DISTINCT oi.order_id' );
		}

		/**
		 * Approved and pending comments/reviews on crowdfunding products.
		 *
		 * @return QueryBuilder
		 */
		protected static function comments_query() {
			$query = Growfund::query()->table( 'comments as c' )
				->where_in( 'c.comment_type', array( '', 'comment', 'review' ) )
				->where_in( 'c.comment_approved', array( '0', '1' ) );
			return self::where_campaign( $query, 'c.comment_post_ID' );
		}

		public static function comment_ids( $cursor, $limit ) {
			$rows = self::comments_query()
				->select( array( 'c.comment_ID' ) )
				->where( 'c.comment_ID', '>', (int) $cursor )
				->order_by( 'c.comment_ID', 'ASC' )
				->limit( (int) $limit )
				->get();
			return self::ids( $rows, 'comment_ID' );
		}

		public static function count_comments() {
			return self::comments_query()->count();
		}

		/**
		 * usermeta rows holding a user's loved (bookmarked) campaigns.
		 *
		 * @return QueryBuilder
		 */
		protected static function bookmarks_query() {
			return Growfund::query()->table( WP::USER_META_TABLE )->where( 'meta_key', 'loved_campaign_ids' );
		}

		public static function bookmark_meta_ids( $cursor, $limit ) {
			$rows = self::bookmarks_query()
				->select( array( 'umeta_id' ) )
				->where( 'umeta_id', '>', (int) $cursor )
				->order_by( 'umeta_id', 'ASC' )
				->limit( (int) $limit )
				->get();
			return self::ids( $rows, 'umeta_id' );
		}

		public static function count_bookmark_meta() {
			return self::bookmarks_query()->count();
		}

		/**
		 * loved_campaign_ids usermeta rows after $cursor, ascending, with their
		 * users primed in the object cache.
		 *
		 * @param int $cursor Last umeta_id seen.
		 * @param int $limit  Maximum number of rows.
		 * @return object[] {umeta_id, user_id, meta_value}
		 */
		public static function bookmark_rows( $cursor, $limit ) {
			$rows = (array) self::bookmarks_query()
				->select( array( 'umeta_id', 'user_id', 'meta_value' ) )
				->where( 'umeta_id', '>', (int) $cursor )
				->order_by( 'umeta_id', 'ASC' )
				->limit( (int) $limit )
				->get();
			if ( $rows ) {
				cache_users( self::ids( $rows, 'user_id' ) );
			}
			return $rows;
		}

		/**
		 * One loved_campaign_ids usermeta row.
		 *
		 * @param int $umeta_id Row ID.
		 * @return object|null {user_id, meta_value}
		 */
		public static function bookmark_meta( $umeta_id ) {
			return Growfund::query()->table( WP::USER_META_TABLE )
				->select( array( 'user_id', 'meta_value' ) )
				->where( 'umeta_id', (int) $umeta_id )
				->first();
		}

		/**
		 * WP Crowdfunding Pro wallet posts (deposits or withdrawals).
		 */
		public static function wallet_post_ids( $post_type, $cursor, $limit ) {
			$rows = Growfund::query()->table( WP::POSTS_TABLE )
				->select( array( 'ID' ) )
				->where( 'post_type', (string) $post_type )
				->where( 'ID', '>', (int) $cursor )
				->order_by( 'ID', 'ASC' )
				->limit( (int) $limit )
				->get();
			return self::ids( $rows, 'ID' );
		}

		public static function count_wallet_posts( $post_type ) {
			$count = function () use ( $post_type ) {
				return Growfund::query()->table( WP::POSTS_TABLE )->where( 'post_type', (string) $post_type )->count();
			};
			// Read on every status request (checks, wallet steps), so cached for a day.
			$keys = array(
				self::DEPOSIT_POST_TYPE  => 'wallet_deposit',
				self::WITHDRAW_POST_TYPE => 'wallet_withdraw',
			);
			return isset( $keys[ $post_type ] ) ? (int) Count_Cache::remember( $keys[ $post_type ], $count ) : $count();
		}

		public static function has_wallet_data() {
			return self::count_wallet_posts( self::DEPOSIT_POST_TYPE ) > 0 || self::count_wallet_posts( self::WITHDRAW_POST_TYPE ) > 0;
		}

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
		 * The campaign's rewards (wpneo_reward), indexed from 0.
		 *
		 * @param int $product_id Crowdfunding product ID.
		 * @return array
		 */
		public static function rewards( $product_id ) {
			return array_values( array_filter( self::json( get_post_meta( $product_id, 'wpneo_reward', true ) ), 'is_array' ) );
		}

		/**
		 * Find which reward of a campaign an order selected.
		 *
		 * The order stores a copy of the reward (wpneo_selected_reward), not its
		 * index, so it is matched on amount, then description.
		 *
		 * @param int   $product_id Crowdfunding product ID.
		 * @param array $selected   Reward stored on the order.
		 * @return int|null Reward index, or null.
		 */
		public static function reward_index( $product_id, array $selected ) {
			if ( empty( $selected ) || ! isset( $selected['wpneo_rewards_pladge_amount'] ) ) {
				return null;
			}
			$amount     = Growfund::cents( $selected['wpneo_rewards_pladge_amount'] );
			$candidates = array();
			foreach ( self::rewards( $product_id ) as $index => $reward ) {
				if ( Growfund::cents( isset( $reward['wpneo_rewards_pladge_amount'] ) ? $reward['wpneo_rewards_pladge_amount'] : 0 ) === $amount ) {
					$candidates[] = $index;
				}
			}
			if ( count( $candidates ) > 1 && isset( $selected['wpneo_rewards_description'] ) ) {
				foreach ( $candidates as $index ) {
					$rewards = self::rewards( $product_id );
					if ( isset( $rewards[ $index ]['wpneo_rewards_description'] ) && $rewards[ $index ]['wpneo_rewards_description'] === $selected['wpneo_rewards_description'] ) {
						return $index;
					}
				}
			}
			return $candidates ? $candidates[0] : null;
		}
	}
}
