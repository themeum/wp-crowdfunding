<?php
/**
 * The migration's own temporary tables.
 *
 *  - jobs:     one row per running job (migration or removal): status, lease,
 *              per-step cursors and counters. Updated in the same database
 *              transaction as the batch it describes.
 *  - map:      source → destination IDs (campaigns, rewards, comments,
 *              contributions, withdrawals), resolved with SQL joins.
 *  - failures: records that could not be migrated, for "Retry".
 *
 * They are durable InnoDB tables (not connection-scoped TEMPORARY tables) so a
 * job survives page reloads and interrupted requests. They are created when a
 * job starts and dropped once it has completed and been validated.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Schema' ) ) {

	class Schema {

		const JOBS     = 'wpcf_gf_jobs';
		const MAP      = 'wpcf_gf_map';
		const FAILURES = 'wpcf_gf_failures';

		/**
		 * Create the tables that are missing.
		 *
		 * @param bool $with_map Also create the ID map (the migration needs it, removal does not).
		 * @return void
		 */
		public static function install( $with_map = true ) {
			$collate = Db::wpdb()->get_charset_collate();

			Db::execute(
				'CREATE TABLE IF NOT EXISTS ' . Db::table( self::JOBS ) . " (
					job varchar(20) NOT NULL,
					status varchar(20) NOT NULL,
					mode varchar(20) NOT NULL DEFAULT '',
					lease_token varchar(64) DEFAULT NULL,
					lease_until bigint(20) unsigned NOT NULL DEFAULT 0,
					current_step varchar(40) NOT NULL DEFAULT '',
					steps longtext,
					context longtext,
					errors longtext,
					started_at bigint(20) unsigned NOT NULL DEFAULT 0,
					updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (job)
				) ENGINE=InnoDB {$collate}"
			);

			Db::execute(
				'CREATE TABLE IF NOT EXISTS ' . Db::table( self::FAILURES ) . " (
					job varchar(20) NOT NULL,
					step varchar(40) NOT NULL,
					source_id bigint(20) unsigned NOT NULL,
					message text,
					created_at bigint(20) unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (job,step,source_id)
				) ENGINE=InnoDB {$collate}"
			);

			if ( $with_map ) {
				// source_sub distinguishes several destination records made from one
				// source record (a campaign's rewards: product ID + reward index).
				Db::execute(
					'CREATE TABLE IF NOT EXISTS ' . Db::table( self::MAP ) . " (
						entity varchar(20) NOT NULL,
						source_id bigint(20) unsigned NOT NULL,
						source_sub int(10) unsigned NOT NULL DEFAULT 0,
						target_id bigint(20) unsigned NOT NULL,
						target_sub bigint(20) unsigned NOT NULL DEFAULT 0,
						payload longtext,
						PRIMARY KEY  (entity,source_id,source_sub),
						KEY target (entity,target_id)
					) ENGINE=InnoDB {$collate}"
				);
			}
		}

		/** @var array<string, bool> Tables known to exist in this request. */
		protected static $known = array();

		public static function exists( $table ) {
			if ( isset( self::$known[ $table ] ) ) {
				return true;
			}
			$name = \Growfund\QueryBuilder::prefix( $table );
			if ( $name === Db::scalar( 'SHOW TABLES LIKE :name', array( 'name' => Db::wpdb()->esc_like( $name ) ) ) ) {
				self::$known[ $table ] = true;
				return true;
			}
			return false;
		}

		public static function drop( $table ) {
			Db::execute( 'DROP TABLE IF EXISTS ' . Db::table( $table ) );
			unset( self::$known[ $table ] );
		}

		/**
		 * Tables (with prefix) among $tables whose engine does not support
		 * transactions. Batches that write them cannot be rolled back.
		 *
		 * @param string[] $tables Tables without prefix.
		 * @return string[]
		 */
		public static function non_transactional( array $tables ) {
			if ( ! $tables ) {
				return array();
			}
			$names = array_map( array( '\Growfund\QueryBuilder', 'prefix' ), $tables );
			list( $in, $bindings ) = Db::in_list( $names, 't' );
			return Db::col(
				"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$in}) AND ENGINE IS NOT NULL AND ENGINE <> 'InnoDB'",
				$bindings
			);
		}
	}
}
