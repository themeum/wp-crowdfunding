<?php

namespace WPCF;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPCF\GrowfundRepair' ) ) {
	/**
	 * Fixes what Growfund's own migration gets wrong, using the original campaign data
	 * saved in the restore point. Safe to run more than once.
	 *
	 *  1. "Campaign never ends" campaigns must not get an end date.
	 *  2. Reward limits (e.g. "100 available") must stay limited, not become unlimited.
	 *  3. Campaigns that had already ended (goal reached or date passed) must be marked ended.
	 */
	class GrowfundRepair {

		public function run() {
			global $wpdb;

			$table = $wpdb->prefix . GrowfundRollback::TABLE_SUFFIX;
			$rows  = $wpdb->get_results( "SELECT campaign_id, payload FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$report = array( 'never_end' => 0, 'rewards' => 0, 'ended' => 0 );

			foreach ( (array) $rows as $row ) {
				$id      = (int) $row['campaign_id'];
				$payload = json_decode( $row['payload'], true );
				if ( empty( $payload['meta'] ) || ! in_array( get_post_type( $id ), array( 'product', 'growfund_campaign' ), true ) ) {
					// The post type only changes to growfund_campaign in Growfund's final step, which runs after this.
					continue;
				}

				$orig = array();
				foreach ( $payload['meta'] as $m ) {
					if ( ! isset( $orig[ $m['meta_key'] ] ) ) {
						$orig[ $m['meta_key'] ] = $m['meta_value'];
					}
				}

				$method = isset( $orig['wpneo_campaign_end_method'] ) ? $orig['wpneo_campaign_end_method'] : '';

				// 1. Never-ending campaigns have no end date.
				if ( 'never_end' === $method ) {
					update_post_meta( $id, 'growfund_end_date', '' );
					++$report['never_end'];
				}

				// 2. Reward limits.
				$report['rewards'] += $this->fix_reward_limits( $id, $orig );

				// 3. Already-ended campaigns.
				if ( $this->was_ended( $id, $method, $orig ) ) {
					update_post_meta( $id, 'growfund_is_ended', 1 );
					++$report['ended'];
				}

				clean_post_cache( $id );
			}

			return $report;
		}

		protected function fix_reward_limits( $campaign_id, $orig ) {
			$old = isset( $orig['wpneo_reward'] ) ? json_decode( $orig['wpneo_reward'], true ) : array();
			if ( empty( $old ) || ! is_array( $old ) ) {
				return 0;
			}
			$old = array_values( $old );

			$meta = get_post_meta( $campaign_id, 'growfund_rewards', true );
			$meta = is_array( $meta ) ? array_values( $meta ) : array();

			// Reward posts were inserted in the same order as the rewards.
			$posts = get_posts(
				array(
					'post_type'      => 'growfund_reward',
					'post_parent'    => $campaign_id,
					'post_status'    => 'any',
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			);

			$fixed = 0;
			foreach ( $old as $i => $reward ) {
				$limit = isset( $reward['wpneo_rewards_item_limit'] ) ? (int) $reward['wpneo_rewards_item_limit'] : 0;
				if ( $limit < 1 ) {
					continue;
				}
				if ( isset( $meta[ $i ] ) ) {
					$meta[ $i ]['quantity_type'] = 'limited';
					$meta[ $i ]['quantity_limit'] = $limit;
					$meta[ $i ]['quantity']       = $limit;
				}
				if ( isset( $posts[ $i ] ) ) {
					update_post_meta( $posts[ $i ], 'growfund_quantity_type', 'limited' );
					update_post_meta( $posts[ $i ], 'growfund_quantity_limit', $limit );
				}
				++$fixed;
			}

			if ( $fixed ) {
				update_post_meta( $campaign_id, 'growfund_rewards', $meta );
			}
			return $fixed;
		}

		/** Same rule WP Crowdfunding used to decide a campaign is closed. */
		protected function was_ended( $campaign_id, $method, $orig ) {
			if ( ! in_array( $method, array( 'target_goal', 'target_date', 'target_goal_and_date' ), true ) ) {
				return false;
			}

			global $wpdb;
			$goal   = isset( $orig['_nf_funding_goal'] ) ? (float) $orig['_nf_funding_goal'] : 0;
			$tbl    = $wpdb->prefix . 'growfund_pledges';
			$raised = 0;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl ) ) === $tbl ) {
				// Growfund stores money in minor units (x100).
				$raised = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$tbl} WHERE campaign_id = %d AND status = 'completed'", $campaign_id ) ) / 100; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}

			if ( $goal > 0 && $raised >= $goal ) {
				return true;
			}

			if ( in_array( $method, array( 'target_date', 'target_goal_and_date' ), true ) ) {
				$end = isset( $orig['_nf_duration_end'] ) ? strtotime( $orig['_nf_duration_end'] ) : false;
				if ( $end && ( $end + 86399 ) <= time() ) {
					return true;
				}
			}
			return false;
		}
	}
}
