<?php
/**
 * WP Crowdfunding orders → Growfund pledges or donations, each with a new,
 * Growfund-linked WooCommerce order. The original order is never written.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use Growfund\Constants\PaymentEngine;
use Growfund\Constants\Pledge\DeliveryOption;
use Growfund\Constants\Pledge\PledgeOption;
use Growfund\Constants\Reward\RewardType;
use Growfund\Constants\Tables;
use Growfund\DTO\Donation\CreateDonationDTO;
use Growfund\DTO\Donation\DonationDonorDTO;
use Growfund\DTO\Pledge\CreatePledgeDTO;
use Growfund\DTO\Pledge\PledgeRewardDTO;
use Growfund\Payments\Constants\PaymentGatewayType;
use Growfund\Payments\DTO\PaymentMethodDTO;
use Growfund\Constants\RewardItem\RewardItemType;
use Growfund\DTO\RewardItemWithQuantityDTO;
use Growfund\Supports\PostMeta;
use WPCF\Growfund_Migration\Db;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Order_Writer;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Users;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Contribution_Step' ) ) {

	class Contribution_Step extends Abstract_Step {

		public function key() {
			return 'contributions';
		}

		public function label() {
			return $this->is_donation_mode() ? __( 'Donations', 'wp-crowdfunding' ) : __( 'Pledges', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 20;
		}

		public function count_total() {
			return Source::count_orders();
		}

		public function fetch_ids( $cursor, $limit ) {
			return Source::order_ids( $cursor, $limit );
		}

		public function map_keys() {
			return array( 'order', 'contribution' );
		}

		public function count_migrated() {
			return Id_Map::count( 'order', 'contribution' );
		}

		public function process( $order_id ) {
			if ( Id_Map::get( 'order', $order_id, 'contribution' ) ) {
				return self::RESULT_SKIPPED;
			}

			$order = wc_get_order( $order_id );

			// Missing orders and refund records (refunds are not migrated).
			if ( ! $order || ! is_a( $order, 'WC_Order' ) || is_a( $order, 'WC_Order_Refund' ) ) {
				return self::RESULT_SKIPPED;
			}
			if ( ! in_array( $order->get_status(), Growfund::WC_ORDER_STATUSES, true ) ) {
				return self::RESULT_SKIPPED;
			}

			list( $item, $campaign_id, $product_id ) = $this->find_campaign_item( $order );
			if ( ! $item ) {
				$pending = $this->unmigrated_campaign( $order );
				if ( $pending ) {
					// The campaign exists but failed to migrate: retry this order once
					// the campaign is in, rather than silently leaving it out.
					/* translators: %d: product ID */
					throw new \RuntimeException( sprintf( esc_html__( 'Campaign #%d has not been migrated yet.', 'wp-crowdfunding' ), esc_html($pending )) );
				}
				return self::RESULT_SKIPPED;
			}

			$donation  = $this->is_donation_mode();
			$user_id   = $this->resolve_user( $order );
			$user_info = Users::info_from_order( $order );
			$created   = $order->get_date_created() ? Growfund::sql_date( $order->get_date_created()->getTimestamp() ) : Growfund::now();
			$modified  = $order->get_date_modified() ? Growfund::sql_date( $order->get_date_modified()->getTimestamp() ) : $created;
			$actor     = $order->get_customer_id() ? (int) $order->get_customer_id() : 0;
			$shipping  = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
			$method    = $order->get_payment_method();

			$payment        = new PaymentMethodDTO();
			$payment->name  = $method;
			$payment->label = $order->get_payment_method_title();
			$payment->type  = in_array( $method, array( 'bacs', 'cheque', 'cod' ), true ) ? PaymentGatewayType::MANUAL : PaymentGatewayType::ONLINE;

			if ( $user_id ) {
				$user_info->id = (string) $user_id;
			}

			// Fields shared by pledges and donations. Unlike PledgeService::create()
			// and DonationService::create(), the record is written as it was:
			// original dates, amounts and statuses, no checkout constraints, and
			// no events (no emails, activities or wallet earnings).
			$common = array(
				'uid'            => growfund_uuid(),
				'campaign_id'    => $campaign_id,
				'user_id'        => $user_id ? $user_id : null,
				'email'          => $order->get_billing_email() ? $order->get_billing_email() : null,
				'notes'          => $order->get_customer_note(),
				'transaction_id' => null,
				'payment_engine' => PaymentEngine::WOOCOMMERCE,
				'payment_method' => wp_json_encode( $payment->to_array() ),
				'payment_status' => Growfund::payment_status( $order->get_status() ),
				'is_manual'      => 0,
				'created_at'     => $created,
				'created_by'     => $actor,
				'updated_at'     => $modified,
				'updated_by'     => $actor,
			);

			if ( $donation ) {
				$fund_id = Growfund::default_fund_id();
				if ( ! $fund_id ) {
					throw new \RuntimeException( 'Growfund has no default fund.' );
				}
				$dto = CreateDonationDTO::from_array(
					array_merge(
						$common,
						array(
							'fund_id'      => $fund_id,
							'amount'       => Growfund::cents( $order->get_total() ),
							'status'       => Growfund::donation_status( $order->get_status() ),
							'is_anonymous' => 'true' === (string) $order->get_meta( 'mark_name_anonymous' ) ? 1 : 0,
							'user_info'    => wp_json_encode( DonationDonorDTO::from_array( $user_info->to_array() )->to_array() ),
						)
					)
				);
				$table = Tables::DONATIONS;
			} else {
				list( $reward_id, $reward_info ) = $this->reward( $order, $product_id );
				$dto = CreatePledgeDTO::from_array(
					array_merge(
						$common,
						array(
							'status'               => Growfund::pledge_status( $order->get_status() ),
							'pledge_option'        => $reward_id ? PledgeOption::WITH_REWARDS : PledgeOption::WITHOUT_REWARDS,
							'reward_id'            => $reward_id ? $reward_id : null,
							'reward_info'          => $reward_id ? wp_json_encode( $reward_info ) : null,
							'amount'               => Growfund::cents( (float) $order->get_total() - $shipping ),
							'bonus_support_amount' => 0,
							'shipping_cost'        => Growfund::cents( $shipping ),
							'delivery_option'      => DeliveryOption::HOME_DELIVERY,
							'user_info'            => wp_json_encode( $user_info->to_array() ),
						)
					)
				);
				$table = Tables::PLEDGES;
			}

			$contribution_id = Db::insert( $table, $dto );

			$new_order = Order_Writer::create(
				$order,
				$item,
				$contribution_id,
				get_post_field( 'post_title', $campaign_id ),
				function ( \WC_Order $new_order ) use ( $dto, $table, $contribution_id ) {
					// Linked exactly like a Growfund checkout order (transaction_id = wc_{order_id}).
					$dto->transaction_id = 'wc_' . $new_order->get_id();
					Db::update( $table, $dto->pick( array( 'transaction_id' ) ), array( 'ID' => $contribution_id ) );
				}
			);

			Id_Map::add( 'order', $order_id, 'contribution', $contribution_id );
			Id_Map::add( 'order', $order_id, 'wc_order', $new_order->get_id() );

			return self::RESULT_MIGRATED;
		}

		/**
		 * The first line item whose product is a migrated campaign.
		 *
		 * @return array{0: \WC_Order_Item_Product|null, 1: int, 2: int}
		 */
		protected function find_campaign_item( \WC_Order $order ) {
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$product_id  = (int) $item->get_product_id();
				$campaign_id = $product_id ? Id_Map::get( 'campaign', $product_id, 'campaign' ) : 0;
				if ( $campaign_id ) {
					return array( $item, $campaign_id, $product_id );
				}
			}
			return array( null, 0, 0 );
		}

		/**
		 * ID of a crowdfunding product in the order that still exists but has no
		 * Growfund campaign yet, or 0.
		 */
		protected function unmigrated_campaign( \WC_Order $order ) {
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$product = wc_get_product( $item->get_product_id() );
				if ( $product && 'crowdfunding' === $product->get_type() ) {
					return (int) $product->get_id();
				}
			}
			return 0;
		}

		protected function resolve_user( \WC_Order $order ) {
			$user_id = (int) $order->get_customer_id();
			if ( $user_id && get_userdata( $user_id ) ) {
				return $user_id;
			}
			$email = $order->get_billing_email();
			if ( $email ) {
				$user = get_user_by( 'email', $email );
				if ( $user ) {
					return (int) $user->ID;
				}
			}
			return 0;
		}

		/**
		 * The Growfund reward the order selected, and Growfund's reward_info
		 * snapshot, prepared as PledgeRewardDTO (items as
		 * RewardItemWithQuantityDTO) from the reward's post and meta.
		 *
		 * @return array{0: int, 1: array}
		 */
		protected function reward( \WC_Order $order, $product_id ) {
			$selected = Source::json( $order->get_meta( 'wpneo_selected_reward' ) );
			$index    = Source::reward_index( $product_id, $selected );
			if ( null === $index ) {
				return array( 0, array() );
			}

			$reward_id = Id_Map::get( 'reward', $product_id . ':' . $index, 'reward' );
			$reward    = $reward_id ? get_post( $reward_id ) : null;
			if ( ! $reward ) {
				return array( 0, array() );
			}

			$meta  = PostMeta::get_all( $reward_id );
			$image = (int) get_post_thumbnail_id( $reward_id );

			$items = array();
			foreach ( (array) maybe_unserialize( isset( $meta['items'] ) ? $meta['items'] : array() ) as $entry ) {
				$item = isset( $entry['id'] ) ? get_post( (int) $entry['id'] ) : null;
				if ( ! $item ) {
					continue;
				}
				$item_image = (int) get_post_thumbnail_id( $item->ID );
				$type       = PostMeta::get( $item->ID, 'type' );
				$items[]    = RewardItemWithQuantityDTO::from_array(
					array(
						'id'          => (string) $item->ID,
						'title'       => $item->post_title,
						'image'       => $item_image ? $item_image : null,
						'campaign_id' => (string) $item->post_parent,
						'created_at'  => $item->post_date_gmt,
						'type'        => $type ? $type : RewardItemType::PHYSICAL,
						'quantity'    => isset( $entry['quantity'] ) ? (int) $entry['quantity'] : 1,
					)
				);
			}

			$info = PledgeRewardDTO::from_array(
				array(
					'id'                        => (string) $reward_id,
					'title'                     => $reward->post_title,
					'description'               => $reward->post_content,
					'image'                     => $image ? $image : null,
					'items'                     => $items,
					'amount'                    => isset( $meta['amount'] ) ? (int) $meta['amount'] : 0,
					'reward_type'               => ! empty( $meta['reward_type'] ) ? $meta['reward_type'] : RewardType::PHYSICAL_GOODS,
					'estimated_delivery_date'   => ! empty( $meta['estimated_delivery_date'] ) ? $meta['estimated_delivery_date'] : null,
					'allow_local_pickup'        => ! empty( $meta['allow_local_pickup'] ) && filter_var( $meta['allow_local_pickup'], FILTER_VALIDATE_BOOLEAN ),
					'local_pickup_instructions' => ! empty( $meta['local_pickup_instructions'] ) ? $meta['local_pickup_instructions'] : null,
				)
			);

			return array( $reward_id, $info->to_array() );
		}
	}
}
