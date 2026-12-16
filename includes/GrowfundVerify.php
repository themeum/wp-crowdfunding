<?php

namespace WPCF;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPCF\GrowfundVerify' ) ) {
	/**
	 * Checks the migrated data against what the restore point says it started from.
	 * Counts alone only catch missing rows, so this also compares each campaign's goal and
	 * the amount raised. If anything differs the migration stops before Growfund's final
	 * step, and the user is offered a rollback.
	 */
	class GrowfundVerify {

		/** Order statuses Growfund migrates as contributions. */
		const STATUSES = array( 'completed', 'processing', 'on-hold', 'pending', 'cancelled', 'refunded', 'failed' );

		/** Plain-text price: strips tags and decodes entities such as the currency symbol. */
		public function money( $amount ) {
			return trim( html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' ) );
		}

		/** Contributions per campaign, worked out from the saved order links. */
		protected function expected( array $rows, array &$problems ) {
			$campaigns = array_map( 'intval', wp_list_pluck( $rows, 'campaign_id' ) );
			$orders    = array();
			foreach ( $rows as $row ) {
				$payload = json_decode( $row['payload'], true );
				foreach ( (array) $payload['order_items'] as $link ) {
					if ( in_array( (int) $link['product'], $campaigns, true ) ) {
						$orders[ (int) $link['order_id'] ][ (int) $link['item_id'] ] = (int) $link['product'];
					}
				}
			}

			$expected = array();
			foreach ( $orders as $order_id => $items ) {
				$order = wc_get_order( $order_id );
				if ( ! $order || ! in_array( $order->get_status(), self::STATUSES, true ) ) {
					continue;
				}
				ksort( $items );
				if ( count( array_unique( $items ) ) > 1 ) {
					/* translators: %d: order number */
					$problems[] = sprintf( __( 'Order #%d backs more than one campaign, and Growfund can only move one of them.', 'wp-crowdfunding' ), $order_id );
				}
				$id = reset( $items );
				if ( ! isset( $expected[ $id ] ) ) {
					$expected[ $id ] = array( 'count' => 0, 'raised' => 0.0 );
				}
				++$expected[ $id ]['count'];
				if ( 'completed' === $order->get_status() ) {
					$expected[ $id ]['raised'] += (float) $order->get_total();
				}
			}
			return $expected;
		}

		/** @return array{ok:bool,campaigns:int,contributions:int,raised:float,problems:string[]} */
		public function run() {
			global $wpdb;

			$table  = $wpdb->prefix . GrowfundRollback::TABLE_SUFFIX;
			$rows   = $wpdb->get_results( "SELECT campaign_id, payload FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$pledge = $wpdb->prefix . ( get_option( 'growfund_is_donation_mode' ) ? 'growfund_donations' : 'growfund_pledges' );

			$result = array( 'ok' => true, 'campaigns' => 0, 'contributions' => 0, 'raised' => 0.0, 'problems' => array() );

			$expected = $this->expected( (array) $rows, $result['problems'] );

			foreach ( (array) $rows as $row ) {
				$id      = (int) $row['campaign_id'];
				$payload = json_decode( $row['payload'], true );
				$title   = isset( $payload['post']['post_title'] ) ? $payload['post']['post_title'] : '#' . $id;

				$orig = array();
				foreach ( (array) $payload['meta'] as $m ) {
					if ( ! isset( $orig[ $m['meta_key'] ] ) ) {
						$orig[ $m['meta_key'] ] = $m['meta_value'];
					}
				}

				// Expected, from the restore point. Growfund makes one contribution per order, for the order
				// total (tax, shipping and fees included), credited to the order's first campaign.
				$exp_count = isset( $expected[ $id ] ) ? $expected[ $id ]['count'] : 0;
				$exp_raised = isset( $expected[ $id ] ) ? $expected[ $id ]['raised'] : 0.0;
				$exp_goal  = isset( $orig['_nf_funding_goal'] ) ? (float) $orig['_nf_funding_goal'] : 0.0;

				// Actual, from Growfund (money is stored in minor units, x100).
				$act_count  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$pledge} WHERE campaign_id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$act_raised = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$pledge} WHERE campaign_id = %d AND status = 'completed'", $id ) ) / 100; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$act_goal   = (float) get_post_meta( $id, 'growfund_goal_amount', true ) / 100;

				if ( $act_count !== $exp_count ) {
					$result['problems'][] = sprintf(
						/* translators: 1: campaign, 2: expected, 3: found */
						__( '%1$s: expected %2$d contributions, found %3$d.', 'wp-crowdfunding' ),
						$title,
						$exp_count,
						$act_count
					);
				}
				if ( abs( $act_raised - $exp_raised ) > 0.01 ) {
					$result['problems'][] = sprintf(
						/* translators: 1: campaign, 2: expected amount, 3: found amount */
						__( '%1$s: expected %2$s raised, found %3$s.', 'wp-crowdfunding' ),
						$title,
						$this->money( $exp_raised ),
						$this->money( $act_raised )
					);
				}
				if ( $exp_goal > 0 && abs( $act_goal - $exp_goal ) > 0.01 ) {
					$result['problems'][] = sprintf(
						/* translators: 1: campaign, 2: expected goal, 3: found goal */
						__( '%1$s: expected a goal of %2$s, found %3$s.', 'wp-crowdfunding' ),
						$title,
						$this->money( $exp_goal ),
						$this->money( $act_goal )
					);
				}

				++$result['campaigns'];
				$result['contributions'] += $act_count;
				$result['raised']        += $act_raised;
			}

			$result['ok'] = empty( $result['problems'] );
			return $result;
		}
	}
}
