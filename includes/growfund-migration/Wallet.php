<?php
/**
 * Writes Growfund Pro wallet records.
 *
 * Follows the ledger conventions of Growfund Pro (WalletTransactionSyncService,
 * WalletTransactionService, WithdrawalService and WalletService) without
 * calling them:
 *
 *  - earning:              action debit,  reference pledge|donation, per contribution
 *  - platform_fee:         action credit, no reference, one per campaign
 *  - withdrawal_request:   action credit, reference withdrawal_request (pending → completed)
 *  - withdrawal_approval:  action credit, reference withdrawal_request, completed
 *  - balance = completed earnings − approvals − platform fees
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use Growfund\Constants\Tables;
use WPCF\Growfund_Migration\DTO\Wallet_DTO;
use WPCF\Growfund_Migration\DTO\Wallet_Transaction_DTO;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Wallet' ) ) {

	class Wallet {

		/**
		 * The user's wallet ID, created if missing.
		 *
		 * @param int $user_id Fundraiser user ID.
		 * @return int
		 */
		public static function ensure( $user_id ) {
			$wallet = Growfund::query()->table( Tables::WALLETS )
				->select( array( 'ID' ) )
				->where( 'user_id', (int) $user_id )
				->order_by( 'ID', 'ASC' )
				->first();

			$id = $wallet ? (int) $wallet->ID : 0;
			if ( ! $id ) {
				$id = Db::insert(
					Tables::WALLETS,
					Wallet_DTO::from_array(
						array(
							'user_id'          => (int) $user_id,
							'balance'          => 0,
							'requested_amount' => 0,
							'withdraw_amount'  => 0,
							'platform_fee'     => 0,
							'updated_at'       => Growfund::now(),
						)
					)
				);
			}

			Id_Map::add( 'wallet_user', $user_id, 'wallet', $id );
			return $id;
		}

		/**
		 * @param Wallet_Transaction_DTO $transaction The transaction; status and created_at default to completed / now.
		 * @return int Transaction ID.
		 */
		public static function add_transaction( Wallet_Transaction_DTO $transaction ) {
			if ( empty( $transaction->status ) ) {
				$transaction->status = 'completed';
			}
			if ( empty( $transaction->created_at ) ) {
				$transaction->created_at = Growfund::now();
			}
			return Db::insert( Tables::WALLET_TRANSACTIONS, $transaction );
		}

		/**
		 * Add $amount to the campaign's single platform_fee transaction.
		 */
		public static function add_platform_fee( $wallet_id, $campaign_id, $amount, $created_at ) {
			$existing = Growfund::query()->table( Tables::WALLET_TRANSACTIONS )
				->select( array( 'ID', 'amount' ) )
				->where( 'campaign_id', (int) $campaign_id )
				->where( 'type', 'platform_fee' )
				->first();

			if ( $existing ) {
				$fee         = new Wallet_Transaction_DTO();
				$fee->amount = (int) $existing->amount + (int) $amount;
				Db::update( Tables::WALLET_TRANSACTIONS, $fee->pick( array( 'amount' ) ), array( 'ID' => (int) $existing->ID ) );
				return (int) $existing->ID;
			}

			return self::add_transaction(
				Wallet_Transaction_DTO::from_array(
					array(
						'wallet_id'   => $wallet_id,
						'campaign_id' => $campaign_id,
						'amount'      => (int) $amount,
						'action'      => 'credit',
						'type'        => 'platform_fee',
						'status'      => 'completed',
						'created_at'  => $created_at,
					)
				)
			);
		}

		/**
		 * Recompute the wallet's totals (WalletService::re_calculate_wallet()).
		 */
		public static function recalculate( $wallet_id ) {
			$totals = Growfund::query()->table( Tables::WALLET_TRANSACTIONS )
				->select(
					array(
						"COALESCE(SUM(CASE WHEN type = 'earning' AND status = 'completed' THEN amount ELSE 0 END), 0) AS earned",
						"COALESCE(SUM(CASE WHEN type = 'withdrawal_approval' THEN amount ELSE 0 END), 0) AS withdrawn",
						"COALESCE(SUM(CASE WHEN type = 'platform_fee' THEN amount ELSE 0 END), 0) AS fees",
						"COALESCE(SUM(CASE WHEN type = 'withdrawal_request' AND status = 'pending' THEN amount ELSE 0 END), 0) AS pending",
					)
				)
				->where( 'wallet_id', (int) $wallet_id )
				->first();

			$wallet                   = new Wallet_DTO();
			$wallet->balance          = (int) $totals->earned - (int) $totals->withdrawn - (int) $totals->fees;
			$wallet->requested_amount = (int) $totals->pending;
			$wallet->withdraw_amount  = (int) $totals->withdrawn;
			$wallet->platform_fee     = (int) $totals->fees;
			$wallet->updated_at       = Growfund::now();

			Db::update(
				Tables::WALLETS,
				$wallet->pick( array( 'balance', 'requested_amount', 'withdraw_amount', 'platform_fee', 'updated_at' ) ),
				array( 'ID' => (int) $wallet_id )
			);
		}
	}
}
