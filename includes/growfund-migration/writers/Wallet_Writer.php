<?php
/**
 * Growfund wallet records, in bulk.
 *
 * Follows the ledger conventions of Growfund Pro (WalletTransactionSyncService,
 * WalletTransactionService, WithdrawalService, WalletService) without calling
 * them:
 *
 *  - earning:              action debit,  reference pledge|donation
 *  - platform_fee:         action credit, no reference, one per campaign
 *  - withdrawal_request:   action credit, reference withdrawal_request (pending → completed)
 *  - withdrawal_approval:  action credit, reference withdrawal_request, completed
 *  - balance = completed earnings − approvals − platform fees
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Writers;

use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Core\Migration_Exception;
use WPCF\Growfund_Migration\Growfund;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Writers\Wallet_Writer' ) ) {

	class Wallet_Writer {

		const TRANSACTION_COLUMNS = array( 'wallet_id', 'campaign_id', 'reference_id', 'reference_type', 'amount', 'action', 'type', 'status', 'created_at' );

		/**
		 * @throws Migration_Exception When Growfund's wallet tables are missing.
		 */
		public static function require_tables() {
			if ( ! Growfund::wallet_tables_exist() ) {
				throw Migration_Exception::systemic( __( 'Growfund wallet tables are missing. Deactivate and reactivate Growfund to create them.', 'wp-crowdfunding' ) );
			}
		}

		/**
		 * Each user's wallet ID, creating missing wallets; recorded in the ID
		 * map so the totals step recalculates exactly these wallets.
		 *
		 * @param Context $ctx      Context.
		 * @param int[]   $user_ids User IDs.
		 * @return array<int, int> User ID => wallet ID.
		 */
		public static function ensure( Context $ctx, array $user_ids ) {
			$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
			if ( ! $user_ids ) {
				return array();
			}
			$table = Db::table( Growfund::TABLE_WALLETS );
			$find  = function () use ( $table, $user_ids ) {
				$out = array();
				foreach ( Db::select( "SELECT ID, user_id FROM {$table} WHERE user_id IN (" . Db::id_list( $user_ids ) . ') ORDER BY ID ASC' ) as $row ) {
					if ( ! isset( $out[ (int) $row->user_id ] ) ) {
						$out[ (int) $row->user_id ] = (int) $row->ID;
					}
				}
				return $out;
			};
			$wallets = $find();

			$missing = array_diff( $user_ids, array_keys( $wallets ) );
			if ( $missing ) {
				$rows = array();
				foreach ( $missing as $user_id ) {
					$rows[] = array( $user_id, 0, 0, 0, 0, $ctx->now() );
				}
				Db::insert_rows( Growfund::TABLE_WALLETS, array( 'user_id', 'balance', 'requested_amount', 'withdraw_amount', 'platform_fee', 'updated_at' ), $rows );
				$wallets = $find();
			}

			$known = Id_Map::targets( Id_Map::WALLET, array_keys( $wallets ) );
			$map   = array();
			foreach ( $wallets as $user_id => $wallet_id ) {
				if ( ! isset( $known[ $user_id ] ) ) {
					$map[] = array( $user_id, 0, $wallet_id );
				}
			}
			Id_Map::add( Id_Map::WALLET, $map );
			return $wallets;
		}

		/**
		 * @param array $rows Lists of TRANSACTION_COLUMNS values.
		 */
		public static function add_transactions( array $rows ) {
			Db::insert_rows( Growfund::TABLE_WALLET_TRANSACTIONS, self::TRANSACTION_COLUMNS, $rows );
		}

		/**
		 * Add to each campaign's single platform_fee transaction.
		 *
		 * @param array<int, array{wallet_id: int, amount: int, created_at: string}> $fees Campaign ID => fee.
		 * @return void
		 */
		public static function add_platform_fees( array $fees ) {
			if ( ! $fees ) {
				return;
			}
			$table    = Db::table( Growfund::TABLE_WALLET_TRANSACTIONS );
			$existing = array();
			foreach ( Db::select(
				"SELECT ID, campaign_id, amount FROM {$table} WHERE type = :type AND campaign_id IN (" . Db::id_list( array_keys( $fees ) ) . ') ORDER BY ID ASC',
				array( 'type' => 'platform_fee' )
			) as $row ) {
				if ( ! isset( $existing[ (int) $row->campaign_id ] ) ) {
					$existing[ (int) $row->campaign_id ] = $row;
				}
			}
			$updates = array();
			$inserts = array();
			foreach ( $fees as $campaign_id => $fee ) {
				if ( isset( $existing[ $campaign_id ] ) ) {
					$updates[ (int) $existing[ $campaign_id ]->ID ] = (int) $existing[ $campaign_id ]->amount + (int) $fee['amount'];
				} else {
					$inserts[] = array( $fee['wallet_id'], $campaign_id, null, null, (int) $fee['amount'], 'credit', 'platform_fee', 'completed', $fee['created_at'] );
				}
			}
			Db::update_by_key( Growfund::TABLE_WALLET_TRANSACTIONS, 'ID', 'amount', $updates );
			self::add_transactions( $inserts );
		}

		/**
		 * Recompute wallet totals (WalletService::re_calculate_wallet()) for a
		 * set of wallets, in one statement.
		 *
		 * @param Context $ctx        Context.
		 * @param int[]   $wallet_ids Wallet IDs.
		 * @return void
		 */
		public static function recalculate( Context $ctx, array $wallet_ids ) {
			if ( ! $wallet_ids ) {
				return;
			}
			$list = Db::id_list( $wallet_ids );
			Db::execute(
				'UPDATE ' . Db::table( Growfund::TABLE_WALLETS ) . ' w
				LEFT JOIN (
					SELECT wallet_id,
						COALESCE(SUM(CASE WHEN type = :earning AND status = :completed THEN amount ELSE 0 END), 0) AS earned,
						COALESCE(SUM(CASE WHEN type = :approval THEN amount ELSE 0 END), 0) AS withdrawn,
						COALESCE(SUM(CASE WHEN type = :fee THEN amount ELSE 0 END), 0) AS fees,
						COALESCE(SUM(CASE WHEN type = :request AND status = :pending THEN amount ELSE 0 END), 0) AS requested
					FROM ' . Db::table( Growfund::TABLE_WALLET_TRANSACTIONS ) . " WHERE wallet_id IN ({$list}) GROUP BY wallet_id
				) t ON t.wallet_id = w.ID
				SET w.balance = CAST(COALESCE(t.earned, 0) AS SIGNED) - CAST(COALESCE(t.withdrawn, 0) AS SIGNED) - CAST(COALESCE(t.fees, 0) AS SIGNED),
					w.requested_amount = COALESCE(t.requested, 0),
					w.withdraw_amount = COALESCE(t.withdrawn, 0),
					w.platform_fee = COALESCE(t.fees, 0),
					w.updated_at = :now
				WHERE w.ID IN ({$list})",
				array(
					'earning'   => 'earning',
					'completed' => 'completed',
					'approval'  => 'withdrawal_approval',
					'fee'       => 'platform_fee',
					'request'   => 'withdrawal_request',
					'pending'   => 'pending',
					'now'       => $ctx->now(),
				)
			);
		}
	}
}
