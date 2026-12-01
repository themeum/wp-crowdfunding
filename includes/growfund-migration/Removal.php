<?php
/**
 * Removal of the original WP Crowdfunding data, after a completed migration.
 *
 * This is a separate, explicit action. It only deletes records whose Growfund
 * counterpart exists, and it never deletes Growfund data, media or users.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use WPCF\Growfund_Migration\Removal\Remove_Orders_Step;
use WPCF\Growfund_Migration\Removal\Remove_Products_Step;
use WPCF\Growfund_Migration\Removal\Remove_Settings_Step;
use WPCF\Growfund_Migration\Removal\Remove_User_Meta_Step;
use WPCF\Growfund_Migration\Removal\Remove_Wallet_Posts_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal' ) ) {

	class Removal {

		const STATE_OPTION     = 'wpcf_growfund_removal_state';
		const LOCK_OPTION      = 'wpcf_growfund_migration_lock'; // Shared: never run both at once.
		const COMPLETED_OPTION = 'wpcf_growfund_removal_completed_at';
		const BATCH_FILTER     = 'wpcf_growfund_removal_batch_size';
		const CONFIRM_WORD     = 'DELETE';

		/** @var State */
		protected $state;

		/** @var Runner */
		protected $runner;

		public function __construct() {
			$this->state  = new State( self::STATE_OPTION );
			$this->runner = new Runner(
				$this->state,
				new Lock( self::LOCK_OPTION ),
				array(
					new Remove_Orders_Step( $this->state ),
					new Remove_Wallet_Posts_Step( $this->state ),
					new Remove_Products_Step( $this->state ),
					new Remove_User_Meta_Step( $this->state ),
					new Remove_Settings_Step( $this->state ),
				),
				self::BATCH_FILTER
			);
		}

		/**
		 * WP Crowdfunding data the removal would delete, by kind. Recomputed
		 * every time: removal is offered whenever original data exists, not
		 * once per lifetime (data can come back, e.g. from a backup or import).
		 *
		 * @return array<string, int>
		 */
		public function remaining() {
			if ( ! Growfund::is_loaded() ) {
				return array();
			}
			// Cached for a day; flushed whenever a removal run changes things.
			return Count_Cache::remember(
				'removal_remaining',
				function () {
					$steps = $this->runner->steps();
					return array(
						'products'  => Source::count_campaigns(),
						'orders'    => Source::count_orders(),
						'wallet'    => Source::count_wallet_posts( Source::DEPOSIT_POST_TYPE ) + Source::count_wallet_posts( Source::WITHDRAW_POST_TYPE ),
						'user_meta' => isset( $steps['user_meta'] ) ? (int) $steps['user_meta']->count_total() : 0,
					);
				}
			);
		}

		public function has_data() {
			return array_sum( $this->remaining() ) > 0;
		}

		/**
		 * The migration is done and no original WP Crowdfunding data is left.
		 */
		public static function is_completed() {
			return Migration::is_completed() && ! ( new self() )->has_data();
		}

		/**
		 * @param string $confirm Text the user typed.
		 * @return true|\WP_Error
		 */
		public function start( $confirm ) {
			Count_Cache::flush(); // Decide from fresh numbers.
			if ( ! Migration::is_completed() ) {
				return new \WP_Error( 'not_migrated', __( 'Finish the migration before removing the original data.', 'wp-crowdfunding' ) );
			}
			$migration = new Migration();
			if ( ! $migration->state()->is( State::STATUS_COMPLETED ) ) {
				return new \WP_Error( 'not_migrated', __( 'The last migration run is not complete. Finish it first.', 'wp-crowdfunding' ) );
			}
			if ( self::CONFIRM_WORD !== $confirm ) {
				/* translators: %s: confirmation word */
				return new \WP_Error( 'confirm', sprintf( __( 'Type %s to confirm.', 'wp-crowdfunding' ), self::CONFIRM_WORD ) );
			}
			if ( ! Growfund::is_active() || ! Id_Map::exists() ) {
				return new \WP_Error( 'growfund', __( 'Growfund must be active, and the migration map must exist.', 'wp-crowdfunding' ) );
			}
			if ( $this->state->is( State::STATUS_RUNNING ) ) {
				return new \WP_Error( 'running', __( 'Removal is already running.', 'wp-crowdfunding' ) );
			}
			if ( ! $this->has_data() ) {
				return new \WP_Error( 'no_data', __( 'There is no WP Crowdfunding data left to remove.', 'wp-crowdfunding' ) );
			}

			$this->state->reset(
				array(
					'status'     => State::STATUS_RUNNING,
					'started_at' => time(),
				)
			);
			$this->runner->count_totals(); // Counted once, for the whole run.
			return true;
		}

		public function run_batch() {
			$result = $this->runner->run_batch();
			$this->after_batch();
			return $result;
		}

		protected function after_batch() {
			$this->state->load();
			// When the last removal finished (informational only).
			if ( $this->state->is( State::STATUS_COMPLETED ) && (int) get_option( self::COMPLETED_OPTION ) < (int) $this->state->get( 'completed_at' ) ) {
				update_option( self::COMPLETED_OPTION, (int) $this->state->get( 'completed_at' ), false );
			}
			// The ID map is kept: if WP Crowdfunding data comes back it tells which
			// originals were migrated, so a migration re-run does not duplicate
			// them and their originals can be removed again.
		}

		public function status() {
			$this->state->load();

			$has_data  = $this->has_data();
			$available = $has_data && Migration::is_completed() && ( new Migration() )->state()->is( State::STATUS_COMPLETED );

			// The last removal finished but original data exists again: offer a
			// new removal instead of showing the old, finished one.
			if ( $has_data && $this->state->is( State::STATUS_COMPLETED ) ) {
				return array(
					'status'       => State::STATUS_IDLE,
					'steps'        => array(),
					'errors'       => array(),
					'failed_count' => 0,
					'completed'    => false,
					'available'    => $available,
					'remaining'    => $this->remaining(),
				);
			}

			$steps = array();
			foreach ( $this->runner->steps() as $key => $step ) {
				$progress = $this->state->step( $key );
				$steps[]  = array(
					'key'       => $key,
					'label'     => $step->label(),
					'total'     => (int) $progress['total'],
					'processed' => (int) $progress['processed'],
					'migrated'  => (int) $progress['migrated'],
					'skipped'   => (int) $progress['skipped'],
					'failed'    => (int) $progress['failed'],
					'done'      => (bool) $progress['done'],
				);
			}
			return array(
				'status'       => $this->state->status(),
				'steps'        => $steps,
				'errors'       => array_slice( (array) $this->state->get( 'errors' ), 0, 20 ),
				'failed_count' => $this->state->failed_count(),
				'completed'    => Migration::is_completed() && ! $has_data,
				'available'    => $available,
				'remaining'    => $this->remaining(),
			);
		}
	}
}
