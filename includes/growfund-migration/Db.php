<?php
/**
 * Small database helpers for the migration.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Db' ) ) {

	class Db {

		public static function begin() {
			Growfund::require_loaded();
			\Growfund\QueryBuilder::begin_transaction();
		}

		public static function commit() {
			\Growfund\QueryBuilder::commit();
		}

		public static function rollback() {
			\Growfund\QueryBuilder::rollback();
			// Cached objects may describe rows that no longer exist.
			Id_Map::flush_cache();
			self::flush_runtime_cache();
		}

		/**
		 * Run $callback in a transaction.
		 *
		 * @param callable $callback Work to do.
		 * @return mixed The callback's return value.
		 * @throws \Throwable Re-thrown after rolling back.
		 */
		public static function transaction( callable $callback ) {
			self::begin();
			try {
				$result = $callback();
				self::commit();
				return $result;
			} catch ( \Throwable $e ) {
				self::rollback();
				throw $e;
			}
		}

		/**
		 * Insert a prepared DTO through Growfund's QueryBuilder and return its ID.
		 *
		 * Records are always prepared as DTOs first (never as ad-hoc arrays), so
		 * only the fields the DTO declares reach the table.
		 *
		 * @param string            $table Table name without the WordPress prefix (Growfund\Constants\Tables).
		 * @param \Growfund\DTO\DTO $dto   The record.
		 * @return int
		 * @throws \RuntimeException On database error.
		 */
		public static function insert( $table, \Growfund\DTO\DTO $dto ) {
			$row = $dto->to_array();
			// Let the table assign the primary key.
			foreach ( array( 'ID', 'id' ) as $key ) {
				if ( array_key_exists( $key, $row ) && empty( $row[ $key ] ) ) {
					unset( $row[ $key ] );
				}
			}

			$id = Growfund::query()->table( $table )->create( self::normalize( $row ) );
			if ( ! $id ) {
				/* translators: %s: table name */
				throw new \RuntimeException( sprintf( esc_html__('Database insert into %s failed.', 'wp-crowdfunding'), esc_html($table) ) );
			}
			return (int) $id;
		}

		/**
		 * Update rows from a prepared DTO through Growfund's QueryBuilder.
		 * Use $dto->pick( array( ... ) ) to write only some fields.
		 *
		 * @param string            $table Table name without the WordPress prefix.
		 * @param \Growfund\DTO\DTO $dto   The fields to write.
		 * @param array             $where Column => value (AND).
		 * @return int Number of rows affected.
		 * @throws \RuntimeException On database error.
		 */
		public static function update( $table, \Growfund\DTO\DTO $dto, array $where ) {
			$query = Growfund::query()->table( $table );
			foreach ( $where as $column => $value ) {
				$query->where( $column, $value );
			}
			$result = $query->update( self::normalize( $dto->to_array() ) );
			if ( false === $result ) {
				/* translators: %s: table name */
				throw new \RuntimeException( sprintf( esc_html__('Database update of %s failed.', 'wp-crowdfunding'), esc_html($table) ) );
			}
			return (int) $result;
		}

		/**
		 * QueryBuilder binds booleans as strings; store them as 0/1.
		 *
		 * @param array $row Column => value.
		 * @return array
		 */
		protected static function normalize( array $row ) {
			foreach ( $row as $column => $value ) {
				if ( is_bool( $value ) ) {
					$row[ $column ] = (int) $value;
				}
			}
			return $row;
		}

		/**
		 * Keep long batches from growing the in-memory object cache.
		 */
		public static function flush_runtime_cache() {
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
				return;
			}
			global $wp_object_cache;
			if ( is_object( $wp_object_cache ) && isset( $wp_object_cache->cache ) && ! wp_using_ext_object_cache() ) {
				$wp_object_cache->cache = array();
			}
		}

		/**
		 * Comma-separated list of integers, safe to put in SQL.
		 *
		 * @param array $ids IDs.
		 * @return string
		 */
		public static function id_list( array $ids ) {
			$ids = array_filter( array_map( 'absint', $ids ) );
			return $ids ? implode( ',', $ids ) : '0';
		}
	}
}
