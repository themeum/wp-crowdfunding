<?php
/**
 * Removes the migration restore point, if one is still stored, when the plugin is deleted.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wpcf_growfund_snapshot_users" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
delete_option( 'wpcf_growfund_pro_was_active' );
delete_option( 'wpcf_growfund_was_set_up' );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wpcf_growfund_snapshot_users_guids" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wpcf_growfund_snapshot" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

foreach ( array( 'wpcf_growfund_snapshot_taken', 'wpcf_growfund_snapshot_expires' ) as $option ) {
	delete_option( $option );
}

delete_metadata( 'user', 0, 'wpcf_growfund_notice_snoozed_until', '', true );
delete_metadata( 'user', 0, 'wpcf_growfund_rollback_snoozed_until', '', true );
