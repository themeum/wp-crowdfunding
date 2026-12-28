<?php
/**
 * One stage of a job (migration or removal).
 *
 * A step walks its source records in ascending key order (keyset pagination
 * on an indexed column, never OFFSET) and processes them a batch at a time:
 * a bounded number of bulk reads, an in-PHP transform where needed, then bulk
 * writes. The runner wraps each batch, its ID map rows and the cursor update
 * in one transaction, so a batch is either fully committed or not at all.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Abstract_Step' ) ) {

	abstract class Abstract_Step {

		/** @var Context */
		protected $ctx;

		public function __construct( Context $ctx ) {
			$this->ctx = $ctx;
		}

		/** Unique key (stable: stored in the job state). */
		abstract public function key();

		/** Human-readable name. */
		abstract public function label();

		/** Number of units the step will go through. */
		abstract public function count_total();

		/**
		 * Next source keys after $cursor, ascending.
		 *
		 * @param int $cursor Last processed key.
		 * @param int $limit  Maximum number of keys.
		 * @return int[]
		 */
		abstract public function next_ids( $cursor, $limit );

		/**
		 * Process one batch. Runs inside the runner's transaction; anything it
		 * throws rolls the whole batch back. Record-level problems are reported
		 * through Batch_Result::fail() instead.
		 *
		 * @param int[] $ids Source keys, ascending.
		 * @return Batch_Result
		 */
		abstract public function process( array $ids );

		public function is_applicable() {
			return true;
		}

		/** Records per batch. */
		public function batch_size() {
			return 100;
		}

		/**
		 * Whether the total can be counted when the job starts. Steps fed by
		 * earlier steps are counted when they are reached.
		 */
		public function count_upfront() {
			return true;
		}

		/**
		 * Whether the step summarises what earlier steps produced (roles of
		 * contributors, wallet totals). Such a step is idempotent and runs again
		 * after Retry recovers records, so the recovered ones are included.
		 */
		public function is_derived() {
			return false;
		}

		/**
		 * Whether a sync run (after the migration completed) goes through every
		 * record again instead of continuing from the saved cursor. True for
		 * idempotent steps that summarise or refresh what exists.
		 */
		public function rerun_on_sync() {
			return $this->is_derived();
		}

		/**
		 * The ID map entity this step fills (one row per migrated record), or
		 * null. A sync run takes the step's migrated count from the map.
		 *
		 * @return string|null
		 */
		public function map_entity() {
			return null;
		}

		/**
		 * Called once all records were processed, inside a transaction.
		 * Set-based post-processing (counters, totals) belongs here.
		 */
		public function complete() {
		}

		/**
		 * Row for the verification table, computed with SQL when the job ends.
		 *
		 * @return array{label: string, source: int, migrated: int, skipped: int}|null
		 */
		public function verification() {
			return null;
		}

		/**
		 * Integrity problems found by aggregate SQL checks when the job ends.
		 *
		 * @return string[]
		 */
		public function validate() {
			return array();
		}

		/**
		 * Destination tables (without prefix) the step writes; checked for
		 * transaction support before the job starts.
		 *
		 * @return string[]
		 */
		public function tables() {
			return array();
		}
	}
}
