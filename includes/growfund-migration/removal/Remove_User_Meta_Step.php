<?php
/**
 * Removal: WP Crowdfunding user meta that Growfund has taken over.
 *
 *  - loved_campaign_ids rows the bookmarks step went through;
 *  - wpneo_wallet_info (a wallet deposit amount kept only during checkout);
 *  - profile_mobile1 / profile_image_id of users the profiles step went
 *    through (they are Growfund's phone and image now).
 *
 * The other WP Crowdfunding profile fields (bio, about, website, address,
 * social links...) have no place in Growfund and are kept.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Removal;

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Cache;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal\Remove_User_Meta_Step' ) ) {

	class Remove_User_Meta_Step extends Abstract_Step {

		/** Keys this step can remove. */
		const KEYS = array(
			'loved_campaign_ids',
			'wpneo_wallet_info',
			'profile_mobile1',
			'profile_image_id',
		);

		public function key() {
			return 'user_meta';
		}

		public function label() {
			return __( 'User profile data', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 1000;
		}

		public function tables() {
			return array( 'usermeta' );
		}

		/**
		 * @return array{0: string, 1: array} WHERE clause and bindings.
		 */
		protected static function where() {
			// Up to where the bookmarks step (usermeta rows) and the profiles
			// step (users) went at the last completed run.
			$cursors = Migration::cursors();
			return array(
				'( meta_key = :k1 AND umeta_id <= :b ) OR meta_key = :k2 OR ( meta_key IN (:k3, :k4) AND user_id <= :p )',
				array(
					'k1' => 'loved_campaign_ids',
					'b'  => isset( $cursors['bookmarks'] ) ? (int) $cursors['bookmarks'] : 0,
					'k2' => 'wpneo_wallet_info',
					'k3' => 'profile_mobile1',
					'k4' => 'profile_image_id',
					'p'  => isset( $cursors['profiles'] ) ? (int) $cursors['profiles'] : 0,
				),
			);
		}

		public static function count_removable() {
			list( $where, $bindings ) = self::where();
			return (int) Db::scalar( 'SELECT COUNT(*) FROM ' . Db::table( 'usermeta' ) . " WHERE {$where}", $bindings );
		}

		public function count_total() {
			return self::count_removable();
		}

		public function next_ids( $cursor, $limit ) {
			list( $where, $bindings ) = self::where();
			$bindings['cursor']       = (int) $cursor;
			return Db::int_col( 'SELECT umeta_id FROM ' . Db::table( 'usermeta' ) . " WHERE ( {$where} ) AND umeta_id > :cursor ORDER BY umeta_id ASC LIMIT " . (int) $limit, $bindings );
		}

		public function process( array $ids ) {
			$result                   = new Batch_Result();
			$users                    = Db::int_col( 'SELECT DISTINCT user_id FROM ' . Db::table( 'usermeta' ) . ' WHERE umeta_id IN (' . Db::id_list( $ids ) . ')' );
			list( $where, $bindings ) = self::where();
			$deleted                  = Db::delete_in( 'usermeta', 'umeta_id', $ids, "( {$where} )", $bindings );
			Cache::users( $users );
			return $result->migrated( $deleted )->skipped( count( $ids ) - $deleted );
		}
	}
}
