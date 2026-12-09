<?php
/**
 * WP Crowdfunding Pro withdrawal requests → Growfund withdrawal requests,
 * their items and wallet transactions.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Writers\User_Writer;
use WPCF\Growfund_Migration\Writers\Wallet_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Wallet_Withdrawal_Step' ) ) {

	class Wallet_Withdrawal_Step extends Abstract_Step {

		const META = array( 'wpneo_wallet_withdrawal_amount', 'withdraw_request_status', 'wpneo_wallet_withdrawal_method' );

		public function key() {
			return 'wallet_withdrawals';
		}

		public function label() {
			return __( 'Withdrawal requests', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 300;
		}

		public function is_applicable() {
			return Source::count_wallet_posts( Source::WITHDRAW_POST_TYPE ) > 0;
		}

		public function count_total() {
			return Source::count_wallet_posts( Source::WITHDRAW_POST_TYPE );
		}

		public function next_ids( $cursor, $limit ) {
			return Source::wallet_post_ids( Source::WITHDRAW_POST_TYPE, $cursor, $limit );
		}

		public function tables() {
			return array( Growfund::TABLE_WALLETS, Growfund::TABLE_WALLET_TRANSACTIONS, Growfund::TABLE_WITHDRAWAL_REQUESTS, Growfund::TABLE_WITHDRAWAL_ITEMS );
		}

		public function map_entity() {
			return Id_Map::WITHDRAWAL;
		}

		public function process( array $ids ) {
			Wallet_Writer::require_tables();
			$result = new Batch_Result();
			// Already in Growfund (a sync run, or a retry after a lost response).
			$done = Id_Map::targets( Id_Map::WITHDRAWAL, $ids );
			if ( $done ) {
				$result->skipped( count( $done ) );
				$ids = array_values( array_diff( $ids, array_keys( $done ) ) );
				if ( ! $ids ) {
					return $result;
				}
			}
			$posts  = Source::posts( $ids );
			$meta   = Source::post_meta( $ids, self::META );

			$parents = array();
			$owners  = array();
			foreach ( $posts as $post ) {
				$parents[] = (int) $post->post_parent;
				$owners[]  = (int) $post->post_author;
			}
			$campaigns = Id_Map::targets( Id_Map::CAMPAIGN, $parents );
			$existing  = User_Writer::existing( $owners );
			$products  = array();
			$parents   = array_values( array_unique( array_filter( $parents ) ) );
			if ( $parents ) {
				foreach ( Db::int_col( 'SELECT ID FROM ' . Db::table( 'posts' ) . ' WHERE post_type = :type AND ID IN (' . Db::id_list( $parents ) . ')', array( 'type' => 'product' ) ) as $pid ) {
					$products[ $pid ] = true;
				}
			}

			$valid = array();
			foreach ( $ids as $id ) {
				$post = isset( $posts[ $id ] ) ? $posts[ $id ] : null;
				if ( ! $post || ! $post->post_author || ! isset( $existing[ (int) $post->post_author ] ) ) {
					$result->skipped();
					continue;
				}
				$parent = (int) $post->post_parent;
				if ( $parent && ! isset( $campaigns[ $parent ] ) && isset( $products[ $parent ] ) ) {
					/* translators: %d: product ID */
					$result->fail( $id, sprintf( __( 'Campaign #%d has not been migrated yet.', 'wp-crowdfunding' ), $parent ) );
					continue;
				}
				$valid[ $id ] = $post;
			}
			if ( ! $valid ) {
				return $result;
			}

			$owner_ids = array();
			foreach ( $valid as $post ) {
				$owner_ids[] = (int) $post->post_author;
			}
			Campaign_Step::make_fundraisers( $this->ctx, $owner_ids );
			$wallets = Wallet_Writer::ensure( $this->ctx, $owner_ids );

			$requests = array();
			$entries  = array();
			foreach ( $valid as $id => $post ) {
				$m          = isset( $meta[ $id ] ) ? $meta[ $id ] : array();
				$method     = isset( $m['wpneo_wallet_withdrawal_method'] ) ? (string) $m['wpneo_wallet_withdrawal_method'] : '';
				$approved   = isset( $m['withdraw_request_status'] ) && 'paid' === $m['withdraw_request_status'];
				$created_at = '0000-00-00 00:00:00' !== $post->post_date_gmt ? $post->post_date_gmt : $this->ctx->now();
				$updated_at = '0000-00-00 00:00:00' !== $post->post_modified_gmt ? $post->post_modified_gmt : $created_at;
				$note       = sprintf( 'Migrated from WP Crowdfunding (#%d).', $id );
				if ( '' !== trim( (string) $post->post_content ) ) {
					$note .= "\n\n" . $post->post_content;
				}
				// payout_info carries the source ID, which makes it unique: it is
				// how the new rows are read back.
				$payout          = wp_json_encode( array( 'wpcf_source_id' => $id ) );
				$requests[ $payout ] = array(
					(int) $post->post_author,
					Growfund::cents( isset( $m['wpneo_wallet_withdrawal_amount'] ) ? $m['wpneo_wallet_withdrawal_amount'] : 0 ),
					'' !== $method ? substr( sanitize_key( $method ), 0, 50 ) : 'others',
					$approved ? 'approved' : 'pending',
					$note,
					null,
					$payout,
					$created_at,
					null,
					$updated_at,
				);
				$entries[ $payout ] = array(
					'id'          => $id,
					'amount'      => $requests[ $payout ][1],
					'approved'    => $approved,
					'campaign_id' => $post->post_parent && isset( $campaigns[ (int) $post->post_parent ] ) ? $campaigns[ (int) $post->post_parent ] : 0,
					'wallet_id'   => $wallets[ (int) $post->post_author ],
					'created_at'  => $created_at,
					'updated_at'  => $updated_at,
				);
			}

			$request_ids = Db::insert_with_markers(
				Growfund::TABLE_WITHDRAWAL_REQUESTS,
				'ID',
				'payout_info',
				array( 'user_id', 'amount', 'method', 'status', 'note', 'attachment', 'payout_info', 'created_at', 'updated_by', 'updated_at' ),
				$requests
			);

			$items        = array();
			$transactions = array();
			$map          = array();
			foreach ( $entries as $payout => $e ) {
				$request_id = $request_ids[ $payout ];
				if ( $e['campaign_id'] ) {
					$items[] = array( $request_id, $e['campaign_id'], $e['amount'] );
				}
				$transactions[] = array( $e['wallet_id'], null, $request_id, Growfund::WALLET_REFERENCE_WITHDRAWAL, $e['amount'], 'credit', 'withdrawal_request', $e['approved'] ? 'completed' : 'pending', $e['created_at'] );
				if ( $e['approved'] ) {
					$transactions[] = array( $e['wallet_id'], null, $request_id, Growfund::WALLET_REFERENCE_WITHDRAWAL, $e['amount'], 'credit', 'withdrawal_approval', 'completed', $e['updated_at'] );
				}
				$map[] = array( $e['id'], 0, $request_id );
			}
			Db::insert_rows( Growfund::TABLE_WITHDRAWAL_ITEMS, array( 'withdrawal_request_id', 'campaign_id', 'amount' ), $items );
			Wallet_Writer::add_transactions( $transactions );
			Id_Map::add( Id_Map::WITHDRAWAL, $map );

			$result->migrated( count( $valid ) );
			return $result;
		}

		public function verification() {
			$progress = $this->ctx->job->step( $this->key() );
			return array(
				'label'    => $this->label(),
				'source'   => (int) $progress['total'],
				'migrated' => Id_Map::count( Id_Map::WITHDRAWAL ),
				'skipped'  => (int) $progress['skipped'],
			);
		}
	}
}
