<?php
/**
 * Runs the steps of a batch job a bit at a time.
 *
 * Each call to run_batch() is one HTTP request from the admin screen. It takes
 * the lock, processes one batch of the current step (bounded by count and by
 * time), stores the cursor and returns. The next request picks up from the
 * stored cursor, so an interrupted job resumes where it stopped.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use WPCF\Growfund_Migration\Steps\Abstract_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Runner' ) ) {

	class Runner {

		/** Hard limit: seconds of work per request (also sizes the PHP time limit). */
		const TIME_BUDGET = 20;

		/**
		 * Soft limit: a request keeps starting new batches until it has worked
		 * this long, then hands back so the admin screen can show progress.
		 * Fewer, fuller requests avoid paying WordPress' bootstrap and the
		 * status response for every small batch.
		 */
		const REQUEST_BUDGET = 5;

		/** @var State */
		protected $state;

		/** @var Lock */
		protected $lock;

		/** @var Abstract_Step[] */
		protected $steps = array();

		/** @var string */
		protected $filter;

		/**
		 * @param State           $state  Run state.
		 * @param Lock            $lock   Concurrency lock.
		 * @param Abstract_Step[] $steps  Steps, in order.
		 * @param string          $filter Batch size filter name.
		 */
		public function __construct( State $state, Lock $lock, array $steps, $filter ) {
			$this->state  = $state;
			$this->lock   = $lock;
			$this->filter = $filter;
			foreach ( $steps as $step ) {
				$this->steps[ $step->key() ] = $step;
			}
		}

		/** @return Abstract_Step[] */
		public function steps() {
			return $this->steps;
		}

		public function applicable_steps() {
			return array_filter(
				$this->steps,
				function ( Abstract_Step $step ) {
					return $step->is_applicable();
				}
			);
		}

		/**
		 * Process one batch.
		 *
		 * @return array{busy?: bool, done: bool}
		 */
		public function run_batch() {
			if ( ! $this->lock->acquire() ) {
				return array(
					'busy' => true,
					'done' => false,
				);
			}

			$started = microtime( true );

			try {
				$this->prepare_environment();
				$this->state->load();

				if ( ! $this->state->is( State::STATUS_RUNNING ) ) {
					return array( 'done' => ! $this->state->is( State::STATUS_RUNNING ) );
				}

				$step = $this->current_step();

				while ( $step ) {
					$handled = $this->run_step_batch( $step, $started );

					// Stop when out of time, when a step stays open without
					// records to process (nothing more to do this request), or
					// when the run was paused from another request meanwhile.
					if ( ! $handled && ! $this->state->step( $step->key() )['done'] ) {
						break;
					}
					if ( $this->out_of_time( $started, self::REQUEST_BUDGET ) || ! $this->still_running() ) {
						break;
					}
					$step = $this->current_step();
				}

				if ( ! $this->current_step() ) {
					$this->finish();
				}

				$this->state->save();

				return array( 'done' => ! $this->state->is( State::STATUS_RUNNING ) );
			} catch ( \Throwable $e ) {
				// Errors outside a single record (missing table, lost connection...).
				// The cursor was not advanced past unprocessed records, so a resume
				// continues from the same place.
				$this->state->load();
				$this->state->set( 'status', State::STATUS_FAILED );
				$this->state->add_error( $this->state->get( 'current_step' ), '', $e->getMessage() );
				$this->state->save();

				return array( 'done' => true );
			} finally {
				Mail_Guard::disable();
				$this->lock->release();
				// The batch changed cursors, the ID map and (removal) the source data.
				Count_Cache::flush();
			}
		}

		/**
		 * Re-run records that failed earlier, then continue normally.
		 *
		 * @return array{busy?: bool, done: bool}
		 */
		public function retry_failed_batch() {
			if ( ! $this->lock->acquire() ) {
				return array(
					'busy' => true,
					'done' => false,
				);
			}

			$started = microtime( true );

			try {
				$this->prepare_environment();
				$this->state->load();

				foreach ( $this->state->failed_items() as $step_key => $items ) {
					if ( ! isset( $this->steps[ $step_key ] ) ) {
						continue;
					}
					$step = $this->steps[ $step_key ];
					foreach ( array_keys( $items ) as $id ) {
						$counts   = $this->process_item( $step, (int) $id );
						$progress = $this->state->step( $step_key );
						if ( null !== $counts ) {
							$this->state->clear_failed( $step_key, $id );
							// The failure was counted as one processed unit; replace it
							// with the units the record really holds.
							$values = array(
								'failed'    => max( 0, $progress['failed'] - 1 ),
								'processed' => max( 0, $progress['processed'] - 1 + array_sum( $counts ) ),
							);
							foreach ( $counts as $result => $count ) {
								$values[ $result ] = $progress[ $result ] + $count;
							}
							$this->state->update_step( $step_key, $values );
						}
						if ( $this->out_of_time( $started ) ) {
							break 2;
						}
					}
				}

				$this->state->save();
				return array( 'done' => 0 === count( $this->state->failed_items() ) );
			} finally {
				Mail_Guard::disable();
				$this->lock->release();
				// The batch changed cursors, the ID map and (removal) the source data.
				Count_Cache::flush();
			}
		}

		/**
		 * Count every step's total once, when a run starts, so the progress bars
		 * show the whole job from the start. Steps that depend on earlier steps
		 * (count_upfront() false) are counted when they are reached.
		 *
		 * @return void
		 */
		public function count_totals() {
			foreach ( $this->applicable_steps() as $key => $step ) {
				if ( ! $step->count_upfront() ) {
					continue;
				}
				$this->state->update_step(
					$key,
					array(
						'total'   => (int) $step->count_total(),
						'counted' => true,
					)
				);
			}
			$this->state->save();
		}

		/**
		 * First step that is not done yet.
		 *
		 * @return Abstract_Step|null
		 */
		public function current_step() {
			foreach ( $this->applicable_steps() as $key => $step ) {
				$progress = $this->state->step( $key );
				if ( ! $progress['done'] ) {
					return $step;
				}
			}
			return null;
		}

		protected function run_step_batch( Abstract_Step $step, $started ) {
			$key = $step->key();
			$this->state->set( 'current_step', $key );

			$progress = $this->state->step( $key );
			if ( ! $progress['counted'] ) {
				$this->state->update_step(
					$key,
					array(
						'total'   => (int) $step->count_total(),
						'counted' => true,
					)
				);
				$this->state->save();
			}

			$limit = (int) apply_filters( $this->filter, $step->batch_size(), $key );
			$limit = max( 1, min( 500, $limit ) );

			$progress = $this->state->step( $key );
			$ids      = $step->fetch_ids( (int) $progress['cursor'], $limit );

			if ( empty( $ids ) ) {
				if ( $step->complete() ) {
					$this->state->update_step( $key, array( 'done' => true ) );
				}
				$this->state->save();
				return 0;
			}

			// One lookup for the whole batch instead of one per record.
			$step->prefetch( $ids );

			$handled = 0;
			foreach ( $ids as $id ) {
				++$handled;
				$counts   = $this->process_item( $step, $id );
				$progress = $this->state->step( $key );
				$values   = array( 'cursor' => (int) $id );

				if ( null === $counts ) {
					$values['processed'] = $progress['processed'] + 1;
					$values['failed']    = $progress['failed'] + 1;
				} else {
					$values['processed'] = $progress['processed'] + array_sum( $counts );
					foreach ( $counts as $result => $count ) {
						$values[ $result ] = $progress[ $result ] + $count;
					}
				}

				// Saved after every record so a crash loses at most one record's
				// bookkeeping; the record itself is protected by the ID map.
				// A pause made meanwhile is adopted first, so saving the
				// progress does not overwrite it, and the request stops.
				$running = $this->still_running();
				$this->state->update_step( $key, $values )->save();

				if ( ! $running || $this->out_of_time( $started ) ) {
					break;
				}
			}

			// Keeps memory flat across the batches of a request.
			Db::flush_runtime_cache();

			return $handled;
		}

		/**
		 * Whether the run is still "running" in the database. A pause saved by
		 * another request is adopted, so the next save does not overwrite it.
		 *
		 * @return bool
		 */
		protected function still_running() {
			$status = $this->state->stored_status();
			if ( null !== $status && State::STATUS_RUNNING !== $status ) {
				$this->state->set( 'status', $status );
				return false;
			}
			return true;
		}

		/**
		 * @return array<string, int>|null Units migrated/skipped, or null when the record failed.
		 */
		protected function process_item( Abstract_Step $step, $id ) {
			try {
				if ( $step->uses_transaction() ) {
					$result = Db::transaction(
						function () use ( $step, $id ) {
							return $step->process( $id );
						}
					);
				} else {
					$result = $step->process( $id );
				}
				return self::counts( $result );
			} catch ( \Throwable $e ) {
				$this->state->add_failed( $step->key(), $id, $e->getMessage() );
				return null;
			}
		}

		/**
		 * A step's process() result as unit counts. A RESULT_* string is one
		 * unit; an array( RESULT_* => count ) lets one record stand for several
		 * units (e.g. one user's list of bookmarks).
		 *
		 * @param mixed $result process() return value.
		 * @return array<string, int>
		 */
		protected static function counts( $result ) {
			if ( ! is_array( $result ) ) {
				return array( Abstract_Step::RESULT_SKIPPED === $result ? Abstract_Step::RESULT_SKIPPED : Abstract_Step::RESULT_MIGRATED => 1 );
			}
			$counts = array();
			foreach ( array( Abstract_Step::RESULT_MIGRATED, Abstract_Step::RESULT_SKIPPED ) as $key ) {
				if ( ! empty( $result[ $key ] ) ) {
					$counts[ $key ] = max( 0, (int) $result[ $key ] );
				}
			}
			return $counts;
		}

		protected function finish() {
			if ( $this->state->failed_count() > 0 ) {
				$this->state->set( 'status', State::STATUS_NEEDS_ATTENTION );
				return;
			}
			$this->state->set( 'status', State::STATUS_COMPLETED );
			$this->state->set( 'completed_at', time() );
			$this->state->set( 'current_step', '' );
			do_action( 'wpcf_growfund_batch_job_completed', $this->state, $this );
		}

		protected function out_of_time( $started, $budget = self::TIME_BUDGET ) {
			return ( microtime( true ) - $started ) >= $budget;
		}

		protected function prepare_environment() {
			if ( function_exists( 'wc_set_time_limit' ) ) {
				wc_set_time_limit( self::TIME_BUDGET * 3 );
			} elseif ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( self::TIME_BUDGET * 3 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			wp_raise_memory_limit( 'admin' );
			// The object cache stays on: with additions suspended every
			// get_post(), get_post_meta(), get_userdata() and WooCommerce order
			// read went back to the database, several hundred queries per
			// order. Memory stays bounded because the runtime cache is flushed
			// after every batch (Db::flush_runtime_cache()).
			Mail_Guard::enable();
		}
	}
}
