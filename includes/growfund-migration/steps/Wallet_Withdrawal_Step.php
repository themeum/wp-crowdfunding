<?php
/**
 * WP Crowdfunding Pro withdrawal requests → Growfund withdrawal requests.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use Growfund\Constants\Tables;
use WPCF\Growfund_Migration\DTO\Wallet_Transaction_DTO;
use WPCF\Growfund_Migration\DTO\Withdrawal_Item_DTO;
use WPCF\Growfund_Migration\DTO\Withdrawal_Request_DTO;
use WPCF\Growfund_Migration\Db;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Users;
use WPCF\Growfund_Migration\Wallet;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Wallet_Withdrawal_Step' ) ) {

	class Wallet_Withdrawal_Step extends Abstract_Step {

		public function key() {
			return 'wallet_withdrawals';
		}

		public function label() {
			return __( 'Withdrawal requests', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 50;
		}

		public function is_applicable() {
			return Source::count_wallet_posts( Source::WITHDRAW_POST_TYPE ) > 0;
		}

		public function count_total() {
			return Source::count_wallet_posts( Source::WITHDRAW_POST_TYPE );
		}

		public function fetch_ids( $cursor, $limit ) {
			return Source::wallet_post_ids( Source::WITHDRAW_POST_TYPE, $cursor, $limit );
		}

		public function map_keys() {
			return array( 'withdrawal', 'withdrawal_request' );
		}

		public function count_migrated() {
			return Id_Map::count( 'withdrawal', 'withdrawal_request' );
		}

		public function process( $withdraw_id ) {
			if ( ! Growfund::wallet_tables_exist() ) {
				throw new \RuntimeException( esc_html__( 'Growfund wallet tables are missing. Deactivate and reactivate Growfund to create them.', 'wp-crowdfunding' ) );
			}
			if ( Id_Map::get( 'withdrawal', $withdraw_id, 'withdrawal_request' ) ) {
				return self::RESULT_SKIPPED;
			}

			$post = get_post( $withdraw_id );
			if ( ! $post || ! $post->post_author || ! get_userdata( (int) $post->post_author ) ) {
				return self::RESULT_SKIPPED;
			}

			$user_id     = (int) $post->post_author;
			$amount      = Growfund::cents( get_post_meta( $withdraw_id, 'wpneo_wallet_withdrawal_amount', true ) );
			$approved    = 'paid' === get_post_meta( $withdraw_id, 'withdraw_request_status', true );
			$method      = (string) get_post_meta( $withdraw_id, 'wpneo_wallet_withdrawal_method', true );
			$campaign_id = $post->post_parent ? Id_Map::get( 'campaign', $post->post_parent, 'campaign' ) : 0;
			if ( ! $campaign_id && $post->post_parent && 'product' === get_post_type( $post->post_parent ) ) {
				/* translators: %d: product ID */
				throw new \RuntimeException( sprintf( esc_html__( 'Campaign #%d has not been migrated yet.', 'wp-crowdfunding' ), esc_html($post->post_parent) ) );
			}
			$created_at  = '0000-00-00 00:00:00' !== $post->post_date_gmt ? $post->post_date_gmt : Growfund::now();
			$updated_at  = '0000-00-00 00:00:00' !== $post->post_modified_gmt ? $post->post_modified_gmt : $created_at;
			$note        = sprintf( 'Migrated from WP Crowdfunding (#%d).', $withdraw_id );

			if ( '' !== trim( (string) $post->post_content ) ) {
				$note .= "\n\n" . $post->post_content;
			}

			Users::make_fundraiser( $user_id );
			$wallet_id = Wallet::ensure( $user_id );

			$request_id = Db::insert(
				Tables::WITHDRAWAL_REQUESTS,
				Withdrawal_Request_DTO::from_array(
					array(
						'user_id'     => $user_id,
						'amount'      => $amount,
						'method'      => '' !== $method ? substr( sanitize_key( $method ), 0, 50 ) : 'others',
						'status'      => $approved ? 'approved' : 'pending',
						'note'        => $note,
						'attachment'  => null,
						'payout_info' => wp_json_encode( array( 'wpcf_source_id' => $withdraw_id ) ),
						'created_at'  => $created_at,
						'updated_by'  => null,
						'updated_at'  => $updated_at,
					)
				)
			);

			if ( $campaign_id ) {
				Db::insert(
					Tables::WITHDRAWAL_ITEMS,
					Withdrawal_Item_DTO::from_array(
						array(
							'withdrawal_request_id' => $request_id,
							'campaign_id'           => $campaign_id,
							'amount'                => $amount,
						)
					)
				);
			}

			Wallet::add_transaction(
				Wallet_Transaction_DTO::from_array(
					array(
						'wallet_id'      => $wallet_id,
						'reference_id'   => $request_id,
						'reference_type' => Growfund::WALLET_REFERENCE_WITHDRAWAL,
						'amount'         => $amount,
						'action'         => 'credit',
						'type'           => 'withdrawal_request',
						'status'         => $approved ? 'completed' : 'pending',
						'created_at'     => $created_at,
					)
				)
			);

			if ( $approved ) {
				Wallet::add_transaction(
					Wallet_Transaction_DTO::from_array(
						array(
							'wallet_id'      => $wallet_id,
							'reference_id'   => $request_id,
							'reference_type' => Growfund::WALLET_REFERENCE_WITHDRAWAL,
							'amount'         => $amount,
							'action'         => 'credit',
							'type'           => 'withdrawal_approval',
							'status'         => 'completed',
							'created_at'     => $updated_at,
						)
					)
				);
			}

			Id_Map::add( 'withdrawal', $withdraw_id, 'withdrawal_request', $request_id );

			return self::RESULT_MIGRATED;
		}
	}
}
