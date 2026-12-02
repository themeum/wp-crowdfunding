<?php
/**
 * Removal of the original WP Crowdfunding data, after a completed migration.
 *
 * A separate, explicit action. It only deletes originals whose Growfund
 * counterpart exists (found through the source references on the Growfund
 * records), and never deletes Growfund data, media or users. Same runner,
 * leases and batching as the migration; its temporary tables are removed
 * when it completes.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Core\Job_Store;
use WPCF\Growfund_Migration\Core\Map_Rebuilder;
use WPCF\Growfund_Migration\Core\Runner;
use WPCF\Growfund_Migration\Core\Schema;
use WPCF\Growfund_Migration\Orders\Order_Storage_Strategy_Resolver;
use WPCF\Growfund_Migration\Removal\Remove_Orders_Step;
use WPCF\Growfund_Migration\Removal\Remove_Products_Step;
use WPCF\Growfund_Migration\Removal\Remove_Settings_Step;
use WPCF\Growfund_Migration\Removal\Remove_User_Meta_Step;
use WPCF\Growfund_Migration\Removal\Remove_Wallet_Posts_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal' ) ) {

	class Removal {

		const JOB              = 'removal';
		const COMPLETED_OPTION = 'wpcf_growfund_removal_completed_at';
		const CONFIRM_WORD     = 'DELETE';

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

		protected function runner() {
			if ( null === $this->runner ) {
				Growfund::require_loaded();
				$this->runner = new Runner(
					$this->job,
					array(
						new Remove_Orders_Step( $this->ctx ),
						new Remove_Wallet_Posts_Step( $this->ctx ),
						new Remove_Products_Step( $this->ctx ),
						new Remove_User_Meta_Step( $this->ctx ),
						new Remove_Settings_Step( $this->ctx ),
					)
				);
			}
			return $this->runner;
		}

		/**
		 * WP Crowdfunding data the removal would delete, by kind.
		 *
		 * @return array<string, int>
		 */
		public function remaining() {
			if ( ! Growfund::is_loaded() ) {
				return array();
			}
			return array(
				'products'  => self::removable_products(),
				'orders'    => Source::count_orders(),
				'wallet'    => Remove_Wallet_Posts_Step::count_removable(),
				'user_meta' => Remove_User_Meta_Step::count_removable(),
			);
		}

		/**
		 * Crowdfunding products that have a Growfund campaign (the others are
		 * kept by the removal).
		 */
		protected static function removable_products() {
			if ( ! Schema::exists( Schema::MAP ) ) {
				// The map is rebuilt when the removal starts; until then count them all.
				return Source::count_campaigns();
			}
			return (int) Db::scalar(
				'SELECT COUNT(*) FROM ' . Id_Map::table() . ' m INNER JOIN ' . Db::table( 'posts' ) . ' p ON p.ID = m.source_id AND p.post_type = :type WHERE m.entity = :entity',
				array(
					'type'   => 'product',
					'entity' => Id_Map::CAMPAIGN,
				)
			);
		}

		public function has_data() {
			return array_sum( $this->remaining() ) > 0;
		}

		/**
		 * The migration is done and the removal ran to the end. Products
		 * without a Growfund campaign and orders that also hold other products
		 * are kept by design, so they do not keep the removal from completing.
		 * WP Crowdfunding data added after the removal is ignored: only
		 * deactivating WP Crowdfunding is left at that point.
		 */
		public static function is_completed() {
			return Migration::is_completed()
				&& (bool) get_option( self::COMPLETED_OPTION );
		}

		/**
		 * @param string $confirm Text the user typed.
		 * @return true|\WP_Error
		 */
		public function start( $confirm ) {
			if ( ! Migration::is_completed() ) {
				return new \WP_Error( 'not_migrated', __( 'Finish the migration before removing the original data.', 'wp-crowdfunding' ) );
			}
			if ( self::CONFIRM_WORD !== $confirm ) {
				/* translators: %s: confirmation word */
				return new \WP_Error( 'confirm', sprintf( __( 'Type %s to confirm.', 'wp-crowdfunding' ), self::CONFIRM_WORD ) );
			}
			if ( ! Growfund::is_active() ) {
				return new \WP_Error( 'growfund', __( 'Growfund must be active.', 'wp-crowdfunding' ) );
			}
			if ( $this->job->load() && $this->job->is( Job_Store::STATUS_RUNNING ) ) {
				return new \WP_Error( 'running', __( 'Removal is already running.', 'wp-crowdfunding' ) );
			}
			if ( Migration::job_exists() ) {
				return new \WP_Error( 'syncing', __( 'A sync is in progress. Finish it before removing the original data.', 'wp-crowdfunding' ) );
			}
			if ( Migration::pending_sync() > 0 ) {
				return new \WP_Error( 'pending_sync', __( 'New WP Crowdfunding data was added after the migration. Run "Sync new data" first.', 'wp-crowdfunding' ) );
			}
			if ( ! $this->has_data() ) {
				return new \WP_Error( 'no_data', __( 'There is no WP Crowdfunding data left to remove.', 'wp-crowdfunding' ) );
			}

			try {
				$storage = ( new Order_Storage_Strategy_Resolver() )->resolve();
				Schema::install( true );
				Db::execute( 'DELETE FROM ' . Db::table( Schema::FAILURES ) . ' WHERE job = :job', array( 'job' => self::JOB ) );
				$this->job->set_context( 'order_storage', $storage->key() );
				Map_Rebuilder::ensure( $this->ctx );
				delete_option( self::COMPLETED_OPTION );
				$this->runner()->count_totals();
				$this->job->create(
					array(
						'status'  => Job_Store::STATUS_RUNNING,
						'steps'   => $this->job->get( 'steps' ),
						'context' => $this->job->get( 'context' ),
					)
				);
			} catch ( \Throwable $e ) {
				return new \WP_Error( 'start', Runner::message( $e ) );
			}
			return true;
		}

		public function run_batch() {
			if ( ! $this->job->load() ) {
				return array( 'done' => true );
			}
			$result = $this->runner()->run();
			$this->job->load();
			if ( $this->job->is( Job_Store::STATUS_COMPLETED ) ) {
				update_option( self::COMPLETED_OPTION, time(), false );
				Migration::cleanup( $this->job, true );
			}
			return $result;
		}

		public function status() {
			$exists  = Growfund::is_loaded() && $this->job->load();
			$status  = $exists ? $this->job->status() : Job_Store::STATUS_IDLE;
			$running = Job_Store::STATUS_RUNNING === $status;

			// Counting the original data is skipped while a removal is running
			// (this response follows every batch).
			$remaining = $running ? array() : $this->remaining();
			$has_data  = $running || array_sum( $remaining ) > 0;
			$completed = ! $exists && self::is_completed();
			$syncing   = Migration::job_exists();
			$pending   = $running || $syncing ? 0 : Migration::pending_sync();
			// Removal waits for a sync of anything added after the migration.
			$available = $has_data && Migration::is_completed() && ! $completed && ! $syncing && 0 === $pending;

			$steps = array();
			if ( $exists ) {
				foreach ( $this->runner()->steps() as $key => $step ) {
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
			}

			return array(
				'status'       => $status,
				'steps'        => $steps,
				'errors'       => $exists ? array_slice( (array) $this->job->get( 'errors' ), 0, 20 ) : array(),
				'failed_count' => $exists ? $this->job->failed_count() : 0,
				'completed'    => $completed,
				'syncing'      => $syncing,
				'pending_sync' => $pending,
				'available'    => $available,
				'remaining'    => $remaining,
			);
		}
	}
}
