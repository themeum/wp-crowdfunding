<?php
/**
 * A row of growfund_withdrawal_items (Growfund Pro).
 *
 * Growfund core ships no DTO for the Growfund Pro wallet tables, so the
 * migration defines one on Growfund's base DTO. Only the declared columns are
 * written, and ID is left out of inserts.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\DTO;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WPCF\\Growfund_Migration\\DTO\\Withdrawal_Item_DTO' ) ) {

	class Withdrawal_Item_DTO extends \Growfund\DTO\DTO {

		/** @var mixed */
		public $ID;

		/** @var mixed */
		public $withdrawal_request_id;

		/** @var mixed */
		public $campaign_id;

		/** @var mixed */
		public $amount;
	}
}
