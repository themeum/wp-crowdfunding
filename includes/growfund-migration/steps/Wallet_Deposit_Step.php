<?php
/**
 * WP Crowdfunding Pro wallet deposits → Growfund wallet earnings and platform fees.
 *
 * Only orders that actually credited a WP Crowdfunding wallet become earnings,
 * so campaigns that were paid out directly do not gain a wallet balance.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use Growfund\Supports\PostMeta;
use WPCF\Growfund_Migration\DTO\Campaign_Platform_Fee_DTO;
use WPCF\Growfund_Migration\DTO\Wallet_Transaction_DTO;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Users;
use WPCF\Growfund_Migration\Wallet;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Wallet_Deposit_Step' ) ) {

	class Wallet_Deposit_Step extends Abstract_Step {

		public function key() {
			return 'wallet_deposits';
		}

		public function label() {
			return __( 'Wallet earnings', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 50;
		}

		public function is_applicable() {
			return Source::count_wallet_posts( Source::DEPOSIT_POST_TYPE ) > 0;
		}

		public function count_total() {
			return Source::count_wallet_posts( Source::DEPOSIT_POST_TYPE );
		}

		public function fetch_ids( $cursor, $limit ) {
			return Source::wallet_post_ids( Source::DEPOSIT_POST_TYPE, $cursor, $limit );
		}

		public function map_keys() {
			return array( 'deposit', 'wallet_transaction' );
		}

		public function count_migrated() {
			return Id_Map::count( 'deposit', 'wallet_transaction' );
		}

		public function process( $deposit_id ) {
			if ( ! Growfund::wallet_tables_exist() ) {
				throw new \RuntimeException( esc_html__( 'Growfund wallet tables are missing. Deactivate and reactivate Growfund to create them.', 'wp-crowdfunding' ) );
			}
			if ( Id_Map::get( 'deposit', $deposit_id, 'wallet_transaction' ) ) {
				return self::RESULT_SKIPPED;
			}

			$deposit = get_post( $deposit_id );
			if ( ! $deposit ) {
				return self::RESULT_SKIPPED;
			}

			$product_id  = (int) get_post_meta( $deposit_id, 'wpcf_deposit_for_campaign_id', true );
			$order_id    = (int) get_post_meta( $deposit_id, 'wpcf_deposit_for_order_id', true );
			$campaign_id = Id_Map::get( 'campaign', $product_id, 'campaign' );
			$owner_id    = (int) $deposit->post_author;

			if ( ! $campaign_id && $product_id && 'product' === get_post_type( $product_id ) ) {
				/* translators: %d: product ID */
				throw new \RuntimeException( sprintf( esc_html__( 'Campaign #%d has not been migrated yet.', 'wp-crowdfunding' ), esc_html($product_id) ) );
			}
			if ( ! $campaign_id || ! $owner_id || ! get_userdata( $owner_id ) ) {
				return self::RESULT_SKIPPED; // The campaign or its owner no longer exists.
			}

			$owner_amount = Growfund::cents( get_post_meta( $deposit_id, 'wpcf_deposit_campaign_owner_amount', true ) );
			$admin_amount = Growfund::cents( get_post_meta( $deposit_id, 'wpcf_deposit_admin_amount', true ) );
			$percent      = get_post_meta( $deposit_id, 'wpcf_deposit_campaign_owner_percent', true );
			$created_at   = '0000-00-00 00:00:00' !== $deposit->post_date_gmt ? $deposit->post_date_gmt : Growfund::now();

			Users::make_fundraiser( $owner_id );
			$wallet_id = Wallet::ensure( $owner_id );

			$contribution_id = $order_id ? Id_Map::get( 'order', $order_id, 'contribution' ) : 0;

			$transaction_id = Wallet::add_transaction(
				Wallet_Transaction_DTO::from_array(
					array(
						'wallet_id'      => $wallet_id,
						'campaign_id'    => $campaign_id,
						'reference_id'   => $contribution_id ? $contribution_id : null,
						'reference_type' => $contribution_id ? ( $this->is_donation_mode() ? Growfund::WALLET_REFERENCE_DONATION : Growfund::WALLET_REFERENCE_PLEDGE ) : null,
						'amount'         => $owner_amount + $admin_amount,
						'action'         => 'debit',
						'type'           => 'earning',
						'status'         => 'completed',
						'created_at'     => $created_at,
					)
				)
			);

			if ( $admin_amount > 0 ) {
				Wallet::add_platform_fee( $wallet_id, $campaign_id, $admin_amount, $created_at );
			}

			if ( '' !== (string) $percent && is_numeric( $percent ) ) {
				$fee_percent = max( 0, min( 100, 100 - (float) $percent ) );
				$fee = Campaign_Platform_Fee_DTO::from_array(
					array(
						'enabled_platform_fee' => $fee_percent > 0 ? 1 : 0,
						'platform_fee_type'    => 'percent',
						// Growfund stores percentages ×100 (Campaign::calculate_platform_fee()).
						'platform_fee'         => Growfund::cents( $fee_percent ),
					)
				);
				PostMeta::update_many( $campaign_id, $fee->get_meta() );
			}

			Id_Map::add( 'deposit', $deposit_id, 'wallet_transaction', $transaction_id );

			return self::RESULT_MIGRATED;
		}
	}
}
