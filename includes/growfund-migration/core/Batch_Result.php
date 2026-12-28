<?php
/**
 * Outcome of one batch of a step, in the step's units.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Batch_Result' ) ) {

	class Batch_Result {

		/** @var int */
		public $migrated = 0;

		/** @var int */
		public $skipped = 0;

		/** @var array<int, string> Source ID => reason. */
		public $failed = array();

		public function migrated( $count = 1 ) {
			$this->migrated += (int) $count;
			return $this;
		}

		public function skipped( $count = 1 ) {
			$this->skipped += (int) $count;
			return $this;
		}

		public function fail( $id, $message ) {
			$this->failed[ (int) $id ] = (string) $message;
			return $this;
		}

		public function processed() {
			return $this->migrated + $this->skipped + count( $this->failed );
		}
	}
}
