<?php
/**
 * Going back: removes what the migration created in Growfund and puts WP Crowdfunding back to work.
 *
 * Only possible while the original data still exists (before "Delete old data"). The migration
 * copies and never changes the originals, so undoing it means deleting the copies. They are found
 * through the source markers the migration left on them (campaigns and comments: _wpcf_source_id,
 * orders: _wpcf_source_order_id, withdrawal requests: wpcf_source_id in payout_info), so anything
 * that was in Growfund before, or was made in Growfund itself, is never touched.
 *
 * Kept on purpose: user accounts, their added Growfund roles, media, shop categories, Growfund's
 * own settings and its WooCommerce product. None of them gets in the way of WP Crowdfunding.
 *
 * Runs in batches, driven by the browser like the migration. Each batch re-reads what is left, so a
 * stopped run simply continues.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Job_Store;
use WPCF\Growfund_Migration\Core\Schema;
use WPCF\Growfund_Migration\Core\Map_Rebuilder;
use WPCF\Growfund_Migration\Orders\Order_Items;
use WPCF\Growfund_Migration\Orders\Order_Storage_Strategy_Resolver;
use WPCF\Growfund_Migration\Steps\Contribution_Step;
use WPCF\Growfund_Migration\Writers\Term_Writer;
use WPCF\Growfund_Migration\Writers\Wallet_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Rollback' ) ) {

	class Rollback {

		const STATE_OPTION = 'wpcf_growfund_rollback';
		const DONE_OPTION  = 'wpcf_growfund_rolled_back_at';
		const LOCK         = 'wpcf_growfund_rollback_lock';

		/** Set when the undone migration had switched WP Crowdfunding Pro off. */
		const PRO_FLAG = 'wpcf_growfund_rollback_pro';

		/**
		 * Post type the migrated campaigns wear while they are being removed. Growfund does not
		 * know it, so nobody can pledge or donate to a campaign that is about to be deleted.
		 */
		const HELD_TYPE = 'wpcf_gf_undo';

		/** Seconds one request keeps working before it answers. */
		const BUDGET = 8;

		const PHASES = array( 'orders', 'withdrawals', 'campaigns', 'finish' );

		/* ---------- What can be undone ---------- */

		/**
		 * Why the migration cannot be undone right now.
		 *
		 * @return string Empty when it can.
		 */
		public static function blocker() {
			if ( ! Growfund::is_loaded() ) {
				return __( 'Growfund has to be active to go back.', 'wp-crowdfunding' );
			}
			if ( Removal::is_completed() || self::removal_started() ) {
				return __( 'The old data has been deleted (or its deletion has started), so there is nothing to go back to. Restore a backup of your site instead.', 'wp-crowdfunding' );
			}
			$job = new Job_Store( Migration::JOB );
			// A run that lost its browser stays "running"; only one that sent a request lately really is.
			if ( $job->load() && $job->is( Job_Store::STATUS_RUNNING ) && get_transient( \WPCF\MigrateIntoGrowfund::RUNNING ) ) {
				return __( 'A migration is running. Pause it, or close its tab and try again in two minutes.', 'wp-crowdfunding' );
			}
			$new = self::new_contributions();
			if ( null === $new ) {
				return __( 'Growfund could not be checked for new contributions, so going back is not offered. Reload this page to try again.', 'wp-crowdfunding' );
			}
			if ( $new > 0 ) {
				/* translators: %s: number of contributions */
				return sprintf( _n( 'Growfund has received %s contribution of its own since the migration. Going back would delete it, so it is not offered.', 'Growfund has received %s contributions of its own since the migration. Going back would delete them, so it is not offered.', $new, 'wp-crowdfunding' ), number_format_i18n( $new ) );
			}
			return '';
		}

		/** A deletion of the old data was started, even if it did not finish. */
		protected static function removal_started() {
			try {
				return ( new Job_Store( Removal::JOB ) )->load();
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		protected static function contribution_table() {
			return 'donation' === Migration::locked_mode() ? Growfund::TABLE_DONATIONS : Growfund::TABLE_PLEDGES;
		}

		/** Where the orders' meta lives: [table, order column]. */
		protected static function order_meta( $storage ) {
			return 0 === strpos( $storage->key(), 'hpos' ) ? array( 'wc_orders_meta', 'order_id' ) : array( 'postmeta', 'post_id' );
		}

		protected static function campaign_filter() {
			return 'SELECT pm.post_id FROM ' . Db::table( 'postmeta' ) . ' pm INNER JOIN ' . Db::table( 'posts' ) . ' p ON p.ID = pm.post_id AND p.post_type IN (:ctype, :held) WHERE pm.meta_key = :ckey';
		}

		protected static function campaign_bindings() {
			return array(
				'ctype' => Growfund::POST_CAMPAIGN,
				'held'  => self::HELD_TYPE,
				'ckey'  => Map_Rebuilder::SOURCE_KEY,
			);
		}

		/** Moves the migrated campaigns out of Growfund's reach, or back. */
		protected static function set_campaign_type( $from, $to ) {
			$ids = array_unique( Db::int_col( self::campaign_filter(), self::campaign_bindings() ) );
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				Db::execute(
					'UPDATE ' . Db::table( 'posts' ) . ' SET post_type = :to WHERE post_type = :from AND ID IN (' . Db::id_list( $chunk ) . ')',
					array(
						'to'   => $to,
						'from' => $from,
					)
				);
				foreach ( $chunk as $id ) {
					wp_cache_delete( $id, 'posts' );
				}
			}
		}

		public static function is_running() {
			$state = self::state();
			return $state && 'running' === $state['status'];
		}

		/**
		 * Contributions to the migrated campaigns that did not come from the migration
		 * (made through Growfund's own checkout).
		 *
		 * @return int|null Null when it could not be checked.
		 */
		public static function new_contributions() {
			try {
				$storage = ( new Order_Storage_Strategy_Resolver() )->resolve();
				list( $meta, $col ) = self::order_meta( $storage );
				$table = Db::table( self::contribution_table() );
				return (int) Db::scalar(
					"SELECT COUNT(*) FROM {$table} c WHERE c.campaign_id IN (" . self::campaign_filter() . ")
					AND c.ID NOT IN (
						SELECT CAST(cid.meta_value AS UNSIGNED) FROM " . Db::table( $meta ) . " cid
						INNER JOIN " . Db::table( $meta ) . " src ON src.{$col} = cid.{$col} AND src.meta_key = :skey
						WHERE cid.meta_key = :idkey
					)",
					array_merge(
						self::campaign_bindings(),
						array(
							'skey'  => Contribution_Step::SOURCE_ORDER_META,
							'idkey' => Growfund::key( 'contribution_id' ),
						)
					)
				);
			} catch ( \Throwable $e ) {
				return null;
			}
		}

		/** What would be removed, by kind. */
		public static function counts() {
			if ( ! Growfund::is_loaded() ) {
				return array();
			}
			try {
				$storage     = ( new Order_Storage_Strategy_Resolver() )->resolve();
				$withdrawals = Growfund::wallet_tables_exist() ? (int) Db::scalar(
					'SELECT COUNT(*) FROM ' . Db::table( Growfund::TABLE_WITHDRAWAL_REQUESTS ) . ' WHERE payout_info LIKE :like',
					array( 'like' => '%' . Db::wpdb()->esc_like( 'wpcf_source_id' ) . '%' )
				) : 0;
				return array(
					'orders'      => (int) $storage->count_with_meta( Contribution_Step::SOURCE_ORDER_META ),
					'withdrawals' => $withdrawals,
					'campaigns'   => (int) Db::scalar(
						'SELECT COUNT(*) FROM (' . self::campaign_filter() . ') x',
						self::campaign_bindings()
					),
				);
			} catch ( \Throwable $e ) {
				return array();
			}
		}

		/* ---------- Actions ---------- */

		/**
		 * @return true|\WP_Error
		 */
		public function start() {
			$state = self::state();
			if ( $state && 'running' === $state['status'] ) {
				return true; // Already going: the browser just continues it.
			}
			if ( ! Migration::has_run() ) {
				return new \WP_Error( 'nothing', __( 'There is no migration to go back from.', 'wp-crowdfunding' ) );
			}
			$blocker = self::blocker();
			if ( '' !== $blocker ) {
				return new \WP_Error( 'blocked', $blocker );
			}
			$counts = self::counts();

			$job = new Job_Store( Migration::JOB );
			if ( $job->load() ) {
				$job->set_status( Job_Store::STATUS_PAUSED, array( Job_Store::STATUS_RUNNING ) );
			}

			// Close the campaigns to new money first, then look once more for any that just arrived.
			try {
				self::set_campaign_type( Growfund::POST_CAMPAIGN, self::HELD_TYPE );
				$blocker = self::blocker();
			} catch ( \Throwable $e ) {
				$blocker = Core\Runner::message( $e );
			}
			if ( '' !== $blocker ) {
				self::set_campaign_type( self::HELD_TYPE, Growfund::POST_CAMPAIGN );
				return new \WP_Error( 'blocked', $blocker );
			}

			delete_option( self::PRO_FLAG );
			update_option(
				self::STATE_OPTION,
				array(
					'status'  => 'running',
					'phase'   => 'orders',
					'totals'  => $counts,
					'done'    => array(
						'orders'      => 0,
						'withdrawals' => 0,
						'campaigns'   => 0,
					),
					'started' => time(),
					'last'    => array(),
				),
				false
			);
			return true;
		}

		/**
		 * One bounded slice of work.
		 *
		 * @return array|\WP_Error
		 */
		public function run_batch() {
			$state = self::state();
			if ( ! $state || 'running' !== $state['status'] ) {
				return array( 'done' => true );
			}
			if ( get_transient( self::LOCK ) ) {
				return array(
					'busy' => true,
					'done' => false,
				);
			}
			set_transient( self::LOCK, 1, 60 );

			try {
				Growfund::require_loaded();
				$storage = ( new Order_Storage_Strategy_Resolver() )->resolve();
				$until   = microtime( true ) + self::BUDGET;

				while ( 'finish' !== $state['phase'] && microtime( true ) < $until ) {
					$method = 'phase_' . $state['phase'];
					$did    = $this->$method( $state, $storage );
					if ( 0 === $did ) {
						$state['phase'] = self::PHASES[ array_search( $state['phase'], self::PHASES, true ) + 1 ];
						$state['last']  = array();
					}
					update_option( self::STATE_OPTION, $state, false );
				}

				if ( 'finish' === $state['phase'] ) {
					$this->finish( $storage );
					$state['status'] = 'done';
					delete_option( self::STATE_OPTION );
				}
			} catch ( \Throwable $e ) {
				delete_transient( self::LOCK );
				return new \WP_Error( 'rollback', Core\Runner::message( $e ) );
			}

			delete_transient( self::LOCK );
			return array( 'done' => 'done' === $state['status'] );
		}

		/* ---------- Phases (each returns how many it removed; 0 = this phase is finished) ---------- */

		protected function phase_orders( array &$state, $storage ) {
			$copies = $storage->orders_with_meta( Contribution_Step::SOURCE_ORDER_META, 0, 100 );
			if ( ! $copies ) {
				return 0;
			}
			$ids = array_keys( $copies );
			$this->no_progress_guard( $state, 'orders', $ids );

			$contributions = array();
			foreach ( $storage->meta_values( $ids, Growfund::key( 'contribution_id' ) ) as $cid ) {
				if ( (int) $cid > 0 ) {
					$contributions[] = (int) $cid;
				}
			}
			if ( $contributions ) {
				if ( Growfund::wallet_tables_exist() ) {
					Db::delete_in(
						Growfund::TABLE_WALLET_TRANSACTIONS,
						'reference_id',
						$contributions,
						'reference_type IN (:pledge, :donation)',
						array(
							'pledge'   => Growfund::WALLET_REFERENCE_PLEDGE,
							'donation' => Growfund::WALLET_REFERENCE_DONATION,
						)
					);
				}
				// What Growfund logged about these contributions.
				Db::delete_in( \Growfund\Constants\Tables::ACTIVITIES, 'donation' === Migration::locked_mode() ? 'donation_id' : 'pledge_id', $contributions );
				Db::delete_in( self::contribution_table(), 'ID', $contributions );
			}

			$all = array_merge( $ids, $storage->refund_ids( $ids ) );
			Order_Items::delete_for_orders( $all );
			$storage->delete( $all );

			$state['done']['orders'] += count( $ids );
			return count( $ids );
		}

		protected function phase_withdrawals( array &$state, $storage ) {
			unset( $storage );
			if ( ! Growfund::wallet_tables_exist() ) {
				return 0;
			}
			$ids = Db::int_col(
				'SELECT ID FROM ' . Db::table( Growfund::TABLE_WITHDRAWAL_REQUESTS ) . ' WHERE payout_info LIKE :like ORDER BY ID ASC LIMIT 200',
				array( 'like' => '%' . Db::wpdb()->esc_like( 'wpcf_source_id' ) . '%' )
			);
			if ( ! $ids ) {
				return 0;
			}
			$this->no_progress_guard( $state, 'withdrawals', $ids );
			Db::delete_in( Growfund::TABLE_WALLET_TRANSACTIONS, 'reference_id', $ids, 'reference_type = :type', array( 'type' => Growfund::WALLET_REFERENCE_WITHDRAWAL ) );
			Db::delete_in( Growfund::TABLE_WITHDRAWAL_ITEMS, 'withdrawal_request_id', $ids );
			Db::delete_in( Growfund::TABLE_WITHDRAWAL_REQUESTS, 'ID', $ids );

			$state['done']['withdrawals'] += count( $ids );
			return count( $ids );
		}

		protected function phase_campaigns( array &$state, $storage ) {
			unset( $storage );
			$ids = Db::int_col(
				self::campaign_filter() . ' GROUP BY pm.post_id ORDER BY pm.post_id ASC LIMIT 20',
				self::campaign_bindings()
			);
			if ( ! $ids ) {
				return 0;
			}
			$this->no_progress_guard( $state, 'campaigns', $ids );

			// Rewards, reward items, campaign updates and revisions hang off the campaign.
			list( $in, $bindings ) = Db::in_list( array( Growfund::POST_REWARD, Growfund::POST_REWARD_ITEM, Growfund::POST_CAMPAIGN_POST, 'revision' ), 't' );
			$children              = Db::int_col( 'SELECT ID FROM ' . Db::table( 'posts' ) . ' WHERE post_parent IN (' . Db::id_list( $ids ) . ") AND post_type IN ({$in})", $bindings );
			$all                   = array_values( array_unique( array_merge( $ids, $children ) ) );

			// Their comments.
			$comments = Db::int_col( 'SELECT comment_ID FROM ' . Db::table( 'comments' ) . ' WHERE comment_post_ID IN (' . Db::id_list( $ids ) . ')' );
			if ( $comments ) {
				Db::delete_in( 'commentmeta', 'comment_id', $comments );
				Db::delete_in( 'comments', 'comment_ID', $comments );
			}

			// Growfund's own tables.
			Db::delete_in( Growfund::TABLE_BOOKMARKS, 'campaign_id', $ids );
			Db::delete_in( \Growfund\Constants\Tables::ACTIVITIES, 'campaign_id', $ids );
			Db::delete_in( \Growfund\Constants\Tables::CAMPAIGN_COLLABORATORS, 'campaign_id', $ids );
			Db::delete_in( \Growfund\Constants\Tables::CAMPAIGN_SNAPSHOTS, 'campaign_id', $ids );
			if ( Growfund::wallet_tables_exist() ) {
				Db::delete_in( Growfund::TABLE_WALLET_TRANSACTIONS, 'campaign_id', $ids );
				Db::delete_in( Growfund::TABLE_WITHDRAWAL_ITEMS, 'campaign_id', $ids );
			}

			Db::delete_in( 'postmeta', 'post_id', $all );
			Db::delete_in( 'term_relationships', 'object_id', $all );
			Db::delete_in( 'posts', 'ID', $all );

			$state['done']['campaigns'] += count( $ids );
			return count( $ids );
		}

		/** Stops a run that would go round forever: the same records came back after being deleted. */
		protected function no_progress_guard( array &$state, $phase, array $ids ) {
			$first = (int) reset( $ids );
			if ( isset( $state['last'][ $phase ] ) && $state['last'][ $phase ] === $first ) {
				throw new \RuntimeException( __( 'Some records could not be removed. Nothing else was changed; try again or contact support.', 'wp-crowdfunding' ) );
			}
			$state['last'][ $phase ] = $first;
		}

		/** The last step: totals, counters, and the migration's own records. */
		protected function finish( $storage ) {
			unset( $storage );

			if ( Growfund::wallet_tables_exist() ) {
				$wallets = Db::int_col( 'SELECT ID FROM ' . Db::table( Growfund::TABLE_WALLETS ) );
				$ctx     = new Context( new Job_Store( Migration::JOB ) );
				foreach ( array_chunk( $wallets, 500 ) as $chunk ) {
					Wallet_Writer::recalculate( $ctx, $chunk );
				}
			}
			Term_Writer::recount( array( Growfund::TAX_CATEGORY, Growfund::TAX_TAG ), Growfund::POST_CAMPAIGN );

			// The migration's own record keeping: from here on it is as if it never ran.
			// (Dropping the tables also ends a paused run; a deletion of the old data never got this far.)
			foreach ( array( Schema::MAP, Schema::JOBS, Schema::FAILURES ) as $table ) {
				Schema::drop( $table );
			}

			delete_option( Migration::COMPLETED_OPTION );
			delete_option( Migration::SUMMARY_OPTION );
			delete_option( Migration::SETTINGS_OPTION );
			delete_option( Removal::COMPLETED_OPTION );
			if ( get_option( Dormant::PRO_OPTION ) ) {
				update_option( self::PRO_FLAG, 1, false );
			}
			delete_option( Dormant::PRO_OPTION );
			\Growfund\Supports\Option::update( Growfund::OPTION_IS_MIGRATED, false );

			update_option( self::DONE_OPTION, time(), false );
			delete_option( 'rewrite_rules' ); // Campaign links come back with WP Crowdfunding.
			wp_cache_flush();
		}

		/* ---------- Status ---------- */

		protected static function state() {
			$state = get_option( self::STATE_OPTION );
			return is_array( $state ) && isset( $state['status'] ) ? $state : null;
		}

		/**
		 * What the screen needs.
		 *
		 * @return array
		 */
		public function status() {
			$state   = self::state();
			$running = $state && 'running' === $state['status'];
			$done_at = (int) get_option( self::DONE_OPTION );
			$done    = $done_at > 0 && ! Migration::has_run();

			$steps = array();
			if ( $running ) {
				$labels = array(
					'orders'      => __( 'Contributions and their orders', 'wp-crowdfunding' ),
					'withdrawals' => __( 'Withdrawal requests', 'wp-crowdfunding' ),
					'campaigns'   => __( 'Campaigns, rewards and comments', 'wp-crowdfunding' ),
				);
				foreach ( $labels as $key => $label ) {
					$total   = isset( $state['totals'][ $key ] ) ? (int) $state['totals'][ $key ] : 0;
					$steps[] = array(
						'key'       => $key,
						'label'     => $label,
						'total'     => $total,
						'processed' => min( $total, (int) $state['done'][ $key ] ),
						'migrated'  => (int) $state['done'][ $key ],
						'skipped'   => 0,
						'failed'    => 0,
						'done'      => (int) $state['done'][ $key ] >= $total,
					);
				}
			}

			$blocker = $running || $done || ! Migration::has_run() ? '' : self::blocker();
			$counts  = $running || $done || ! Migration::has_run() ? array() : self::counts();

			return array(
				'status'    => $running ? 'running' : ( $done ? 'done' : 'idle' ),
				'available' => ! $running && ! $done && Migration::has_run() && '' === $blocker,
				'blocker'   => $blocker,
				'counts'    => $counts,
				'steps'     => $steps,
				'done'      => $done,
				'home'      => admin_url( 'admin.php?page=wpcf-home' ),
				'pro'       => (bool) get_option( self::PRO_FLAG ),
			);
		}
	}
}
