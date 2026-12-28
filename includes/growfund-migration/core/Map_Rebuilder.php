<?php
/**
 * Rebuilds the ID map from the source markers the migration leaves on what it
 * creates, when the map table is missing or empty (a migration that completed
 * before the map was kept, or a map table dropped by hand).
 *
 * Markers: _wpcf_source_id on campaigns and comments, _wpcf_source_order_id
 * plus growfund_contribution_id on the Growfund orders, wpcf_source_id in a
 * withdrawal request's payout_info, and one wallet per user. Rewards are not
 * needed after the migration and are not rebuilt.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Steps\Contribution_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Map_Rebuilder' ) ) {

	class Map_Rebuilder {

		const SOURCE_KEY = '_wpcf_source_id';

		/**
		 * Create the map table if needed and fill it when it is empty.
		 *
		 * @param Context $ctx Context (its order storage decides where order meta lives).
		 * @return bool Whether the map was rebuilt.
		 */
		public static function ensure( Context $ctx ) {
			Schema::install( true );
			if ( (int) Db::scalar( 'SELECT COUNT(*) FROM ' . Id_Map::table() ) > 0 ) {
				return false;
			}
			self::campaigns();
			self::comments();
			self::contributions( $ctx );
			if ( Growfund::wallet_tables_exist() ) {
				self::withdrawals();
				self::wallets();
			}
			return true;
		}

		public static function campaigns() {
			Db::execute( 'DELETE FROM ' . Id_Map::table() . ' WHERE entity = :entity', array( 'entity' => Id_Map::CAMPAIGN ) );
			Db::execute(
				'INSERT INTO ' . Id_Map::table() . ' (entity, source_id, source_sub, target_id, target_sub, payload)
				SELECT :entity, CAST(pm.meta_value AS UNSIGNED), 0, MIN(pm.post_id), 0, NULL
				FROM ' . Db::table( 'postmeta' ) . ' pm INNER JOIN ' . Db::table( 'posts' ) . ' p ON p.ID = pm.post_id AND p.post_type = :type
				WHERE pm.meta_key = :key
				GROUP BY CAST(pm.meta_value AS UNSIGNED)',
				array(
					'entity' => Id_Map::CAMPAIGN,
					'type'   => Growfund::POST_CAMPAIGN,
					'key'    => self::SOURCE_KEY,
				)
			);
		}

		protected static function comments() {
			Db::execute(
				'INSERT INTO ' . Id_Map::table() . ' (entity, source_id, source_sub, target_id, target_sub, payload)
				SELECT :entity, CAST(cm.meta_value AS UNSIGNED), 0, MIN(cm.comment_id), 0, NULL
				FROM ' . Db::table( 'commentmeta' ) . ' cm
				INNER JOIN ' . Db::table( 'comments' ) . ' c ON c.comment_ID = cm.comment_id
				INNER JOIN ' . Db::table( 'posts' ) . ' p ON p.ID = c.comment_post_ID AND p.post_type = :type
				WHERE cm.meta_key = :key
				GROUP BY CAST(cm.meta_value AS UNSIGNED)',
				array(
					'entity' => Id_Map::COMMENT,
					'type'   => Growfund::POST_CAMPAIGN,
					'key'    => self::SOURCE_KEY,
				)
			);
		}

		protected static function contributions( Context $ctx ) {
			$hpos   = 0 === strpos( $ctx->orders()->key(), 'hpos' );
			$table  = Db::table( $hpos ? 'wc_orders_meta' : 'postmeta' );
			$column = $hpos ? 'order_id' : 'post_id';
			Db::execute(
				'INSERT INTO ' . Id_Map::table() . " (entity, source_id, source_sub, target_id, target_sub, payload)
				SELECT :entity, CAST(src.meta_value AS UNSIGNED), 0, CAST(MIN(cid.meta_value) AS UNSIGNED), MIN(src.{$column}), NULL
				FROM {$table} src
				INNER JOIN {$table} cid ON cid.{$column} = src.{$column} AND cid.meta_key = :ckey
				WHERE src.meta_key = :skey
				GROUP BY CAST(src.meta_value AS UNSIGNED)",
				array(
					'entity' => Id_Map::CONTRIBUTION,
					'ckey'   => Growfund::key( 'contribution_id' ),
					'skey'   => Contribution_Step::SOURCE_ORDER_META,
				)
			);
		}

		protected static function withdrawals() {
			$rows = array();
			foreach ( Db::select(
				'SELECT ID, payout_info FROM ' . Db::table( Growfund::TABLE_WITHDRAWAL_REQUESTS ) . ' WHERE payout_info LIKE :like ORDER BY ID ASC',
				array( 'like' => '%' . Db::wpdb()->esc_like( 'wpcf_source_id' ) . '%' )
			) as $row ) {
				$info = json_decode( (string) $row->payout_info, true );
				if ( is_array( $info ) && ! empty( $info['wpcf_source_id'] ) && ! isset( $rows[ (int) $info['wpcf_source_id'] ] ) ) {
					$rows[ (int) $info['wpcf_source_id'] ] = array( (int) $info['wpcf_source_id'], 0, (int) $row->ID );
				}
			}
			Id_Map::add( Id_Map::WITHDRAWAL, array_values( $rows ) );
		}

		protected static function wallets() {
			Db::execute(
				'INSERT INTO ' . Id_Map::table() . ' (entity, source_id, source_sub, target_id, target_sub, payload)
				SELECT :entity, user_id, 0, MIN(ID), 0, NULL FROM ' . Db::table( Growfund::TABLE_WALLETS ) . ' WHERE user_id IS NOT NULL GROUP BY user_id',
				array( 'entity' => Id_Map::WALLET )
			);
		}
	}
}
