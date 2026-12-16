<?php
/**
 * Raw SQL access for the migration, through Growfund's QueryBuilder.
 *
 * Every statement is built with named placeholders (:name) and prepared by
 * QueryBuilder::raw_prepare(), then run on the same wpdb connection the
 * QueryBuilder uses. Nothing here calls a WordPress or WooCommerce entity API,
 * so no post, meta, user, comment or order hooks run.
 *
 * Only values are ever bound. Table and column names are never taken from
 * input: callers pass names from the migration's own schema constants, and
 * self::ident() rejects anything that is not a plain identifier.
 *
 * Literal colons and percent signs must not appear in SQL text (the
 * QueryBuilder treats ":word" as a placeholder and wpdb treats "%" as a
 * format), so such literals are always passed as bindings.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Db' ) ) {

	class Db {

		/** Rows per multi-row INSERT. */
		const MAX_ROWS = 500;

		/** Upper bound for one statement; lowered to a quarter of max_allowed_packet. */
		const MAX_BYTES = 1048576;

		/** @var int|null */
		protected static $max_bytes = null;

		/** @var int Statements run by the migration in this request (diagnostics). */
		public static $statements = 0;

		/**
		 * @return \wpdb
		 */
		public static function wpdb() {
			return \Growfund\QueryBuilder::get_db();
		}

		/**
		 * Full table name for a table without the WordPress prefix.
		 *
		 * @param string $name Table name without prefix.
		 * @return string
		 */
		public static function table( $name ) {
			return '`' . self::ident( \Growfund\QueryBuilder::prefix( $name ) ) . '`';
		}

		/**
		 * Validate an SQL identifier (table, column or alias).
		 *
		 * @param string $name Identifier.
		 * @return string
		 * @throws \InvalidArgumentException When it is not a plain identifier.
		 */
		public static function ident( $name ) {
			if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $name ) ) {
				throw new \InvalidArgumentException( 'Invalid SQL identifier.' );
			}
			return $name;
		}

		/**
		 * @param string $sql      SQL with :named placeholders.
		 * @param array  $bindings Name => value.
		 * @return string
		 */
		public static function prepare( $sql, array $bindings = array() ) {
			if ( ! $bindings ) {
				return $sql;
			}
			return \Growfund\QueryBuilder::raw_prepare( $sql, $bindings );
		}

		/**
		 * @return object[]
		 * @throws Migration_Exception On database error.
		 */
		public static function select( $sql, array $bindings = array() ) {
			$db = self::wpdb();
			++self::$statements;
			$rows = $db->get_results( self::prepare( $sql, $bindings ) );
			self::check( $db );
			return is_array( $rows ) ? $rows : array();
		}

		/**
		 * First column of every row.
		 *
		 * @return array
		 */
		public static function col( $sql, array $bindings = array() ) {
			$db = self::wpdb();
			++self::$statements;
			$col = $db->get_col( self::prepare( $sql, $bindings ) );
			self::check( $db );
			return is_array( $col ) ? $col : array();
		}

		/**
		 * @return int[]
		 */
		public static function int_col( $sql, array $bindings = array() ) {
			return array_map( 'intval', self::col( $sql, $bindings ) );
		}

		/**
		 * @return string|null
		 */
		public static function scalar( $sql, array $bindings = array() ) {
			$db = self::wpdb();
			++self::$statements;
			$value = $db->get_var( self::prepare( $sql, $bindings ) );
			self::check( $db );
			return $value;
		}

		/**
		 * Run a statement that returns no rows.
		 *
		 * @return int Affected rows.
		 * @throws Migration_Exception On database error.
		 */
		public static function execute( $sql, array $bindings = array() ) {
			$db = self::wpdb();
			++self::$statements;
			$result = $db->query( self::prepare( $sql, $bindings ) );
			self::check( $db );
			if ( false === $result ) {
				throw new Migration_Exception( 'A database statement failed.' );
			}
			return (int) $result;
		}

		/**
		 * @throws Migration_Exception When the last statement failed.
		 */
		protected static function check( $db ) {
			if ( empty( $db->last_error ) ) {
				return;
			}
			$detail         = (string) $db->last_error;
			$db->last_error = '';

			// The full error (it can quote SQL and schema names) only goes to
			// the PHP error log, and only when debugging is on.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'WP Crowdfunding → Growfund migration: ' . $detail ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}

			// Errors about the environment stop the job (it is resumed later);
			// any other error only fails the record being processed.
			$kinds = array(
				'Deadlock'                   => array( 'A database deadlock occurred; the batch will be retried.', true ),
				'Lock wait timeout'          => array( 'A database lock timed out; the batch will be retried.', true ),
				'MySQL server has gone away' => array( 'The database connection was lost.', true ),
				'Lost connection'            => array( 'The database connection was lost.', true ),
				'max_allowed_packet'         => array( 'A database statement was too large.', true ),
				"doesn't exist"              => array( 'A database table is missing.', true ),
				'Duplicate entry'            => array( 'A record already exists in the destination table.', false ),
				'foreign key'                => array( 'A related record is missing (foreign key check failed).', false ),
			);
			foreach ( $kinds as $needle => $kind ) {
				if ( false !== stripos( $detail, $needle ) ) {
					throw new Migration_Exception( $kind[0], $kind[1] );
				}
			}
			throw new Migration_Exception( 'A database error occurred. Enable WP_DEBUG to log the details.' );
		}

		/* ---------- Transactions ---------- */

		public static function begin() {
			++self::$statements;
			\Growfund\QueryBuilder::begin_transaction();
		}

		public static function commit() {
			++self::$statements;
			\Growfund\QueryBuilder::commit();
		}

		public static function rollback() {
			++self::$statements;
			\Growfund\QueryBuilder::rollback();
		}

		/* ---------- Bulk writes ---------- */

		/**
		 * Multi-row INSERT, split by row count and statement size.
		 *
		 * @param string $table   Table without prefix.
		 * @param array  $columns Column names.
		 * @param array  $rows    Rows: lists of values in column order. null → NULL.
		 * @param bool   $keep    Keep existing rows on a duplicate unique key (no-op
		 *                        ON DUPLICATE KEY UPDATE; unlike INSERT IGNORE, other
		 *                        errors such as failed foreign keys still fail).
		 * @return int Rows affected.
		 */
		public static function insert_rows( $table, array $columns, array $rows, $keep = false ) {
			if ( ! $rows ) {
				return 0;
			}
			$first    = self::quote_ident( $columns[0] );
			$tail     = $keep ? " ON DUPLICATE KEY UPDATE {$first} = {$first}" : '';
			$head     = 'INSERT INTO ' . self::table( $table ) . ' (' . implode( ',', array_map( array( __CLASS__, 'quote_ident' ), $columns ) ) . ') VALUES ';
			$limit    = self::max_bytes();
			$count    = count( $columns );
			$inserted = 0;

			// Split into chunks bounded by row count and approximate size.
			$chunks = array();
			$chunk  = array();
			$bytes  = 0;
			foreach ( $rows as $row ) {
				$row = array_values( $row );
				if ( count( $row ) !== $count ) {
					throw new \InvalidArgumentException( 'Row does not match the column list.' );
				}
				$size = 8 * $count;
				foreach ( $row as $value ) {
					$size += null === $value ? 4 : strlen( (string) $value );
				}
				if ( $chunk && ( count( $chunk ) >= self::MAX_ROWS || $bytes + $size > $limit ) ) {
					$chunks[] = $chunk;
					$chunk    = array();
					$bytes    = 0;
				}
				$chunk[] = $row;
				$bytes  += $size;
			}
			if ( $chunk ) {
				$chunks[] = $chunk;
			}

			foreach ( $chunks as $chunk ) {
				$values   = array();
				$bindings = array();
				foreach ( $chunk as $row ) {
					$parts = array();
					foreach ( $row as $value ) {
						if ( null === $value ) {
							$parts[] = 'NULL';
							continue;
						}
						$key              = 'b' . count( $bindings );
						$bindings[ $key ] = self::bind_value( $value );
						$parts[]          = ':' . $key;
					}
					$values[] = '(' . implode( ',', $parts ) . ')';
				}
				$inserted += self::execute( $head . implode( ',', $values ) . $tail, $bindings );
			}
			return $inserted;
		}

		/**
		 * Insert rows whose primary keys are needed afterwards.
		 *
		 * Multi-row INSERTs are not guaranteed to get contiguous IDs, so every
		 * row carries a unique marker in $marker_column. After the insert, the
		 * new rows are read back by primary key range (only keys above the
		 * previous maximum, i.e. a short PK range scan) and marker.
		 *
		 * @param string $table         Table without prefix.
		 * @param string $pk            Auto-increment primary key column.
		 * @param string $marker_column Column holding the marker until the caller rewrites it.
		 * @param array  $columns       Column names (must include $marker_column).
		 * @param array  $rows          Marker => row values (column order).
		 * @return array<string, int> Marker => new primary key.
		 * @throws Migration_Exception When a row cannot be read back.
		 */
		public static function insert_with_markers( $table, $pk, $marker_column, array $columns, array $rows ) {
			if ( ! $rows ) {
				return array();
			}
			$pk            = self::quote_ident( $pk );
			$marker_q      = self::quote_ident( $marker_column );
			$tbl           = self::table( $table );
			$floor         = (int) self::scalar( "SELECT COALESCE(MAX({$pk}), 0) FROM {$tbl}" );

			self::insert_rows( $table, $columns, array_values( $rows ) );

			$found = array();
			foreach ( array_chunk( array_keys( $rows ), self::MAX_ROWS ) as $chunk ) {
				list( $in, $bindings ) = self::in_list( $chunk, 'm' );
				$bindings['floor']     = $floor;
				foreach ( self::select( "SELECT {$pk} AS id, {$marker_q} AS marker FROM {$tbl} WHERE {$pk} > :floor AND {$marker_q} IN ({$in})", $bindings ) as $row ) {
					$found[ (string) $row->marker ] = (int) $row->id;
				}
			}
			if ( count( $found ) !== count( $rows ) ) {
				throw new Migration_Exception( sprintf( 'Inserted %s rows could not all be read back.', $table ) );
			}
			return $found;
		}

		/**
		 * UPDATE one column with a different value per primary key.
		 *
		 * @param string $table  Table without prefix.
		 * @param string $pk     Primary key column.
		 * @param string $column Column to set.
		 * @param array  $values Primary key => value.
		 * @return void
		 */
		public static function update_by_key( $table, $pk, $column, array $values ) {
			if ( ! $values ) {
				return;
			}
			$tbl = self::table( $table );
			$pk  = self::quote_ident( $pk );
			$col = self::quote_ident( $column );
			foreach ( array_chunk( $values, self::MAX_ROWS, true ) as $chunk ) {
				$cases    = array();
				$bindings = array();
				$i        = 0;
				foreach ( $chunk as $key => $value ) {
					$bindings[ 'k' . $i ] = (int) $key;
					if ( null === $value ) {
						$cases[] = "WHEN :k{$i} THEN NULL";
					} else {
						$bindings[ 'v' . $i ] = self::bind_value( $value );
						$cases[]              = "WHEN :k{$i} THEN :v{$i}";
					}
					++$i;
				}
				$in = self::id_list( array_keys( $chunk ) );
				self::execute( "UPDATE {$tbl} SET {$col} = CASE {$pk} " . implode( ' ', $cases ) . " ELSE {$col} END WHERE {$pk} IN ({$in})", $bindings );
			}
		}

		/**
		 * DELETE rows whose $column is one of $ids.
		 *
		 * @return int Rows deleted.
		 */
		public static function delete_in( $table, $column, array $ids, $extra_where = '', array $bindings = array() ) {
			$deleted = 0;
			$col     = self::quote_ident( $column );
			$tbl     = self::table( $table );
			foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $ids ) ) ), self::MAX_ROWS ) as $chunk ) {
				$deleted += self::execute( "DELETE FROM {$tbl} WHERE {$col} IN (" . self::id_list( $chunk ) . ')' . ( $extra_where ? ' AND ' . $extra_where : '' ), $bindings );
			}
			return $deleted;
		}

		/* ---------- Helpers ---------- */

		/**
		 * Placeholders and bindings for an IN (...) list of arbitrary values.
		 *
		 * @param array  $values Values.
		 * @param string $prefix Binding name prefix (unique within the statement).
		 * @return array{0: string, 1: array}
		 */
		public static function in_list( array $values, $prefix = 'i' ) {
			if ( ! $values ) {
				return array( 'NULL', array() );
			}
			$holders  = array();
			$bindings = array();
			foreach ( array_values( $values ) as $i => $value ) {
				$bindings[ $prefix . $i ] = self::bind_value( $value );
				$holders[]                = ':' . $prefix . $i;
			}
			return array( implode( ',', $holders ), $bindings );
		}

		/**
		 * Comma-separated integers, safe in SQL as they are cast here.
		 *
		 * @param array $ids IDs.
		 * @return string
		 */
		public static function id_list( array $ids ) {
			$ids = array_map( 'intval', $ids );
			return $ids ? implode( ',', $ids ) : '0';
		}

		public static function quote_ident( $name ) {
			return '`' . self::ident( $name ) . '`';
		}

		/**
		 * Bindings keep ints as %d; everything else is bound as a string so
		 * decimals are never reformatted by %f.
		 */
		protected static function bind_value( $value ) {
			if ( is_bool( $value ) ) {
				return (int) $value;
			}
			if ( is_int( $value ) ) {
				return $value;
			}
			return (string) $value;
		}

		protected static function max_bytes() {
			if ( null === self::$max_bytes ) {
				$packet          = (int) self::scalar( 'SELECT @@max_allowed_packet' );
				self::$max_bytes = $packet > 0 ? (int) min( self::MAX_BYTES, max( 65536, $packet / 4 ) ) : self::MAX_BYTES;
			}
			return self::$max_bytes;
		}

		/**
		 * Current UTC datetime.
		 *
		 * @return string
		 */
		public static function now() {
			return gmdate( 'Y-m-d H:i:s' );
		}
	}
}
