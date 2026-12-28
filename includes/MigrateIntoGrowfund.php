<?php

namespace WPCF;

defined( 'ABSPATH' ) || exit;

use WPCF\Growfund_Migration\Dormant;
use WPCF\Growfund_Migration\Migration;
use WPCF\Growfund_Migration\Migration_Controller;
use WPCF\Growfund_Migration\Removal;
use WPCF\Growfund_Migration\EraseCrowdfundingData;

if ( ! class_exists( 'WPCF\MigrateIntoGrowfund' ) ) {
	/**
	 * The screens for moving to Growfund: the Plugins-page banner and a full-screen page.
	 * The migration itself is done by includes/growfund-migration/, over its AJAX actions.
	 */
	class MigrateIntoGrowfund {

		const PAGE_SLUG   = 'wpcf-migrate-growfund';
		const HOME_SLUG   = 'wpcf-home';
		const UNDO_SLUG   = 'wpcf-gf-undo';
		const SNOOZE_META = 'wpcf_growfund_notice_snoozed_until';
		const SNOOZE_DAYS = 7;
		const RUNNING     = 'wpcf_gf_migrating';
		const KEEPING     = 'wpcf-old-data';
		const OLD_DATA    = 'wpcf_gf_has_old_data';

		public function __construct() {
			require_once __DIR__ . '/GrowfundCleanupGuard.php';
			new GrowfundCleanupGuard();
			add_filter( 'woocommerce_is_purchasable', array( $this, 'pause_pledging' ), 99, 2 );
			add_action( 'admin_init', array( $this, 'mark_running' ) );
			add_action( 'add_option_' . Migration::COMPLETED_OPTION, array( $this, 'on_completed' ) );
			add_action( 'update_option_' . Migration::COMPLETED_OPTION, array( $this, 'on_completed' ) );
			add_filter( 'plugin_action_links_' . WPCF_BASENAME, array( $this, 'action_links' ) );
			add_action( 'admin_menu', array( $this, 'register_page' ), 99 );
			add_action( 'admin_menu', array( $this, 'register_housekeeping' ), 100 );
			add_action( 'admin_head', array( $this, 'hide_submenu' ) );
			// The old data has a screen of its own, so drop the settings tab the migration adds.
			add_filter( 'wpcf_settings_panel_tabs', array( $this, 'remove_settings_tab' ), 99 );
			add_filter( 'admin_body_class', array( $this, 'body_class' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
			add_action( 'wp_ajax_wpcf_gf_snooze', array( $this, 'ajax_snooze' ) );
		}

		public function page_url() {
			return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		}

		protected function img( $name ) {
			return WPCF_DIR_URL . 'assets/images/migration/' . $name;
		}

		protected function is_migration_screen() {
			$screen = get_current_screen();
			return $screen && false !== strpos( $screen->id, self::PAGE_SLUG );
		}

		/**
		 * Growfund builds its URL rules when it is activated, before its campaign type exists. Clear them
		 * once the migration has finished, so WordPress rebuilds them and campaign pages can be found.
		 */
		public function on_completed() {
			delete_option( 'rewrite_rules' );

			// The add-on calls into this plugin, which stops loading from the next request.
			$pro = 'wp-crowdfunding-pro/wp-crowdfunding-pro.php';
			if ( current_user_can( 'activate_plugins' ) && is_plugin_active( $pro ) ) {
				deactivate_plugins( $pro );
				update_option( Dormant::PRO_OPTION, 1, false );
			}
		}

		/* ---------- Pledging pause ---------- */

		/** Each migration request keeps the pause alive; it lapses by itself if the page is closed. */
		public function mark_running() {
			$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only extends a pause; the action itself is verified by its handler.
			if ( 0 === strpos( $action, 'wpcf_gf_removal_' ) || 0 === strpos( $action, 'wpcf_gf_migration_' ) ) {
				delete_transient( self::OLD_DATA );
			}
			if ( wp_doing_ajax() && current_user_can( 'manage_options' ) && in_array( $action, array( 'wpcf_gf_migration_start', 'wpcf_gf_migration_resume', 'wpcf_gf_migration_batch', 'wpcf_gf_migration_retry' ), true ) ) {
				set_transient( self::RUNNING, 1, 2 * MINUTE_IN_SECONDS );
			}
		}

		public function pause_pledging( $purchasable, $product ) {
			if ( $purchasable && 'crowdfunding' === $product->get_type() && get_transient( self::RUNNING ) && ! Migration::is_completed() ) {
				return false;
			}
			return $purchasable;
		}

		/* ---------- Data for the screens ---------- */

		/** @return array{campaigns:int,rewards:int,contributions:int} */
		protected function counts() {
			global $wpdb;
			$ids = $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE p.post_type = 'product' AND p.post_status <> 'auto-draft' AND tt.taxonomy = 'product_type' AND t.slug = 'crowdfunding'" );

			$rewards       = 0;
			$contributions = 0;
			foreach ( $ids as $id ) {
				$data     = json_decode( (string) get_post_meta( $id, 'wpneo_reward', true ), true );
				$rewards += is_array( $data ) ? count( $data ) : 0;
			}
			if ( $ids ) {
				$list          = implode( ',', array_map( 'absint', $ids ) );
				$contributions = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT oi.order_id) FROM {$wpdb->prefix}woocommerce_order_items oi INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta im ON im.order_item_id = oi.order_item_id AND im.meta_key = '_product_id' AND im.meta_value IN ($list)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}

			return array(
				'campaigns'     => count( $ids ),
				'rewards'       => $rewards,
				'contributions' => $contributions,
			);
		}

        /**
         * The Growfund mode that fits this site, so the owner does not have to choose.
         * Rewards only exist in reward-based mode; without any, a Growfund that is already
         * set up keeps its mode, and a new one is set up for donations.
         *
         * @return string 'pledge' or 'donation'.
         */
        protected function detect_mode() {
            global $wpdb;

            $rewards = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'wpneo_reward' AND meta_value <> ''" );
            foreach ( $rewards as $value ) {
                foreach ( (array) json_decode( $value, true ) as $reward ) {
                    // Saving a campaign can leave an empty reward row behind; only a priced one counts.
                    if ( ! empty( $reward['wpneo_rewards_pladge_amount'] ) ) {
                        return 'pledge';
                    }
                }
            }

            if ( get_option( 'growfund_is_onboarding_completed' ) ) {
                return get_option( 'growfund_is_donation_mode' ) ? 'donation' : 'pledge';
            }

            return 'donation';
        }

		/* ---------- Growfund plugin (used by the migration's setup request) ---------- */

        /**
         * @return bool Whether Growfund is active.
         */
        public static function activate_growfund_plugin()
        {
            $result = activate_plugin( \WPCF\Growfund_Migration\Growfund::PLUGIN );

            if ( is_wp_error( $result ) ) {
                return false;
            }

            // Growfund redirects to its own onboarding right after activation;
            // the migration takes care of onboarding, so stay in WP Crowdfunding.
            // activate_plugin() included Growfund's file, so its autoloader
            // (and the TransientKeys constant behind this alias) is available.
            if ( class_exists( '\Growfund\Constants\TransientKeys' ) ) {
                delete_transient( \WPCF\Growfund_Migration\Growfund::TRANSIENT_ACTIVATED_REDIRECT );
            }

            return true;
        }

        /**
         * @return bool Whether Growfund is installed.
         */
        public static function install_growfund_plugin() {
			
			// request_filesystem_credentials() & co. are only loaded on full admin
			// screens; admin-action and AJAX requests need them included.
			include_once ABSPATH . 'wp-admin/includes/file.php';
			include_once ABSPATH . 'wp-admin/includes/misc.php';
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
			include_once ABSPATH . 'wp-admin/includes/plugin-install.php';
			include_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

			if ( ! class_exists( 'Plugin_Upgrader' ) ) {
				include_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
			}

            if ( !class_exists('Automatic_Upgrader_Skin')) {
                include_once ABSPATH . 'wp-admin/includes/class-automatic-upgrader-skin.php';
            }

			$plugin = 'growfund';

			$api = plugins_api(
				'plugin_information',
				array(
					'slug'   => $plugin,
					'fields' => array(
						'short_description' => false,
						'sections'          => false,
						'requires'          => false,
						'rating'            => false,
						'ratings'           => false,
						'downloaded'        => false,
						'last_updated'      => false,
						'added'             => false,
						'tags'              => false,
						'compatibility'     => false,
						'homepage'          => false,
						'donate_link'       => false,
					),
				)
			);

			if ( is_wp_error( $api ) || empty( $api->download_link ) ) {
				return false;
			}

			$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin());
			$result   = $upgrader->install( $api->download_link );

            return true === $result && \WPCF\Growfund_Migration\Growfund::is_installed();
		}

		/* ---------- Menu and assets ---------- */

		public function register_page() {
			// The plugin's home: where the sidebar link lands. Gone once the site is on Growfund.
			if ( ! Migration::is_completed() ) {
				add_submenu_page(
					'wpcf-crowdfunding',
					__( 'WP Crowdfunding', 'wp-crowdfunding' ),
					__( 'Home', 'wp-crowdfunding' ),
					'manage_options',
					self::HOME_SLUG,
					array( $this, 'render_home' )
				);
			}

			// Not listed in the menu: it is reached from Home, the banner and the plugin links.
			add_submenu_page(
				'options.php',
				__( 'Migrate to Growfund', 'wp-crowdfunding' ),
				__( 'Migrate to Growfund', 'wp-crowdfunding' ),
				'manage_options',
				self::PAGE_SLUG,
				array( $this, 'render_page' )
			);

			// Home first. WordPress sends the top-level menu link to the first submenu item,
			// so this is also where "WP Crowdfunding" in the sidebar lands.
			global $submenu;
			if ( ! empty( $submenu['wpcf-crowdfunding'] ) ) {
				foreach ( $submenu['wpcf-crowdfunding'] as $i => $item ) {
					if ( self::HOME_SLUG === $item[2] ) {
						unset( $submenu['wpcf-crowdfunding'][ $i ] );
						array_unshift( $submenu['wpcf-crowdfunding'], $item );
						break;
					}
				}
			}
		}

		/* ---------- Delete old data ---------- */

		/**
		 * Offered once the migration has finished. Owners check their campaigns in Growfund first,
		 * then come here to bring over anything added since, and to remove the old data.
		 */
		public function register_housekeeping() {
			if ( ! GrowfundCleanupGuard::allowed() || ! class_exists( '\Growfund\QueryBuilder' ) ) {
				return;
			}
			if ( ! Migration::is_completed() ) {
				// A migration that stopped part way can be undone from an unlisted screen.
				if ( Migration::has_run() ) {
					add_submenu_page( 'options.php', __( 'Undo the migration', 'wp-crowdfunding' ), __( 'Undo the migration', 'wp-crowdfunding' ), 'manage_options', self::UNDO_SLUG, array( $this, 'render_undo' ) );
				}
				return;
			}
			add_menu_page(
				__( 'Delete old data', 'wp-crowdfunding' ),
				__( 'WP Crowdfunding', 'wp-crowdfunding' ),
				'manage_options',
				self::KEEPING,
				array( $this, 'render_housekeeping' ),
				WPCF_DIR_URL . 'assets/images/menu-icon.svg',
				81
			);
			add_action( 'admin_head', array( $this, 'housekeeping_menu_style' ) );
		}

		/**
		 * Same look as the regular "WP Crowdfunding" menu item: label on one line, icon level with it.
		 */
		public function housekeeping_menu_style() {
			echo '<style>#adminmenu .toplevel_page_' . esc_attr( self::KEEPING ) . ' .wp-menu-name{white-space:nowrap;letter-spacing:-.01em;padding-right:4px}#adminmenu .toplevel_page_' . esc_attr( self::KEEPING ) . ' .wp-menu-image img{opacity:1;width:20px;height:20px;padding:7px 0 0;box-sizing:content-box}</style>';
		}

		public function action_links( $links ) {
			if ( Migration::is_completed() && GrowfundCleanupGuard::allowed() ) {
				array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::KEEPING ) ) . '">' . esc_html__( 'Delete old data', 'wp-crowdfunding' ) . '</a>' );
			}
			return $links;
		}

		public function render_housekeeping() {
			EraseCrowdfundingData::enqueue_assets();
			wp_enqueue_style( 'wpcf-gf-housekeeping', WPCF_DIR_URL . 'assets/css/dist/growfund-housekeeping.css', array(), wpcf_asset_version( 'assets/css/dist/growfund-housekeeping.css' ) );
			include WPCF_DIR_PATH . 'includes/views/growfund-housekeeping.php';
		}

		public function render_undo() {
			EraseCrowdfundingData::enqueue_assets();
			wp_enqueue_style( 'wpcf-gf-housekeeping', WPCF_DIR_URL . 'assets/css/dist/growfund-housekeeping.css', array(), wpcf_asset_version( 'assets/css/dist/growfund-housekeeping.css' ) );
			include WPCF_DIR_PATH . 'includes/views/growfund-undo.php';
		}

		public function remove_settings_tab( $tabs ) {
			unset( $tabs[ EraseCrowdfundingData::TAB ] );
			return $tabs;
		}

		public function body_class( $classes ) {
			return $this->is_migration_screen() ? $classes . ' wpcf-gf-wizard-page' : $classes;
		}

		public function enqueue() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			$screen = get_current_screen();
			if ( ! self::is_notice_screen( $screen ) ) {
				return;
			}
			wp_enqueue_style( 'wpcf-gf-screens', WPCF_DIR_URL . 'assets/css/dist/migrate-wizard.css', array( 'dashicons' ), wpcf_asset_version( 'assets/css/dist/migrate-wizard.css' ) );
			wp_enqueue_script( 'wpcf-gf-screens', WPCF_DIR_URL . 'assets/js/dist/migrate-to-growfund.min.js', array(), wpcf_asset_version( 'assets/js/dist/migrate-to-growfund.min.js' ), true );
			wp_localize_script(
				'wpcf-gf-screens',
				'wpcfGrowfund',
				array(
					'ajaxUrl'     => admin_url( 'admin-ajax.php?referer=wp-crowdfunding' ),
					'nonce'       => wp_create_nonce( Migration_Controller::NONCE ),
					'snoozeNonce' => wp_create_nonce( 'wpcf_gf_snooze' ),
					'i18n'        => array(
						'working'    => __( 'Working…', 'wp-crowdfunding' ),
						'stopped'    => __( 'Stopped here', 'wp-crowdfunding' ),
						'of'         => __( 'of', 'wp-crowdfunding' ),
						'skipped'    => __( 'skipped', 'wp-crowdfunding' ),
						'network'    => __( 'The connection was lost. Check your internet and try again.', 'wp-crowdfunding' ),
						'server'     => __( 'Your server returned an unexpected response. Try again.', 'wp-crowdfunding' ),
						'attention'  => __( 'Some records could not be moved.', 'wp-crowdfunding' ),
						/* translators: %d: number of contributions */
						'modeSwitch' => __( 'Growfund already holds %d contributions that this setup would hide. Continue?', 'wp-crowdfunding' ),
						'copy'       => __( 'Copy details', 'wp-crowdfunding' ),
						'copied'     => __( 'Copied', 'wp-crowdfunding' ),
					),
				)
			);
		}

		public function ajax_snooze() {
			check_ajax_referer( 'wpcf_gf_snooze', 'nonce' );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array(), 403 );
			}
			update_user_meta( get_current_user_id(), self::SNOOZE_META, time() + self::SNOOZE_DAYS * DAY_IN_SECONDS );
			wp_send_json_success();
		}

		/* ---------- Banner ---------- */

		/**
		 * Screens that show the banner: the Dashboard, Plugins and WP Crowdfunding's own.
		 *
		 * @param \WP_Screen|null $screen Current screen.
		 */
		protected static function is_notice_screen( $screen ) {
			return $screen && false === strpos( $screen->id, self::HOME_SLUG ) && false === strpos( $screen->id, self::UNDO_SLUG ) && ( in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) || false !== strpos( $screen->id, 'wpcf' ) );
		}

		public function maybe_render_admin_notice() {
			$screen = get_current_screen();
			if ( ! current_user_can( 'manage_options' ) || ! $screen || $this->is_migration_screen() || ! EraseCrowdfundingData::should_show_notice() ) {
				return;
			}
			if ( ! self::is_notice_screen( $screen ) ) {
				return;
			}
			// A run that was started is always offered, so it can be finished.
			if ( ! Migration::has_run() && (int) get_user_meta( get_current_user_id(), self::SNOOZE_META, true ) > time() ) {
				return;
			}
			$this->render_admin_notice();
		}

		protected function render_admin_notice() {
?>
			<div id="wpcf-gf-notice" class="wpcf-gf-notice wpcf-gf-notice--promo notice notice-info" role="region" aria-labelledby="wpcf-gf-notice-title">
				<div class="wpcf-gf-notice__body">
					<div class="wpcf-gf-notice__text">
						<h3 id="wpcf-gf-notice-title"><?php esc_html_e( 'WP Crowdfunding is now Growfund', 'wp-crowdfunding' ); ?></h3>
						<p>
							<?php esc_html_e( 'As part of our rebranding, all future development and updates will continue under Growfund. WP Crowdfunding will no longer receive updates.', 'wp-crowdfunding' ); ?>
						</p>
						<p>
							<?php esc_html_e( 'Easily migrate your existing campaigns and contributions to Growfund while keeping your original data intact.', 'wp-crowdfunding' ); ?>
							<a class="wpcf-gf-link" href="https://growfund.com/blog/wp-crowdfunding-is-now-growfund/" target="_blank" rel="noopener"><?php esc_html_e( 'Read the announcement', 'wp-crowdfunding' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wp-crowdfunding' ); ?></span><span aria-hidden="true"> &#8599;</span></a>
						</p>
					</div>
					<div class="wpcf-gf-notice__actions">
						<a class="wpcf-gf-btn wpcf-gf-btn--primary" href="<?php echo esc_url( $this->page_url() ); ?>">
							<span class="dashicons dashicons-randomize" aria-hidden="true"></span>
							<?php Migration::has_run() ? esc_html_e( 'Continue migration', 'wp-crowdfunding' ) : esc_html_e( 'Migrate to Growfund', 'wp-crowdfunding' ); ?>
						</a>
						<button type="button" class="wpcf-gf-btn wpcf-gf-btn--ghost" id="wpcf-gf-snooze" data-kind="notice" data-notice="wpcf-gf-notice" title="<?php echo esc_attr( sprintf( /* translators: %d: days */ __( 'Hide this for %d days', 'wp-crowdfunding' ), self::SNOOZE_DAYS ) ); ?>">
							<span class="dashicons dashicons-clock" aria-hidden="true"></span>
							<?php esc_html_e( 'Remind me later', 'wp-crowdfunding' ); ?>
						</button>
					</div>
				</div>
				<img class="wpcf-gf-notice__promo-art" src="<?php echo esc_url( $this->img( 'rebrand-banner.png' ) ); ?>" alt="" width="640" height="265" aria-hidden="true" />
			</div>
			<?php
		}

		/**
		 * The sidebar shows just "WP Crowdfunding", which opens Home; Add-ons and Settings are
		 * linked from there. The pages stay registered, only their menu list is hidden.
		 */
		public function hide_submenu() {
			if ( Migration::is_completed() ) {
				return;
			}
			echo '<style>#adminmenu #toplevel_page_wpcf-crowdfunding .wp-submenu{display:none!important}</style>';
		}

		/* ---------- Home ---------- */

		/** Every page in the hidden submenu, as [label, URL] for the current user. */
		protected function menu_links() {
			global $submenu;
			$links = array();
			foreach ( isset( $submenu['wpcf-crowdfunding'] ) ? $submenu['wpcf-crowdfunding'] : array() as $item ) {
				if ( self::HOME_SLUG === $item[2] || ! current_user_can( $item[1] ) ) {
					continue;
				}
				$url     = menu_page_url( $item[2], false );
				$links[] = array( trim( wp_strip_all_tags( $item[0] ) ), $url ? html_entity_decode( $url ) : admin_url( $item[2] ) );
			}
			return $links;
		}

		public function render_home() {
			$more = array(
				array( __( 'Migration guide', 'wp-crowdfunding' ), 'https://growfund.com/docs/migration/migrating-from-wp-crowdfunding-to-growfund/' ),
				array( __( 'Announcement', 'wp-crowdfunding' ), 'https://growfund.com/blog/wp-crowdfunding-is-now-growfund/' ),
			);
			$links = array_merge( $this->menu_links(), $more );
			?>
			<style>
				.wpcf-home{max-width:880px;margin:24px 20px 0 0}
				.wpcf-home__hero{display:flex;gap:24px;align-items:center;justify-content:space-between;background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:28px 32px}
				.wpcf-home__hero h2{margin:0 0 8px;font-size:22px}
				.wpcf-home__hero p{margin:0 0 8px;font-size:14px;line-height:1.6;color:#3c434a;max-width:48ch}
				.wpcf-home__hero img{width:240px;height:auto;border-radius:8px;flex:none}
				.wpcf-home__actions{display:flex;gap:12px;align-items:center;margin-top:16px}
				.wpcf-home__links{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:12px;margin:16px 0 0;padding:0;list-style:none}
				.wpcf-home__links a{display:block;background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:14px 16px;text-decoration:none;font-weight:600}
				.wpcf-home__links a:hover{border-color:#2271b1}
				@media(max-width:782px){.wpcf-home__hero{flex-direction:column;align-items:flex-start}.wpcf-home__links{grid-template-columns:1fr 1fr}}
			</style>
			<div class="wrap wpcf-home">
				<h1><?php esc_html_e( 'WP Crowdfunding', 'wp-crowdfunding' ); ?></h1>
				<div class="wpcf-home__hero">
					<div>
						<h2><?php esc_html_e( 'WP Crowdfunding is now Growfund', 'wp-crowdfunding' ); ?></h2>
						<p><?php esc_html_e( 'As part of our rebranding, all future development and updates will continue under Growfund. WP Crowdfunding will no longer receive updates.', 'wp-crowdfunding' ); ?></p>
						<p><?php esc_html_e( 'Easily migrate your existing campaigns and contributions to Growfund while keeping your original data intact.', 'wp-crowdfunding' ); ?></p>
						<div class="wpcf-home__actions">
							<a class="button button-primary button-hero" href="<?php echo esc_url( $this->page_url() ); ?>"><?php Migration::has_run() ? esc_html_e( 'Continue migration', 'wp-crowdfunding' ) : esc_html_e( 'Migrate to Growfund', 'wp-crowdfunding' ); ?></a>
							<a href="https://growfund.com/blog/wp-crowdfunding-is-now-growfund/" target="_blank" rel="noopener"><?php esc_html_e( 'Read the announcement', 'wp-crowdfunding' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wp-crowdfunding' ); ?></span> <span aria-hidden="true">&#8599;</span></a>
						</div>
					</div>
					<img src="<?php echo esc_url( $this->img( 'rebrand-banner.png' ) ); ?>" alt="" width="640" height="265" aria-hidden="true" />
				</div>

				<ul class="wpcf-home__links">
					<?php foreach ( $links as $link ) : ?>
						<li><a href="<?php echo esc_url( $link[1] ); ?>"<?php echo 0 === strpos( $link[1], 'https://growfund.com' ) ? ' target="_blank" rel="noopener"' : ''; ?>><?php echo esc_html( $link[0] ); ?></a></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php
		}

		public function render_page() {
			$counts    = $this->counts();
			$completed = Migration::is_completed();
			$mode      = $this->detect_mode();
			$installed = file_exists( WP_PLUGIN_DIR . '/growfund/growfund.php' );

			$back = wp_validate_redirect( (string) wp_get_referer(), '' );
			if ( ! $back || false !== strpos( $back, self::PAGE_SLUG ) ) {
				$back = admin_url( 'admin.php?page=wpcf-crowdfunding' );
			}

			// Backdrop colour. Filterable: add_filter( 'wpcf_growfund_wizard_background', fn() => '#406b52' );
			$bg = sanitize_hex_color( (string) apply_filters( 'wpcf_growfund_wizard_background', '#123524' ) );
			$bg = $bg ? $bg : '#123524';

			$wordmark = WPCF_DIR_URL . 'assets/images/growfund-wordmark.svg';
			$bars     = function ( $on ) {
				$out = '<div class="gfw__bars" aria-hidden="true">';
				for ( $i = 1; $i <= 3; $i++ ) {
					$out .= '<i class="' . ( $i <= $on ? 'on' : '' ) . '"></i>';
				}
				return $out . '</div>';
			};
			$arrow = '<span class="dashicons dashicons-arrow-right-alt" aria-hidden="true"></span>';
			?>
			<div class="gfw" id="wpcf-gf-wizard" data-view="<?php echo $completed ? 'done' : 'ready'; ?>" data-mode="<?php echo esc_attr( $mode ); ?>" data-has-run="<?php echo Migration::has_run() && ! $completed ? '1' : '0'; ?>" style="--gfw-bg: <?php echo esc_attr( $bg ); ?>;">
				<div class="gfw__inner">
					<header class="gfw__top">
						<img class="gfw__logo" src="<?php echo esc_url( $wordmark ); ?>" alt="Growfund" height="24" />
						<a class="wpcf-gf-topbar__tag" href="https://growfund.com/blog/wp-crowdfunding-is-now-growfund/" target="_blank" rel="noopener"><?php esc_html_e( 'WP Crowdfunding is Growfund now', 'wp-crowdfunding' ); ?> <span aria-hidden="true">&#8599;</span><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wp-crowdfunding' ); ?></span></a>
					</header>

					<div id="wpcf-gf-card">
						<section class="wpcf-gf-view gfw__grid<?php echo $completed ? '' : ' is-active'; ?>" data-view="ready">
							<div class="gfw__panel gfw__main">
								<img class="gfw__hero" src="<?php echo esc_url( $this->img( 'rebrand-hero.png' ) ); ?>" alt="" width="1160" height="481" />
								<?php echo $bars( 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from integers. ?>
								<h1 class="gfw__title"><?php esc_html_e( 'Migrate to Growfund', 'wp-crowdfunding' ); ?></h1>
								<p class="gfw__lead"><?php esc_html_e( 'Growfund (formerly WP Crowdfunding) replaces this plugin. It takes a few minutes and your site stays online.', 'wp-crowdfunding' ); ?></p>
								<ul class="gfw__stats">
									<li><strong><?php echo esc_html( number_format_i18n( $counts['campaigns'] ) ); ?></strong><span><?php esc_html_e( 'Campaigns', 'wp-crowdfunding' ); ?></span></li>
									<li><strong><?php echo esc_html( number_format_i18n( $counts['rewards'] ) ); ?></strong><span><?php esc_html_e( 'Rewards', 'wp-crowdfunding' ); ?></span></li>
									<li><strong><?php echo esc_html( number_format_i18n( $counts['contributions'] ) ); ?></strong><span><?php esc_html_e( 'Contributions', 'wp-crowdfunding' ); ?></span></li>
								</ul>
								<ul class="gfw__facts">
									<li><span class="dashicons dashicons-backup" aria-hidden="true"></span><div><strong><?php esc_html_e( 'Safe to try.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'Your data is copied. The originals stay until you delete them.', 'wp-crowdfunding' ); ?></div></li>
									<li><span class="dashicons dashicons-randomize" aria-hidden="true"></span><div><strong><?php esc_html_e( 'What moves.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'Campaigns, rewards, contributions, comments, bookmarks and wallet records.', 'wp-crowdfunding' ); ?></div></li>
									<li><span class="dashicons dashicons-cart" aria-hidden="true"></span><div><strong><?php esc_html_e( 'Your orders.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'Each order is copied. WooCommerce lists it once; the originals stay hidden until you delete the old data.', 'wp-crowdfunding' ); ?></div></li>
									<?php $processing_notice = \WPCF\Growfund_Migration\Environment::processing_notice(); ?>
									<?php if ( '' !== $processing_notice ) : ?>
										<li><span class="dashicons dashicons-warning" aria-hidden="true"></span><div><strong><?php esc_html_e( 'Raised amounts.', 'wp-crowdfunding' ); ?></strong> <?php echo esc_html( $processing_notice ); ?></div></li>
									<?php endif; ?>
									<li><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><div><strong><?php esc_html_e( 'What changes.', 'wp-crowdfunding' ); ?></strong>
										<?php echo esc_html( 'donation' === $mode ? __( 'Growfund is set up for donations, like your campaigns.', 'wp-crowdfunding' ) : __( 'Growfund is set up for rewards, like your campaigns.', 'wp-crowdfunding' ) ); ?>
										<?php esc_html_e( 'WP Crowdfunding gets no new features and will leave WordPress.org.', 'wp-crowdfunding' ); ?></div></li>
									<?php if ( ! $installed ) : ?>
										<li><span class="dashicons dashicons-download" aria-hidden="true"></span><div><?php esc_html_e( 'Growfund is installed from WordPress.org when you start.', 'wp-crowdfunding' ); ?></div></li>
									<?php endif; ?>
								</ul>
								<?php if ( ! $completed && Migration::has_run() && GrowfundCleanupGuard::allowed() && class_exists( '\Growfund\QueryBuilder' ) ) : ?>
									<p><a class="wpcf-gf-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::UNDO_SLUG ) ); ?>"><?php esc_html_e( 'Undo this migration instead', 'wp-crowdfunding' ); ?></a></p>
								<?php endif; ?>
								<div class="gfw__actions">
									<a class="wpcf-gf-link" style="margin:0 auto 0 0" href="https://growfund.com/docs/migration/migrating-from-wp-crowdfunding-to-growfund/" target="_blank" rel="noopener"><?php esc_html_e( 'Read the migration guide', 'wp-crowdfunding' ); ?> <span aria-hidden="true">&#8599;</span></a>
									<a class="wpcf-gf-btn wpcf-gf-btn--text" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'wp-crowdfunding' ); ?></a>
									<button type="button" class="wpcf-gf-btn wpcf-gf-btn--primary" id="wpcf-gf-start"><?php Migration::has_run() ? esc_html_e( 'Resume migration', 'wp-crowdfunding' ) : esc_html_e( 'Start safe migration', 'wp-crowdfunding' ); ?><?php echo $arrow; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?></button>
								</div>
							</div>
						</section>

						<section class="wpcf-gf-view gfw__grid" data-view="running">
							<div class="gfw__panel gfw__main">
								<?php echo $bars( 2 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<h1 class="gfw__title" id="wpcf-gf-run-title" data-run="<?php esc_attr_e( 'Migrating to Growfund', 'wp-crowdfunding' ); ?>" data-fail="<?php esc_attr_e( 'The migration did not finish', 'wp-crowdfunding' ); ?>"><?php esc_html_e( 'Migrating to Growfund', 'wp-crowdfunding' ); ?></h1>
								<p class="gfw__lead" id="wpcf-gf-run-lead" data-run="<?php esc_attr_e( 'Please keep this page open.', 'wp-crowdfunding' ); ?>" data-fail="<?php esc_attr_e( 'Your original data is untouched.', 'wp-crowdfunding' ); ?>"><?php esc_html_e( 'Please keep this page open.', 'wp-crowdfunding' ); ?></p>
								<ol class="wpcf-gf-steps" id="wpcf-gf-steps">
									<li data-step="setup"><span class="wpcf-gf-ico"></span><div><strong><?php esc_html_e( 'Set up Growfund', 'wp-crowdfunding' ); ?></strong><small></small></div></li>
								</ol>
								<div id="wpcf-gf-failure" class="gfw__alert" role="alert" hidden>
									<p class="gfw__alert-title"><span class="dashicons dashicons-warning" aria-hidden="true"></span><?php esc_html_e( 'What went wrong', 'wp-crowdfunding' ); ?></p>
									<p id="wpcf-gf-error-msg"></p>
									<ul class="gfw__errlist" id="wpcf-gf-error-list"></ul>
									<div class="gfw__actions gfw__actions--left"><button type="button" class="wpcf-gf-btn wpcf-gf-btn--primary" id="wpcf-gf-retry"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Try again', 'wp-crowdfunding' ); ?></button></div>
									<p class="gfw__hint"><?php esc_html_e( 'Try again picks up where it stopped.', 'wp-crowdfunding' ); ?></p>
								</div>
							</div>
						</section>

						<section class="wpcf-gf-view gfw__grid<?php echo $completed ? ' is-active' : ''; ?>" data-view="done">
							<div class="gfw__panel gfw__main">
								<img class="gfw__hero" src="<?php echo esc_url( $this->img( 'rebrand-hero.png' ) ); ?>" alt="" width="1160" height="481" />
								<?php echo $bars( 3 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<h1 class="gfw__title"><?php esc_html_e( 'You are now on Growfund', 'wp-crowdfunding' ); ?></h1>
								<p class="gfw__lead"><?php esc_html_e( 'Your campaigns, rewards and contributions are now in Growfund.', 'wp-crowdfunding' ); ?></p>
								<ul class="gfw__rows" id="wpcf-gf-result" hidden></ul>
								<ul class="gfw__facts">
									<li><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><div><strong><?php esc_html_e( 'Your originals are still here.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'Check your campaigns in Growfund. When everything works as you expect, delete the old data from WP Crowdfunding → Delete old data.', 'wp-crowdfunding' ); ?></div></li>
									<?php if ( is_plugin_active( Dormant::PRO ) || get_option( Dormant::PRO_OPTION ) ) : ?>
									<li><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><div><strong><?php esc_html_e( 'WP Crowdfunding Pro was switched off.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'It works with WP Crowdfunding, which Growfund replaces. Growfund Pro is a separate plugin with its own license, for the Pro-only screens.', 'wp-crowdfunding' ); ?> <a class="wpcf-gf-link" href="https://growfund.com" target="_blank" rel="noopener"><?php esc_html_e( 'About Growfund Pro', 'wp-crowdfunding' ); ?> &#8599;</a></div></li>
									<?php endif; ?>
								</ul>
								<div class="gfw__actions">
									<a class="wpcf-gf-btn wpcf-gf-btn--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=growfund' ) ); ?>"><?php esc_html_e( 'Open Growfund', 'wp-crowdfunding' ); ?><?php echo $arrow; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
								</div>
							</div>
						</section>
					</div>
				</div>
			</div>
			<?php
		}
	}
}
