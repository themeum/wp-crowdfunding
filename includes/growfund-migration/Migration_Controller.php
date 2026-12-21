<?php
/**
 * admin-ajax endpoints behind the migration modal and the Growfund Migration settings tab.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Migration_Controller' ) ) {

	class Migration_Controller {

		const NONCE = 'wpcf_growfund_migration';

		public function __construct() {
			$actions = array(
				'wp_ajax_wpcf_gf_setup_growfund'         => 'setup_growfund',
				'wp_ajax_wpcf_gf_migration_status'       => 'migration_status',
				'wp_ajax_wpcf_gf_migration_start'        => 'migration_start',
				'wp_ajax_wpcf_gf_migration_resume'       => 'migration_resume',
				'wp_ajax_wpcf_gf_migration_pause'        => 'migration_pause',
				'wp_ajax_wpcf_gf_migration_batch'        => 'migration_batch',
				'wp_ajax_wpcf_gf_migration_retry'        => 'migration_retry',
				'wp_ajax_wpcf_gf_migration_sync'         => 'migration_sync',
				'wp_ajax_wpcf_gf_removal_status'         => 'removal_status',
				'wp_ajax_wpcf_gf_removal_start'          => 'removal_start',
				'wp_ajax_wpcf_gf_removal_batch'          => 'removal_batch',
				'wp_ajax_wpcf_gf_deactivate_crowdfunding' => 'deactivate_crowdfunding',
				'wp_ajax_wpcf_gf_rollback_status'        => 'rollback_status',
				'wp_ajax_wpcf_gf_rollback_start'         => 'rollback_start',
				'wp_ajax_wpcf_gf_rollback_batch'         => 'rollback_batch',
			);
			foreach ( $actions as $action => $method ) {
				add_action( $action, array( $this, $method ) );
			}
		}

		protected function authorize() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'wp-crowdfunding' ) ), 403 );
			}
			if ( false === check_ajax_referer( self::NONCE, 'nonce', false ) ) {
				wp_send_json_error( array( 'message' => __( 'Your session expired. Reload the page and try again.', 'wp-crowdfunding' ) ), 403 );
			}
		}

		protected function respond( $result, $status_callback ) {
			if ( is_wp_error( $result ) ) {
				wp_send_json_error(
					array(
						'message' => $result->get_error_message(),
						'state'   => call_user_func( $status_callback ),
					)
				);
			}
			$data          = is_array( $result ) ? $result : array();
			$data['state'] = call_user_func( $status_callback );
			wp_send_json_success( $data );
		}

		/* ---------- Migration ---------- */

		/**
		 * First request of the modal's "Start migration": records the consent and
		 * installs / activates Growfund. Growfund only boots on the next request,
		 * so the browser starts the migration with a separate request.
		 */
		public function setup_growfund() {
			$this->authorize();

			$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
			if ( ! in_array( $mode, array( 'donation', 'pledge' ), true ) ) {
				wp_send_json_error( array( 'message' => __( 'Choose donation or reward (pledge) mode first.', 'wp-crowdfunding' ) ) );
			}

			update_option( EraseCrowdfundingData::AGREED_OPTION, 1 );

			if ( ! Growfund::is_installed() ) {
				if ( ! current_user_can( 'install_plugins' ) || ! \WPCF\MigrateIntoGrowfund::install_growfund_plugin() ) {
					wp_send_json_error( array( 'message' => __( 'Growfund could not be installed automatically. Install it from Plugins → Add New, then try again.', 'wp-crowdfunding' ) ) );
				}
			}

			if ( ! is_plugin_active( Growfund::PLUGIN ) ) {
				if ( ! current_user_can( 'activate_plugins' ) || ! \WPCF\MigrateIntoGrowfund::activate_growfund_plugin() ) {
					wp_send_json_error( array( 'message' => __( 'Growfund could not be activated. Activate it from the Plugins page, then try again.', 'wp-crowdfunding' ) ) );
				}
			}

			wp_send_json_success();
		}

		public function migration_status() {
			$this->authorize();
			$migration = new Migration();
			$this->respond( array(), array( $migration, 'status' ) );
		}

		public function migration_start() {
			$this->authorize();
			$mode      = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
			$migration = new Migration();
			$this->respond( $migration->start( $mode ), array( $migration, 'status' ) );
		}

		public function migration_resume() {
			$this->authorize();
			$migration = new Migration();
			$this->respond( $migration->resume(), array( $migration, 'status' ) );
		}

		public function migration_pause() {
			$this->authorize();
			$migration = new Migration();
			$this->respond( $migration->pause(), array( $migration, 'status' ) );
		}

		public function migration_batch() {
			$this->authorize();
			$migration = new Migration();
			$this->respond( $migration->run_batch(), array( $migration, 'status' ) );
		}

		public function migration_retry() {
			$this->authorize();
			$migration = new Migration();
			$this->respond( $migration->retry_failed(), array( $migration, 'status' ) );
		}

		/** "Sync new data": bring over what was added after the migration completed. */
		public function migration_sync() {
			$this->authorize();
			$migration = new Migration();
			$this->respond( $migration->sync(), array( $migration, 'status' ) );
		}

		/* ---------- Removal ---------- */

		public function removal_status() {
			$this->authorize();
			$removal = new Removal();
			$this->respond( array(), array( $removal, 'status' ) );
		}

		public function removal_start() {
			$this->authorize();
			$confirm = isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
			$removal = new Removal();
			$this->respond( $removal->start( $confirm ), array( $removal, 'status' ) );
		}

		public function removal_batch() {
			$this->authorize();
			$removal = new Removal();
			$this->respond( $removal->run_batch(), array( $removal, 'status' ) );
		}

		/* ---------- Going back ---------- */

		public function rollback_status() {
			$this->authorize();
			$rollback = new Rollback();
			$this->respond( array(), array( $rollback, 'status' ) );
		}

		public function rollback_start() {
			$this->authorize();
			$rollback = new Rollback();
			$this->respond( $rollback->start(), array( $rollback, 'status' ) );
		}

		public function rollback_batch() {
			$this->authorize();
			$rollback = new Rollback();
			$this->respond( $rollback->run_batch(), array( $rollback, 'status' ) );
		}

		public function deactivate_crowdfunding() {
			$this->authorize();
			if ( ! current_user_can( 'activate_plugins' ) ) {
				wp_send_json_error( array( 'message' => __( 'You are not allowed to deactivate plugins.', 'wp-crowdfunding' ) ), 403 );
			}
			if ( ! Removal::is_completed() ) {
				wp_send_json_error( array( 'message' => __( 'Remove the original data first.', 'wp-crowdfunding' ) ) );
			}
			if ( ! function_exists( 'deactivate_plugins' ) ) {
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$setup = new \WPCF\Initial_Setup();
			$setup->deactivate();
			wp_send_json_success( array( 'redirect' => admin_url( 'plugins.php' ) ) );
		}
	}
}
