<?php
/**
 * A row of growfund_wallet_transactions (Growfund Pro).
 *
 * Growfund core ships no DTO for the Growfund Pro wallet tables, so the
 * migration defines one on Growfund's base DTO. Only the declared columns are
 * written, and ID is left out of inserts.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\DTO;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WPCF\\Growfund_Migration\\DTO\\Wallet_Transaction_DTO' ) ) {

	class Wallet_Transaction_DTO extends \Growfund\DTO\DTO {

		/** @var mixed */
		public $ID;

		/** @var mixed */
		public $wallet_id;

		/** @var mixed */
		public $campaign_id;

		/** @var mixed */
		public $reference_id;

		/** @var mixed */
		public $reference_type;

		/** @var mixed */
		public $amount;

		/** @var mixed */
		public $action;

		/** @var mixed */
		public $type;

		/** @var mixed */
		public $status;

		/** @var mixed */
		public $created_at;
	}
}
