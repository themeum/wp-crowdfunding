<?php
/**
 * A row of growfund_withdrawal_requests (Growfund Pro).
 *
 * Growfund core ships no DTO for the Growfund Pro wallet tables, so the
 * migration defines one on Growfund's base DTO. Only the declared columns are
 * written, and ID is left out of inserts.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\DTO;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WPCF\\Growfund_Migration\\DTO\\Withdrawal_Request_DTO' ) ) {

	class Withdrawal_Request_DTO extends \Growfund\DTO\DTO {

		/** @var mixed */
		public $ID;

		/** @var mixed */
		public $user_id;

		/** @var mixed */
		public $amount;

		/** @var mixed */
		public $method;

		/** @var mixed */
		public $status;

		/** @var mixed */
		public $note;

		/** @var mixed */
		public $attachment;

		/** @var mixed */
		public $payout_info;

		/** @var mixed */
		public $created_at;

		/** @var mixed */
		public $updated_by;

		/** @var mixed */
		public $updated_at;
	}
}
