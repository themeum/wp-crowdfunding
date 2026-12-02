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

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\DTO\Campaign_Platform_Fee_DTO;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Writers\Meta_Writer;
use WPCF\Growfund_Migration\Writers\User_Writer;
use WPCF\Growfund_Migration\Writers\Wallet_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Wallet_Deposit_Step' ) ) {

	class Wallet_Deposit_Step extends Abstract_Step {

		const META = array( 'wpcf_deposit_for_campaign_id', 'wpcf_deposit_for_order_id', 'wpcf_deposit_campaign_owner_amount', 'wpcf_deposit_admin_amount', 'wpcf_deposit_campaign_owner_percent' );

		public function key() {
			return 'wallet_deposits';
		}

		public function label() {
			return __( 'Wallet earnings', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 300;
		}

		public function is_applicable() {
			return Source::count_wallet_posts( Source::DEPOSIT_POST_TYPE ) > 0;
		}

		public function count_total() {
			return Source::count_wallet_posts( Source::DEPOSIT_POST_TYPE );
		}

		public function next_ids( $cursor, $limit ) {
			return Source::wallet_post_ids( Source::DEPOSIT_POST_TYPE, $cursor, $limit );
		}

		public function tables() {
			return array( Growfund::TABLE_WALLETS, Growfund::TABLE_WALLET_TRANSACTIONS, 'postmeta' );
		}

		public function process( array $ids ) {
			Wallet_Writer::require_tables();
			$result = new Batch_Result();
			$posts  = Source::posts( $ids );
			$meta   = Source::post_meta( $ids, self::META );

			$product_ids = array();
			$order_ids   = array();
			$owners      = array();
			foreach ( $posts as $id => $post ) {
				$product_ids[] = (int) ( isset( $meta[ $id ]['wpcf_deposit_for_campaign_id'] ) ? $meta[ $id ]['wpcf_deposit_for_campaign_id'] : 0 );
				$order_ids[]   = (int) ( isset( $meta[ $id ]['wpcf_deposit_for_order_id'] ) ? $meta[ $id ]['wpcf_deposit_for_order_id'] : 0 );
				$owners[]      = (int) $post->post_author;
			}
			$campaigns     = Id_Map::targets( Id_Map::CAMPAIGN, $product_ids );
			$contributions = Id_Map::targets( Id_Map::CONTRIBUTION, $order_ids );
			$existing      = User_Writer::existing( $owners );
			$products      = $this->products( $product_ids );

			$valid = array();
			foreach ( $ids as $id ) {
				if ( ! isset( $posts[ $id ] ) ) {
					$result->skipped();
					continue;
				}
				$m          = isset( $meta[ $id ] ) ? $meta[ $id ] : array();
				$product_id = (int) ( isset( $m['wpcf_deposit_for_campaign_id'] ) ? $m['wpcf_deposit_for_campaign_id'] : 0 );
				$owner      = (int) $posts[ $id ]->post_author;
				if ( $product_id && ! isset( $campaigns[ $product_id ] ) && isset( $products[ $product_id ] ) ) {
					/* translators: %d: product ID */
					$result->fail( $id, sprintf( __( 'Campaign #%d has not been migrated yet.', 'wp-crowdfunding' ), $product_id ) );
					continue;
				}
				if ( ! isset( $campaigns[ $product_id ] ) || ! $owner || ! isset( $existing[ $owner ] ) ) {
					$result->skipped(); // The campaign or its owner no longer exists.
					continue;
				}
				$valid[ $id ] = $m;
			}
			if ( ! $valid ) {
				return $result;
			}

			$owner_ids = array();
			foreach ( array_keys( $valid ) as $id ) {
				$owner_ids[] = (int) $posts[ $id ]->post_author;
			}
			Campaign_Step::make_fundraisers( $this->ctx, $owner_ids );
			$wallets = Wallet_Writer::ensure( $this->ctx, $owner_ids );

			$transactions = array();
			$fees         = array();
			$fee_meta     = array();
			$reference    = $this->ctx->is_donation_mode() ? Growfund::WALLET_REFERENCE_DONATION : Growfund::WALLET_REFERENCE_PLEDGE;
			foreach ( $valid as $id => $m ) {
				$post         = $posts[ $id ];
				$campaign_id  = $campaigns[ (int) $m['wpcf_deposit_for_campaign_id'] ];
				$wallet_id    = $wallets[ (int) $post->post_author ];
				$order_id     = (int) ( isset( $m['wpcf_deposit_for_order_id'] ) ? $m['wpcf_deposit_for_order_id'] : 0 );
				$contribution = $order_id && isset( $contributions[ $order_id ] ) ? $contributions[ $order_id ] : 0;
				$owner_amount = Growfund::cents( isset( $m['wpcf_deposit_campaign_owner_amount'] ) ? $m['wpcf_deposit_campaign_owner_amount'] : 0 );
				$admin_amount = Growfund::cents( isset( $m['wpcf_deposit_admin_amount'] ) ? $m['wpcf_deposit_admin_amount'] : 0 );
				$created_at   = '0000-00-00 00:00:00' !== $post->post_date_gmt ? $post->post_date_gmt : $this->ctx->now();

				$transactions[] = array( $wallet_id, $campaign_id, $contribution ? $contribution : null, $contribution ? $reference : null, $owner_amount + $admin_amount, 'debit', 'earning', 'completed', $created_at );

				if ( $admin_amount > 0 ) {
					if ( ! isset( $fees[ $campaign_id ] ) ) {
						$fees[ $campaign_id ] = array(
							'wallet_id'  => $wallet_id,
							'amount'     => 0,
							'created_at' => $created_at,
						);
					}
					$fees[ $campaign_id ]['amount'] += $admin_amount;
				}

				$percent = isset( $m['wpcf_deposit_campaign_owner_percent'] ) ? $m['wpcf_deposit_campaign_owner_percent'] : '';
				if ( '' !== (string) $percent && is_numeric( $percent ) ) {
					$fee_percent = max( 0, min( 100, 100 - (float) $percent ) );
					// The latest deposit's percentage wins, as before.
					$fee_meta[ $campaign_id ] = Campaign_Platform_Fee_DTO::from_array(
						array(
							'enabled_platform_fee' => $fee_percent > 0 ? 1 : 0,
							'platform_fee_type'    => 'percent',
							// Growfund stores percentages ×100 (Campaign::calculate_platform_fee()).
							'platform_fee'         => Growfund::cents( $fee_percent ),
						)
					)->get_meta();
				}
			}

			Wallet_Writer::add_transactions( $transactions );
			Wallet_Writer::add_platform_fees( $fees );
			$this->replace_campaign_meta( $fee_meta );

			$result->migrated( count( $valid ) );
			return $result;
		}

		/**
		 * update_post_meta() semantics in bulk: replace the campaigns' values.
		 *
		 * @param array<int, array<string, mixed>> $values Campaign ID => field => value.
		 */
		protected function replace_campaign_meta( array $values ) {
			if ( ! $values ) {
				return;
			}
			$keys = array();
			$rows = array();
			foreach ( $values as $campaign_id => $fields ) {
				foreach ( $fields as $field => $value ) {
					$keys[ Growfund::key( $field ) ] = true;
					$rows[]                          = array( $campaign_id, Growfund::key( $field ), $value );
				}
			}
			list( $in, $bindings ) = Db::in_list( array_keys( $keys ), 'k' );
			Db::execute( 'DELETE FROM ' . Db::table( 'postmeta' ) . ' WHERE post_id IN (' . Db::id_list( array_keys( $values ) ) . ") AND meta_key IN ({$in})", $bindings );
			Meta_Writer::insert( 'postmeta', $rows );
			\WPCF\Growfund_Migration\Core\Cache::posts( array_keys( $values ) );
		}

		/** Products among $ids that still exist. */
		protected function products( array $ids ) {
			$ids = array_values( array_unique( array_filter( $ids ) ) );
			$out = array();
			if ( $ids ) {
				foreach ( Db::int_col( 'SELECT ID FROM ' . Db::table( 'posts' ) . ' WHERE post_type = :type AND ID IN (' . Db::id_list( $ids ) . ')', array( 'type' => 'product' ) ) as $id ) {
					$out[ $id ] = true;
				}
			}
			return $out;
		}

		public function verification() {
			$progress = $this->ctx->job->step( $this->key() );
			return array(
				'label'    => $this->label(),
				'source'   => (int) $progress['total'],
				'migrated' => (int) $progress['migrated'],
				'skipped'  => (int) $progress['skipped'],
			);
		}
	}
}
