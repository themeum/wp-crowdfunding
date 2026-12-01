<?php
/**
 * A row of growfund_bookmarks.
 *
 * Growfund core has no DTO for a bookmark row (only BookmarkFilterDTO for
 * listing), so the migration defines one on Growfund's base DTO.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\DTO;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WPCF\\Growfund_Migration\\DTO\\Bookmark_DTO' ) ) {

	class Bookmark_DTO extends \Growfund\DTO\DTO {

		/** @var mixed */
		public $ID;

		/** @var int */
		public $user_id;

		/** @var int */
		public $campaign_id;

		/** @var string UTC */
		public $created_at;
	}
}
