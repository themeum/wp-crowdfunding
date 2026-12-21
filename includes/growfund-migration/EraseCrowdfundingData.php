<?php
/**
 * The "Erase Data" tab in Crowdfunding → Settings (removal of the
 * original data) and the assets shared with the migration modal.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\EraseCrowdfundingData' ) ) {

	class EraseCrowdfundingData {

		const TAB = 'growfund-migration';

		/** Set to 1 once the migration was started from the admin notice modal. */
		const AGREED_OPTION = 'growfund_agree_to_migrate_from_crowdfunding';

		/** Handle of assets/js/growfund-migration.js. */
		const SCRIPT = 'wpcf-growfund-migration';

		public function __construct() {
			add_filter( 'wpcf_settings_panel_tabs', array( $this, 'add_tab' ) );
			add_filter( 'wpcf_settings_tab_has_form_actions', array( $this, 'hide_form_actions' ), 10, 2 );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		}

		public static function url( array $args = array() ) {
			return add_query_arg(
				array_merge(
					array(
						'page' => 'wpcf-settings',
						'tab'  => self::TAB,
					),
					$args
				),
				admin_url( 'admin.php' )
			);
		}

		public static function is_screen() {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
			return is_admin()
				&& isset( $_GET['page'], $_GET['tab'] )
				&& 'wpcf-settings' === sanitize_key( wp_unslash( $_GET['page'] ) )
				&& self::TAB === sanitize_key( wp_unslash( $_GET['tab'] ) );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}

		/**
		 * The tab appears only once "Migrate to Growfund" was clicked, a run has
		 * started, or the migration has completed.
		 */
		public static function is_growfund_tab_visible() {
			return 1 === (int) get_option( self::AGREED_OPTION )
				|| Migration::has_run();
		}

		public function add_tab( $tabs ) {
			if ( ! self::is_growfund_tab_visible() ) {
				return $tabs;
			}

			$tabs[ self::TAB ] = array(
				'tab_name'       => __( 'Erase Data', 'wp-crowdfunding' ),
				'load_form_file' => WPCF_DIR_PATH . 'includes/growfund-migration/views/tab-growfund-migration.php',
			);
			return $tabs;
		}

		/**
		 * The settings page wraps every tab in a form with Save/Reset buttons.
		 * This tab has its own actions and saves nothing.
		 */
		public function hide_form_actions( $show, $tab ) {
			return self::TAB === $tab ? false : $show;
		}

		public function enqueue() {
			if ( ! self::is_screen() || ! self::is_growfund_tab_visible() ) {
				return;
			}
			self::enqueue_assets();
		}

		/**
		 * Style and script shared by the migration modal (admin notice) and the
		 * removal section (settings tab). Safe to call more than once.
		 */
		public static function enqueue_assets() {
			static $done = false;
			if ( $done ) {
				return;
			}
			$done = true;

			wp_enqueue_style( 'wpcf-migrate-to-growfund-css', WPCF_DIR_URL . 'assets/css/dist/migrate-to-growfund.css', array(), wpcf_asset_version( 'assets/css/dist/migrate-to-growfund.css' ) );

			$script = 'production' === WPCF_ENV || file_exists( WPCF_DIR_PATH . 'assets/js/dist/growfund-migration.min.js' )
				? 'assets/js/dist/growfund-migration.min.js'
				: 'assets/js/growfund-migration.js';

			wp_enqueue_script( self::SCRIPT, WPCF_DIR_URL . $script, array( 'jquery' ), wpcf_asset_version( $script ), true );
			wp_localize_script( self::SCRIPT, 'wpcfGrowfundMigration', self::script_config() );
		}

		/**
		 * @return array Data for assets/js/growfund-migration.js.
		 */
		public static function script_config() {
			return array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'migration_nonce' => wp_create_nonce( Migration_Controller::NONCE ),
				'confirmWord'     => Removal::CONFIRM_WORD,
				'i18n'            => array(
					'status'            => array(
						'idle'            => __( 'Not started', 'wp-crowdfunding' ),
						'running'         => __( 'Running', 'wp-crowdfunding' ),
						'paused'          => __( 'Paused', 'wp-crowdfunding' ),
						'failed'          => __( 'Stopped by an error', 'wp-crowdfunding' ),
						'needs_attention' => __( 'Finished with failed records', 'wp-crowdfunding' ),
						'completed'       => __( 'Completed', 'wp-crowdfunding' ),
					),
					'loading'           => __( 'Loading…', 'wp-crowdfunding' ),
					'settingUp'         => __( 'Installing and activating Growfund…', 'wp-crowdfunding' ),
					/* translators: %d: number of contributions */
					'confirmModeSwitch' => __( 'Growfund already has %d contributions in the other mode. They will be hidden while Growfund is in the selected mode. Continue?', 'wp-crowdfunding' ),
					'confirmRemoval'    => __( 'This permanently deletes the original WP Crowdfunding data. It cannot be undone. Continue?', 'wp-crowdfunding' ),
					'confirmRollback'   => __( 'Go back to WP Crowdfunding? The copies the migration made in Growfund are removed. Your original data is not touched.', 'wp-crowdfunding' ),
					'rolledBack'        => __( 'Done. WP Crowdfunding is back.', 'wp-crowdfunding' ),
					'confirmDeactivate' => __( 'Deactivate WP Crowdfunding (and WP Crowdfunding Pro)?', 'wp-crowdfunding' ),
					'requestFailed'     => __( 'The request failed. Check your connection; the run resumes from where it stopped.', 'wp-crowdfunding' ),
					'retrying'          => __( 'Another batch is still running. Waiting…', 'wp-crowdfunding' ),
					'of'                => __( 'of', 'wp-crowdfunding' ),
					'migrated'          => __( 'migrated', 'wp-crowdfunding' ),
					'removed'           => __( 'removed', 'wp-crowdfunding' ),
					'skipped'           => __( 'skipped', 'wp-crowdfunding' ),
					'failed'            => __( 'failed', 'wp-crowdfunding' ),
					/* translators: %d: number of records */
					'pendingSync'       => __( '(%d new records to sync)', 'wp-crowdfunding' ),
					'upToDate'          => __( '(up to date)', 'wp-crowdfunding' ),
					'synced'            => __( 'synced', 'wp-crowdfunding' ),
				),
			);
		}

		/**
		 * Whether the "Migrate to Growfund" notice should still be shown.
		 */
		public static function should_show_notice() {
			if ( self::is_screen() ) {
				return false;
			}
			return ! Migration::is_completed();
		}
	}
}
