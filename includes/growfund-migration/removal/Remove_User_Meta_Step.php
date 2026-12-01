<?php
/**
 * Deletes WP Crowdfunding user meta (profile fields, loved campaigns, wallet session).
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Removal;

use Growfund\Constants\WP;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Steps\Abstract_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal\Remove_User_Meta_Step' ) ) {

	class Remove_User_Meta_Step extends Abstract_Step {

		const KEYS = array(
			'loved_campaign_ids',
			'wpneo_wallet_info',
			'profile_about',
			'profile_address',
			'profile_bio',
			'profile_email1',
			'profile_facebook',
			'profile_fax',
			'profile_image_id',
			'profile_linkedin',
			'profile_mobile1',
			'profile_name',
			'profile_pinterest',
			'profile_portfolio',
			'profile_show_contact',
			'profile_twitter',
			'profile_vk',
			'profile_website',
		);

		public function key() {
			return 'user_meta';
		}

		public function label() {
			return __( 'User profile data', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 200;
		}

		/**
		 * @return \Growfund\QueryBuilder
		 */
		protected function query() {
			return Growfund::query()->table( WP::USER_META_TABLE )->where_in( 'meta_key', self::KEYS );
		}

		public function count_total() {
			return $this->query()->count();
		}

		public function fetch_ids( $cursor, $limit ) {
			$rows = $this->query()
				->select( array( 'umeta_id' ) )
				->where( 'umeta_id', '>', (int) $cursor )
				->order_by( 'umeta_id', 'ASC' )
				->limit( (int) $limit )
				->get();
			return array_map(
				function ( $row ) {
					return (int) $row->umeta_id;
				},
				(array) $rows
			);
		}

		public function process( $umeta_id ) {
			return delete_metadata_by_mid( 'user', $umeta_id ) ? self::RESULT_MIGRATED : self::RESULT_SKIPPED;
		}
	}
}
