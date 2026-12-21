<?php
/**
 * The WP Crowdfunding → Growfund migration job: what the admin-ajax
 * endpoints call (start, resume, pause, batch, retry, status).
 *
 * Lifecycle:
 *  1. start()  — checks, one-time Growfund setup, temporary tables, job row with totals.
 *  2. run_batch() repeatedly — the browser drives it; each call is bounded in time.
 *  3. When every step is done: aggregate validation; then the verification
 *     summary and each step's final cursor are saved, the migration marked
 *     completed and the job row removed. The ID map is kept until the
 *     original data is removed.
 *  4. sync() (after completion): the same steps, each continuing from its
 *     saved cursor, bring over what was added to WP Crowdfunding since, and
 *     carry status changes of migrated orders and withdrawals.
 *  On failure, the job, its map and the failed records are kept for Resume/Retry.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Core\Job_Store;
use WPCF\Growfund_Migration\Core\Map_Rebuilder;
use WPCF\Growfund_Migration\Core\Runner;
use WPCF\Growfund_Migration\Core\Schema;
use WPCF\Growfund_Migration\Orders\Order_Storage_Strategy_Resolver;
use WPCF\Growfund_Migration\Steps\Bookmark_Step;
use WPCF\Growfund_Migration\Steps\Campaign_Step;
use WPCF\Growfund_Migration\Steps\Comment_Step;
use WPCF\Growfund_Migration\Steps\Contribution_Status_Step;
use WPCF\Growfund_Migration\Steps\Contribution_Step;
use WPCF\Growfund_Migration\Steps\Contributor_Step;
use WPCF\Growfund_Migration\Steps\Profile_Step;
use WPCF\Growfund_Migration\Steps\Wallet_Deposit_Step;
use WPCF\Growfund_Migration\Steps\Wallet_Summary_Step;
use WPCF\Growfund_Migration\Steps\Wallet_Withdrawal_Step;
use WPCF\Growfund_Migration\Steps\Withdrawal_Status_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Migration' ) ) {

	class Migration {

		const JOB              = 'migration';
		const COMPLETED_OPTION = 'wpcf_growfund_migration_completed_at';
		const SUMMARY_OPTION   = 'wpcf_growfund_migration_summary';
		/** The mode chosen at the first start (kept for good: it decides where contributions live). */
		const SETTINGS_OPTION  = 'wpcf_growfund_migration_settings_applied';

		/** @var Job_Store */
		protected $job;

		/** @var Context */
		protected $ctx;

		/** @var Runner|null */
		protected $runner;

		public function __construct() {
			$this->job = new Job_Store( self::JOB );
			$this->ctx = new Context( $this->job );
		}

		/**
		 * Steps in dependency order: campaigns before everything that points at
		 * them; contributions before contributors and wallet earnings; wallet
		 * records before wallet totals.
		 *
		 * @return Runner
		 */
		protected function runner() {
			if ( null === $this->runner ) {
				Growfund::require_loaded();
				$this->runner = new Runner(
					$this->job,
					array(
						new Campaign_Step( $this->ctx ),
						new Comment_Step( $this->ctx ),
						new Contribution_Step( $this->ctx ),
						new Contribution_Status_Step( $this->ctx ),
						new Contributor_Step( $this->ctx ),
						new Profile_Step( $this->ctx ),
						new Bookmark_Step( $this->ctx ),
						new Wallet_Deposit_Step( $this->ctx ),
						new Wallet_Withdrawal_Step( $this->ctx ),
						new Withdrawal_Status_Step( $this->ctx ),
						new Wallet_Summary_Step( $this->ctx ),
					),
					array( $this, 'validate' )
				);
			}
			return $this->runner;
		}

		/* ---------- Cheap static checks (no tables touched) ---------- */

		/**
		 * The Growfund mode chosen when the migration was first started, or ''.
		 *
		 * @return string 'donation', 'pledge' or ''.
		 */
		public static function locked_mode() {
			$mode = (string) get_option( self::SETTINGS_OPTION );
			return in_array( $mode, array( 'donation', 'pledge' ), true ) ? $mode : '';
		}

		public static function is_completed() {
			return (bool) get_option( self::COMPLETED_OPTION );
		}

		/** Whether a migration was ever started. */
		public static function has_run() {
			return '' !== self::locked_mode() || self::is_completed();
		}

		/* ---------- Actions ---------- */

		/**
		 * @param string $mode 'donation' or 'pledge'.
		 * @return true|\WP_Error
		 */
		public function start( $mode ) {
			if ( Rollback::is_running() ) {
				return new \WP_Error( 'rolling_back', __( 'The migration is being rolled back. Let that finish first.', 'wp-crowdfunding' ) );
			}
			if ( ! in_array( $mode, array( 'donation', 'pledge' ), true ) ) {
				return new \WP_Error( 'invalid_mode', __( 'Choose donation or reward (pledge) mode.', 'wp-crowdfunding' ) );
			}
			if ( self::is_completed() ) {
				return new \WP_Error( 'completed', __( 'The migration has already been completed.', 'wp-crowdfunding' ) );
			}
			if ( ! Environment::can_start() ) {
				return new \WP_Error( 'preflight', __( 'Resolve the failed checks before migrating.', 'wp-crowdfunding' ) );
			}
			$this->job->load();
			if ( ! $this->job->is( Job_Store::STATUS_IDLE ) ) {
				return new \WP_Error( 'already_started', __( 'The migration has already been started. Use Resume to continue it.', 'wp-crowdfunding' ) );
			}
			$chosen = self::locked_mode();
			if ( '' !== $chosen && $chosen !== $mode ) {
				return new \WP_Error( 'mode_locked', __( 'The Growfund mode was chosen when the migration was first started and cannot be changed.', 'wp-crowdfunding' ) );
			}

			try {
				$storage = ( new Order_Storage_Strategy_Resolver() )->resolve();
			} catch ( \Throwable $e ) {
				return new \WP_Error( 'order_storage', $e->getMessage() );
			}

			// One-time Growfund setup (before any data is written): its WooCommerce
			// product and onboarding settings, through Growfund's own code.
			if ( ! Growfund::ensure_wc_product() ) {
				return new \WP_Error( 'product', __( 'Could not create Growfund\'s WooCommerce product.', 'wp-crowdfunding' ) );
			}
			if ( get_option( self::SETTINGS_OPTION ) !== $mode ) {
				Growfund::apply_settings( $mode );
				update_option( self::SETTINGS_OPTION, $mode, false );
			}
			if ( 'donation' === $mode && ! $this->ctx->default_fund_id() ) {
				return new \WP_Error( 'fund', __( 'Growfund has no default fund. Deactivate and reactivate Growfund to recreate it.', 'wp-crowdfunding' ) );
			}

			try {
				Schema::install( true );
				// A fresh start never reuses mappings or failures of an older run.
				Db::execute( 'DELETE FROM ' . Id_Map::table() );
				Db::execute( 'DELETE FROM ' . Db::table( Schema::FAILURES ) . ' WHERE job = :job', array( 'job' => self::JOB ) );

				$this->job->set( 'mode', $mode );
				$this->job->set_context( 'order_storage', $storage->key() );
				$this->runner()->count_totals();
				$this->job->create(
					array(
						'status'  => Job_Store::STATUS_RUNNING,
						'mode'    => $mode,
						'steps'   => $this->job->get( 'steps' ),
						'context' => $this->job->get( 'context' ),
					)
				);
			} catch ( \Throwable $e ) {
				return new \WP_Error( 'start', Runner::message( $e ) );
			}
			return true;
		}

		/**
		 * Continue a paused or stopped run from its last committed batch.
		 *
		 * @return true|\WP_Error
		 */
		public function resume() {
			if ( Rollback::is_running() ) {
				return new \WP_Error( 'rolling_back', __( 'The migration is being rolled back. Let that finish first.', 'wp-crowdfunding' ) );
			}
			if ( ! Environment::can_start() ) {
				return new \WP_Error( 'preflight', __( 'Resolve the failed checks before resuming.', 'wp-crowdfunding' ) );
			}
			$from = array( Job_Store::STATUS_PAUSED, Job_Store::STATUS_FAILED );
			$exists = $this->job->load();
			if ( $exists && $this->job->is( Job_Store::STATUS_NEEDS_ATTENTION ) && 0 === $this->job->failed_count() ) {
				// Nothing left to retry: finishing it completes the job.
				$from[] = Job_Store::STATUS_NEEDS_ATTENTION;
			}
			if ( ! $exists || ! $this->job->set_status( Job_Store::STATUS_RUNNING, $from ) ) {
				return new \WP_Error( 'not_resumable', __( 'There is no paused or stopped migration to resume.', 'wp-crowdfunding' ) );
			}
			return true;
		}

		public function pause() {
			if ( $this->job->load() ) {
				$this->job->set_status( Job_Store::STATUS_PAUSED, array( Job_Store::STATUS_RUNNING ) );
			}
			return true;
		}

		/**
		 * One bounded slice of work.
		 *
		 * @return array{busy?: bool, done: bool}|\WP_Error
		 */
		public function run_batch() {
			if ( ! $this->job->load() ) {
				return array( 'done' => true );
			}
			$result = $this->runner()->run();
			$this->after_run();
			return $result;
		}

		/**
		 * @return array|\WP_Error
		 */
		public function retry_failed() {
			if ( Rollback::is_running() ) {
				return new \WP_Error( 'rolling_back', __( 'The migration is being rolled back. Let that finish first.', 'wp-crowdfunding' ) );
			}
			if ( ! $this->job->load() || $this->job->is( Job_Store::STATUS_RUNNING ) || 0 === $this->job->failed_count() ) {
				return new \WP_Error( 'nothing_to_retry', __( 'There are no failed records to retry.', 'wp-crowdfunding' ) );
			}
			$result = $this->runner()->retry_failed();
			$this->after_run();
			return $result;
		}

		/**
		 * Aggregate checks when every step is done (called by the runner).
		 *
		 * @return string[] Problems; empty when the migration is consistent.
		 */
		public function validate() {
			$problems = array();
			foreach ( $this->runner()->applicable_steps() as $step ) {
				$problems = array_merge( $problems, $step->validate() );
			}
			return $problems;
		}

		/**
		 * Once the job is completed: keep the summary, mark the migration
		 * completed, remove every temporary table and the job state.
		 */
		protected function after_run() {
			$this->job->load();
			if ( ! $this->job->is( Job_Store::STATUS_COMPLETED ) ) {
				return;
			}

			$is_sync  = (bool) $this->job->context( 'sync', false );
			$previous = (array) get_option( self::SUMMARY_OPTION, array() );

			$verification = array();
			foreach ( $this->runner()->applicable_steps() as $step ) {
				$row = $step->verification();
				if ( $row ) {
					$verification[] = $row;
				}
			}
			// Where each step stopped: a sync run continues from there.
			$cursors = $is_sync ? self::cursors() : array();
			// (Steps that go through every record again on a sync ignore theirs;
			// the removal uses them to know which rows were gone through.)
			foreach ( $this->runner()->applicable_steps() as $key => $step ) {
				$cursors[ $key ] = (int) $this->job->step( $key )['cursor'];
			}
			update_option(
				self::SUMMARY_OPTION,
				array(
					'mode'         => $this->job->get( 'mode' ),
					'steps'        => $this->steps_for_status(),
					'verification' => $verification,
					'cursors'      => $cursors,
					'started_at'   => $is_sync && ! empty( $previous['started_at'] ) ? (int) $previous['started_at'] : (int) $this->job->get( 'started_at' ),
					'synced_at'    => $is_sync ? time() : ( isset( $previous['synced_at'] ) ? (int) $previous['synced_at'] : 0 ),
				),
				false
			);
			if ( ! $is_sync ) {
				update_option( self::COMPLETED_OPTION, time(), false );
			}
			// Hides Growfund's own (legacy) migration banner and page.
			\Growfund\Supports\Option::update( Growfund::OPTION_IS_MIGRATED, true );

			self::cleanup( $this->job );
		}

		/**
		 * Drop the job and, when no other job uses them, the job and failure
		 * tables. The ID map is kept (sync and removal use it) unless $drop_map.
		 *
		 * @param Job_Store $job      Finished job.
		 * @param bool      $drop_map Also drop the ID map (once the original data is removed).
		 * @return void
		 */
		public static function cleanup( Job_Store $job, $drop_map = false ) {
			$job->delete_failures();
			$job->delete();
			if ( $drop_map ) {
				Schema::drop( Schema::MAP );
			}
			if ( 0 === (int) Db::scalar( 'SELECT COUNT(*) FROM ' . Db::table( Schema::JOBS ) ) ) {
				Schema::drop( Schema::JOBS );
				Schema::drop( Schema::FAILURES );
			}
		}

		/* ---------- Sync ---------- */

		/**
		 * Bring over what was added to WP Crowdfunding after the migration
		 * completed, and status changes of migrated orders and withdrawals.
		 *
		 * Every step continues from the cursor it stopped at; idempotent steps
		 * (statuses, roles, profiles, bookmarks, wallet totals) go through all
		 * records again. Steps never migrate a record that is in the ID map.
		 *
		 * @return true|\WP_Error
		 */
		public function sync() {
			if ( Rollback::is_running() ) {
				return new \WP_Error( 'rolling_back', __( 'The migration is being rolled back. Let that finish first.', 'wp-crowdfunding' ) );
			}
			if ( ! self::is_completed() ) {
				return new \WP_Error( 'not_completed', __( 'The migration has not completed yet.', 'wp-crowdfunding' ) );
			}
			$mode = self::locked_mode();
			if ( '' === $mode ) {
				return new \WP_Error( 'mode', __( 'The Growfund mode of the migration is unknown.', 'wp-crowdfunding' ) );
			}
			if ( ! Environment::can_start() ) {
				return new \WP_Error( 'preflight', __( 'Resolve the failed checks before syncing.', 'wp-crowdfunding' ) );
			}
			if ( $this->job->load() ) {
				return new \WP_Error( 'already_started', __( 'A sync is already in progress. Use Resume to continue it.', 'wp-crowdfunding' ) );
			}

			try {
				$storage = ( new Order_Storage_Strategy_Resolver() )->resolve();
				Schema::install( true );
				Db::execute( 'DELETE FROM ' . Db::table( Schema::FAILURES ) . ' WHERE job = :job', array( 'job' => self::JOB ) );

				$this->job->set( 'mode', $mode );
				$this->job->set_context( 'order_storage', $storage->key() );
				$this->job->set_context( 'sync', true );
				Map_Rebuilder::ensure( $this->ctx );

				$summary = (array) get_option( self::SUMMARY_OPTION, array() );
				$before  = array();
				foreach ( isset( $summary['steps'] ) ? (array) $summary['steps'] : array() as $row ) {
					if ( is_array( $row ) && isset( $row['key'] ) ) {
						$before[ $row['key'] ] = $row;
					}
				}
				$cursors = self::cursors();
				foreach ( $this->runner()->steps() as $key => $step ) {
					if ( $step->rerun_on_sync() ) {
						continue;
					}
					$prev     = isset( $before[ $key ] ) ? $before[ $key ] : array();
					$entity   = $step->map_entity();
					$migrated = $entity ? Id_Map::count( $entity ) : ( isset( $prev['migrated'] ) ? (int) $prev['migrated'] : 0 );
					$skipped  = isset( $prev['skipped'] ) ? (int) $prev['skipped'] : 0;
					$this->job->update_step(
						$key,
						array(
							'cursor'    => isset( $cursors[ $key ] ) ? (int) $cursors[ $key ] : 0,
							'total'     => isset( $prev['total'] ) ? (int) $prev['total'] : 0,
							'processed' => $migrated + $skipped,
							'migrated'  => $migrated,
							'skipped'   => $skipped,
						)
					);
				}
				$this->job->create(
					array(
						'status'  => Job_Store::STATUS_RUNNING,
						'mode'    => $mode,
						'steps'   => $this->job->get( 'steps' ),
						'context' => $this->job->get( 'context' ),
					)
				);
			} catch ( \Throwable $e ) {
				return new \WP_Error( 'sync', Runner::message( $e ) );
			}
			return true;
		}

		/** Whether a migration or sync job exists (running, paused or stopped). */
		public static function job_exists() {
			if ( ! Growfund::is_loaded() ) {
				return false;
			}
			try {
				return ( new Job_Store( self::JOB ) )->load();
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		/**
		 * Where each step stopped, saved when the migration (or last sync)
		 * completed. For a migration completed before cursors were saved, the
		 * highest migrated source ID of each mapped step is used, and for
		 * wallet deposits the last one created before the migration completed.
		 *
		 * @return array<string, int> Step key => cursor.
		 */
		public static function cursors() {
			$summary = (array) get_option( self::SUMMARY_OPTION, array() );
			if ( isset( $summary['cursors'] ) && is_array( $summary['cursors'] ) ) {
				return array_map( 'intval', $summary['cursors'] );
			}
			static $legacy = null;
			if ( null === $legacy ) {
				$legacy = self::legacy_cursors();
			}
			return $legacy;
		}

		/**
		 * Cursors of a migration completed before they were saved, read from the
		 * source markers the migration left on what it created (the ID map may
		 * be gone): the highest migrated product, comment, order and withdrawal.
		 *
		 * @return array<string, int>
		 */
		protected static function legacy_cursors() {
			$max = function ( $sql, array $bindings ) {
				try {
					return (int) Db::scalar( $sql, $bindings );
				} catch ( \Throwable $e ) {
					return 0;
				}
			};
			$cursors = array(
				'campaigns' => $max(
					'SELECT COALESCE(MAX(CAST(pm.meta_value AS UNSIGNED)), 0) FROM ' . Db::table( 'postmeta' ) . ' pm INNER JOIN ' . Db::table( 'posts' ) . ' p ON p.ID = pm.post_id AND p.post_type = :type WHERE pm.meta_key = :key',
					array(
						'type' => Growfund::POST_CAMPAIGN,
						'key'  => Map_Rebuilder::SOURCE_KEY,
					)
				),
				'comments'  => $max(
					'SELECT COALESCE(MAX(CAST(cm.meta_value AS UNSIGNED)), 0) FROM ' . Db::table( 'commentmeta' ) . ' cm INNER JOIN ' . Db::table( 'comments' ) . ' c ON c.comment_ID = cm.comment_id INNER JOIN ' . Db::table( 'posts' ) . ' p ON p.ID = c.comment_post_ID AND p.post_type = :type WHERE cm.meta_key = :key',
					array(
						'type' => Growfund::POST_CAMPAIGN,
						'key'  => Map_Rebuilder::SOURCE_KEY,
					)
				),
			);

			// Orders: the copies carry the original's ID, in whichever storage holds them.
			$orders = $max( 'SELECT COALESCE(MAX(CAST(meta_value AS UNSIGNED)), 0) FROM ' . Db::table( 'postmeta' ) . ' WHERE meta_key = :key', array( 'key' => Contribution_Step::SOURCE_ORDER_META ) );
			if ( \WPCF\Growfund_Migration\Orders\Order_Items::has_table( 'wc_orders_meta' ) ) {
				$orders = max( $orders, $max( 'SELECT COALESCE(MAX(CAST(meta_value AS UNSIGNED)), 0) FROM ' . Db::table( 'wc_orders_meta' ) . ' WHERE meta_key = :key', array( 'key' => Contribution_Step::SOURCE_ORDER_META ) ) );
			}
			$cursors['contributions'] = $orders;

			$withdrawals = 0;
			if ( Growfund::wallet_tables_exist() ) {
				try {
					foreach ( Db::col(
						'SELECT payout_info FROM ' . Db::table( Growfund::TABLE_WITHDRAWAL_REQUESTS ) . ' WHERE payout_info LIKE :like',
						array( 'like' => '%' . Db::wpdb()->esc_like( 'wpcf_source_id' ) . '%' )
					) as $info ) {
						$info = json_decode( (string) $info, true );
						if ( is_array( $info ) && ! empty( $info['wpcf_source_id'] ) ) {
							$withdrawals = max( $withdrawals, (int) $info['wpcf_source_id'] );
						}
					}
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
			$cursors['wallet_withdrawals'] = $withdrawals;

			// Deposits leave no marker: the last one created before completion.
			$cursors['wallet_deposits'] = $max(
				'SELECT COALESCE(MAX(ID), 0) FROM ' . Db::table( 'posts' ) . ' WHERE post_type = :type AND post_date_gmt <= :until',
				array(
					'type'  => Source::DEPOSIT_POST_TYPE,
					'until' => gmdate( 'Y-m-d H:i:s', (int) get_option( self::COMPLETED_OPTION ) ),
				)
			);
			return $cursors;
		}

		/**
		 * WP Crowdfunding records added after the migration (or last sync)
		 * that a sync would bring over.
		 *
		 * @return int
		 */
		public static function pending_sync() {
			if ( ! self::is_completed() || ! Growfund::is_loaded() ) {
				return 0;
			}
			try {
				$c   = self::cursors();
				$get = function ( $key ) use ( $c ) {
					return isset( $c[ $key ] ) ? (int) $c[ $key ] : 0;
				};
				return Source::count_campaigns( $get( 'campaigns' ) )
					+ Source::count_comments( $get( 'comments' ) )
					+ Source::count_orders( $get( 'contributions' ) )
					+ Source::count_wallet_posts( Source::DEPOSIT_POST_TYPE, $get( 'wallet_deposits' ) )
					+ Source::count_wallet_posts( Source::WITHDRAW_POST_TYPE, $get( 'wallet_withdrawals' ) );
			} catch ( \Throwable $e ) {
				return 0;
			}
		}

		/* ---------- Status ---------- */

		protected function steps_for_status() {
			$steps = array();
			if ( ! Growfund::is_loaded() ) {
				return $steps;
			}
			foreach ( $this->runner()->steps() as $key => $step ) {
				/** @var Abstract_Step $step */
				if ( ! $this->safe( array( $step, 'is_applicable' ), false ) ) {
					continue;
				}
				$progress = $this->job->step( $key );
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
			return $steps;
		}

		/**
		 * Everything the admin screen needs (same shape as before).
		 *
		 * @return array
		 */
		public function status() {
			$completed = self::is_completed();
			$summary   = $completed ? (array) get_option( self::SUMMARY_OPTION, array() ) : array();

			// After completion, an existing job is a sync run.
			$exists = Growfund::is_loaded() && $this->safe( array( $this->job, 'load' ), false );
			$status = $exists ? $this->job->status() : ( $completed ? Job_Store::STATUS_COMPLETED : Job_Store::STATUS_IDLE );

			$running      = Job_Store::STATUS_RUNNING === $status;
			$idle         = Job_Store::STATUS_IDLE === $status;
			$failed_count = $exists ? (int) $this->safe( array( $this->job, 'failed_count' ), 0 ) : 0;
			$checks       = Environment::checks();
			$can_start    = Environment::can_start( $checks );
			$pending_sync = $completed && ! $exists ? self::pending_sync() : 0;

			if ( $exists ) {
				$steps = $this->steps_for_status();
			} elseif ( $completed ) {
				$steps = isset( $summary['steps'] ) ? (array) $summary['steps'] : array();
			} else {
				$steps = array();
			}

			return array(
				'pending'          => null,
				'actions'          => array(
					'start'  => array(
						'visible' => $idle && ! $completed,
						'enabled' => $idle && ! $completed && $can_start,
					),
					'resume' => array(
						'visible' => $exists,
						'enabled' => $can_start && ( in_array( $status, array( Job_Store::STATUS_PAUSED, Job_Store::STATUS_FAILED ), true )
							|| ( Job_Store::STATUS_NEEDS_ATTENTION === $status && 0 === $failed_count ) ),
					),
					'pause'  => array(
						'visible' => $exists,
						'enabled' => $running,
					),
					'retry'  => array(
						'visible' => $exists,
						'enabled' => ! $running && $failed_count > 0,
					),
					'sync'   => array(
						'visible' => $completed && ! $exists,
						// Nothing new since the last run: nothing to sync.
						'enabled' => $completed && ! $exists && $can_start && $pending_sync > 0,
					),
				),
				'status'           => $status,
				'mode'             => self::locked_mode(),
				'mode_locked'      => '' !== self::locked_mode(),
				'current_step'     => $exists ? $this->job->get( 'current_step' ) : '',
				'steps'            => $steps,
				'errors'           => $exists ? array_slice( (array) $this->job->get( 'errors' ), 0, 20 ) : array(),
				'failed_count'     => $failed_count,
				'completed'        => $completed,
				'syncing'          => $completed && $exists,
				'pending_sync'     => $pending_sync,
				'synced_at'        => isset( $summary['synced_at'] ) ? (int) $summary['synced_at'] : 0,
				'completed_at'     => (int) get_option( self::COMPLETED_OPTION ),
				'checks'           => $checks,
				'can_start'        => $can_start,
				'growfund_mode'    => Growfund::is_active() ? ( Growfund::is_donation_mode() ? 'donation' : 'pledge' ) : '',
				'settings_applied' => (string) get_option( self::SETTINGS_OPTION ),
				// Contributions already in Growfund that a given mode would hide.
				'hidden_by_mode'   => Growfund::is_active() && $idle ? array(
					'donation' => Environment::other_mode_contributions( 'donation' ),
					'pledge'   => Environment::other_mode_contributions( 'pledge' ),
				) : array(),
				'verification'     => isset( $summary['verification'] ) ? (array) $summary['verification'] : array(),
			);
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
