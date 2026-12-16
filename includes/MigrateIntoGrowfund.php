<?php

namespace WPCF;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPCF\MigrateIntoGrowfund' ) ) {
	/**
	 * Guided migration from WP Crowdfunding to Growfund.
	 *
	 * - A single banner (snoozable, not dismissible) points to the migration screen.
	 * - The migration screen (WP Crowdfunding > Migrate to Growfund) saves a restore point,
	 *   installs and activates Growfund, then runs Growfund's own migration endpoint step by
	 *   step while showing live progress. Growfund's onboarding wizard is never shown.
	 */
	class MigrateIntoGrowfund {

		const PAGE_SLUG      = 'wpcf-migrate-growfund';
		const NONCE_ACTION   = 'wpcf_gf_migrate';
		const SNOOZE_META    = 'wpcf_growfund_notice_snoozed_until';
		const SNOOZE_DAYS    = 7;
		const LOCK_TRANSIENT = 'wpcf_gf_migration_lock';
		const GROWFUND_FILE  = 'growfund/growfund.php';

		public function __construct() {
			add_filter( 'woocommerce_is_purchasable', array( $this, 'pause_pledging' ), 99, 2 );
			add_action( 'admin_head', array( $this, 'hide_growfund_banner' ) );
			add_action( 'admin_menu', array( $this, 'register_page' ), 99 );
			add_filter( 'admin_body_class', array( $this, 'body_class' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
			add_action( 'wp_ajax_wpcf_gf_prepare', array( $this, 'ajax_prepare' ) );
			add_action( 'wp_ajax_wpcf_gf_onboard', array( $this, 'ajax_onboard' ) );
			add_action( 'wp_ajax_wpcf_gf_repair', array( $this, 'ajax_repair' ) );
			add_action( 'wp_ajax_wpcf_gf_verify', array( $this, 'ajax_verify' ) );
			add_action( 'wp_ajax_wpcf_gf_snooze', array( $this, 'ajax_snooze' ) );
		}

		/* ------------------------------------------------------------------
		 * Helpers
		 * ---------------------------------------------------------------- */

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

		protected function is_notice_screen() {
			$screen = get_current_screen();
			if ( ! $screen ) {
				return false;
			}
			// Only where it is relevant: the plugin list and this plugin's own screens.
			return 'plugins' === $screen->id || false !== strpos( $screen->id, 'wpcf' ) || false !== strpos( $screen->id, 'crowdfunding' );
		}

		protected function growfund_installed() {
			return file_exists( WP_PLUGIN_DIR . '/' . self::GROWFUND_FILE );
		}

		protected function growfund_active() {
			return function_exists( 'is_plugin_active' ) && is_plugin_active( self::GROWFUND_FILE );
		}

		/** Numbers shown before the migration starts. */
		protected function preflight() {
			global $wpdb;

			require_once WPCF_DIR_PATH . 'includes/GrowfundRollback.php';
			$ids = ( new GrowfundRollback() )->get_campaign_ids();

			$contributions = 0;
			$rewards       = 0;
			if ( $ids ) {
				$list          = implode( ',', array_map( 'absint', $ids ) );
				$contributions = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT oi.order_id) FROM {$wpdb->prefix}woocommerce_order_items oi INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta im ON im.order_item_id = oi.order_item_id AND im.meta_key = '_product_id' AND im.meta_value IN ($list)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( $ids as $id ) {
					$json = get_post_meta( $id, 'wpneo_reward', true );
					if ( ! $json ) {
						// An interrupted run may already have rewritten the live meta.
						$json = ( new GrowfundRollback() )->get_snapshot_meta( $id, 'wpneo_reward' );
					}
					$data = $json ? json_decode( $json, true ) : array();
					$rewards += is_array( $data ) ? count( $data ) : 0;
				}
			}

			if ( ! function_exists( 'get_filesystem_method' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			return array(
				'campaigns'     => count( $ids ),
				'contributions' => $contributions,
				'rewards'       => $rewards,
				'installed'     => $this->growfund_installed(),
				'can_install'   => $this->growfund_installed() || 'direct' === get_filesystem_method( array(), WP_PLUGIN_DIR ),
			);
		}

		/* ------------------------------------------------------------------
		 * Assets & menu
		 * ---------------------------------------------------------------- */

		public function register_page() {
			add_submenu_page(
				'wpcf-crowdfunding',
				__( 'Migrate to Growfund', 'wp-crowdfunding' ),
				__( 'Migrate to Growfund', 'wp-crowdfunding' ),
				'manage_options',
				self::PAGE_SLUG,
				array( $this, 'render_page' )
			);

			// Put it first. WordPress sends the top-level menu link to the first submenu item,
			// so this is also where "WP Crowdfunding" in the sidebar now lands.
			global $submenu;
			if ( ! empty( $submenu['wpcf-crowdfunding'] ) ) {
				foreach ( $submenu['wpcf-crowdfunding'] as $i => $item ) {
					if ( self::PAGE_SLUG === $item[2] ) {
						unset( $submenu['wpcf-crowdfunding'][ $i ] );
						array_unshift( $submenu['wpcf-crowdfunding'], $item );
						break;
					}
				}
			}
		}

		public function body_class( $classes ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['page'] ) && self::PAGE_SLUG === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
				$classes .= ' wpcf-gf-wizard-page';
			}
			return $classes;
		}

		public function enqueue() {
			require_once WPCF_DIR_PATH . 'includes/GrowfundRollback.php';

			if ( ! $this->is_migration_screen() && ! ( $this->is_notice_screen() && $this->should_show_notice() ) && ! ( new GrowfundRollback() )->should_show_banner() ) {
				return;
			}

			$css = WPCF_DIR_PATH . 'assets/css/dist/migrate-to-growfund.css';
			$js  = WPCF_DIR_PATH . 'assets/js/dist/migrate-to-growfund.min.js';

			wp_enqueue_style( 'wpcf-migrate-to-growfund-css', WPCF_DIR_URL . 'assets/css/dist/migrate-to-growfund.css', array(), filemtime( $css ) );
			if ( $this->is_migration_screen() ) {
				wp_enqueue_style( 'wpcf-migrate-wizard-css', WPCF_DIR_URL . 'assets/css/dist/migrate-wizard.css', array( 'wpcf-migrate-to-growfund-css' ), filemtime( WPCF_DIR_PATH . 'assets/css/dist/migrate-wizard.css' ) );
			}
			wp_enqueue_script( 'wpcf-migrate-to-growfund-scripts', WPCF_DIR_URL . 'assets/js/dist/migrate-to-growfund.min.js', array(), filemtime( $js ), true );
			wp_localize_script(
				'wpcf-migrate-to-growfund-scripts',
				'wpcfGrowfund',
				array(
					// The referer flag stops Growfund redirecting our first request to its own onboarding.
					'ajaxUrl'     => admin_url( 'admin-ajax.php?referer=wp-crowdfunding' ),
					'version'     => WPCF_VERSION,
					'nonce'       => wp_create_nonce( self::NONCE_ACTION ),
					'restUrl'     => esc_url_raw( rest_url( 'growfund/v1/migration' ) ),
					'restNonce'   => wp_create_nonce( 'wp_rest' ),
					'growfundUrl' => admin_url( 'admin.php?page=growfund' ),
					'pluginsUrl'  => admin_url( 'plugins.php' ),
					'rollbackUrl' => htmlspecialchars_decode( wp_nonce_url( add_query_arg( 'action', 'wpcf_rollback_growfund', admin_url() ), 'wpcf_rollback_nonce' ) ),
					'token'       => wp_generate_password( 12, false ),
					'i18n'        => array(
						'working'  => __( 'Working…', 'wp-crowdfunding' ),
						'failed'   => __( 'Something went wrong.', 'wp-crowdfunding' ),
						'stalled'  => __( 'The migration stopped making progress. Try again to continue.', 'wp-crowdfunding' ),
						'network'  => __( 'Could not reach your site. Check your connection and try again.', 'wp-crowdfunding' ),
						'session'  => __( 'Your session expired. Reload this page and try again.', 'wp-crowdfunding' ),
						'server'   => __( 'Your server returned an unexpected response. Try again.', 'wp-crowdfunding' ),
						'andMore'  => __( 'and %d more', 'wp-crowdfunding' ),
						'copy'     => __( 'Copy details', 'wp-crowdfunding' ),
						'copied'   => __( 'Copied', 'wp-crowdfunding' ),
						'campaigns' => __( 'campaigns', 'wp-crowdfunding' ),
						'contributions' => __( 'contributions', 'wp-crowdfunding' ),
						'raised'        => __( 'raised', 'wp-crowdfunding' ),
						'stopped'       => __( 'Stopped here', 'wp-crowdfunding' ),
						'verified'      => __( 'Verified:', 'wp-crowdfunding' ),
					),
				)
			);
		}

		/* ------------------------------------------------------------------
		 * Banner
		 * ---------------------------------------------------------------- */

		protected function should_show_notice() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return false;
			}
			if ( (int) get_user_meta( get_current_user_id(), self::SNOOZE_META, true ) > time() ) {
				return false;
			}
			// Keep inviting until the data has actually moved, even if Growfund is already switched on.
			if ( get_option( 'growfund_is_migrated_from_crowdfunding' ) ) {
				return false;
			}
			return true;
		}

		/**
		 * No new pledges while campaigns are being moved, or are half moved after a failed run: they would
		 * be missed by both the migration and a rollback.
		 */
		public function pause_pledging( $purchasable, $product ) {
			if ( ! $purchasable || 'crowdfunding' !== $product->get_type() ) {
				return $purchasable;
			}
			static $paused = null;
			if ( null === $paused ) {
				require_once WPCF_DIR_PATH . 'includes/GrowfundRollback.php';
				$rollback = new GrowfundRollback();
				$paused   = ! $rollback->is_migrated() && ( get_transient( self::LOCK_TRANSIENT ) || $rollback->is_touched() );
			}
			return $paused ? false : $purchasable;
		}

		/** Growfund's own migration has no restore point or verification; this screen replaces it. */
		public function hide_growfund_banner() {
			echo '<style>#growfund_admin_migration_banner{display:none!important}</style>';
		}

		public function render_admin_notice() {
			if ( ! $this->is_notice_screen() || $this->is_migration_screen() || ! $this->should_show_notice() ) {
				return;
			}
			?>
			<div id="wpcf-gf-notice" class="wpcf-gf-notice wpcf-gf-notice--promo notice notice-info" role="region" aria-labelledby="wpcf-gf-notice-title">
				<div class="wpcf-gf-notice__body">
					<div class="wpcf-gf-notice__text">
						<h3 id="wpcf-gf-notice-title"><?php esc_html_e( 'WP Crowdfunding is now Growfund', 'wp-crowdfunding' ); ?></h3>
						<p>
							<?php esc_html_e( 'WP Crowdfunding will stop receiving new features and will be removed from WordPress.org. Your campaigns, contributions and orders move with you, and you can roll back at any time.', 'wp-crowdfunding' ); ?>
							<a class="wpcf-gf-link" href="https://growfund.com/blog/wp-crowdfunding-is-now-growfund/" target="_blank" rel="noopener"><?php esc_html_e( 'Read the announcement', 'wp-crowdfunding' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wp-crowdfunding' ); ?></span><span aria-hidden="true"> &#8599;</span></a>
						</p>
					</div>
					<div class="wpcf-gf-notice__actions">
						<a class="wpcf-gf-btn wpcf-gf-btn--primary" href="<?php echo esc_url( $this->page_url() ); ?>">
							<span class="dashicons dashicons-randomize" aria-hidden="true"></span>
							<?php esc_html_e( 'Start safe migration', 'wp-crowdfunding' ); ?>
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

		/* ------------------------------------------------------------------
		 * Migration screen
		 * ---------------------------------------------------------------- */

		public function render_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to do this.', 'wp-crowdfunding' ) );
			}

			$p = $this->preflight();

			require_once WPCF_DIR_PATH . 'includes/GrowfundRollback.php';
			$rollback = new GrowfundRollback();
			$migrated = $rollback->is_migrated() && $this->growfund_active();
			// Before a run there is no restore point yet, but there will be by the time the success screen shows.
			$can_undo = ! $migrated || $rollback->has_snapshot();
			$partial  = ! $migrated && $rollback->has_snapshot();
			$undo_url = htmlspecialchars_decode( wp_nonce_url( add_query_arg( 'action', 'wpcf_rollback_growfund', admin_url() ), 'wpcf_rollback_nonce' ) );

			// The run switches this plugin off, so the success screen has to switch it back on before rolling back.
			$basename     = plugin_basename( WPCF_FILE );
			$activate_url = htmlspecialchars_decode( wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $basename ) ), 'activate-plugin_' . $basename ) );

			$back = wp_validate_redirect( (string) wp_get_referer(), '' );
			if ( ! $back || false !== strpos( $back, self::PAGE_SLUG ) ) {
				$back = admin_url( 'admin.php?page=wpcf-crowdfunding' );
			}

			// Backdrop colour. Filterable: add_filter( 'wpcf_growfund_wizard_background', fn() => '#406b52' );
			$bg = sanitize_hex_color( (string) apply_filters( 'wpcf_growfund_wizard_background', '#123524' ) );
			$bg = $bg ? $bg : '#123524';

			// Arriving from "Stay on Growfund": congratulate, then switch WP Crowdfunding off once this page has been sent.
			$kept_key = 'wpcf_gf_kept_' . get_current_user_id();
			$kept     = (bool) get_transient( $kept_key );
			if ( $kept ) {
				delete_transient( $kept_key );
				add_action(
					'shutdown',
					function () {
						do_action( 'wp_crowdfunding_deactivate' );
					}
				);
			}
			$kept_until = $kept ? date_i18n( get_option( 'date_format' ), $rollback->expires_at() ) : '';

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
			<div class="gfw" id="wpcf-gf-wizard" data-view="<?php echo $kept ? 'congrats' : ( $migrated ? 'done' : 'ready' ); ?>" style="--gfw-bg: <?php echo esc_attr( $bg ); ?>;">
				<div class="gfw__inner">
					<header class="gfw__top">
						<img class="gfw__logo" src="<?php echo esc_url( $wordmark ); ?>" alt="Growfund" height="24" />
						<a class="wpcf-gf-topbar__tag" href="https://growfund.com/blog/wp-crowdfunding-is-now-growfund/" target="_blank" rel="noopener"><?php esc_html_e( 'WP Crowdfunding is Growfund now', 'wp-crowdfunding' ); ?> <span aria-hidden="true">&#8599;</span><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wp-crowdfunding' ); ?></span></a>
					</header>

					<div id="wpcf-gf-card" data-total-campaigns="<?php echo esc_attr( $p['campaigns'] ); ?>" data-total-contributions="<?php echo esc_attr( $p['contributions'] ); ?>">

						<!-- Ready -->
						<section class="wpcf-gf-view gfw__grid<?php echo ( $migrated || $kept ) ? '' : ' is-active'; ?>" data-view="ready">
							<div class="gfw__panel gfw__main">
								<img class="gfw__hero" src="<?php echo esc_url( $this->img( 'rebrand-hero.png' ) ); ?>" alt="<?php esc_attr_e( 'The WP Crowdfunding logo, an arrow, then the Growfund logo: WP Crowdfunding is now Growfund.', 'wp-crowdfunding' ); ?>" width="1160" height="481" />
								<?php echo $bars( 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from integers. ?>
								<h1 class="gfw__title"><?php esc_html_e( 'Migrate to Growfund', 'wp-crowdfunding' ); ?></h1>
								<p class="gfw__lead"><?php esc_html_e( 'Growfund (formerly WP Crowdfunding) replaces this plugin. It takes a few minutes and your site stays online.', 'wp-crowdfunding' ); ?></p>

								<?php if ( $partial ) : ?>
									<div class="gfw__note gfw__note--warn">
										<span class="dashicons dashicons-warning" aria-hidden="true"></span>
										<div><strong><?php esc_html_e( 'An earlier attempt did not finish', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'Resuming continues where it stopped. Or roll back to restore everything as it was.', 'wp-crowdfunding' ); ?> <a class="wpcf-gf-link" href="<?php echo esc_url( $undo_url ); ?>"><?php esc_html_e( 'Roll back', 'wp-crowdfunding' ); ?></a></div>
									</div>
								<?php endif; ?>

								<ul class="gfw__stats">
									<li><strong><?php echo esc_html( number_format_i18n( $p['campaigns'] ) ); ?></strong><span><?php esc_html_e( 'Campaigns', 'wp-crowdfunding' ); ?></span></li>
									<li><strong><?php echo esc_html( number_format_i18n( $p['rewards'] ) ); ?></strong><span><?php esc_html_e( 'Rewards', 'wp-crowdfunding' ); ?></span></li>
									<li><strong><?php echo esc_html( number_format_i18n( $p['contributions'] ) ); ?></strong><span><?php esc_html_e( 'Contributions', 'wp-crowdfunding' ); ?></span></li>
								</ul>

								<ul class="gfw__facts">
									<li>
										<span class="dashicons dashicons-backup" aria-hidden="true"></span>
										<div><strong><?php esc_html_e( 'Safe to try.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'A restore point is saved first, so you can roll back at any time.', 'wp-crowdfunding' ); ?></div>
									</li>
									<li>
										<span class="dashicons dashicons-randomize" aria-hidden="true"></span>
										<div><strong><?php esc_html_e( 'What moves.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'Campaigns, rewards and contributions, automatically.', 'wp-crowdfunding' ); ?></div>
									</li>
									<li>
										<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
										<div><strong><?php esc_html_e( 'What stays.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'Your site, your backers, and your WooCommerce orders and payments.', 'wp-crowdfunding' ); ?></div>
									</li>
									<li>
										<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
										<div><strong><?php esc_html_e( 'What changes.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'WP Crowdfunding gets no new features, leaves WordPress.org, and switches off when you finish.', 'wp-crowdfunding' ); ?></div>
									</li>
									<?php if ( ! $p['installed'] && $p['can_install'] ) : ?>
										<li>
											<span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span>
											<div><?php esc_html_e( 'Growfund is installed from WordPress.org first.', 'wp-crowdfunding' ); ?></div>
										</li>
									<?php endif; ?>
									<?php if ( ! $p['can_install'] ) : ?>
										<li class="is-warn">
											<span class="dashicons dashicons-warning" aria-hidden="true"></span>
											<div><?php esc_html_e( 'WordPress cannot install plugins on this server. Install Growfund from Plugins > Add New, then come back.', 'wp-crowdfunding' ); ?></div>
										</li>
									<?php endif; ?>
								</ul>

								<p class="gfw__links"><a class="wpcf-gf-link" href="https://growfund.com/docs/migrating-from-wp-crowdfunding-to-growfund/" target="_blank" rel="noopener"><?php esc_html_e( 'Read the migration guide', 'wp-crowdfunding' ); ?> &#8599;</a></p>

								<div class="gfw__actions">
									<a class="wpcf-gf-btn wpcf-gf-btn--text" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'wp-crowdfunding' ); ?></a>
									<button type="button" class="wpcf-gf-btn wpcf-gf-btn--primary" id="wpcf-gf-start" <?php disabled( ! $p['can_install'] ); ?>>
										<?php echo esc_html( $partial ? __( 'Resume migration', 'wp-crowdfunding' ) : __( 'Start safe migration', 'wp-crowdfunding' ) ); ?>
										<?php echo $arrow; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?>
									</button>
								</div>
							</div>
						</section>

						<!-- Running (also shows a failure in place) -->
						<section class="wpcf-gf-view gfw__grid" data-view="running">
							<div class="gfw__panel gfw__main">
								<?php echo $bars( 2 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from integers. ?>
								<h1 class="gfw__title" id="wpcf-gf-run-title" data-fail="<?php echo esc_attr__( 'The migration did not finish', 'wp-crowdfunding' ); ?>" data-run="<?php echo esc_attr__( 'Migrating to Growfund', 'wp-crowdfunding' ); ?>"><?php esc_html_e( 'Migrating to Growfund', 'wp-crowdfunding' ); ?></h1>
								<p class="gfw__lead" id="wpcf-gf-run-lead" data-fail="<?php echo esc_attr__( 'Your original data is saved.', 'wp-crowdfunding' ); ?>" data-run="<?php echo esc_attr__( 'Please keep this page open. It only takes a moment.', 'wp-crowdfunding' ); ?>"><?php esc_html_e( 'Please keep this page open. It only takes a moment.', 'wp-crowdfunding' ); ?></p>

								<ol class="wpcf-gf-steps" id="wpcf-gf-steps">
									<li data-step="prepare"><span class="wpcf-gf-ico"></span><div><strong><?php esc_html_e( 'Save restore point and install Growfund', 'wp-crowdfunding' ); ?></strong><small></small></div></li>
									<li data-step="onboard"><span class="wpcf-gf-ico"></span><div><strong><?php esc_html_e( 'Set up Growfund with your store settings', 'wp-crowdfunding' ); ?></strong><small></small></div></li>
									<li data-step="migrate-campaigns"><span class="wpcf-gf-ico"></span><div><strong><?php esc_html_e( 'Move campaigns and rewards', 'wp-crowdfunding' ); ?></strong><small></small><div class="wpcf-gf-bar"><i></i></div></div></li>
									<li data-step="migrate-contributions"><span class="wpcf-gf-ico"></span><div><strong><?php esc_html_e( 'Move contributions', 'wp-crowdfunding' ); ?></strong><small></small><div class="wpcf-gf-bar"><i></i></div></div></li>
									<li data-step="repair"><span class="wpcf-gf-ico"></span><div><strong><?php esc_html_e( 'Check campaign settings', 'wp-crowdfunding' ); ?></strong><small></small></div></li>
									<li data-step="verify"><span class="wpcf-gf-ico"></span><div><strong><?php esc_html_e( 'Verify nothing was lost', 'wp-crowdfunding' ); ?></strong><small></small></div></li>
									<li data-step="final"><span class="wpcf-gf-ico"></span><div><strong><?php esc_html_e( 'Finish up', 'wp-crowdfunding' ); ?></strong><small></small></div></li>
								</ol>

								<div class="wpcf-gf-alert" id="wpcf-gf-failure" hidden>
									<div class="wpcf-gf-alert__msg" role="alert">
										<span class="dashicons dashicons-warning" aria-hidden="true"></span>
										<div>
											<strong><?php esc_html_e( 'What went wrong', 'wp-crowdfunding' ); ?></strong>
											<span id="wpcf-gf-error-msg"></span>
											<ul class="gfw__errlist" id="wpcf-gf-error-list" hidden></ul>
										</div>
									</div>
									<div class="gfw__actions gfw__actions--start">
										<button type="button" class="wpcf-gf-btn wpcf-gf-btn--primary" id="wpcf-gf-retry"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Try again', 'wp-crowdfunding' ); ?></button>
										<a class="wpcf-gf-btn wpcf-gf-btn--ghost" id="wpcf-gf-rollback" href="#"><span class="dashicons dashicons-backup" aria-hidden="true"></span><?php esc_html_e( 'Roll back', 'wp-crowdfunding' ); ?></a>
									</div>
									<p class="gfw__hint" id="wpcf-gf-fail-hint" data-default="<?php echo esc_attr__( 'Try again picks up where it stopped. Roll back restores everything as it was.', 'wp-crowdfunding' ); ?>" data-norestore="<?php echo esc_attr__( 'Nothing was changed, so there is nothing to roll back. Try again.', 'wp-crowdfunding' ); ?>"><?php esc_html_e( 'Try again picks up where it stopped. Roll back restores everything as it was.', 'wp-crowdfunding' ); ?></p>
									<button type="button" class="gfw__copy" id="wpcf-gf-copy"><svg class="gfw__ico-copy" viewBox="0 0 512 512" width="16" height="16" fill="none" stroke="currentColor" stroke-width="42" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="62" y="104" width="306" height="388" rx="62"/><path d="M170 22h222a58 58 0 0 1 58 58v300"/></svg><svg class="gfw__ico-done" viewBox="0 0 512 512" width="16" height="16" fill="none" stroke="currentColor" stroke-width="52" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M96 272l116 116L424 148"/></svg><span class="gfw__copy-label"><?php esc_html_e( 'Copy details', 'wp-crowdfunding' ); ?></span></button>
								</div>
							</div>
						</section>

						<!-- Done -->
						<section class="wpcf-gf-view gfw__grid<?php echo ( $migrated && ! $kept ) ? ' is-active' : ''; ?>" data-view="done">
							<div class="gfw__panel gfw__main">
								<img class="gfw__hero" src="<?php echo esc_url( $this->img( 'rebrand-hero.png' ) ); ?>" alt="<?php esc_attr_e( 'The WP Crowdfunding logo, an arrow, then the Growfund logo: WP Crowdfunding is now Growfund.', 'wp-crowdfunding' ); ?>" width="1160" height="481" />
								<?php echo $bars( 3 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from integers. ?>
								<h1 class="gfw__title"><?php esc_html_e( 'You are now on Growfund', 'wp-crowdfunding' ); ?></h1>
								<p class="gfw__lead"><?php esc_html_e( 'Your campaigns, rewards and contributions are now in Growfund.', 'wp-crowdfunding' ); ?></p>

								<div class="gfw__result" id="wpcf-gf-result" hidden>
									<ul class="gfw__stats">
										<li><strong id="wpcf-gf-r-campaigns">0</strong><span><?php esc_html_e( 'Campaigns', 'wp-crowdfunding' ); ?></span></li>
										<li><strong id="wpcf-gf-r-contributions">0</strong><span><?php esc_html_e( 'Contributions', 'wp-crowdfunding' ); ?></span></li>
										<li><strong id="wpcf-gf-r-raised">0</strong><span><?php esc_html_e( 'Raised', 'wp-crowdfunding' ); ?></span></li>
									</ul>
									<p class="gfw__verified"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Checked against your original data. Everything matches.', 'wp-crowdfunding' ); ?></p>
								</div>

								<ul class="gfw__facts">
									<li>
										<span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span>
										<div><strong><?php esc_html_e( 'WP Crowdfunding is switched off.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'Your WooCommerce orders and payments carry on as before.', 'wp-crowdfunding' ); ?></div>
									</li>
									<li>
										<span class="dashicons dashicons-backup" aria-hidden="true"></span>
										<div>
											<strong><?php esc_html_e( 'Need to undo?', 'wp-crowdfunding' ); ?></strong>
											<?php
											echo esc_html(
												$can_undo
													? __( 'Roll back restores everything as it was. Contributions made on Growfund since then are not carried back.', 'wp-crowdfunding' )
													: __( 'Turn WP Crowdfunding back on from Plugins and choose Roll back.', 'wp-crowdfunding' )
											);
											?>
										</div>
									</li>
								</ul>
								<div class="gfw__actions">
									<?php if ( $can_undo ) : ?>
										<a class="wpcf-gf-btn wpcf-gf-btn--text" id="wpcf-gf-done-rollback" href="<?php echo esc_url( $activate_url ); ?>" data-rollback="<?php echo esc_url( $undo_url ); ?>"><span class="dashicons dashicons-backup" aria-hidden="true"></span><?php esc_html_e( 'Roll back', 'wp-crowdfunding' ); ?></a>
									<?php endif; ?>
									<a class="wpcf-gf-btn wpcf-gf-btn--primary" id="wpcf-gf-open" href="<?php echo esc_url( admin_url( 'admin.php?page=growfund' ) ); ?>"><?php esc_html_e( 'Open Growfund', 'wp-crowdfunding' ); ?><?php echo $arrow; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?></a>
								</div>
							</div>
						</section>

						<!-- Congratulations (after "Stay on Growfund") -->
						<section class="wpcf-gf-view gfw__grid<?php echo $kept ? ' is-active' : ''; ?>" data-view="congrats">
							<div class="gfw__panel gfw__main">
								<img class="gfw__hero" src="<?php echo esc_url( $this->img( 'rebrand-hero.png' ) ); ?>" alt="" width="1160" height="481" />
								<?php echo $bars( 3 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from integers. ?>
								<h1 class="gfw__title"><?php esc_html_e( 'Congratulations!', 'wp-crowdfunding' ); ?></h1>
								<p class="gfw__lead"><?php esc_html_e( 'You are now fully on Growfund. Welcome aboard.', 'wp-crowdfunding' ); ?></p>
								<ul class="gfw__facts">
									<li>
										<span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span>
										<div><strong><?php esc_html_e( 'WP Crowdfunding is switched off.', 'wp-crowdfunding' ); ?></strong> <?php esc_html_e( 'Your WooCommerce orders and payments carry on as before.', 'wp-crowdfunding' ); ?></div>
									</li>
									<li>
										<span class="dashicons dashicons-backup" aria-hidden="true"></span>
										<div>
											<strong><?php esc_html_e( 'Changed your mind?', 'wp-crowdfunding' ); ?></strong>
											<?php
											echo esc_html(
												sprintf(
													/* translators: %s: date */
													__( 'Your restore point is kept until %s. Turn WP Crowdfunding back on from Plugins and choose Roll back.', 'wp-crowdfunding' ),
													$kept_until
												)
											);
											?>
										</div>
									</li>
								</ul>
								<div class="gfw__actions">
									<a class="wpcf-gf-btn wpcf-gf-btn--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=growfund' ) ); ?>"><?php esc_html_e( 'Open Growfund', 'wp-crowdfunding' ); ?><?php echo $arrow; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup. ?></a>
								</div>
							</div>
						</section>
					</div>
				</div>
			</div>
			<?php
		}

		/* ------------------------------------------------------------------
		 * AJAX
		 * ---------------------------------------------------------------- */

		protected function guard() {
			check_ajax_referer( self::NONCE_ACTION, 'nonce' );

			if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'install_plugins' ) || ! current_user_can( 'activate_plugins' ) ) {
				wp_send_json_error( array( 'message' => __( 'Only an administrator can run the migration.', 'wp-crowdfunding' ) ), 403 );
			}
		}

		/** Step 1: restore point, install, activate. */
		public function ajax_prepare() {
			$this->guard();
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
			}

			// One run at a time (a second tab or a double click must not start a parallel run).
			$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
			$lock  = get_transient( self::LOCK_TRANSIENT );
			if ( $lock && $lock !== $token ) {
				wp_send_json_error( array( 'message' => __( 'A migration is already running in another tab or window. Close it, or wait a few minutes, then try again.', 'wp-crowdfunding' ) ) );
			}
			set_transient( self::LOCK_TRANSIENT, $token, 15 * MINUTE_IN_SECONDS );

			// Before anything is saved or changed: is there a Growfund that can migrate this site safely?
			$ready = $this->prepare_growfund();
			if ( is_wp_error( $ready ) ) {
				delete_transient( self::LOCK_TRANSIENT );
				wp_send_json_error(
					array(
						'message' => $ready->get_error_message(),
						'restore' => false,
					)
				);
			}

			require_once WPCF_DIR_PATH . 'includes/GrowfundRollback.php';

			$rollback = new GrowfundRollback();
			// A fresh start clears Growfund's leftover progress; an interrupted run keeps it and resumes.
			if ( ! $rollback->has_snapshot() ) {
				$rollback->reset_growfund_progress();
			}

			if ( ! $rollback->take_snapshot() ) {
				delete_transient( self::LOCK_TRANSIENT );
				wp_send_json_error(
					array(
						'message' => __( 'Could not save a restore point, so nothing was changed.', 'wp-crowdfunding' ),
						'restore' => false,
					)
				);
			}

			if ( ! function_exists( 'activate_plugin' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			if ( ! is_plugin_active( self::GROWFUND_FILE ) ) {
				$activated = activate_plugin( self::GROWFUND_FILE );
				if ( is_wp_error( $activated ) ) {
					delete_transient( self::LOCK_TRANSIENT );
					wp_send_json_error( array( 'message' => $activated->get_error_message() ) );
				}
			}

			wp_send_json_success();
		}

		/** Step 2 (a fresh request, so Growfund is loaded): apply store settings, skipping its wizard. */
		public function ajax_onboard() {
			$this->guard();

			if ( ! function_exists( 'growfund_app' ) ) {
				wp_send_json_error( array( 'message' => __( 'Growfund is not switched on yet. Try again.', 'wp-crowdfunding' ) ) );
			}

			do_action( 'growfund_apply_onboarding_from_wp_crowdfunding' );

			if ( function_exists( 'growfund_app' ) && ! growfund_app()->is_onboarding_completed() ) {
				wp_send_json_error( array( 'message' => __( 'Growfund could not be set up automatically.', 'wp-crowdfunding' ) ) );
			}

			wp_send_json_success();
		}

		/** Runs after the data has moved, before Growfund's final step switches this plugin off. */
		public function ajax_repair() {
			$this->guard();
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
			}

			require_once WPCF_DIR_PATH . 'includes/GrowfundRollback.php';
			require_once WPCF_DIR_PATH . 'includes/GrowfundRepair.php';

			try {
				$report = ( new GrowfundRepair() )->run();
			} catch ( \Throwable $e ) {
				wp_send_json_error(
					array(
						'message' => __( 'Something went wrong while checking the data. Try again.', 'wp-crowdfunding' ),
						'detail'  => $e->getMessage(),
					)
				);
			}

			wp_send_json_success( $report );
		}

		/** Gate before cutover: the result must match what we started from. */
		public function ajax_verify() {
			$this->guard();
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
			}

			require_once WPCF_DIR_PATH . 'includes/GrowfundRollback.php';
			require_once WPCF_DIR_PATH . 'includes/GrowfundVerify.php';

			try {
				$report = ( new GrowfundVerify() )->run();
			} catch ( \Throwable $e ) {
				wp_send_json_error(
					array(
						'message' => __( 'Something went wrong while checking the data. Try again.', 'wp-crowdfunding' ),
						'detail'  => $e->getMessage(),
					)
				);
			}

			if ( ! $report['ok'] ) {
				$shown = array_slice( $report['problems'], 0, 3 );
				wp_send_json_error(
					array(
						'message'  => __( 'Some migrated data does not match the original, so the migration was stopped before finishing.', 'wp-crowdfunding' ),
						'problems' => $shown,
						'more'     => count( $report['problems'] ) - count( $shown ),
					)
				);
			}

			require_once WPCF_DIR_PATH . 'includes/GrowfundAccounts.php';
			GrowfundAccounts::restore_guids();

			// Growfund builds its URL rules before its campaign type exists; let WordPress rebuild them on the next visit.
			delete_option( 'rewrite_rules' );

			wp_send_json_success(
				array(
					'campaigns'     => $report['campaigns'],
					'contributions' => $report['contributions'],
					'raised'        => ( new GrowfundVerify() )->money( $report['raised'] ),
				)
			);
		}

		/** "Remind me later": hide the banner for a week, then show it again. */
		public function ajax_snooze() {
			check_ajax_referer( self::NONCE_ACTION, 'nonce' );
			if ( current_user_can( 'manage_options' ) ) {
				$kind = isset( $_POST['kind'] ) && 'rollback' === sanitize_key( wp_unslash( $_POST['kind'] ) ) ? 'wpcf_growfund_rollback_snoozed_until' : self::SNOOZE_META;
				update_user_meta( get_current_user_id(), $kind, time() + self::SNOOZE_DAYS * DAY_IN_SECONDS );
			}
			wp_send_json_success();
		}

		/**
		 * Make sure the installed Growfund carries the migration fixes, installing or updating it from
		 * WordPress.org if needed. Older releases link pledges to the wrong rewards and break campaign links.
		 *
		 * @return true|\WP_Error
		 */
		protected function prepare_growfund() {
			if ( ! function_exists( 'activate_plugin' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			if ( ! $this->growfund_installed() ) {
				$installed = $this->install_growfund();
				if ( is_wp_error( $installed ) ) {
					return $installed;
				}
			} elseif ( ! $this->growfund_is_capable() ) {
				$updated = $this->install_growfund( true );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
			}

			if ( ! $this->growfund_is_capable() ) {
				return new \WP_Error( 'wpcf_growfund_outdated', __( 'This version of Growfund cannot migrate your site safely. Update Growfund when a newer version is available, then try again. Nothing was changed.', 'wp-crowdfunding' ) );
			}
			return true;
		}

		/** Growfund releases that include the migration fixes declare it in their plugin header. */
		protected function growfund_is_capable() {
			clearstatcache();
			$data = get_file_data( WP_PLUGIN_DIR . '/' . self::GROWFUND_FILE, array( 'migration' => 'WPCF Migration' ) );
			return (int) $data['migration'] >= 1;
		}

		protected function install_growfund( $update = false ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

			$api = plugins_api( 'plugin_information', array( 'slug' => 'growfund', 'fields' => array( 'sections' => false ) ) );
			if ( is_wp_error( $api ) ) {
				return $api;
			}

			if ( $update ) {
				// Never replace the installed copy with the same or an older release.
				$current = get_file_data( WP_PLUGIN_DIR . '/' . self::GROWFUND_FILE, array( 'version' => 'Version' ) );
				if ( ! version_compare( $api->version, $current['version'], '>' ) ) {
					return true;
				}
			}

			$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
			$result   = $upgrader->install( $api->download_link, array( 'overwrite_package' => $update ) );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( ! $this->growfund_installed() ) {
				return new \WP_Error( 'wpcf_install_failed', __( 'Growfund could not be installed. Install it from Plugins > Add New and try again.', 'wp-crowdfunding' ) );
			}
			return true;
		}
	}
}
