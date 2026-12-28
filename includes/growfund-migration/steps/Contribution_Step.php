<?php
/**
 * WP Crowdfunding orders → Growfund pledges or donations, each with a new,
 * Growfund-linked WooCommerce order. The original order is never written.
 *
 * The new order is linked exactly like an order from Growfund's checkout:
 * its only line item is Growfund's internal product, order and item meta
 * growfund_contribution_id hold the contribution ID, and the contribution's
 * transaction_id is "wc_{order_id}". It is written with SQL through the
 * order storage strategy (HPOS or posts), so no WooCommerce order hooks run:
 * no emails, no stock or sales updates, no payment gateway calls.
 *
 * Per batch: a fixed number of reads (orders, addresses, meta, items, item
 * meta, campaign/reward map, users) and bulk writes (orders, order rows,
 * items, item meta, notes, contributions, map).
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use Growfund\Constants\PaymentEngine;
use Growfund\Constants\Pledge\DeliveryOption;
use Growfund\Constants\Pledge\PledgeOption;
use Growfund\Constants\Tables;
use Growfund\DTO\Donation\CreateDonationDTO;
use Growfund\DTO\Donation\DonationDonorDTO;
use Growfund\DTO\Pledge\CreatePledgeDTO;
use Growfund\DTO\Pledge\PledgeBackerDTO;
use Growfund\DTO\AddressDTO;
use Growfund\Payments\Constants\PaymentGatewayType;
use Growfund\Payments\DTO\PaymentMethodDTO;
use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Core\Migration_Exception;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Orders\Order_Items;
use WPCF\Growfund_Migration\Orders\Order_Record;
use WPCF\Growfund_Migration\Source;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Contribution_Step' ) ) {

	class Contribution_Step extends Abstract_Step {

		const CREATED_VIA = 'wpcf-growfund-migration';

		/** Original order ID on the new order (also how the removal finds originals). */
		const SOURCE_ORDER_META = '_wpcf_source_order_id';

		/** Statuses that had WooCommerce record sales, stock and coupon usage. */
		const RECORDED_STATUSES = array( 'processing', 'completed', 'on-hold' );

		public function key() {
			return 'contributions';
		}

		public function label() {
			return $this->ctx->is_donation_mode() ? __( 'Donations', 'wp-crowdfunding' ) : __( 'Pledges', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 200;
		}

		public function count_total() {
			return Source::count_orders();
		}

		public function next_ids( $cursor, $limit ) {
			return Source::order_ids( $cursor, $limit );
		}

		protected function contribution_table() {
			return $this->ctx->is_donation_mode() ? Tables::DONATIONS : Tables::PLEDGES;
		}

		public function tables() {
			return array( $this->contribution_table(), 'posts', 'postmeta', 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'comments' );
		}

		public function map_entity() {
			return Id_Map::CONTRIBUTION;
		}

		public function process( array $ids ) {
			$result   = new Batch_Result();
			$ctx      = $this->ctx;
			// Already in Growfund (a sync run, or a retry after a lost response).
			$done = Id_Map::targets( Id_Map::CONTRIBUTION, $ids );
			if ( $done ) {
				$result->skipped( count( $done ) );
				$ids = array_values( array_diff( $ids, array_keys( $done ) ) );
				if ( ! $ids ) {
					return $result;
				}
			}
			$storage  = $ctx->orders();
			$donation = $ctx->is_donation_mode();

			$product_id = $ctx->growfund_product_id();
			if ( ! $product_id ) {
				throw Migration_Exception::systemic( __( 'Growfund\'s WooCommerce product is missing.', 'wp-crowdfunding' ) );
			}
			$fund_id = $donation ? $ctx->default_fund_id() : 0;
			if ( $donation && ! $fund_id ) {
				throw Migration_Exception::systemic( __( 'Growfund has no default fund.', 'wp-crowdfunding' ) );
			}

			/* 1. Read the batch. */
			$orders = $storage->load( $ids, array( 'wpneo_selected_reward', 'mark_name_anonymous' ) );
			$items  = Order_Items::load( array_keys( $orders ) );

			$product_ids = array();
			foreach ( $items as $order_items ) {
				foreach ( $order_items as $item ) {
					if ( 'line_item' === $item['type'] && ! empty( $item['meta']['_product_id'] ) ) {
						$product_ids[] = (int) $item['meta']['_product_id'];
					}
				}
			}
			$campaigns    = Id_Map::targets( Id_Map::CAMPAIGN, $product_ids );
			$rewards      = $donation ? array() : Id_Map::rows( Id_Map::REWARD, array_keys( $campaigns ) );
			$reward_meta  = $donation ? array() : Source::post_meta( array_keys( $campaigns ), array( 'wpneo_reward' ) );
			$crowdfunding = Source::crowdfunding_products( $product_ids );
			$titles       = $this->campaign_titles( array_values( $campaigns ) );
			$users        = $this->resolve_users( $orders );

			/* 2. Transform. */
			$batch = array();
			foreach ( $ids as $source_id ) {
				$order = isset( $orders[ $source_id ] ) ? $orders[ $source_id ] : null;
				// Missing orders, refunds and statuses that are not migrated.
				if ( ! $order || Order_Record::TYPE_ORDER !== $order->type || ! in_array( $order->status, Growfund::WC_ORDER_STATUSES, true ) ) {
					$result->skipped();
					continue;
				}

				$item = null;
				foreach ( isset( $items[ $source_id ] ) ? $items[ $source_id ] : array() as $candidate ) {
					$pid = isset( $candidate['meta']['_product_id'] ) ? (int) $candidate['meta']['_product_id'] : 0;
					if ( 'line_item' === $candidate['type'] && $pid && isset( $campaigns[ $pid ] ) ) {
						$item = $candidate;
						break;
					}
				}
				if ( ! $item ) {
					$pending = 0;
					foreach ( isset( $items[ $source_id ] ) ? $items[ $source_id ] : array() as $candidate ) {
						$pid = isset( $candidate['meta']['_product_id'] ) ? (int) $candidate['meta']['_product_id'] : 0;
						if ( 'line_item' === $candidate['type'] && isset( $crowdfunding[ $pid ] ) && $this->product_exists( $pid ) ) {
							$pending = $pid;
							break;
						}
					}
					if ( $pending ) {
						// The campaign exists but failed to migrate: retried once it is in.
						/* translators: %d: product ID */
						$result->fail( $source_id, sprintf( __( 'Campaign #%d has not been migrated yet.', 'wp-crowdfunding' ), $pending ) );
					} else {
						$result->skipped();
					}
					continue;
				}

				$batch[ $source_id ] = $this->transform( $order, $item, $items, $campaigns, $rewards, $reward_meta, $users, $titles, $product_id, $fund_id );
			}
			if ( ! $batch ) {
				return $result;
			}

			/* 3. New WooCommerce orders (storage strategy) and their items. */
			$copies = array();
			foreach ( $batch as $source_id => $entry ) {
				$copies[ $source_id ] = $entry['copy'];
			}
			$storage->insert( $ctx, $copies );

			/* 4. Contributions, linked to the new orders. */
			$rows    = array();
			$columns = null;
			foreach ( $batch as $source_id => $entry ) {
				$entry['dto']->transaction_id = 'wc_' . $copies[ $source_id ]->id;
				$row                          = self::normalize( $entry['dto']->to_array() );
				unset( $row['ID'], $row['id'] );
				if ( null === $columns ) {
					$columns = array_keys( $row );
				}
				$rows[ $entry['dto']->uid ] = array_values( array_merge( array_fill_keys( $columns, null ), array_intersect_key( $row, array_flip( $columns ) ) ) );
			}
			$contribution_ids = $this->insert_contributions( $columns, $rows );

			/* 5. Contribution IDs on the new orders and their line items, notes, map. */
			$order_meta = array();
			$new_items  = array();
			$notes      = array();
			$map        = array();
			$note       = __( 'Migrated from WP Crowdfunding order #%d.', 'wp-crowdfunding' );
			foreach ( $batch as $source_id => $entry ) {
				$copy_id         = $copies[ $source_id ]->id;
				$contribution_id = $contribution_ids[ $entry['dto']->uid ];
				$order_meta[]    = array( $copy_id, Growfund::key( 'contribution_id' ), $contribution_id );
				foreach ( $entry['items'] as $new_item ) {
					$new_item['order_id'] = $copy_id;
					if ( 'line_item' === $new_item['type'] ) {
						$new_item['meta'][] = array( Growfund::key( 'contribution_id' ), $contribution_id );
					}
					$new_items[] = $new_item;
				}
				$notes[ $copy_id ] = sprintf( $note, $source_id );
				$map[]             = array( $source_id, 0, $contribution_id, $copy_id );
			}
			$this->add_order_meta( $order_meta );
			Order_Items::insert( $new_items );
			Order_Items::add_notes( $ctx, $notes );
			Id_Map::add( Id_Map::CONTRIBUTION, $map );

			$result->migrated( count( $batch ) );
			return $result;
		}

		/**
		 * One order → contribution DTO, new order record and its items.
		 */
		protected function transform( Order_Record $order, array $item, array $items, array $campaigns, array $rewards, array $reward_meta, array $users, array $titles, $growfund_product, $fund_id ) {
			$ctx         = $this->ctx;
			$product_id  = (int) $item['meta']['_product_id'];
			$campaign_id = $campaigns[ $product_id ];
			$user_id     = isset( $users[ $order->id ] ) ? $users[ $order->id ] : 0;
			$user_info   = $this->user_info( $order );
			$created     = $order->date_created_gmt ? $order->date_created_gmt : $ctx->now();
			$modified    = $order->date_updated_gmt ? $order->date_updated_gmt : $created;
			$actor       = (int) $order->customer_id;
			$shipping    = (float) $order->shipping_total + (float) $order->shipping_tax;
			$method      = $order->payment_method;

			$payment        = new PaymentMethodDTO();
			$payment->name  = $method;
			$payment->label = $order->payment_method_title;
			$payment->type  = in_array( $method, array( 'bacs', 'cheque', 'cod' ), true ) ? PaymentGatewayType::MANUAL : PaymentGatewayType::ONLINE;

			if ( $user_id ) {
				$user_info->id = (string) $user_id;
			}

			// The record as it was: original dates, amounts and statuses, without
			// checkout constraints or events (emails, activities, wallet earnings).
			$common = array(
				'uid'            => growfund_uuid(),
				'campaign_id'    => $campaign_id,
				'user_id'        => $user_id ? $user_id : null,
				'email'          => '' !== $order->billing( 'email' ) ? $order->billing( 'email' ) : null,
				'notes'          => $order->customer_note,
				'transaction_id' => null,
				'payment_engine' => PaymentEngine::WOOCOMMERCE,
				'payment_method' => wp_json_encode( $payment->to_array() ),
				'payment_status' => Growfund::payment_status( $order->status ),
				'is_manual'      => 0,
				'created_at'     => $created,
				'created_by'     => $actor,
				'updated_at'     => $modified,
				'updated_by'     => $actor,
			);

			if ( $ctx->is_donation_mode() ) {
				$dto = CreateDonationDTO::from_array(
					array_merge(
						$common,
						array(
							'fund_id'      => $fund_id,
							'amount'       => Growfund::cents( $order->total ),
							'status'       => Growfund::donation_status( $order->status ),
							'is_anonymous' => 'true' === (string) $order->meta( 'mark_name_anonymous' ) ? 1 : 0,
							'user_info'    => wp_json_encode( DonationDonorDTO::from_array( $user_info->to_array() )->to_array() ),
						)
					)
				);
			} else {
				list( $reward_id, $reward_info ) = $this->reward( $order, $product_id, $rewards, $reward_meta );
				$dto                             = CreatePledgeDTO::from_array(
					array_merge(
						$common,
						array(
							'status'               => Growfund::pledge_status( $order->status ),
							'pledge_option'        => $reward_id ? PledgeOption::WITH_REWARDS : PledgeOption::WITHOUT_REWARDS,
							'reward_id'            => $reward_id ? $reward_id : null,
							'reward_info'          => $reward_id ? $reward_info : null,
							'amount'               => Growfund::cents( (float) $order->total - $shipping ),
							'bonus_support_amount' => 0,
							'shipping_cost'        => Growfund::cents( $shipping ),
							'delivery_option'      => DeliveryOption::HOME_DELIVERY,
							'user_info'            => wp_json_encode( $user_info->to_array() ),
						)
					)
				);
			}

			/* The Growfund-linked copy of the order. Amounts are copied, never recalculated. */
			$copy                       = clone $order;
			$copy->id                   = 0;
			$copy->created_via          = self::CREATED_VIA;
			$copy->order_key            = Order_Items::order_key();
			$copy->date_updated_gmt     = $ctx->now();
			// Not the order's transaction ID, so gateway webhooks for the original
			// payment can never match the copy.
			$copy->transaction_id       = '';
			$copy->recorded             = in_array( $order->status, self::RECORDED_STATUSES, true );
			$copy->meta                 = array();
			$copy->write_meta           = array( array( self::SOURCE_ORDER_META, $order->id ) );
			if ( '' !== $order->transaction_id ) {
				$copy->write_meta[] = array( '_wpcf_source_transaction_id', $order->transaction_id );
			}

			$cart_tax   = (float) $order->cart_tax;
			$line_total = max( 0, (float) $order->total - (float) $order->shipping_total - (float) $order->shipping_tax - $cart_tax );
			$taxes      = isset( $item['meta']['_line_tax_data'] ) ? maybe_unserialize( $item['meta']['_line_tax_data'] ) : null;
			$new_items  = array(
				array(
					'name' => isset( $titles[ $campaign_id ] ) ? $titles[ $campaign_id ] : '',
					'type' => 'line_item',
					'meta' => array(
						array( '_product_id', $growfund_product ),
						array( '_variation_id', 0 ),
						array( '_qty', 1 ),
						array( '_tax_class', '' ),
						array( '_line_subtotal', Order_Items::decimal( $line_total ) ),
						array( '_line_subtotal_tax', Order_Items::decimal( $cart_tax ) ),
						array( '_line_total', Order_Items::decimal( $line_total ) ),
						array( '_line_tax', Order_Items::decimal( $cart_tax ) ),
						array(
							'_line_tax_data',
							// WC_Order_Item_Product::set_taxes() stores "total" before "subtotal".
							array(
								'total'    => is_array( $taxes ) && isset( $taxes['total'] ) ? $taxes['total'] : array(),
								'subtotal' => is_array( $taxes ) && isset( $taxes['subtotal'] ) ? $taxes['subtotal'] : array(),
							),
						),
					),
				),
			);
			foreach ( isset( $items[ $order->id ] ) ? $items[ $order->id ] : array() as $source_item ) {
				if ( 'shipping' === $source_item['type'] ) {
					$new_items[] = $this->copy_item( $source_item, array( 'method_id', 'instance_id', 'cost', 'total_tax', 'taxes' ) );
				} elseif ( 'tax' === $source_item['type'] ) {
					$new_items[] = $this->copy_item( $source_item, array( 'rate_id', 'label', 'compound', 'tax_amount', 'shipping_tax_amount', 'rate_percent' ) );
				}
			}

			return array(
				'dto'   => $dto,
				'copy'  => $copy,
				'items' => $new_items,
			);
		}

		protected function copy_item( array $item, array $keys ) {
			$meta = array();
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $item['meta'] ) ) {
					$meta[] = array( $key, maybe_unserialize( $item['meta'][ $key ] ) );
				}
			}
			return array(
				'name' => $item['name'],
				'type' => $item['type'],
				'meta' => $meta,
			);
		}

		/**
		 * The user_info snapshot Growfund stores with a contribution.
		 *
		 * @return PledgeBackerDTO
		 */
		protected function user_info( Order_Record $order ) {
			$billing  = self::address( $order, 'billing' );
			$shipping = self::address( $order, 'shipping' );
			return PledgeBackerDTO::from_array(
				array(
					'id'                      => $order->customer_id ? (string) $order->customer_id : '',
					'first_name'              => $order->billing( 'first_name' ),
					'last_name'               => $order->billing( 'last_name' ),
					'email'                   => $order->billing( 'email' ),
					'phone'                   => $order->billing( 'phone' ),
					'image'                   => null,
					'shipping_address'        => $shipping,
					'billing_address'         => $billing,
					'is_billing_address_same' => $billing === $shipping,
				)
			);
		}

		protected static function address( Order_Record $order, $type ) {
			$get = function ( $field ) use ( $order, $type ) {
				return 'billing' === $type ? $order->billing( $field ) : $order->shipping( $field );
			};
			return AddressDTO::from_array(
				array(
					'address'   => $get( 'address_1' ),
					'address_2' => $get( 'address_2' ),
					'city'      => $get( 'city' ),
					'state'     => $get( 'state' ),
					'zip_code'  => $get( 'postcode' ),
					'country'   => $get( 'country' ),
				)
			)->only( array( 'address', 'address_2', 'city', 'state', 'zip_code', 'country' ) );
		}

		/**
		 * The Growfund reward the order selected, and its reward_info snapshot
		 * (prepared when the reward was created, kept in the ID map).
		 *
		 * @return array{0: int, 1: string|null}
		 */
		protected function reward( Order_Record $order, $product_id, array $rewards, array $reward_meta ) {
			$selected = Source::json( $order->meta( 'wpneo_selected_reward' ) );
			$raw      = isset( $reward_meta[ $product_id ]['wpneo_reward'] ) ? $reward_meta[ $product_id ]['wpneo_reward'] : '';
			$index    = Source::reward_index( Source::rewards( $raw ), $selected );
			if ( null === $index || ! isset( $rewards[ $product_id ][ $index ] ) ) {
				return array( 0, null );
			}
			$row = $rewards[ $product_id ][ $index ];
			return array( (int) $row->target_id, (string) $row->payload );
		}

		/**
		 * Registered customer, else the user with the billing email, per order.
		 *
		 * @param Order_Record[] $orders Orders.
		 * @return array<int, int> Order ID => user ID.
		 */
		protected function resolve_users( array $orders ) {
			$customer_ids = array();
			$emails       = array();
			foreach ( $orders as $order ) {
				if ( $order->customer_id ) {
					$customer_ids[] = (int) $order->customer_id;
				}
				if ( '' !== $order->billing( 'email' ) ) {
					$emails[] = $order->billing( 'email' );
				}
			}
			$existing = array();
			foreach ( array_chunk( array_values( array_unique( $customer_ids ) ), Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::int_col( 'SELECT ID FROM ' . Db::table( 'users' ) . ' WHERE ID IN (' . Db::id_list( $chunk ) . ')' ) as $id ) {
					$existing[ $id ] = true;
				}
			}
			$by_email = array();
			foreach ( array_chunk( array_values( array_unique( $emails ) ), Db::MAX_ROWS ) as $chunk ) {
				list( $in, $bindings ) = Db::in_list( $chunk, 'e' );
				foreach ( Db::select( 'SELECT ID, user_email FROM ' . Db::table( 'users' ) . " WHERE user_email IN ({$in}) ORDER BY ID ASC", $bindings ) as $row ) {
					$key = strtolower( (string) $row->user_email );
					if ( ! isset( $by_email[ $key ] ) ) {
						$by_email[ $key ] = (int) $row->ID;
					}
				}
			}
			$out = array();
			foreach ( $orders as $id => $order ) {
				if ( $order->customer_id && isset( $existing[ (int) $order->customer_id ] ) ) {
					$out[ $id ] = (int) $order->customer_id;
				} elseif ( isset( $by_email[ strtolower( $order->billing( 'email' ) ) ] ) ) {
					$out[ $id ] = $by_email[ strtolower( $order->billing( 'email' ) ) ];
				}
			}
			return $out;
		}

		/**
		 * @param int[] $campaign_ids Campaign post IDs.
		 * @return array<int, string>
		 */
		protected function campaign_titles( array $campaign_ids ) {
			$out = array();
			if ( ! $campaign_ids ) {
				return $out;
			}
			foreach ( Db::select( 'SELECT ID, post_title FROM ' . Db::table( 'posts' ) . ' WHERE ID IN (' . Db::id_list( $campaign_ids ) . ')' ) as $row ) {
				$out[ (int) $row->ID ] = (string) $row->post_title;
			}
			return $out;
		}

		protected function product_exists( $product_id ) {
			static $cache = array();
			if ( ! isset( $cache[ $product_id ] ) ) {
				$cache[ $product_id ] = (bool) Db::scalar( 'SELECT COUNT(*) FROM ' . Db::table( 'posts' ) . ' WHERE ID = :id AND post_type = :type', array( 'id' => (int) $product_id, 'type' => 'product' ) );
			}
			return $cache[ $product_id ];
		}

		/**
		 * Bulk insert, read back by uid (unique index).
		 *
		 * @return array<string, int> uid => contribution ID.
		 */
		protected function insert_contributions( array $columns, array $rows ) {
			$table = $this->contribution_table();
			Db::insert_rows( $table, $columns, array_values( $rows ) );
			$out = array();
			foreach ( array_chunk( array_keys( $rows ), Db::MAX_ROWS ) as $chunk ) {
				list( $in, $bindings ) = Db::in_list( $chunk, 'u' );
				foreach ( Db::select( 'SELECT ID, uid FROM ' . Db::table( $table ) . " WHERE uid IN ({$in})", $bindings ) as $row ) {
					$out[ (string) $row->uid ] = (int) $row->ID;
				}
			}
			if ( count( $out ) !== count( $rows ) ) {
				throw new Migration_Exception( __( 'Contributions could not be read back after inserting them.', 'wp-crowdfunding' ) );
			}
			return $out;
		}

		protected function add_order_meta( array $rows ) {
			// Through the strategy's meta table: wc_orders_meta (HPOS) or postmeta.
			$table = 0 === strpos( $this->ctx->orders()->key(), 'hpos' ) ? 'wc_orders_meta' : 'postmeta';
			\WPCF\Growfund_Migration\Writers\Meta_Writer::insert( $table, $rows );
		}

		/**
		 * QueryBuilder binds booleans as strings; store them as 0/1.
		 */
		protected static function normalize( array $row ) {
			foreach ( $row as $column => $value ) {
				if ( is_bool( $value ) ) {
					$row[ $column ] = (int) $value;
				} elseif ( is_array( $value ) || is_object( $value ) ) {
					$row[ $column ] = wp_json_encode( $value );
				}
			}
			return $row;
		}

		public function validate() {
			$problems = array();
			$table    = Db::table( $this->contribution_table() );
			$map      = Id_Map::table();
			$progress = $this->ctx->job->step( $this->key() );

			if ( Id_Map::count( Id_Map::CONTRIBUTION ) !== (int) $progress['migrated'] ) {
				$problems[] = __( 'The number of migrated contributions does not match the contributions recorded by the migration.', 'wp-crowdfunding' );
			}
			$missing = (int) Db::scalar(
				"SELECT COUNT(*) FROM {$map} m LEFT JOIN {$table} c ON c.ID = m.target_id WHERE m.entity = :entity AND c.ID IS NULL",
				array( 'entity' => Id_Map::CONTRIBUTION )
			);
			if ( $missing ) {
				/* translators: %d: number of contributions */
				$problems[] = sprintf( __( '%d migrated contributions are missing in Growfund.', 'wp-crowdfunding' ), $missing );
			}
			$unlinked = (int) Db::scalar(
				"SELECT COUNT(*) FROM {$map} m INNER JOIN {$table} c ON c.ID = m.target_id WHERE m.entity = :entity AND ( c.transaction_id IS NULL OR c.transaction_id <> CONCAT(:prefix, m.target_sub) )",
				array(
					'entity' => Id_Map::CONTRIBUTION,
					'prefix' => 'wc_',
				)
			);
			if ( $unlinked ) {
				/* translators: %d: number of contributions */
				$problems[] = sprintf( __( '%d migrated contributions are not linked to their WooCommerce order.', 'wp-crowdfunding' ), $unlinked );
			}
			$copies = $this->ctx->orders()->count_with_meta( self::SOURCE_ORDER_META );
			if ( $copies < Id_Map::count( Id_Map::CONTRIBUTION ) ) {
				$problems[] = __( 'Some migrated contributions have no WooCommerce order.', 'wp-crowdfunding' );
			}
			return $problems;
		}

		public function verification() {
			$progress = $this->ctx->job->step( $this->key() );
			return array(
				'label'    => $this->label(),
				'source'   => Source::count_orders(),
				'migrated' => Id_Map::count( Id_Map::CONTRIBUTION ),
				'skipped'  => (int) $progress['skipped'],
			);
		}
	}
}
