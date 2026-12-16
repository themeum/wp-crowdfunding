<?php

namespace WPCF;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/GrowfundAccounts.php';

if ( ! class_exists( 'WPCF\GrowfundRollback' ) ) {
	/**
	 * Restore point for the WP Crowdfunding -> Growfund migration.
	 *
	 * Growfund's migration rewrites each campaign in place: it deletes all of the campaign's
	 * post meta and changes its post type. It cannot undo that, so we save every campaign
	 * (post row, post meta and term relationships) before the migration starts, and can put
	 * it back afterwards.
	 */
	class GrowfundRollback {

		const TABLE_SUFFIX   = 'wpcf_growfund_snapshot';
		const OPTION_TAKEN   = 'wpcf_growfund_snapshot_taken';
		const MIGRATED_OPTION = 'growfund_is_migrated_from_crowdfunding';
		const SNOOZE_META     = 'wpcf_growfund_rollback_snoozed_until';
		const EXPIRES_OPTION  = 'wpcf_growfund_snapshot_expires';
		const KEEP_DAYS       = 30;

		public function __construct() {
			add_action( 'admin_action_wpcf_rollback_growfund', array( $this, 'handle_rollback' ) );
			add_action( 'admin_action_wpcf_keep_growfund', array( $this, 'handle_keep' ) );
			// A deactivated plugin cannot run a scheduled task, so expired restore points are removed
			// the next time WordPress admin loads while WP Crowdfunding is active (and on uninstall).
			add_action( 'admin_init', array( $this, 'purge_if_expired' ) );
		}

		protected function table() {
			global $wpdb;
			return $wpdb->prefix . self::TABLE_SUFFIX;
		}

		protected function ensure_table() {
			global $wpdb;
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset = $wpdb->get_charset_collate();
			dbDelta( "CREATE TABLE {$this->table()} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				campaign_id bigint(20) unsigned NOT NULL,
				payload longtext NOT NULL,
				PRIMARY KEY  (id),
				KEY campaign_id (campaign_id)
			) $charset;" );
		}

		/** @return array meta_id => original product id, for every item in orders that contain this campaign. */
		protected function order_item_links( $campaign_id ) {
			global $wpdb;
			$items = $wpdb->prefix . 'woocommerce_order_items';
			$meta  = $wpdb->prefix . 'woocommerce_order_itemmeta';

			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT im.meta_id, im.meta_value, oi.order_id, oi.order_item_id
					FROM {$meta} im
					INNER JOIN {$items} oi ON oi.order_item_id = im.order_item_id
					WHERE im.meta_key = '_product_id'
					AND oi.order_id IN (
						SELECT oi2.order_id FROM {$items} oi2
						INNER JOIN {$meta} im2 ON im2.order_item_id = oi2.order_item_id AND im2.meta_key = '_product_id' AND im2.meta_value = %d
					)",
					$campaign_id
				),
				ARRAY_A
			); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$out = array();
			foreach ( (array) $rows as $r ) {
				$out[ (int) $r['meta_id'] ] = array(
					'product'    => (int) $r['meta_value'],
					'order_id'   => (int) $r['order_id'],
					'item_id'    => (int) $r['order_item_id'],
				);
			}
			return $out;
		}

		/**
		 * Growfund remembers how far its migration got. Left over from an earlier attempt, it
		 * makes the next run think everything is already done and silently move nothing.
		 */
		public function reset_growfund_progress() {
			foreach ( array( 'campaign', 'pledge', 'donation' ) as $kind ) {
				delete_option( "growfund_{$kind}_migration_offset" );
				delete_option( "growfund_{$kind}_migration_total" );
			}
		}

		/** An original meta value of a campaign, from the restore point (the live meta may already be rewritten). */
		public function get_snapshot_meta( $campaign_id, $key ) {
			global $wpdb;
			if ( ! $this->has_snapshot() ) {
				return null;
			}
			$json = $wpdb->get_var( $wpdb->prepare( "SELECT payload FROM {$this->table()} WHERE campaign_id = %d", $campaign_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$data = $json ? json_decode( $json, true ) : null;
			foreach ( (array) ( $data['meta'] ?? array() ) as $m ) {
				if ( $m['meta_key'] === $key ) {
					return $m['meta_value'];
				}
			}
			return null;
		}

		public function get_campaign_ids() {
			return $this->campaign_ids();
		}

		protected function campaign_ids() {
			global $wpdb;
			return array_map(
				'intval',
				$wpdb->get_col(
					"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
					INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type'
					INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug = 'crowdfunding'
					WHERE p.post_type = 'product'"
				)
			);
		}

		/** Whether Growfund has already rewritten at least one saved campaign. */
		public function is_touched() {
			global $wpdb;
			if ( ! get_option( self::OPTION_TAKEN ) ) {
				return false;
			}
			return (bool) $wpdb->get_var( "SELECT 1 FROM {$this->table()} s INNER JOIN {$wpdb->postmeta} m ON m.post_id = s.campaign_id AND m.meta_key = 'growfund_goal_type' LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		public function has_snapshot() {
			$this->purge_if_expired();
			return (bool) get_option( self::OPTION_TAKEN );
		}

		/** When the kept restore point is deleted, or 0 if nobody has chosen to stay on Growfund yet. */
		public function expires_at() {
			return (int) get_option( self::EXPIRES_OPTION );
		}

		public function purge_if_expired() {
			$expires = $this->expires_at();
			if ( $expires && time() > $expires ) {
				$this->discard();
			}
		}

		/** Delete the restore point for good. */
		public function discard() {
			global $wpdb;
			delete_option( self::OPTION_TAKEN );
			delete_option( self::EXPIRES_OPTION );
			$wpdb->query( "DROP TABLE IF EXISTS {$this->table()}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			GrowfundAccounts::discard();
		}

		public function is_migrated() {
			return (bool) get_option( self::MIGRATED_OPTION );
		}

		/**
		 * Save every campaign before Growfund touches it. Returns false if it could not be saved,
		 * in which case the migration must not start.
		 */
		public function take_snapshot() {
			global $wpdb;

			// Never overwrite an existing restore point. If an earlier attempt was interrupted, some
			// campaigns may already be rewritten, so a new snapshot would capture the wrong data.
			if ( $this->has_snapshot() ) {
				if ( $this->is_migrated() || $this->is_touched() ) {
					return true;
				}
				// An earlier attempt stopped before changing anything. Its copy may be weeks old, so take a new one.
				$this->discard();
				$this->reset_growfund_progress();
			}

			$this->ensure_table();
			$wpdb->query( "TRUNCATE TABLE {$this->table()}" );

			foreach ( $this->campaign_ids() as $id ) {
				$payload = array(
					'post'  => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A ),
					'meta'  => $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d", $id ), ARRAY_A ),
					'terms' => $wpdb->get_results( $wpdb->prepare( "SELECT term_taxonomy_id, term_order FROM {$wpdb->term_relationships} WHERE object_id = %d", $id ), ARRAY_A ),
					// Growfund re-points every item of a contribution's order at its own internal product,
					// including other items in the same order, so keep the original link of all of them.
					'order_items' => $this->order_item_links( $id ),
				);

				$ok = $wpdb->insert(
					$this->table(),
					array(
						'campaign_id' => $id,
						'payload'     => wp_json_encode( $payload ),
					)
				);

				if ( false === $ok ) {
					return false;
				}
			}

			if ( ! GrowfundAccounts::save() ) {
				return false;
			}

			update_option( self::OPTION_TAKEN, time(), false );
			return true;
		}

		/**
		 * Put every saved campaign back and remove what the migration created.
		 *
		 * @return array|\WP_Error Counts on success.
		 */
		public function rollback() {
			global $wpdb;

			if ( ! $this->has_snapshot() ) {
				return new \WP_Error( 'wpcf_no_snapshot', __( 'No restore point was found.', 'wp-crowdfunding' ) );
			}

			$rows = $wpdb->get_results( "SELECT campaign_id, payload FROM {$this->table()}", ARRAY_A );
			if ( empty( $rows ) ) {
				return new \WP_Error( 'wpcf_empty_snapshot', __( 'The restore point is empty.', 'wp-crowdfunding' ) );
			}

			$restored = 0;
			$ids      = array();
			$taxes    = array();

			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged
			}

			$wpdb->query( 'START TRANSACTION' );

			foreach ( $rows as $row ) {
				$id      = (int) $row['campaign_id'];
				$payload = json_decode( $row['payload'], true );
				if ( empty( $payload['post'] ) ) {
					continue;
				}
				$ids[] = $id;

				// Child posts created by Growfund (rewards, reward items, updates).
				$children = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type LIKE %s",
						$id,
						$wpdb->esc_like( 'growfund_' ) . '%'
					)
				);
				foreach ( $children as $child_id ) {
					wp_delete_post( (int) $child_id, true );
				}

				// Post row.
				$post = $payload['post'];
				unset( $post['ID'] );
				$wpdb->update( $wpdb->posts, $post, array( 'ID' => $id ) );

				// Post meta.
				$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id ) );
				foreach ( $payload['meta'] as $meta ) {
					$wpdb->insert(
						$wpdb->postmeta,
						array(
							'post_id'    => $id,
							'meta_key'   => $meta['meta_key'],
							'meta_value' => $meta['meta_value'],
						)
					);
				}

				// Terms.
				$current = $wpdb->get_col( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id = %d", $id ) );
				$wpdb->delete( $wpdb->term_relationships, array( 'object_id' => $id ) );
				$saved_tt = array();
				foreach ( $payload['terms'] as $term ) {
					$wpdb->insert(
						$wpdb->term_relationships,
						array(
							'object_id'        => $id,
							'term_taxonomy_id' => (int) $term['term_taxonomy_id'],
							'term_order'       => (int) $term['term_order'],
						)
					);
					$saved_tt[] = (int) $term['term_taxonomy_id'];
				}
				$taxes = array_merge( $taxes, $current, $saved_tt );

				// Point every saved order item back at its original product.
				if ( ! empty( $payload['order_items'] ) ) {
					foreach ( $payload['order_items'] as $meta_id => $link ) {
						$wpdb->update(
							$wpdb->prefix . 'woocommerce_order_itemmeta',
							array( 'meta_value' => (int) $link['product'] ),
							array( 'meta_id' => (int) $meta_id, 'meta_key' => '_product_id' )
						);
					}
				}

				// Growfund payment records for this campaign.
				foreach ( array( 'growfund_pledges', 'growfund_donations' ) as $name ) {
					$tbl = $wpdb->prefix . $name;
					if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl ) ) === $tbl ) {
						$wpdb->delete( $tbl, array( 'campaign_id' => $id ) );
					}
				}

				if ( $wpdb->last_error ) {
					$wpdb->query( 'ROLLBACK' );
					return new \WP_Error( 'wpcf_restore_failed', __( 'The rollback could not be completed. Your restore point is still saved; try again.', 'wp-crowdfunding' ) );
				}

				clean_post_cache( $id );
				++$restored;
			}

			$wpdb->query( 'COMMIT' );

			$taxes = array_values( array_unique( array_map( 'intval', $taxes ) ) );
			if ( $taxes ) {
				wp_update_term_count_now( $taxes, 'product_cat' );
				wp_update_term_count_now( $taxes, 'product_tag' );
			}

			// Accounts first: if this is interrupted, the restore point is still there to run again.
			GrowfundAccounts::restore();

			delete_option( self::MIGRATED_OPTION );
			delete_option( self::OPTION_TAKEN );
			delete_option( self::EXPIRES_OPTION );
			delete_transient( 'wpcf_gf_migration_lock' );
			$this->reset_growfund_progress();
			$wpdb->query( "DROP TABLE IF EXISTS {$this->table()}" );
			GrowfundAccounts::discard();

			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients();
			}
			flush_rewrite_rules( false );

			return array( 'restored' => $restored );
		}

		public function handle_rollback() {
			check_admin_referer( 'wpcf_rollback_nonce' );

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to do this.', 'wp-crowdfunding' ) );
			}

			// Growfund has to be off while its data is removed.
			if ( ! function_exists( 'deactivate_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			deactivate_plugins( 'growfund/growfund.php' );

			$result = $this->rollback();

			if ( is_wp_error( $result ) ) {
				wp_die( esc_html( $result->get_error_message() ), '', array( 'back_link' => true ) );
			}

			wp_safe_redirect( add_query_arg( 'wpcf_rolled_back', (int) $result['restored'], admin_url( 'plugins.php' ) ) );
			exit;
		}

		/**
		 * The user decided to stay on Growfund. The restore point is kept for KEEP_DAYS so they can still
		 * change their mind, then it is deleted. They are sent to a congratulations screen; WP Crowdfunding
		 * is switched off once that page has been sent (see MigrateIntoGrowfund::render_page).
		 */
		public function handle_keep() {
			check_admin_referer( 'wpcf_rollback_nonce' );

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to do this.', 'wp-crowdfunding' ) );
			}

			// Never extend the window if they already chose once.
			if ( ! $this->expires_at() ) {
				update_option( self::EXPIRES_OPTION, time() + self::KEEP_DAYS * DAY_IN_SECONDS, false );
			}

			// One-time flag, so the congratulations screen cannot be triggered by just opening a link.
			set_transient( 'wpcf_gf_kept_' . get_current_user_id(), 1, 5 * MINUTE_IN_SECONDS );

			wp_safe_redirect( admin_url( 'admin.php?page=wpcf-migrate-growfund' ) );
			exit;
		}

		/** Whether the "roll back or stay" banner should show on the current admin screen. */
		public function should_show_banner() {
			if ( ! current_user_can( 'manage_options' ) || ! $this->is_migrated() || ! $this->has_snapshot() ) {
				return false;
			}
			if ( (int) get_user_meta( get_current_user_id(), self::SNOOZE_META, true ) > time() ) {
				return false;
			}
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || false !== strpos( $screen->id, 'wpcf-migrate-growfund' ) ) {
				return false; // The migration screen shows these choices itself.
			}
			return 'plugins' === $screen->id || false !== strpos( $screen->id, 'wpcf' );
		}

		/** Shown when WP Crowdfunding is switched on again after a completed migration. */
		public function render_rollback_notice() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			if ( isset( $_GET['wpcf_rolled_back'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$count = absint( $_GET['wpcf_rolled_back'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				printf(
					'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %d: number of campaigns */
							_n( 'Rolled back. %d campaign was restored to WP Crowdfunding.', 'Rolled back. %d campaigns were restored to WP Crowdfunding.', $count, 'wp-crowdfunding' ),
							$count
						)
					)
				);
				return;
			}

			if ( ! $this->should_show_banner() ) {
				return;
			}

			wp_enqueue_style( 'wpcf-migrate-to-growfund-css', WPCF_DIR_URL . 'assets/css/dist/migrate-to-growfund.css', array(), filemtime( WPCF_DIR_PATH . 'assets/css/dist/migrate-to-growfund.css' ) );

			$url = function ( $action ) {
				return htmlspecialchars_decode( wp_nonce_url( add_query_arg( 'action', $action, admin_url() ), 'wpcf_rollback_nonce' ) );
			};
			?>
			<div id="wpcf-gf-rollback-notice" class="wpcf-gf-notice notice notice-info" role="region" aria-labelledby="wpcf-gf-rb-title">
				<span class="wpcf-gf-notice__logo" aria-hidden="true"><img src="<?php echo esc_url( WPCF_DIR_URL . 'assets/images/growfund-logo.svg' ); ?>" alt="" width="28" height="28" /></span>
				<div class="wpcf-gf-notice__body">
					<div class="wpcf-gf-notice__text">
						<h3 id="wpcf-gf-rb-title"><?php esc_html_e( 'Your campaigns now run on Growfund', 'wp-crowdfunding' ); ?></h3>
						<p><?php esc_html_e( 'WP Crowdfunding is switched on again, but your campaigns live in Growfund now. You can still roll back; contributions made on Growfund since the migration are not carried back.', 'wp-crowdfunding' ); ?>
							<?php
							if ( $this->expires_at() ) {
								/* translators: %s: date */
								echo esc_html( sprintf( __( 'Your restore point is kept until %s.', 'wp-crowdfunding' ), date_i18n( get_option( 'date_format' ), $this->expires_at() ) ) );
							}
							?>
						</p>
					</div>
					<div class="wpcf-gf-notice__actions">
						<a class="wpcf-gf-btn wpcf-gf-btn--primary" href="<?php echo esc_url( $url( 'wpcf_keep_growfund' ) ); ?>">
							<span class="dashicons dashicons-yes" aria-hidden="true"></span>
							<?php esc_html_e( 'Stay on Growfund', 'wp-crowdfunding' ); ?>
						</a>
						<a class="wpcf-gf-btn wpcf-gf-btn--ghost" href="<?php echo esc_url( $url( 'wpcf_rollback_growfund' ) ); ?>">
							<span class="dashicons dashicons-backup" aria-hidden="true"></span>
							<?php esc_html_e( 'Roll back', 'wp-crowdfunding' ); ?>
						</a>
						<button type="button" class="wpcf-gf-btn wpcf-gf-btn--ghost" id="wpcf-gf-snooze" data-kind="rollback" data-notice="wpcf-gf-rollback-notice" title="<?php echo esc_attr( sprintf( /* translators: %d: days */ __( 'Hide this for %d days', 'wp-crowdfunding' ), 7 ) ); ?>">
							<span class="dashicons dashicons-clock" aria-hidden="true"></span>
							<?php esc_html_e( 'Remind me later', 'wp-crowdfunding' ); ?>
						</button>
					</div>
				</div>
			</div>
			<?php
		}
	}
}
