<?php
/**
 * Runs a job's steps a bounded amount at a time.
 *
 * Each run() is one admin-ajax request from the browser. It takes the job's
 * lease, then processes batches of the current step until its time budget is
 * used, saving progress in the same transaction as each batch. The browser
 * calls again for the next slice; an interrupted request simply resumes from
 * the last committed cursor.
 *
 * The runner coordinates only: it holds no SQL of its own beyond the job
 * store, and no transformation logic.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Runner' ) ) {

	class Runner {

		/** Seconds of work per request (override with WPCF_GF_MIGRATION_REQUEST_SECONDS). */
		const REQUEST_SECONDS = 6;

		/** @var Job_Store */
		protected $job;

		/** @var Abstract_Step[] */
		protected $steps = array();

		/** @var callable|null Called when every step is done; returns error messages. */
		protected $on_finish;

		/**
		 * @param Job_Store       $job       Job state.
		 * @param Abstract_Step[] $steps     Steps, in dependency order.
		 * @param callable|null   $on_finish Finalizer: receives the runner, returns string[] problems.
		 */
		public function __construct( Job_Store $job, array $steps, callable $on_finish = null ) {
			$this->job       = $job;
			$this->on_finish = $on_finish;
			foreach ( $steps as $step ) {
				$this->steps[ $step->key() ] = $step;
			}
		}

		/** @return Abstract_Step[] */
		public function steps() {
			return $this->steps;
		}

		/** @return Abstract_Step[] */
		public function applicable_steps() {
			return array_filter(
				$this->steps,
				function ( Abstract_Step $step ) {
					return $step->is_applicable();
				}
			);
		}

		public function current_step() {
			foreach ( $this->applicable_steps() as $key => $step ) {
				if ( ! $this->job->step( $key )['done'] ) {
					return $step;
				}
			}
			return null;
		}

		/**
		 * Count every step that can be counted up front (once, at start).
		 */
		public function count_totals() {
			foreach ( $this->applicable_steps() as $key => $step ) {
				if ( $step->count_upfront() ) {
					$this->job->update_step(
						$key,
						array(
							'total'   => (int) $step->count_total(),
							'counted' => true,
						)
					);
				}
			}
		}

		/**
		 * Process batches for up to the request's time budget.
		 *
		 * @return array{busy?: bool, done: bool}
		 */
		public function run() {
			return $this->with_lease(
				function () {
					$started = microtime( true );

					while ( true ) {
						if ( Job_Store::STATUS_RUNNING !== $this->job->stored_status() ) {
							$this->job->set( 'status', $this->job->stored_status() );
							break; // Paused from another request.
						}

						$step = $this->current_step();
						if ( ! $step ) {
							$this->finish();
							break;
						}

						$this->run_step_batch( $step );

						if ( $this->out_of_time( $started ) ) {
							break;
						}
						if ( ! $this->job->renew() ) {
							throw new Lease_Lost_Exception( 'Another request took over this job.' );
						}
					}

					return array( 'done' => Job_Store::STATUS_RUNNING !== $this->job->stored_status() );
				}
			);
		}

		/**
		 * Re-run records that failed, then finish the job if nothing is left.
		 *
		 * A record leaves the failure list only in the same transaction that
		 * migrates it (or records its new failure), so an interrupted retry
		 * never loses a record: it simply stays in the list.
		 *
		 * @return array{busy?: bool, done: bool}
		 */
		public function retry_failed() {
			return $this->with_lease(
				function () {
					$started = microtime( true );
					$before  = $this->job->failed_count();

					foreach ( $this->steps as $key => $step ) {
						// Each failed record is tried once per request.
						$after = 0;
						while ( ! $this->out_of_time( $started ) ) {
							$failed = $this->job->failed_ids( $key, $step->batch_size(), $after );
							if ( empty( $failed[ $key ] ) ) {
								break;
							}
							$ids   = $failed[ $key ];
							$after = max( $ids );
							$this->process_ids( $step, $ids, true );
						}
					}

					$left = $this->job->failed_count();
					if ( $left < $before ) {
						$this->reopen_derived();
					}
					if ( 0 === $left && ! $this->current_step() && $this->job->is( Job_Store::STATUS_NEEDS_ATTENTION ) ) {
						$this->finish();
					}
					return array( 'done' => 0 === $left );
				}
			);
		}

		/**
		 * Records were recovered: run the derived steps again from the start so
		 * they include them. A finished job continues as "running", so the
		 * browser's batch loop picks the steps up.
		 */
		protected function reopen_derived() {
			$reopened = false;
			foreach ( $this->applicable_steps() as $key => $step ) {
				if ( $step->is_derived() && $this->job->step( $key )['done'] ) {
					$this->job->update_step(
						$key,
						array(
							'cursor'    => 0,
							'processed' => 0,
							'migrated'  => 0,
							'skipped'   => 0,
							'failed'    => 0,
							'done'      => false,
							'counted'   => false,
						)
					);
					$reopened = true;
				}
			}
			if ( $reopened ) {
				$this->job->save_progress();
				$this->job->set_status( Job_Store::STATUS_RUNNING, array( Job_Store::STATUS_NEEDS_ATTENTION ) );
			}
		}

		/**
		 * Run $work while holding the lease, turning unexpected errors into a
		 * "failed" job that can be resumed.
		 */
		protected function with_lease( callable $work ) {
			if ( ! $this->job->acquire() ) {
				return array(
					'busy' => true,
					'done' => false,
				);
			}

			$db         = Db::wpdb();
			$suppressed = $db->suppress_errors( true );
			$this->prepare_environment();

			try {
				$this->job->load();
				if ( ! $this->job->is( Job_Store::STATUS_RUNNING ) && ! $this->job->is( Job_Store::STATUS_NEEDS_ATTENTION ) && ! $this->job->is( Job_Store::STATUS_PAUSED ) && ! $this->job->is( Job_Store::STATUS_FAILED ) ) {
					return array( 'done' => true );
				}
				return $work();
			} catch ( \Throwable $e ) {
				// Errors outside a single record (lost connection, missing table,
				// lost lease...). The cursor only moves on commit, so a resume
				// continues from the last committed batch.
				Cache::discard();
				try {
					$this->reload();
					$this->job->add_error( $this->job->get( 'current_step' ), '', self::message( $e ) );
					$this->job->save_progress();
					$this->job->set_status( Job_Store::STATUS_FAILED, array( Job_Store::STATUS_RUNNING, Job_Store::STATUS_NEEDS_ATTENTION ) );
				} catch ( \Throwable $inner ) {
					unset( $inner );
				}
				return array( 'done' => true );
			} finally {
				$this->job->release();
				$db->suppress_errors( $suppressed );
			}
		}

		/**
		 * One batch of the step from its cursor, or close the step when no
		 * records are left.
		 */
		protected function run_step_batch( Abstract_Step $step ) {
			$key = $step->key();
			$this->job->set( 'current_step', $key );

			$progress = $this->job->step( $key );
			if ( ! $progress['counted'] ) {
				$this->job->update_step(
					$key,
					array(
						'total'   => (int) $step->count_total(),
						'counted' => true,
					)
				);
				$this->job->save_progress();
			}

			$ids = $step->next_ids( (int) $this->job->step( $key )['cursor'], $this->batch_size( $step ) );

			if ( ! $ids ) {
				Db::begin();
				try {
					$step->complete();
					$this->job->update_step( $key, array( 'done' => true ) );
					$this->job->save_progress();
					Db::commit();
					Cache::flush();
				} catch ( \Throwable $e ) {
					Db::rollback();
					Cache::discard();
					throw $e;
				}
				return;
			}

			$this->process_ids( $step, $ids );
		}

		/**
		 * Process IDs as one transaction; if that fails, process them one at a
		 * time so only the records that fail are recorded as failed.
		 *
		 * Systemic errors (lost connection, deadlock, missing tables, lost
		 * lease) stop the request instead: nothing is recorded, the cursor
		 * stays where it was and the job can be resumed.
		 *
		 * @param Abstract_Step $step  Step.
		 * @param int[]         $ids   Source keys, ascending.
		 * @param bool          $retry Whether the IDs come from the failure list.
		 */
		protected function process_ids( Abstract_Step $step, array $ids, $retry = false ) {
			try {
				$this->commit_batch( $step, $ids, $retry );
				return;
			} catch ( \Throwable $e ) {
				if ( self::is_systemic( $e ) ) {
					throw $e;
				}
			}

			foreach ( $ids as $id ) {
				try {
					$this->commit_batch( $step, array( $id ), $retry );
				} catch ( \Throwable $e ) {
					if ( self::is_systemic( $e ) ) {
						throw $e;
					}
					$this->record_failures( $step, array( (int) $id => self::message( $e ) ), $retry );
				}
			}
		}

		/**
		 * Whether an error is about the environment rather than one record.
		 */
		public static function is_systemic( \Throwable $e ) {
			return $e instanceof Migration_Exception && $e->is_systemic();
		}

		/**
		 * Process IDs and save progress in one transaction.
		 *
		 * @param Abstract_Step $step  Step.
		 * @param int[]         $ids   Source keys.
		 * @param bool          $retry Whether the IDs come from the failure list:
		 *                             they leave it (and its counters) in this transaction.
		 * @throws \Throwable After rolling back.
		 */
		protected function commit_batch( Abstract_Step $step, array $ids, $retry = false ) {
			$key = $step->key();
			Db::begin();
			try {
				if ( $retry ) {
					$this->leave_failures( $key, $ids );
				}
				$result = $step->process( $ids );
				if ( $result->failed ) {
					$this->job->add_failures( $key, $result->failed );
				}
				$progress = $this->job->step( $key );
				$this->job->update_step(
					$key,
					array(
						'cursor'    => max( (int) $progress['cursor'], (int) max( $ids ) ),
						'processed' => $progress['processed'] + $result->processed(),
						'migrated'  => $progress['migrated'] + $result->migrated,
						'skipped'   => $progress['skipped'] + $result->skipped,
						'failed'    => $progress['failed'] + count( $result->failed ),
					)
				);
				$this->save_or_lose();
				Db::commit();
				Cache::flush();
			} catch ( \Throwable $e ) {
				Db::rollback();
				Cache::discard();
				$this->reload(); // Drop the in-memory changes of the rolled-back batch.
				throw $e;
			}
		}

		/**
		 * Take records off the failure list and its counters (inside the
		 * caller's transaction).
		 *
		 * @param string $key Step key.
		 * @param int[]  $ids Source keys.
		 */
		protected function leave_failures( $key, array $ids ) {
			$this->job->clear_failures( $key, $ids );
			$progress = $this->job->step( $key );
			$this->job->update_step(
				$key,
				array(
					'failed'    => max( 0, $progress['failed'] - count( $ids ) ),
					'processed' => max( 0, $progress['processed'] - count( $ids ) ),
				)
			);
		}

		/**
		 * @param Abstract_Step     $step     Step.
		 * @param array<int,string> $failures ID => message.
		 * @param bool              $retry    Whether the IDs come from the failure list.
		 */
		protected function record_failures( Abstract_Step $step, array $failures, $retry = false ) {
			if ( ! $failures ) {
				return;
			}
			$key = $step->key();
			Db::begin();
			try {
				if ( $retry ) {
					$this->leave_failures( $key, array_keys( $failures ) );
				}
				$progress = $this->job->step( $key );
				$this->job->add_failures( $key, $failures );
				$this->job->update_step(
					$key,
					array(
						'cursor'    => max( (int) $progress['cursor'], (int) max( array_keys( $failures ) ) ),
						'processed' => $progress['processed'] + count( $failures ),
						'failed'    => $progress['failed'] + count( $failures ),
					)
				);
				$this->save_or_lose();
				Db::commit();
			} catch ( \Throwable $e ) {
				Db::rollback();
				$this->reload();
				throw $e;
			}
		}

		/** Reload the job state, keeping the step this request is on. */
		protected function reload() {
			$step = $this->job->get( 'current_step' );
			$this->job->load();
			$this->job->set( 'current_step', $step );
		}

		protected function save_or_lose() {
			try {
				$this->job->save_progress();
			} catch ( Migration_Exception $e ) {
				throw new Lease_Lost_Exception( $e->getMessage() );
			}
		}

		/**
		 * Every step is done: validate, then complete (or ask for attention).
		 */
		protected function finish() {
			if ( $this->job->failed_count() > 0 ) {
				$this->job->set_status( Job_Store::STATUS_NEEDS_ATTENTION );
				return;
			}
			$problems = $this->on_finish ? (array) call_user_func( $this->on_finish, $this ) : array();
			if ( $problems ) {
				foreach ( $problems as $problem ) {
					$this->job->add_error( 'validation', '', $problem );
				}
				$this->job->save_progress();
				$this->job->set_status( Job_Store::STATUS_FAILED );
				return;
			}
			$this->job->set_status( Job_Store::STATUS_COMPLETED );
		}

		protected function batch_size( Abstract_Step $step ) {
			$size = defined( 'WPCF_GF_MIGRATION_BATCH_SIZE' ) ? (int) WPCF_GF_MIGRATION_BATCH_SIZE : $step->batch_size();
			return max( 1, min( 1000, $size ) );
		}

		protected function out_of_time( $started ) {
			$budget = defined( 'WPCF_GF_MIGRATION_REQUEST_SECONDS' ) ? (float) WPCF_GF_MIGRATION_REQUEST_SECONDS : self::REQUEST_SECONDS;
			return ( microtime( true ) - $started ) >= $budget;
		}

		protected function prepare_environment() {
			// Memory is bounded by the batch size, so only the time limit is raised.
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}

		/**
		 * A message safe for the admin screen.
		 */
		public static function message( \Throwable $e ) {
			if ( $e instanceof Migration_Exception ) {
				return $e->getMessage();
			}
			if ( $e instanceof \Growfund\Exceptions\QueryException ) {
				return 'A database error occurred. Enable WP_DEBUG to log the details.';
			}
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'WP Crowdfunding → Growfund migration: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return $e->getMessage();
		}
	}
}
