<?php
/**
 * The request no longer holds the job's lease: stop without recording failures.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Lease_Lost_Exception' ) ) {

	class Lease_Lost_Exception extends Migration_Exception {

		public function is_systemic() {
			return true;
		}
	}
}
