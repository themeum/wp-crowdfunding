<?php
/**
 * Users behind the migrated contributions → Growfund backers (pledge mode) or
 * donors (donation mode).
 *
 * Runs after the contributions step. Each registered user who made a migrated
 * contribution gets the Growfund backer/donor role (admins and fundraisers
 * keep theirs and are counted as skipped) and the profile details from their
 * latest contribution's user_info snapshot, where their profile has none.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use Growfund\Constants\Tables;
use Growfund\DTO\Pledge\PledgeBackerDTO;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Users;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Contributor_Step' ) ) {

	class Contributor_Step extends Abstract_Step {

		public function key() {
			return 'contributors';
		}

		public function label() {
			return $this->is_donation_mode() ? __( 'Donors', 'wp-crowdfunding' ) : __( 'Backers', 'wp-crowdfunding' );
		}

		/** Its records come from the earlier steps of the same run. */
		public function count_upfront() {
			return false;
		}

		public function batch_size() {
			return 50;
		}

		/**
		 * Map target type: one row per user who became a backer/donor.
		 */
		protected function target_type() {
			return $this->is_donation_mode() ? 'donor' : 'backer';
		}

		/**
		 * Migrated contributions (pledges or donations, by mode) that have a user.
		 *
		 * @return \Growfund\QueryBuilder
		 */
		protected function contributions_query() {
			$table = $this->is_donation_mode() ? Tables::DONATIONS : Tables::PLEDGES;
			return Growfund::query()->table( $table . ' as c' )
				->inner_join( Id_Map::TABLE . ' as m', 'm.target_id', 'c.ID' )
				->where( 'm.source_type', 'order' )
				->where( 'm.target_type', 'contribution' )
				->where_not_null( 'c.user_id' );
		}

		public function count_total() {
			return $this->contributions_query()->count( 'DISTINCT c.user_id' );
		}

		public function fetch_ids( $cursor, $limit ) {
			$rows = $this->contributions_query()
				->select( array( 'DISTINCT c.user_id' ) )
				->where( 'c.user_id', '>', (int) $cursor )
				->order_by( 'c.user_id', 'ASC' )
				->limit( (int) $limit )
				->get();
			return array_map(
				function ( $row ) {
					return (int) $row->user_id;
				},
				(array) $rows
			);
		}

		public function map_keys() {
			return array( 'contributor', $this->target_type() );
		}

		public function count_migrated() {
			return Id_Map::count( 'contributor', $this->target_type() );
		}

		public function process( $user_id ) {
			if ( ! get_userdata( $user_id ) ) {
				return self::RESULT_SKIPPED;
			}

			// The user's latest migrated contribution carries the freshest details.
			$latest = $this->contributions_query()
				->select( array( 'c.user_info' ) )
				->where( 'c.user_id', (int) $user_id )
				->order_by( 'c.created_at', 'DESC' )
				->first();

			$info = PledgeBackerDTO::from_array( $latest ? Source::json( $latest->user_info ) : array() );

			if ( ! Users::make_contributor( $user_id, $this->is_donation_mode(), $info ) ) {
				return self::RESULT_SKIPPED; // Admin or fundraiser: keeps their own role.
			}

			Id_Map::add( 'contributor', $user_id, $this->target_type(), $user_id );
			return self::RESULT_MIGRATED;
		}
	}
}
