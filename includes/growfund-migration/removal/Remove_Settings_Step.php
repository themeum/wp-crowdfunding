<?php
/**
 * Trashes the WP Crowdfunding pages and removes the Campaign Creator role and
 * capability. Runs last.
 *
 * Nothing is deleted from the options table: WP Crowdfunding's settings are
 * kept, so the plugin keeps working (its templates are resolved from them)
 * for as long as it stays active, and the migration bookkeeping options
 * (wpcf_growfund_*) still record that the migration and removal completed.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Removal;

use WPCF\Growfund_Migration\Steps\Abstract_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal\Remove_Settings_Step' ) ) {

	class Remove_Settings_Step extends Abstract_Step {

		/** Options holding the IDs of the WP Crowdfunding pages (read only). */
		const PAGE_OPTIONS = array(
			'wpneo_crowdfunding_dashboard_page_id',
			'wpneo_form_page_id',
			'wpneo_listing_page_id',
			'wpneo_registration_page_id',
		);

		public function key() {
			// Unchanged so saved removal state still matches this step.
			return 'settings';
		}

		public function label() {
			return __( 'Pages & roles', 'wp-crowdfunding' );
		}

		public function count_total() {
			return 1;
		}

		public function fetch_ids( $cursor, $limit ) {
			return $cursor < 1 ? array( 1 ) : array();
		}

		public function uses_transaction() {
			return false;
		}

		public function process( $id ) {
			foreach ( self::PAGE_OPTIONS as $option ) {
				$page_id = (int) get_option( $option );
				if ( $page_id && 'page' === get_post_type( $page_id ) ) {
					wp_trash_post( $page_id );
				}
			}

			remove_role( 'campaign_creator' );
			foreach ( wp_roles()->role_objects as $role ) {
				if ( $role->has_cap( 'campaign_form_submit' ) ) {
					$role->remove_cap( 'campaign_form_submit' );
				}
			}

			return self::RESULT_MIGRATED;
		}
	}
}
