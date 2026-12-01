<?php
/**
 * Creates the Growfund-linked copy of a WP Crowdfunding order.
 *
 * The original order is only read. The copy is built through the WooCommerce
 * order API (so it works on every WooCommerce version and with HPOS on or off)
 * and is linked to its contribution exactly like an order placed through
 * Growfund's own checkout:
 *
 *  - its only line item is Growfund's internal product,
 *  - order meta and item meta `growfund_contribution_id` hold the contribution ID,
 *  - the contribution's transaction_id is 'wc_{order_id}'.
 *
 * With that in place Growfund keeps the contribution in sync when the order's
 * status changes later.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Order_Writer' ) ) {

	class Order_Writer {

		const CREATED_VIA = 'wpcf-growfund-migration';

		/**
		 * @param \WC_Order              $source          Original order (read only).
		 * @param \WC_Order_Item_Product $source_item     The crowdfunding line item.
		 * @param int                    $contribution_id Growfund contribution ID.
		 * @param string                 $item_name       Line item name (campaign title).
		 * @return \WC_Order The new order.
		 * @throws \RuntimeException When the order cannot be created.
		 */
		public static function create( \WC_Order $source, \WC_Order_Item_Product $source_item, $contribution_id, $item_name ) {
			$product_id = Growfund::wc_product_id();
			if ( ! $product_id ) {
				throw new \RuntimeException( esc_html__('Growfund\'s WooCommerce product is missing.', 'wp-crowdfunding') );
			}

			$order = new \WC_Order();

			$order->set_created_via( self::CREATED_VIA );
			$order->set_customer_id( $source->get_customer_id() );
			$order->set_currency( $source->get_currency() );
			$order->set_prices_include_tax( $source->get_prices_include_tax() );
			$order->set_payment_method( $source->get_payment_method() );
			$order->set_payment_method_title( $source->get_payment_method_title() );
			$order->set_customer_note( $source->get_customer_note() );
			$order->set_customer_ip_address( $source->get_customer_ip_address() );
			$order->set_customer_user_agent( $source->get_customer_user_agent() );
			$order->set_address( $source->get_address( 'billing' ), 'billing' );
			$order->set_address( $source->get_address( 'shipping' ), 'shipping' );
			$order->set_date_created( $source->get_date_created() ? $source->get_date_created()->getTimestamp() : time() );
			if ( $source->get_date_paid() ) {
				$order->set_date_paid( $source->get_date_paid()->getTimestamp() );
			}
			if ( $source->get_date_completed() ) {
				$order->set_date_completed( $source->get_date_completed()->getTimestamp() );
			}

			// The amounts are copied, never recalculated, so the totals match the original.
			$shipping_total = (float) $source->get_shipping_total();
			$shipping_tax   = (float) $source->get_shipping_tax();
			$cart_tax       = (float) $source->get_cart_tax();
			$total          = (float) $source->get_total();
			$line_total     = max( 0, $total - $shipping_total - $shipping_tax - $cart_tax );

			$item = new \WC_Order_Item_Product();
			$item->set_props(
				array(
					'product_id'   => $product_id,
					'variation_id' => 0,
					'quantity'     => 1,
					'name'         => $item_name,
					'subtotal'     => wc_format_decimal( $line_total ),
					'total'        => wc_format_decimal( $line_total ),
					'subtotal_tax' => wc_format_decimal( $cart_tax ),
					'total_tax'    => wc_format_decimal( $cart_tax ),
					'taxes'        => $source_item->get_taxes(),
				)
			);
			$item->add_meta_data( Growfund::key( 'contribution_id' ), $contribution_id, true );
			$order->add_item( $item );

			foreach ( $source->get_items( 'shipping' ) as $source_shipping ) {
				if ( ! $source_shipping instanceof \WC_Order_Item_Shipping ) {
					continue;
				}
				$shipping = new \WC_Order_Item_Shipping();
				$shipping->set_props(
					array(
						'method_title' => $source_shipping->get_method_title(),
						'method_id'    => $source_shipping->get_method_id(),
						'instance_id'  => $source_shipping->get_instance_id(),
						'total'        => wc_format_decimal( $source_shipping->get_total() ),
						'taxes'        => $source_shipping->get_taxes(),
					)
				);
				$order->add_item( $shipping );
			}

			foreach ( $source->get_items( 'tax' ) as $source_tax ) {
				if ( ! $source_tax instanceof \WC_Order_Item_Tax ) {
					continue;
				}
				$tax = new \WC_Order_Item_Tax();
				$tax->set_props(
					array(
						'rate_id'            => $source_tax->get_rate_id(),
						'label'              => $source_tax->get_label(),
						'compound'           => $source_tax->get_compound(),
						'tax_total'          => $source_tax->get_tax_total(),
						'shipping_tax_total' => $source_tax->get_shipping_tax_total(),
					)
				);
				$tax->set_rate_code( $source_tax->get_rate_code() );
				$order->add_item( $tax );
			}

			$order->set_shipping_total( wc_format_decimal( $shipping_total ) );
			$order->set_shipping_tax( wc_format_decimal( $shipping_tax ) );
			$order->set_cart_tax( wc_format_decimal( $cart_tax ) );
			$order->set_discount_total( wc_format_decimal( $source->get_discount_total() ) );
			$order->set_discount_tax( wc_format_decimal( $source->get_discount_tax() ) );
			$order->set_total( wc_format_decimal( $total ) );

			$order->update_meta_data( Growfund::key( 'contribution_id' ), $contribution_id );
			$order->update_meta_data( '_wpcf_source_order_id', $source->get_id() );
			// Not set as the order's transaction ID, so payment gateway webhooks
			// for the original payment can never match this copy.
			if ( $source->get_transaction_id() ) {
				$order->update_meta_data( '_wpcf_source_transaction_id', $source->get_transaction_id() );
			}

			// Saved as pending first. The final status is applied in finish(), after
			// the refunds are copied: saving straight to "refunded" would make
			// WooCommerce create an automatic full refund of its own.
			$order->set_status( 'pending' );
			$order_id = $order->save();

			if ( ! $order_id ) {
				throw new \RuntimeException( esc_html__('WooCommerce could not save the new order.', 'wp-crowdfunding') );
			}

			return $order;
		}

		/**
		 * Copy refunds and finish the order. Runs after the contribution's
		 * transaction_id points at the new order, so any status sync Growfund
		 * performs lands on the right contribution.
		 *
		 * @param \WC_Order $source Original order.
		 * @param \WC_Order $order  New order.
		 * @return void
		 * @throws \RuntimeException When a refund cannot be created.
		 */
		public static function finish( \WC_Order $source, \WC_Order $order ) {
			$status  = $source->get_status();
			$refunds = array_reverse( $source->get_refunds() ); // Oldest first.

			foreach ( $refunds as $source_refund ) {
				$refund = wc_create_refund(
					array(
						'order_id'       => $order->get_id(),
						'amount'         => wc_format_decimal( $source_refund->get_amount() ),
						'reason'         => $source_refund->get_reason(),
						'refund_payment' => false,
						'restock_items'  => false,
					)
				);
				if ( is_wp_error( $refund ) ) {
					throw new \RuntimeException( esc_html__('Refund copy failed: ', 'wp-crowdfunding') . esc_html($refund->get_error_message()) );
				}
				if ( $source_refund->get_date_created() ) {
					$refund->set_date_created( $source_refund->get_date_created()->getTimestamp() );
				}
				$refund->set_refunded_by( $source_refund->get_refunded_by() );
				$refund->save();
			}

			$order = wc_get_order( $order->get_id() );
			if ( ! $order ) {
				throw new \RuntimeException( esc_html__('The new order disappeared while it was being created.', 'wp-crowdfunding') );
			}

			// Apply the original status. The transition stamps "paid" and
			// "completed" dates with the current time, so restore the original ones.
			if ( $order->get_status() !== $status ) {
				$order->set_status( $status );
				$order->save();
			}
			$order->set_date_paid( $source->get_date_paid() ? $source->get_date_paid()->getTimestamp() : null );
			$order->set_date_completed( $source->get_date_completed() ? $source->get_date_completed()->getTimestamp() : null );
			$order->save();

			if ( $order ) {
				/* translators: %d: original order ID */
				$order->add_order_note( sprintf( __( 'Migrated from WP Crowdfunding order #%d.', 'wp-crowdfunding' ), $source->get_id() ), 0, false );
			}
		}
	}
}
