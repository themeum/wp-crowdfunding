<?php
/**
 * One unit of a batch run.
 *
 * A step walks its source records in ascending ID order (stable cursor
 * pagination; no OFFSET) and processes each record on its own, inside its own
 * transaction. Steps must be idempotent: processing a record twice must not
 * create a second copy.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Abstract_Step' ) ) {

	abstract class Abstract_Step {

		const RESULT_MIGRATED = 'migrated';
		const RESULT_SKIPPED  = 'skipped';

		/** @var \WPCF\Growfund_Migration\State */
		protected $state;

		/**
		 * @param \WPCF\Growfund_Migration\State $state Run state (mode, context).
		 */
		public function __construct( $state ) {
			$this->state = $state;
		}

		/** Unique key. */
		abstract public function key();

		/** Human-readable name. */
		abstract public function label();

		/** Total number of source records. */
		abstract public function count_total();

		/**
		 * Next source IDs after $cursor, ascending.
		 *
		 * @param int $cursor Last processed ID.
		 * @param int $limit  Maximum number of IDs.
		 * @return int[]
		 */
		abstract public function fetch_ids( $cursor, $limit );

		/**
		 * Process one record.
		 *
		 * @param int $id Source ID.
		 * @return string|array One of the RESULT_* constants, or
		 *                      array( RESULT_* => count ) when the record holds
		 *                      several units (count_total() counts units).
		 * @throws \Throwable On failure; the runner rolls back and records it.
		 */
		abstract public function process( $id );

		/**
		 * Load what process() will look up for a batch of records, in bulk.
		 * By default: the batch's ID map rows (found or not), so the
		 * "already migrated?" check costs one query per batch, not per record.
		 *
		 * @param int[] $ids Source IDs of the batch.
		 * @return void
		 */
		public function prefetch( array $ids ) {
			$keys = $this->map_keys();
			if ( $keys && $ids ) {
				\WPCF\Growfund_Migration\Id_Map::get_many( $keys[0], $ids, $keys[1] );
			}
		}

		/**
		 * Whether the step applies to this run at all.
		 */
		public function is_applicable() {
			return true;
		}

		/**
		 * Whether process() runs inside a database transaction. Steps that call
		 * APIs which manage their own transactions or schema can opt out.
		 */
		public function uses_transaction() {
			return true;
		}

		/**
		 * Default batch size; filterable through wpcf_growfund_migration_batch_size.
		 */
		public function batch_size() {
			return 25;
		}

		/**
		 * Called once when every record of the step has been processed.
		 * Return false to keep the step open (e.g. more work queued).
		 */
		public function complete() {
			return true;
		}

		/**
		 * Number of records that ended up in Growfund, for the verification table.
		 * Return null when there is nothing meaningful to compare.
		 */
		public function count_migrated() {
			return null;
		}

		/**
		 * Whether the step's total can be counted when the run starts. Steps
		 * whose records are produced by an earlier step of the same run return
		 * false and are counted when they are reached.
		 */
		public function count_upfront() {
			return true;
		}

		/**
		 * Where a migrated record of this step is recorded in the ID map, as
		 * array( source_type, target_type ), or null when the step keeps no map
		 * record per source record.
		 *
		 * @return array{0: string, 1: string}|null
		 */
		public function map_keys() {
			return null;
		}

		/**
		 * The step's numbers as the data is now (not as the last run saw it),
		 * in count_total() units:
		 *  - total:     source records that exist now,
		 *  - processed: those the migration has gone through (up to the cursor;
		 *               records are walked in ascending ID order and new ones get
		 *               higher IDs, so everything after the cursor is pending),
		 *  - migrated:  processed records that are in Growfund (ID map),
		 *  - failed:    recorded failures whose record still exists,
		 *  - skipped:   the rest of the processed records.
		 *
		 * @param int   $cursor     The step's saved cursor.
		 * @param array $failed_ids IDs recorded as failed.
		 * @return array{total: int, processed: int, migrated: int, skipped: int, failed: int}
		 */
		public function live_counts( $cursor, array $failed_ids ) {
			$ids       = array_map( 'intval', $this->fetch_ids( 0, PHP_INT_MAX ) );
			$processed = array_values(
				array_filter(
					$ids,
					function ( $id ) use ( $cursor ) {
						return $id <= (int) $cursor;
					}
				)
			);
			$failed    = count( array_intersect( array_map( 'intval', $failed_ids ), $processed ) );

			$keys = $this->map_keys();
			if ( $keys ) {
				$migrated = 0;
				foreach ( array_chunk( $processed, 500 ) as $chunk ) {
					$migrated += count( \WPCF\Growfund_Migration\Id_Map::get_many( $keys[0], $chunk, $keys[1] ) );
				}
			} else {
				$migrated = count( $processed ) - $failed;
			}

			return self::counts_from( count( $ids ), count( $processed ), $migrated, $failed );
		}

		/**
		 * @return array{total: int, processed: int, migrated: int, skipped: int, failed: int}
		 */
		protected static function counts_from( $total, $processed, $migrated, $failed ) {
			$migrated = max( 0, min( (int) $migrated, (int) $processed - (int) $failed ) );
			return array(
				'total'     => (int) $total,
				'processed' => (int) $processed,
				'migrated'  => $migrated,
				'skipped'   => max( 0, (int) $processed - $migrated - (int) $failed ),
				'failed'    => (int) $failed,
			);
		}

		protected function is_donation_mode() {
			return 'donation' === $this->state->get( 'mode' );
		}
	}
}
