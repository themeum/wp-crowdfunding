<?php
/**
 * A campaign's platform fee settings (Growfund Pro campaign meta).
 *
 * UpdateCampaignDTO in Growfund core does not carry the Pro platform fee
 * fields, so the migration defines them on Growfund's base DTO and writes them
 * with PostMeta::update_many( $id, $dto->get_meta() ).
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\DTO;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WPCF\\Growfund_Migration\\DTO\\Campaign_Platform_Fee_DTO' ) ) {

	class Campaign_Platform_Fee_DTO extends \Growfund\DTO\DTO {

		/** @var bool|int */
		public $enabled_platform_fee;

		/** @var string percent */
		public $platform_fee_type;

		/** @var int Percentage ×100 (Campaign::calculate_platform_fee()). */
		public $platform_fee;
	}
}
