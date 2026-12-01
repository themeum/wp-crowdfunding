<?php
/**
 * A row of growfund_wallets (Growfund Pro).
 *
 * Growfund core ships no DTO for the Growfund Pro wallet tables, so the
 * migration defines one on Growfund's base DTO. Only the declared columns are
 * written, and ID is left out of inserts.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\DTO;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WPCF\\Growfund_Migration\\DTO\\Wallet_DTO' ) ) {

	class Wallet_DTO extends \Growfund\DTO\DTO {

		/** @var mixed */
		public $ID;

		/** @var mixed */
		public $user_id;

		/** @var mixed */
		public $balance;

		/** @var mixed */
		public $requested_amount;

		/** @var mixed */
		public $withdraw_amount;

		/** @var mixed */
		public $platform_fee;

		/** @var mixed */
		public $updated_at;
	}
}
