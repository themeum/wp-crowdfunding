<?php

namespace WPCF;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'MigrateIntoGrowfund' ) ) {
    class MigrateIntoGrowfund {
        public function __construct() 
        {
            add_action( 'admin_action_migrate_into_growfund', array( $this, 'migrate_to_growfund' ) ); // @todo: need to check if this is required or not
        }

        public function get_last_checked_time() 
        {
            $default = [
                'last_checked' => null,
                'iteration' => 0
            ];

            $last_check_info = get_option( 'wpcf_last_checked_info_for_growfund_migration', $default );

            if ( empty( $last_check_info ) ) {
                $last_check_info = $default;
            }

            return $last_check_info;
        }

        protected function add_styles() 
        {
          wp_enqueue_style('wpcf-migrate-to-growfund-css', WPCF_DIR_URL . 'assets/css/dist/migrate-to-growfund.css', ['dashicons'], wpcf_asset_version( 'assets/css/dist/migrate-to-growfund.css' ));
        }

        protected function add_scripts()
        {
            // The modal's progress view is driven by the migration script.
            \WPCF\Growfund_Migration\EraseCrowdfundingData::enqueue_assets();

            wp_enqueue_script('wpcf-migrate-to-growfund-scripts', WPCF_DIR_URL . 'assets/js/dist/migrate-to-growfund.min.js', array('wpcf-jquery-scripts', \WPCF\Growfund_Migration\EraseCrowdfundingData::SCRIPT), wpcf_asset_version( 'assets/js/dist/migrate-to-growfund.min.js' ), true);
        }

        /**
         * "Not ready yet" from the admin notice: hides the notice for a while.
         *
         * The migration itself runs in the notice's modal over admin-ajax
         * (see Growfund_Migration\Migration_Controller), without leaving the page.
         */
        public function migrate_to_growfund()
        {
            check_admin_referer( 'wpcf_migrate_nonce' );

            if ( ! isset( $_GET['referer'] ) || 'wp-crowdfunding' !== sanitize_key( wp_unslash( $_GET['referer'] ) ) ) {
                wp_die( esc_html__( 'Invalid request.', 'wp-crowdfunding' ), 400 );
            }

            if ( ! current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'You are not allowed to do this.', 'wp-crowdfunding' ), 403 );
            }

            $cancel_migration = isset( $_POST['cancel_migration'] ) ? absint( $_POST['cancel_migration'] ) : 0;

            if ( ! empty( $cancel_migration ) ) {
                $this->not_ready_yet();
            }

            wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
            exit;
        }

        protected function not_ready_yet() 
        {
            $last_check_info = $this->get_last_checked_time();

            update_option('wpcf_last_checked_info_for_growfund_migration', [
                'last_checked' => time(),
                'iteration' => ++$last_check_info['iteration']
            ]);

            wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );

            die();
        }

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

        /**
         * Show the notice until the migration has completed (and not on the
         * migration screen itself).
         */
        public function maybe_render_admin_notice() {
            if ( ! current_user_can( 'manage_options' ) || ! \WPCF\Growfund_Migration\EraseCrowdfundingData::should_show_notice() ) {
                return;
            }

            $this->render_admin_notice();
        }

        public function render_admin_notice() {
            $last_check_info = $this->get_last_checked_time();

            $twelve_hour = 12 * 60 * 60;
            $last_checked = (int) $last_check_info['last_checked'] ?? 0;

            // A run that was started (and not completed) is always offered, so it can be continued.
            $has_run = \WPCF\Growfund_Migration\Migration::has_run();

            if ( ! $has_run && !empty( $last_checked ) && $last_checked > ( time() - $twelve_hour ) ) {
                return '';
            }

            $this->add_styles();
            $this->add_scripts();
    
            $action_url = htmlspecialchars_decode(
                wp_nonce_url(
                    add_query_arg( 
                        array( 
                            'action' => 'migrate_into_growfund', 
                            'referer' => 'wp-crowdfunding' 
                        ), 
                        admin_url() 
                    ),
                    'wpcf_migrate_nonce'
                )
            );
    
            ?>
            <div id="wpcf-migration-notice" class="wpcf-admin-migration notice wpcf-migration-notice" role="region" aria-labelledby="wpcf-gf-notice-title">
                <div class="wpcf-gf-promo">
                    <div class="wpcf-gf-promo__text">
                        <h3 id="wpcf-gf-notice-title"><?php esc_html_e( 'WP Crowdfunding is now Growfund', 'wp-crowdfunding' ); ?></h3>
                        <p>
                            <?php esc_html_e( 'WP Crowdfunding will stop receiving new features and will be removed from WordPress.org. Your campaigns and contributions are copied into Growfund, and your original data stays until you choose to erase it.', 'wp-crowdfunding' ); ?>
                            <a href="<?php echo esc_url( 'https://growfund.com/blog/wp-crowdfunding-is-now-growfund/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Read the announcement', 'wp-crowdfunding' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wp-crowdfunding' ); ?></span><span aria-hidden="true"> &#8599;</span></a>
                        </p>
                        <form class="wpcf-migration-consent-wrapper" method="POST" action="<?php echo esc_url( $action_url ) ?>">
                            <div class="wpcf-migration-consent-btn-wrapper">
                                <button id="wpcf-migration-confirm-btn" type="button" class="wpcf-migration-confirm-btn active" aria-haspopup="dialog" aria-controls="wpcf-migration-mode-modal">
                                    <span class="dashicons dashicons-randomize" aria-hidden="true"></span>
                                    <?php $has_run ? esc_html_e( 'Continue migration', 'wp-crowdfunding' ) : esc_html_e( 'Start safe migration', 'wp-crowdfunding' ); ?>
                                </button>
                                <button id="wpcf-migration-cancel-btn" type="button" class="wpcf-migration-cancel-btn">
                                    <input type="hidden" id="wpcf-migration-cancel-input" name="cancel_migration" value="0" />
                                    <span class="dashicons dashicons-clock" aria-hidden="true"></span>
                                    <?php esc_html_e( 'Remind me later', 'wp-crowdfunding' ); ?>
                                </button>
                            </div>
                        </form>
                    </div>
                    <img class="wpcf-gf-promo__art" src="<?php echo esc_url( WPCF_DIR_URL . 'assets/images/migration/rebrand-banner.png' ); ?>" alt="" width="640" height="265" />
                </div>

                <div id="wpcf-migration-mode-modal" class="wpcf-migration-modal" role="dialog" aria-modal="true" aria-labelledby="<?php echo $has_run ? 'wpcf-gf-migrate-title' : 'wpcf-migration-mode-title'; ?>" data-has-run="<?php echo $has_run ? '1' : '0'; ?>" data-erase-url="<?php echo esc_url( \WPCF\Growfund_Migration\EraseCrowdfundingData::url() ); ?>" hidden>
                    <div class="wpcf-migration-modal-backdrop"></div>
                    <div class="wpcf-gf-screen">
                    <img class="wpcf-gf-screen__wordmark" src="<?php echo esc_url( WPCF_DIR_URL . 'assets/images/growfund-wordmark.svg' ); ?>" alt="Growfund" width="120" height="24" />
                    <div class="wpcf-migration-modal-dialog">
                        <img class="wpcf-gf-screen__hero" src="<?php echo esc_url( WPCF_DIR_URL . 'assets/images/migration/rebrand-hero.png' ); ?>" alt="" width="1160" height="481" />
                        <?php // View 1: choose the mode (first run only). ?>
                        <div class="wpcf-migration-modal-view" data-view="mode"<?php echo $has_run ? ' hidden' : ''; ?>>
                            <h2 id="wpcf-migration-mode-title" class="wpcf-migration-modal-title">
                                <?php esc_html_e( 'Choose your Growfund mode', 'wp-crowdfunding' ) ?>
                            </h2>
                            <p id="wpcf-migration-mode-desc" class="wpcf-migration-modal-text">
                                <?php esc_html_e( 'Your campaigns and contributions are migrated into this mode.', 'wp-crowdfunding' ) ?>
                            </p>
                            <fieldset class="wpcf-migration-mode-options">
                                <legend class="screen-reader-text"><?php esc_html_e( 'Growfund mode', 'wp-crowdfunding' ) ?></legend>
                                <label class="wpcf-migration-mode-option">
                                    <input type="radio" name="wpcf_gf_mode" value="pledge" required />
                                    <span>
                                        <strong><?php esc_html_e( 'Reward-based', 'wp-crowdfunding' ) ?></strong>
                                        <span><?php esc_html_e( 'Backers pledge and receive rewards.', 'wp-crowdfunding' ) ?></span>
                                    </span>
                                </label>
                                <label class="wpcf-migration-mode-option">
                                    <input type="radio" name="wpcf_gf_mode" value="donation" required />
                                    <span>
                                        <strong><?php esc_html_e( 'Donation-based', 'wp-crowdfunding' ) ?></strong>
                                        <span><?php esc_html_e( 'Supporters donate without rewards.', 'wp-crowdfunding' ) ?></span>
                                    </span>
                                </label>
                            </fieldset>
                            <p>
                                <?php esc_html_e( 'Growfund\'s payment, general and mode settings will be overwritten with your WooCommerce store settings and the mode chosen here. Your WP Crowdfunding data will not be changed.', 'wp-crowdfunding' ) ?>
                            </p>
                            <div class="wpcf-migration-modal-btn-wrapper">
                                <button id="wpcf-migration-mode-confirm" type="button" class="wpcf-migration-confirm-btn" disabled>
                                    <?php esc_html_e( 'Start safe migration', 'wp-crowdfunding' ) ?>
                                </button>
                                <button type="button" class="wpcf-migration-cancel-btn" data-modal-close>
                                    <?php esc_html_e( 'Cancel', 'wp-crowdfunding' ) ?>
                                </button>
                            </div>
                        </div>

                        <?php // View 2: progress of the run, driven by assets/js/growfund-migration.js. ?>
                        <?php include WPCF_DIR_PATH . 'includes/growfund-migration/views/modal-growfund-migration.php'; ?>
                    </div>
                    </div>
                </div>
            </div>
            <?php
        }
    }
}
