<?php
/**
 * WP Crowdfunding profile phone and photo (user meta profile_mobile1 and
 * profile_image_id) → Growfund's phone and image user fields, where the user
 * has none yet. Growfund has no place for the other WP Crowdfunding profile
 * fields; they are left untouched (and are never removed).
 *
 * Walks users that have either field; per batch, one meta read and the
 * writes of User_Writer::fill_meta().
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Writers\User_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Profile_Step' ) ) {

	class Profile_Step extends Abstract_Step {

		/** WP Crowdfunding key => Growfund field. */
		const FIELDS = array(
			'profile_mobile1'  => 'phone',
			'profile_image_id' => 'image',
		);

		public function key() {
			return 'profiles';
		}

		public function label() {
			return __( 'Profile phone & photo', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 500;
		}

		/** Only fills empty fields, so it can go through every user again. */
		public function rerun_on_sync() {
			return true;
		}

		public function tables() {
			return array( 'usermeta' );
		}

		protected function where() {
			list( $in, $bindings ) = Db::in_list( array_keys( self::FIELDS ), 'k' );
			return array( "meta_key IN ({$in}) AND meta_value <> ''", $bindings );
		}

		public function count_total() {
			list( $where, $bindings ) = $this->where();
			return (int) Db::scalar( 'SELECT COUNT(DISTINCT user_id) FROM ' . Db::table( 'usermeta' ) . " WHERE {$where}", $bindings );
		}

		public function next_ids( $cursor, $limit ) {
			list( $where, $bindings ) = $this->where();
			$bindings['cursor']       = (int) $cursor;
			return Db::int_col( 'SELECT DISTINCT user_id FROM ' . Db::table( 'usermeta' ) . " WHERE {$where} AND user_id > :cursor ORDER BY user_id ASC LIMIT " . (int) $limit, $bindings );
		}

		public function process( array $ids ) {
			$result   = new Batch_Result();
			$existing = User_Writer::existing( $ids );
			$result->skipped( count( $ids ) - count( $existing ) );
			if ( ! $existing ) {
				return $result;
			}

			list( $where, $bindings ) = $this->where();
			$values                   = array();
			foreach ( Db::select(
				'SELECT user_id, meta_key, meta_value FROM ' . Db::table( 'usermeta' ) . ' WHERE user_id IN (' . Db::id_list( array_keys( $existing ) ) . ") AND {$where} ORDER BY umeta_id ASC",
				$bindings
			) as $row ) {
				$user  = (int) $row->user_id;
				$field = self::FIELDS[ (string) $row->meta_key ];
				if ( isset( $values[ $user ][ $field ] ) ) {
					continue; // get_user_meta( ..., true ) reads the first row.
				}
				$value = 'image' === $field ? absint( $row->meta_value ) : trim( (string) $row->meta_value );
				if ( $value ) {
					$values[ $user ][ $field ] = $value;
				}
			}

			User_Writer::fill_meta( $values );
			$result->migrated( count( $values ) );
			$result->skipped( count( $existing ) - count( $values ) );
			return $result;
		}

		public function verification() {
			$progress = $this->ctx->job->step( $this->key() );
			return array(
				'label'    => $this->label(),
				'source'   => (int) $progress['total'],
				'migrated' => (int) $progress['migrated'],
				'skipped'  => (int) $progress['skipped'],
			);
		}
	}
}
