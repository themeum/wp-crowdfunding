<?php
/**
 * Source → Growfund ID map.
 *
 * Every migrated record gets a row here, written in the same transaction as
 * the record itself. It is what makes batches safe to retry (anything already
 * mapped is skipped) and it links related records across steps, without ever
 * tagging the original WP Crowdfunding data.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Id_Map' ) ) {

	class Id_Map {

		const TABLE         = 'wpcf_growfund_migration_map';
		const DB_VERSION    = '1';
		const VERSION_OPTION = 'wpcf_growfund_migration_map_db_version';

		/** @var array<string, array<string, int>> Per-request cache. */
		protected static $cache = array();

		public static function table() {
			global $wpdb;
			return $wpdb->prefix . self::TABLE;
		}

		public static function install() {
			global $wpdb;

			if ( self::DB_VERSION === get_option( self::VERSION_OPTION ) && self::exists() ) {
				return;
			}

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';

			$table   = self::table();
			$charset = $wpdb->get_charset_collate();

			dbDelta(
				"CREATE TABLE {$table} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					source_type varchar(32) NOT NULL,
					source_id varchar(64) NOT NULL,
					target_type varchar(32) NOT NULL,
					target_id bigint(20) unsigned NOT NULL,
					created_at datetime NOT NULL,
					PRIMARY KEY  (id),
					UNIQUE KEY source_target (source_type,source_id,target_type),
					KEY target (target_type,target_id)
				) {$charset};"
			);

			update_option( self::VERSION_OPTION, self::DB_VERSION, false );
		}

		public static function exists() {
			global $wpdb;
			$table = self::table();
			return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		public static function drop() {
			global $wpdb;
			$table = self::table();
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange
			delete_option( self::VERSION_OPTION );
			self::$cache = array();
		}

		/**
		 * Remove every mapping row, keeping the table.
		 */
		public static function clear() {
			global $wpdb;
			$table = self::table();
			$wpdb->query( "DELETE FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::$cache = array();
		}

		/**
		 * @param string     $source_type Source kind (campaign, order, ...).
		 * @param string|int $source_id   Source ID.
		 * @param string     $target_type Target kind (campaign, contribution, ...).
		 * @return int Target ID, 0 if not mapped.
		 */
		public static function get( $source_type, $source_id, $target_type ) {
			$found = self::get_many( $source_type, array( $source_id ), $target_type );
			return isset( $found[ (string) $source_id ] ) ? $found[ (string) $source_id ] : 0;
		}

		/**
		 * @param string $source_type Source kind.
		 * @param array  $source_ids  Source IDs.
		 * @param string $target_type Target kind.
		 * @return array<string, int> Source ID => target ID, for the mapped ones.
		 */
		public static function get_many( $source_type, array $source_ids, $target_type ) {
			$bucket = $source_type . '>' . $target_type;
			$result = array();
			$query  = array();

			foreach ( $source_ids as $id ) {
				$id = (string) $id;
				if ( isset( self::$cache[ $bucket ][ $id ] ) ) {
					// 0 is a cached "not mapped".
					if ( self::$cache[ $bucket ][ $id ] ) {
						$result[ $id ] = self::$cache[ $bucket ][ $id ];
					}
				} else {
					$query[ $id ] = $id;
				}
			}

			if ( $query ) {
				$rows = Growfund::query()->table( self::TABLE )
					->select( array( 'source_id', 'target_id' ) )
					->where( 'source_type', (string) $source_type )
					->where( 'target_type', (string) $target_type )
					->where_in( 'source_id', array_values( $query ) )
					->get();
				foreach ( (array) $rows as $row ) {
					$result[ (string) $row->source_id ] = (int) $row->target_id;
				}
				// Misses are remembered too. Only the request holding the
				// migration lock writes the map, and add() updates this cache,
				// so a cached miss cannot go stale (rollbacks flush it).
				foreach ( $query as $id ) {
					self::$cache[ $bucket ][ $id ] = isset( $result[ $id ] ) ? $result[ $id ] : 0;
				}
			}

			return $result;
		}

		/**
		 * Record a mapping. Must be called inside the item's transaction.
		 *
		 * @throws \Growfund\Exceptions\QueryException When the row cannot be written.
		 */
		public static function add( $source_type, $source_id, $target_type, $target_id ) {
			Growfund::require_loaded();

			// Throws a QueryException on a database error.
			\Growfund\QueryBuilder::raw(
				'INSERT INTO `' . self::table() . '` (source_type, source_id, target_type, target_id, created_at)
				VALUES (:source_type, :source_id, :target_type, :target_id, :created_at)
				ON DUPLICATE KEY UPDATE target_id = VALUES(target_id)',
				array(
					'source_type' => (string) $source_type,
					'source_id'   => (string) $source_id,
					'target_type' => (string) $target_type,
					'target_id'   => (int) $target_id,
					'created_at'  => Growfund::now(),
				)
			);

			self::$cache[ $source_type . '>' . $target_type ][ (string) $source_id ] = (int) $target_id;
		}

		/**
		 * Count mappings of a kind.
		 */
		public static function count( $source_type, $target_type ) {
			return Growfund::query()->table( self::TABLE )
				->where( 'source_type', (string) $source_type )
				->where( 'target_type', (string) $target_type )
				->count();
		}

		/**
		 * Distinct target IDs of a mapping kind after $cursor, ascending.
		 *
		 * @param string $source_type Source kind.
		 * @param string $target_type Target kind.
		 * @param int    $cursor      Last target ID seen.
		 * @param int    $limit       Maximum number of IDs.
		 * @return int[]
		 */
		public static function target_ids( $source_type, $target_type, $cursor, $limit ) {
			$rows = Growfund::query()->table( self::TABLE )
				->select( array( 'DISTINCT target_id' ) )
				->where( 'source_type', (string) $source_type )
				->where( 'target_type', (string) $target_type )
				->where( 'target_id', '>', (int) $cursor )
				->order_by( 'target_id', 'ASC' )
				->limit( (int) $limit )
				->get();
			return array_map(
				function ( $row ) {
					return (int) $row->target_id;
				},
				(array) $rows
			);
		}

		/**
		 * Numeric source IDs of a mapping kind after $cursor, ascending.
		 *
		 * @param string $source_type Source kind.
		 * @param string $target_type Target kind.
		 * @param int    $cursor      Last source ID seen.
		 * @param int    $limit       Maximum number of IDs.
		 * @return int[]
		 */
		public static function source_ids( $source_type, $target_type, $cursor, $limit ) {
			$rows = Growfund::query()->table( self::TABLE )
				->select( array( 'CAST(source_id AS UNSIGNED) AS id' ) )
				->where( 'source_type', (string) $source_type )
				->where( 'target_type', (string) $target_type )
				->where_raw( 'CAST(source_id AS UNSIGNED) > :cursor', array( 'cursor' => (int) $cursor ) )
				->order_by( 'id', 'ASC' )
				->limit( (int) $limit )
				->get();
			return array_map(
				function ( $row ) {
					return (int) $row->id;
				},
				(array) $rows
			);
		}

		/**
		 * Forget cached lookups (after a rollback).
		 */
		public static function flush_cache() {
			self::$cache = array();
		}
	}
}
