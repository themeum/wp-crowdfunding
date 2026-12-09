<?php
/**
 * Carries status changes made in WP Crowdfunding after a record was migrated
 * over to its Growfund copy: an order that was paid, refunded or cancelled
 * later, a withdrawal request that was marked paid later.
 *
 * Used by the sync run and, as a last check, by the removal right before the
 * originals are deleted. SQL only: no order hooks, no emails.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Sync;

use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Core\Schema;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Writers\Wallet_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Sync\Status_Sync' ) ) {

	class Status_Sync {

		/**
		 * Bring the Growfund copies of these original orders to their status.
		 *
		 * @param Context $ctx        Context.
		 * @param int[]   $source_ids Original order IDs.
		 * @return int Copies updated.
		 */
		public static function orders( Context $ctx, array $source_ids ) {
			if ( ! $source_ids || ! Schema::exists( Schema::MAP ) ) {
				return 0;
			}
			$map = Id_Map::rows( Id_Map::CONTRIBUTION, $source_ids );
			if ( ! $map ) {
				return 0;
			}
			$storage = $ctx->orders();
			$copies  = array();
			foreach ( $map as $source_id => $subs ) {
				if ( isset( $subs[0] ) && (int) $subs[0]->target_sub ) {
					$copies[ $source_id ] = $subs[0];
				}
			}
			$source_status = $storage->statuses( array_keys( $copies ) );
			$copy_status   = $storage->statuses(
				array_map(
					function ( $row ) {
						return (int) $row->target_sub;
					},
					array_values( $copies )
				)
			);

			$order_updates  = array();
			$status_updates = array();
			$payment        = array();
			foreach ( $copies as $source_id => $row ) {
				$copy_id = (int) $row->target_sub;
				if ( ! isset( $source_status[ $source_id ], $copy_status[ $copy_id ] ) ) {
					continue;
				}
				$status = $source_status[ $source_id ];
				if ( $status === $copy_status[ $copy_id ] || ! in_array( $status, Growfund::WC_ORDER_STATUSES, true ) ) {
					continue;
				}
				$order_updates[ $copy_id ]                     = $status;
				$status_updates[ (int) $row->target_id ]       = $ctx->is_donation_mode() ? Growfund::donation_status( $status ) : Growfund::pledge_status( $status );
				$payment[ (int) $row->target_id ]              = Growfund::payment_status( $status );
			}
			if ( ! $order_updates ) {
				return 0;
			}

			$storage->update_status( $ctx, $order_updates );
			$table = $ctx->is_donation_mode() ? Growfund::TABLE_DONATIONS : Growfund::TABLE_PLEDGES;
			Db::update_by_key( $table, 'ID', 'status', $status_updates );
			Db::update_by_key( $table, 'ID', 'payment_status', $payment );
			Db::execute(
				'UPDATE ' . Db::table( $table ) . ' SET updated_at = :now WHERE ID IN (' . Db::id_list( array_keys( $status_updates ) ) . ')',
				array( 'now' => $ctx->now() )
			);
			return count( $order_updates );
		}

		/**
		 * Approve the Growfund requests of withdrawals that were marked paid
		 * after they were migrated, the way Growfund Pro approves one: the
		 * request's wallet transaction completes and an approval transaction is
		 * added. Wallet totals of the affected wallets are recalculated.
		 *
		 * @param Context $ctx        Context.
		 * @param int[]   $source_ids Withdrawal post IDs.
		 * @return int Requests approved.
		 */
		public static function withdrawals( Context $ctx, array $source_ids ) {
			if ( ! $source_ids || ! Schema::exists( Schema::MAP ) || ! Growfund::wallet_tables_exist() ) {
				return 0;
			}
			$targets = Id_Map::targets( Id_Map::WITHDRAWAL, $source_ids );
			if ( ! $targets ) {
				return 0;
			}
			$meta = Source::post_meta( array_keys( $targets ), array( 'withdraw_request_status' ) );
			$paid = array();
			foreach ( $targets as $source_id => $request_id ) {
				if ( isset( $meta[ $source_id ]['withdraw_request_status'] ) && 'paid' === $meta[ $source_id ]['withdraw_request_status'] ) {
					$paid[ $source_id ] = $request_id;
				}
			}
			if ( ! $paid ) {
				return 0;
			}

			$requests = Db::table( Growfund::TABLE_WITHDRAWAL_REQUESTS );
			$pending  = Db::select(
				"SELECT ID, user_id, amount FROM {$requests} WHERE status = :status AND ID IN (" . Db::id_list( array_values( $paid ) ) . ')',
				array( 'status' => 'pending' )
			);
			if ( ! $pending ) {
				return 0;
			}
			$ids = array();
			foreach ( $pending as $row ) {
				$ids[] = (int) $row->ID;
			}
			$transactions = Db::table( Growfund::TABLE_WALLET_TRANSACTIONS );
			$wallets      = array();
			foreach ( Db::select(
				"SELECT ID, wallet_id, reference_id, amount FROM {$transactions} WHERE type = :type AND reference_type = :ref AND reference_id IN (" . Db::id_list( $ids ) . ')',
				array(
					'type' => 'withdrawal_request',
					'ref'  => Growfund::WALLET_REFERENCE_WITHDRAWAL,
				)
			) as $row ) {
				$wallets[ (int) $row->reference_id ] = $row;
			}

			$now = $ctx->now();
			Db::execute(
				"UPDATE {$requests} SET status = :status, updated_at = :now WHERE ID IN (" . Db::id_list( $ids ) . ')',
				array(
					'status' => 'approved',
					'now'    => $now,
				)
			);
			$approvals = array();
			$complete  = array();
			foreach ( $pending as $row ) {
				$request_id = (int) $row->ID;
				if ( ! isset( $wallets[ $request_id ] ) ) {
					continue;
				}
				$complete[]  = (int) $wallets[ $request_id ]->ID;
				$approvals[] = array( (int) $wallets[ $request_id ]->wallet_id, null, $request_id, Growfund::WALLET_REFERENCE_WITHDRAWAL, (int) $row->amount, 'credit', 'withdrawal_approval', 'completed', $now );
			}
			if ( $complete ) {
				Db::execute(
					"UPDATE {$transactions} SET status = :status WHERE ID IN (" . Db::id_list( $complete ) . ')',
					array( 'status' => 'completed' )
				);
			}
			Wallet_Writer::add_transactions( $approvals );
			Wallet_Writer::recalculate(
				$ctx,
				array_values(
					array_unique(
						array_map(
							function ( $row ) {
								return (int) $row[0];
							},
							$approvals
						)
					)
				)
			);
			return count( $ids );
		}
	}
}
