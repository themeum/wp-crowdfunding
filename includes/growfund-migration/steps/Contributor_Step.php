<?php
/**
 * Users behind the migrated contributions → Growfund backers (pledge mode) or
 * donors (donation mode).
 *
 * Runs after the contributions step. Each registered user who made a migrated
 * contribution gets the backer/donor role (admins and fundraisers keep theirs
 * and are counted as skipped) and, where their profile has none, the details
 * of their latest contribution's user_info snapshot.
 *
 * Per batch of users: one query for their latest contributions, one for their
 * roles, then bulk role and meta writes.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use Growfund\Constants\Tables;
use Growfund\DTO\Backer\UpdateBackerDTO;
use Growfund\DTO\Donor\UpdateDonorDTO;
use Growfund\DTO\Pledge\PledgeBackerDTO;
use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Writers\User_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Contributor_Step' ) ) {

	class Contributor_Step extends Abstract_Step {

		public function key() {
			return 'contributors';
		}

		public function label() {
			return $this->ctx->is_donation_mode() ? __( 'Donors', 'wp-crowdfunding' ) : __( 'Backers', 'wp-crowdfunding' );
		}

		/** Its records come from the contributions step. */
		public function count_upfront() {
			return false;
		}

		public function is_derived() {
			return true;
		}

		public function batch_size() {
			return 300;
		}

		public function tables() {
			return array( 'usermeta' );
		}

		protected function from() {
			$table = $this->ctx->is_donation_mode() ? Tables::DONATIONS : Tables::PLEDGES;
			return Db::table( $table ) . ' c INNER JOIN ' . Id_Map::table() . ' m ON m.entity = :entity AND m.target_id = c.ID WHERE c.user_id IS NOT NULL';
		}

		public function count_total() {
			return (int) Db::scalar( 'SELECT COUNT(DISTINCT c.user_id) FROM ' . $this->from(), array( 'entity' => Id_Map::CONTRIBUTION ) );
		}

		public function next_ids( $cursor, $limit ) {
			return Db::int_col(
				'SELECT DISTINCT c.user_id FROM ' . $this->from() . ' AND c.user_id > :cursor ORDER BY c.user_id ASC LIMIT ' . (int) $limit,
				array(
					'entity' => Id_Map::CONTRIBUTION,
					'cursor' => (int) $cursor,
				)
			);
		}

		public function process( array $ids ) {
			$result   = new Batch_Result();
			$donation = $this->ctx->is_donation_mode();

			$existing = User_Writer::existing( $ids );
			$result->skipped( count( $ids ) - count( $existing ) );
			if ( ! $existing ) {
				return $result;
			}

			// Each user's latest migrated contribution (highest created_at, then ID).
			$latest = array();
			foreach ( Db::select(
				'SELECT c.user_id, c.user_info, c.created_at, c.ID FROM ' . $this->from() . ' AND c.user_id IN (' . Db::id_list( array_keys( $existing ) ) . ')',
				array( 'entity' => Id_Map::CONTRIBUTION )
			) as $row ) {
				$id = (int) $row->user_id;
				if ( ! isset( $latest[ $id ] ) || array( $row->created_at, (int) $row->ID ) > array( $latest[ $id ]->created_at, (int) $latest[ $id ]->ID ) ) {
					$latest[ $id ] = $row;
				}
			}

			$caps    = User_Writer::caps( $this->ctx, array_keys( $existing ) );
			$role    = $donation ? Growfund::ROLE_DONOR : Growfund::ROLE_BACKER;
			$outcome = User_Writer::add_role( $this->ctx, $caps, $role, array( \Growfund\Constants\UserTypes\Admin::ROLE, Growfund::ROLE_FUNDRAISER ) );

			// Profile details: the fields UserService::update() stores as meta.
			$meta = array();
			foreach ( array_keys( $existing ) as $user_id ) {
				$info = PledgeBackerDTO::from_array( isset( $latest[ $user_id ] ) ? Source::json( $latest[ $user_id ]->user_info ) : array() );
				$data = $info->to_array();
				$dto  = $donation ? UpdateDonorDTO::from_array( $data ) : UpdateBackerDTO::from_array( $data );
				$meta[ $user_id ] = array_filter(
					$dto->get_meta( array( 'username' ) ),
					function ( $value ) {
						return null !== $value;
					}
				);
			}
			User_Writer::fill_meta( $meta );

			foreach ( $outcome as $what ) {
				if ( User_Writer::OUTCOME_BLOCKED === $what ) {
					$result->skipped();
				} else {
					$result->migrated();
				}
			}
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
