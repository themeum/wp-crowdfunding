<?php
/**
 * Error raised by the migration. Its message is safe to show in the admin
 * screen: SQL text and bound values are never part of it.
 *
 * A systemic error is about the environment (lost connection, deadlock,
 * missing tables), not about one record: the job stops so it can be resumed.
 * Any other error only fails the record being processed.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Migration_Exception' ) ) {

	class Migration_Exception extends \RuntimeException {

		/** @var bool */
		protected $systemic = false;

		/**
		 * @param string $message  Message safe for the admin screen.
		 * @param bool   $systemic Whether the error is about the environment.
		 */
		public function __construct( $message = '', $systemic = false ) {
			parent::__construct( (string) $message );
			$this->systemic = (bool) $systemic;
		}

		public function is_systemic() {
			return $this->systemic;
		}

		/**
		 * @param string $message Message safe for the admin screen.
		 * @return static
		 */
		public static function systemic( $message ) {
			return new static( $message, true );
		}
	}
}
