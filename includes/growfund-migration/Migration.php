<?php
/**
 * The WP Crowdfunding → Growfund migration job.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use WPCF\Growfund_Migration\Steps\Abstract_Step;
use WPCF\Growfund_Migration\Steps\Bookmark_Step;
use WPCF\Growfund_Migration\Steps\Campaign_Step;
use WPCF\Growfund_Migration\Steps\Comment_Step;
use WPCF\Growfund_Migration\Steps\Contribution_Step;
use WPCF\Growfund_Migration\Steps\Contributor_Step;
use WPCF\Growfund_Migration\Steps\Wallet_Deposit_Step;
use WPCF\Growfund_Migration\Steps\Wallet_Summary_Step;
use WPCF\Growfund_Migration\Steps\Wallet_Withdrawal_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Migration' ) ) {

	class Migration {

		const STATE_OPTION     = 'wpcf_growfund_migration_state';
		const LOCK_OPTION      = 'wpcf_growfund_migration_lock';
		const COMPLETED_OPTION = 'wpcf_growfund_migration_completed_at';
		const BATCH_FILTER     = 'wpcf_growfund_migration_batch_size';
		const SETTINGS_OPTION  = 'wpcf_growfund_migration_settings_applied';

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
					new Campaign_Step( $this->state ),
					new Comment_Step( $this->state ),
					new Contribution_Step( $this->state ),
					new Contributor_Step( $this->state ),
					new Bookmark_Step( $this->state ),
					new Wallet_Deposit_Step( $this->state ),
					new Wallet_Withdrawal_Step( $this->state ),
					new Wallet_Summary_Step( $this->state ),
				),
				self::BATCH_FILTER
			);
		}

		public function state() {
			return $this->state;
		}

		/**
		 * The Growfund mode chosen when the migration was first started, or ''
		 * before that. Once chosen it cannot be changed.
		 *
		 * @return string 'donation', 'pledge' or ''.
		 */
		public function chosen_mode() {
			return self::locked_mode();
		}

		/**
		 * The chosen mode, read straight from the saved options (no steps or
		 * runner are built), for cheap checks such as Mode_Lock.
		 *
		 * @return string 'donation', 'pledge' or ''.
		 */
		public static function locked_mode() {
			$state = get_option( self::STATE_OPTION, array() );
			$mode  = is_array( $state ) && ! empty( $state['mode'] ) ? (string) $state['mode'] : '';
			if ( '' === $mode ) {
				$mode = (string) get_option( self::SETTINGS_OPTION );
			}
			return in_array( $mode, array( 'donation', 'pledge' ), true ) ? $mode : '';
		}

		public static function is_completed() {
			return (bool) get_option( self::COMPLETED_OPTION );
		}

		/**
		 * Start a run (or a re-run, which only picks up records not migrated yet).
		 *
		 * @param string $mode 'donation' or 'pledge'.
		 * @return true|\WP_Error
		 */
		public function start( $mode ) {
			Count_Cache::flush(); // Decide from fresh numbers.
			if ( ! in_array( $mode, array( 'donation', 'pledge' ), true ) ) {
				return new \WP_Error( 'invalid_mode', __( 'Choose donation or reward (pledge) mode.', 'wp-crowdfunding' ) );
			}
			if ( $this->state->is( State::STATUS_RUNNING ) ) {
				return new \WP_Error( 'running', __( 'The migration is already running.', 'wp-crowdfunding' ) );
			}
			if ( ! Environment::can_start() ) {
				return new \WP_Error( 'preflight', __( 'Resolve the failed checks before migrating.', 'wp-crowdfunding' ) );
			}

			// Start is only for the first run; after that the migration continues
			// with Resume, in the mode chosen here.
			if ( ! $this->state->is( State::STATUS_IDLE ) ) {
				return new \WP_Error( 'already_started', __( 'The migration has already been started. Use Resume to migrate new records.', 'wp-crowdfunding' ) );
			}

			// The mode is chosen once and cannot be changed later: it decides where
			// contributions go (pledges or donations) for good.
			$chosen = $this->chosen_mode();
			if ( '' !== $chosen && $chosen !== $mode ) {
				return new \WP_Error( 'mode_locked', __( 'The Growfund mode was chosen when the migration was first started and cannot be changed.', 'wp-crowdfunding' ) );
			}

			Id_Map::install();
			// A fresh migration starts from an empty map: rows left by an earlier run
			// would be counted as migrated and could point at reused Growfund IDs.
			Id_Map::clear();
			Count_Cache::flush();

			if ( ! Growfund::ensure_wc_product() ) {
				return new \WP_Error( 'product', __( 'Could not create Growfund\'s WooCommerce product.', 'wp-crowdfunding' ) );
			}

			// Growfund's settings are overwritten on the first run (and whenever the
			// mode changes), not on every re-run, so later edits made in Growfund
			// survive a re-run that only picks up new records.
			if ( get_option( self::SETTINGS_OPTION ) !== $mode ) {
				Growfund::apply_settings( $mode );
				update_option( self::SETTINGS_OPTION, $mode, false );
			}

			if ( 'donation' === $mode && ! Growfund::default_fund_id() ) {
				return new \WP_Error( 'fund', __( 'Growfund has no default fund. Deactivate and reactivate Growfund to recreate it.', 'wp-crowdfunding' ) );
			}

			$this->state->reset(
				array(
					'status'     => State::STATUS_RUNNING,
					'mode'       => $mode,
					'started_at' => time(),
				)
			);
			$this->runner->count_totals(); // Counted once, for the whole run.

			return true;
		}

		/**
		 * Every applicable step's numbers as the data is now
		 * (see Abstract_Step::live_counts()), keyed by step.
		 *
		 * @return array<string, array{total: int, processed: int, migrated: int, skipped: int, failed: int}>
		 */
		public function live_counts() {
			if ( ! Growfund::is_loaded() ) {
				return array();
			}
			// The counts join the ID map, which may not exist before the first run
			// (e.g. status right after Growfund was installed). No-op once created.
			Id_Map::install();
			// Cached for a day; flushed whenever a migration run changes things.
			return Count_Cache::remember(
				'migration_live',
				function () {
					$counts = array();
					foreach ( $this->runner->applicable_steps() as $key => $step ) {
						$progress       = $this->state->step( $key );
						$counts[ $key ] = $step->live_counts( (int) $progress['cursor'], array_keys( $this->state->failed_items( $key ) ) );
					}
					return $counts;
				}
			);
		}

		/**
		 * Units not migrated yet, per applicable step: source records the
		 * migration has not gone through.
		 *
		 * @param array|null $live live_counts(), when already computed.
		 * @return array<string, int>
		 */
		public function pending_by_step( $live = null ) {
			$pending = array();
			foreach ( null === $live ? $this->live_counts() : $live as $key => $counts ) {
				$pending[ $key ] = max( 0, $counts['total'] - $counts['processed'] );
			}
			return $pending;
		}

		public function pending( $live = null ) {
			return array_sum( $this->pending_by_step( $live ) );
		}

		/**
		 * Continue the migration: a paused or stopped run picks up where it
		 * left off, and a finished run picks up the WP Crowdfunding records
		 * added since (records already migrated are not processed again).
		 *
		 * @return true|\WP_Error
		 */
		public function resume() {
			Count_Cache::flush(); // Decide from fresh numbers.
			$this->state->load();
			$status = $this->state->status();

			if ( ! Environment::can_start() ) {
				return new \WP_Error( 'preflight', __( 'Resolve the failed checks before resuming.', 'wp-crowdfunding' ) );
			}

			if ( in_array( $status, array( State::STATUS_PAUSED, State::STATUS_FAILED ), true ) ) {
				$this->state->set( 'status', State::STATUS_RUNNING )->save();
				return true;
			}

			if ( ! in_array( $status, array( State::STATUS_COMPLETED, State::STATUS_NEEDS_ATTENTION ), true ) ) {
				return new \WP_Error( 'not_resumable', __( 'Start the migration first.', 'wp-crowdfunding' ) );
			}

			$pending = $this->pending_by_step();
			if ( 0 === array_sum( $pending ) ) {
				return new \WP_Error( 'nothing_to_migrate', __( 'There is no new WP Crowdfunding data to migrate.', 'wp-crowdfunding' ) );
			}

			Id_Map::install();
			if ( ! Growfund::ensure_wc_product() ) {
				return new \WP_Error( 'product', __( 'Could not create Growfund\'s WooCommerce product.', 'wp-crowdfunding' ) );
			}
			if ( 'donation' === $this->state->get( 'mode' ) && ! Growfund::default_fund_id() ) {
				return new \WP_Error( 'fund', __( 'Growfund has no default fund. Deactivate and reactivate Growfund to recreate it.', 'wp-crowdfunding' ) );
			}

			// Reopen every step from its cursor. Progress stays cumulative: the
			// total grows by what is new, and failed records stay for "Retry".
			$steps = $this->runner->steps();
			foreach ( $pending as $key => $count ) {
				$progress = $this->state->step( $key );
				// Steps fed by earlier steps of this run are counted when reached
				// (cumulative, like their processed count).
				$upfront  = isset( $steps[ $key ] ) && $steps[ $key ]->count_upfront();
				$this->state->update_step(
					$key,
					array(
						'done'    => false,
						'counted' => $upfront,
						'total'   => $upfront ? (int) $progress['processed'] + $count : (int) $progress['total'],
					)
				);
			}
			$this->state->set( 'status', State::STATUS_RUNNING )->set( 'current_step', '' )->save();
			return true;
		}

		public function pause() {
			if ( $this->state->is( State::STATUS_RUNNING ) ) {
				$this->state->set( 'status', State::STATUS_PAUSED )->save();
			}
			return true;
		}

		public function run_batch() {
			$result = $this->runner->run_batch();
			$this->after_batch();
			return $result;
		}

		public function retry_failed() {
			$this->state->load();
			if ( $this->state->is( State::STATUS_RUNNING ) || 0 === $this->state->failed_count() ) {
				return new \WP_Error( 'nothing_to_retry', __( 'There are no failed records to retry.', 'wp-crowdfunding' ) );
			}
			// Only a finished run becomes "completed" once its failures are fixed;
			// a paused or stopped run still has records to go.
			$finished = $this->state->is( State::STATUS_NEEDS_ATTENTION );
			$result   = $this->runner->retry_failed_batch();
			$this->state->load();
			if ( $finished && ! empty( $result['done'] ) && 0 === $this->state->failed_count() ) {
				$this->state->set( 'status', State::STATUS_COMPLETED )->set( 'completed_at', time() )->save();
				$this->after_batch();
			}
			return $result;
		}

		/**
		 * Mark the migration complete once every step succeeded.
		 */
		protected function after_batch() {
			$this->state->load();
			if ( $this->state->is( State::STATUS_COMPLETED ) ) {
				update_option( self::COMPLETED_OPTION, time(), false );
				// Hides Growfund's own (legacy) migration banner and page.
				\Growfund\Supports\Option::update( Growfund::OPTION_IS_MIGRATED, true );
			}
		}

		/**
		 * Everything the admin screen needs.
		 *
		 * @return array
		 */
		public function status() {
			$this->state->load();
			$steps = array();

			$status  = $this->state->status();
			$running = State::STATUS_RUNNING === $status;
			$idle    = State::STATUS_IDLE === $status;

			// Real numbers, recounted from the data as it is now, decide whether
			// there is anything to resume and fill the verification table. Not
			// recounted while a batch loop is running.
			$live = ( Growfund::is_loaded() && ! $running ) ? $this->live_counts() : null;

			// The steps query through Growfund's QueryBuilder, so they are only
			// listed once Growfund is loaded (the checks explain what is missing).
			$step_list = Growfund::is_loaded() ? $this->runner->steps() : array();

			foreach ( $step_list as $key => $step ) {
				/** @var Abstract_Step $step */
				$applicable = $this->safe(
					function () use ( $step ) {
						return $step->is_applicable();
					},
					false
				);
				if ( ! $applicable ) {
					continue;
				}
				// The run's own progress: totals counted once when the run
				// started, then updated after every record.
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

			// Each check queries the database; computed once for the response.
			$checks       = Environment::checks();
			$can_start    = Environment::can_start( $checks );
			$pending      = ( null === $live || $idle ) ? null : $this->pending( $live );
			$failed_count = $this->state->failed_count();

			return array(
				'pending'      => $pending,
				// Which migration buttons are shown and usable. Start is only for
				// the first run; afterwards Resume continues with whatever is left.
				'actions'      => array(
					'start'  => array(
						'visible' => $idle,
						'enabled' => $idle && $can_start,
					),
					'resume' => array(
						'visible' => ! $idle,
						'enabled' => ! $running && $can_start && ( in_array( $status, array( State::STATUS_PAUSED, State::STATUS_FAILED ), true ) || $pending > 0 ),
					),
					'pause'  => array(
						'visible' => ! $idle,
						'enabled' => $running,
					),
					'retry'  => array(
						'visible' => ! $idle,
						'enabled' => ! $running && $failed_count > 0,
					),
				),
				'status'       => $status,
				'mode'         => $this->chosen_mode(),
				'mode_locked'  => '' !== $this->chosen_mode(),
				'current_step' => $this->state->get( 'current_step' ),
				'steps'        => $steps,
				'errors'       => array_slice( (array) $this->state->get( 'errors' ), 0, 20 ),
				'failed_count' => $failed_count,
				'completed'    => self::is_completed(),
				'completed_at' => (int) get_option( self::COMPLETED_OPTION ),
				'checks'       => $checks,
				'can_start'    => $can_start,
				'growfund_mode' => Growfund::is_active() ? ( Growfund::is_donation_mode() ? 'donation' : 'pledge' ) : '',
				'settings_applied' => (string) get_option( self::SETTINGS_OPTION ),
				// Contributions already in Growfund that a given mode would hide.
				'hidden_by_mode'   => Growfund::is_active() ? array(
					'donation' => Environment::other_mode_contributions( 'donation' ),
					'pledge'   => Environment::other_mode_contributions( 'pledge' ),
				) : array(),
				'verification' => $this->state->is( State::STATUS_COMPLETED ) ? $this->verification( $live ) : array(),
			);
		}

		/**
		 * Source vs migrated counts per step.
		 */
		public function verification( $live = null ) {
			if ( ! Growfund::is_loaded() || ! Id_Map::exists() ) {
				return array();
			}
			if ( null === $live ) {
				$live = $this->live_counts();
			}
			$rows = array();
			foreach ( $this->runner->applicable_steps() as $key => $step ) {
				$migrated = $step->count_migrated();
				if ( null === $migrated || ! isset( $live[ $key ] ) ) {
					continue;
				}
				$rows[] = array(
					'label'    => $step->label(),
					// WP Crowdfunding records that exist now.
					'source'   => $live[ $key ]['total'],
					// Records in Growfund (also those whose original was deleted since).
					'migrated' => (int) $migrated,
					'skipped'  => $live[ $key ]['skipped'],
				);
			}
			return $rows;
		}

		protected function safe( callable $callback, $default ) {
			try {
				return $callback();
			} catch ( \Throwable $e ) {
				return $default;
			}
		}
	}
}
