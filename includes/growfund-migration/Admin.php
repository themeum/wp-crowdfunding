<?php
/**
 * The "Growfund Migration" tab in Crowdfunding → Settings.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Admin' ) ) {

	class Admin {

		const TAB = 'growfund-migration';

		/** Set to 1 once "Migrate to Growfund" was submitted from the admin notice. */
		const AGREED_OPTION = 'growfund_agree_to_migrate_from_crowdfunding';

		/**
		 * Per-user transient (suffixed with the user ID) holding the mode chosen in
		 * the admin notice popup; the migration tab starts with it once, then clears it.
		 */
		const AUTOSTART_TRANSIENT = 'wpcf_gf_autostart_';
		const AUTOSTART_TTL       = 600;

		/**
		 * Remember that the migration screen should start right away in this mode.
		 *
		 * @param string $mode 'donation' or 'pledge'.
		 */
		public static function queue_autostart( $mode ) {
			set_transient( self::AUTOSTART_TRANSIENT . get_current_user_id(), $mode, self::AUTOSTART_TTL );
		}

		/**
		 * Read and clear the queued autostart mode for the current user.
		 *
		 * @return string The mode, or '' when nothing is queued.
		 */
		public static function take_autostart() {
			$key  = self::AUTOSTART_TRANSIENT . get_current_user_id();
			$mode = get_transient( $key );
			if ( false === $mode ) {
				return '';
			}
			delete_transient( $key );
			return in_array( $mode, array( 'donation', 'pledge' ), true ) ? $mode : '';
		}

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
				|| Migration::is_completed()
				|| ! empty( get_option( Migration::STATE_OPTION ) );
		}

		public function add_tab( $tabs ) {
			if ( ! self::is_growfund_tab_visible() ) {
				return $tabs;
			}

			$tabs[ self::TAB ] = array(
				'tab_name'       => __( 'Growfund Migration', 'wp-crowdfunding' ),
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

			wp_enqueue_style( 'wpcf-migrate-to-growfund-css', WPCF_DIR_URL . 'assets/css/dist/migrate-to-growfund.css', array(), wpcf_asset_version( 'assets/css/dist/migrate-to-growfund.css' ) );

			$script = 'production' === WPCF_ENV || file_exists( WPCF_DIR_PATH . 'assets/js/dist/growfund-migration.min.js' )
				? 'assets/js/dist/growfund-migration.min.js'
				: 'assets/js/growfund-migration.js';

			wp_enqueue_script( 'wpcf-growfund-migration', WPCF_DIR_URL . $script, array( 'jquery' ), wpcf_asset_version( $script ), true );

			// Queued by the admin notice popup; consumed here so a reload does not start again.
			$autostart_mode = self::take_autostart();

			wp_localize_script(
				'wpcf-growfund-migration',
				'wpcfGrowfundMigration',
				array(
					'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
					'migration_nonce' => wp_create_nonce( Migration_Controller::NONCE ),
					'autostart'   => $autostart_mode,
					'growfundUrl' => admin_url( 'admin.php?page=growfund' ),
					'confirmWord' => Removal::CONFIRM_WORD,
					'i18n'        => array(
						'status'            => array(
							'idle'            => __( 'Not started', 'wp-crowdfunding' ),
							'running'         => __( 'Running', 'wp-crowdfunding' ),
							'paused'          => __( 'Paused', 'wp-crowdfunding' ),
							'failed'          => __( 'Stopped by an error', 'wp-crowdfunding' ),
							'needs_attention' => __( 'Finished with failed records', 'wp-crowdfunding' ),
							'completed'       => __( 'Completed', 'wp-crowdfunding' ),
						),
						'chooseMode'        => __( 'Choose donation or reward (pledge) mode first.', 'wp-crowdfunding' ),
						'confirmStart'      => __( 'Start the migration? Growfund\'s payment, general and mode settings will be overwritten. Your WP Crowdfunding data will not be changed.', 'wp-crowdfunding' ),
						/* translators: %d: number of contributions */
						'confirmModeSwitch' => __( 'Growfund already has %d contributions in the other mode. They will be hidden while Growfund is in the selected mode. Continue?', 'wp-crowdfunding' ),
						'confirmRemoval'    => __( 'This permanently deletes the original WP Crowdfunding data. It cannot be undone. Continue?', 'wp-crowdfunding' ),
						'confirmDeactivate' => __( 'Deactivate WP Crowdfunding (and WP Crowdfunding Pro)?', 'wp-crowdfunding' ),
						'requestFailed'     => __( 'The request failed. Check your connection; the run resumes from where it stopped.', 'wp-crowdfunding' ),
						'retrying'          => __( 'Another batch is still running. Waiting…', 'wp-crowdfunding' ),
						'of'                => __( 'of', 'wp-crowdfunding' ),
						'migrated'          => __( 'migrated', 'wp-crowdfunding' ),
						'removed'           => __( 'removed', 'wp-crowdfunding' ),
						'skipped'           => __( 'skipped', 'wp-crowdfunding' ),
						'failed'            => __( 'failed', 'wp-crowdfunding' ),
					),
				)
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
