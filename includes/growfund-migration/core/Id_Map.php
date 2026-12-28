<?php
/**
 * Source → destination ID map, kept in the map table.
 *
 * Rows are written in the same transaction as the records they describe, in
 * bulk, and are read either in bulk for one batch or joined straight into the
 * SQL of a later step. The whole map is never loaded into PHP.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Id_Map' ) ) {

	class Id_Map {

		/** Crowdfunding product → growfund_campaign post. */
		const CAMPAIGN = 'campaign';
		/** (product, reward index) → growfund_reward (target) + growfund_reward_item (target_sub); payload: reward_info JSON. */
		const REWARD = 'reward';
		/** Product comment → campaign comment. */
		const COMMENT = 'comment';
		/** Original WooCommerce order → pledge/donation (target) + new WooCommerce order (target_sub). */
		const CONTRIBUTION = 'contribution';
		/** Withdrawal post → withdrawal request. */
		const WITHDRAWAL = 'withdrawal';
		/** User → wallet. */
		const WALLET = 'wallet';

		public static function table() {
			return Db::table( Schema::MAP );
		}

		/**
		 * @param string $entity Entity.
		 * @param array  $rows   Lists of [source_id, source_sub, target_id, target_sub, payload].
		 * @return void
		 */
		public static function add( $entity, array $rows ) {
			if ( ! $rows ) {
				return;
			}
			$values = array();
			foreach ( $rows as $row ) {
				$values[] = array(
					$entity,
					(int) $row[0],
					isset( $row[1] ) ? (int) $row[1] : 0,
					(int) $row[2],
					isset( $row[3] ) ? (int) $row[3] : 0,
					isset( $row[4] ) ? $row[4] : null,
				);
			}
			Db::insert_rows( Schema::MAP, array( 'entity', 'source_id', 'source_sub', 'target_id', 'target_sub', 'payload' ), $values );
		}

		/**
		 * Target IDs for a batch of source IDs (sub 0).
		 *
		 * @param string $entity     Entity.
		 * @param int[]  $source_ids Source IDs.
		 * @return array<int, int> Source ID => target ID, for mapped ones.
		 */
		public static function targets( $entity, array $source_ids ) {
			$out = array();
			foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $source_ids ) ) ), Db::MAX_ROWS ) as $chunk ) {
				if ( ! $chunk ) {
					continue;
				}
				$rows = Db::select(
					'SELECT source_id, target_id FROM ' . self::table() . ' WHERE entity = :entity AND source_sub = 0 AND source_id IN (' . Db::id_list( $chunk ) . ')',
					array( 'entity' => $entity )
				);
				foreach ( $rows as $row ) {
					$out[ (int) $row->source_id ] = (int) $row->target_id;
				}
			}
			return $out;
		}

		/**
		 * All rows of an entity for a batch of source IDs (every sub).
		 *
		 * @param string $entity     Entity.
		 * @param int[]  $source_ids Source IDs.
		 * @return array<int, array<int, object>> Source ID => sub => row {target_id, target_sub, payload}.
		 */
		public static function rows( $entity, array $source_ids ) {
			$out = array();
			foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $source_ids ) ) ), Db::MAX_ROWS ) as $chunk ) {
				if ( ! $chunk ) {
					continue;
				}
				$rows = Db::select(
					'SELECT source_id, source_sub, target_id, target_sub, payload FROM ' . self::table() . ' WHERE entity = :entity AND source_id IN (' . Db::id_list( $chunk ) . ')',
					array( 'entity' => $entity )
				);
				foreach ( $rows as $row ) {
					$out[ (int) $row->source_id ][ (int) $row->source_sub ] = $row;
				}
			}
			return $out;
		}

		public static function count( $entity ) {
			if ( ! Schema::exists( Schema::MAP ) ) {
				return 0;
			}
			return (int) Db::scalar( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE entity = :entity', array( 'entity' => $entity ) );
		}
	}
}
