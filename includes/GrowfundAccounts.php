<?php

namespace WPCF;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPCF\GrowfundAccounts' ) ) {
	/**
	 * The part of the restore point that is not campaign data: what Growfund changes on user accounts
	 * (roles, display names, its own user meta), and whether the Pro add-on was switched on.
	 */
	class GrowfundAccounts {

		const TABLE_SUFFIX = 'wpcf_growfund_snapshot_users';
		const PRO_OPTION   = 'wpcf_growfund_pro_was_active';

		protected static function table() {
			global $wpdb;
			return $wpdb->prefix . self::TABLE_SUFFIX;
		}

		public static function save() {
			global $wpdb;
			$table = self::table();
			$caps  = $wpdb->prefix . 'capabilities';

			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// One query, so it stays quick on sites with many backers.
			$ok = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"CREATE TABLE {$table} AS SELECT u.ID AS user_id, u.display_name,
						( SELECT MAX(c.meta_value) FROM {$wpdb->usermeta} c WHERE c.user_id = u.ID AND c.meta_key = %s ) AS caps,
						EXISTS( SELECT 1 FROM {$wpdb->usermeta} g WHERE g.user_id = u.ID AND g.meta_key LIKE %s ) AS had_meta
					FROM {$wpdb->users} u",
					$caps,
					$wpdb->esc_like( 'growfund_' ) . '%'
				)
			);

			$pro = preg_grep( '#^wp-crowdfunding-pro/#', (array) get_option( 'active_plugins', array() ) );
			update_option( self::PRO_OPTION, $pro ? reset( $pro ) : '', false );

			// Was Growfund already in use here? If not, what it sets up is ours to remove on rollback.
			update_option( 'wpcf_growfund_was_set_up', get_option( 'growfund_is_onboarding_completed' ) ? 1 : 0, false );

			return false !== $ok && self::save_guids();
		}

		/** Growfund rewrites the GUID of every post on the site, so keep the originals. */
		protected static function save_guids() {
			global $wpdb;
			$table = self::table() . '_guids';
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return false !== $wpdb->query( "CREATE TABLE {$table} (PRIMARY KEY (ID)) AS SELECT ID, guid FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		public static function restore_guids() {
			global $wpdb;
			$table = self::table() . '_guids';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
				$wpdb->query( "UPDATE {$wpdb->posts} p INNER JOIN {$table} g ON g.ID = p.ID SET p.guid = g.guid WHERE p.guid <> g.guid" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}

		/** Remove the pages and internal product Growfund created when the migration set it up. */
		protected static function remove_growfund_setup() {
			global $wpdb;
			$table = self::table() . '_guids';
			if ( get_option( 'wpcf_growfund_was_set_up', 1 ) || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return;
			}

			$existed = function ( $id ) use ( $wpdb, $table ) {
				return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			};

			foreach ( (array) get_option( 'growfund_page', array() ) as $id ) {
				if ( $id && ! $existed( $id ) && 'page' === get_post_type( $id ) ) {
					wp_delete_post( (int) $id, true );
				}
			}

			// Keep the internal product if an order placed on Growfund still points at it.
			$product = (int) get_option( 'growfund_wc_product_id' );
			if ( $product && ! $existed( $product ) && ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key = '_product_id' AND meta_value = %d LIMIT 1", $product ) ) ) {
				wp_delete_post( $product, true );
				delete_option( 'growfund_wc_product_id' );
			}

			// So that migrating again creates them afresh.
			delete_option( 'growfund_page' );
			delete_option( 'growfund_is_onboarding_completed' );
		}

		public static function restore() {
			self::restore_guids();
			self::remove_growfund_setup();
			global $wpdb;
			$table = self::table();

			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
				$last = 0;
				do {
					$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id > %d ORDER BY user_id LIMIT 500", $last ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					foreach ( $rows as $row ) {
						$last = (int) $row->user_id;
						self::restore_user( $row );
					}
				} while ( $rows );
			}

			$pro = (string) get_option( self::PRO_OPTION );
			if ( $pro ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				activate_plugin( $pro );
			}
		}

		protected static function restore_user( $row ) {
			global $wpdb;
			$user = new \WP_User( (int) $row->user_id );
			if ( ! $user->exists() ) {
				return;
			}

			// Only take away Growfund roles that were not there before; other role changes are left alone.
			$before = (array) maybe_unserialize( $row->caps );
			// Read the raw capabilities: with Growfund switched off its roles are no longer registered, so
			// $user->roles and remove_role() would both skip them.
			foreach ( array_keys( (array) $user->caps ) as $role ) {
				if ( 0 === strpos( $role, 'growfund_' ) && empty( $before[ $role ] ) ) {
					$user->remove_cap( $role );
				}
			}

			if ( ! (int) $row->had_meta ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s", $user->ID, $wpdb->esc_like( 'growfund_' ) . '%' ) );
			}

			if ( $user->display_name !== $row->display_name ) {
				$wpdb->update( $wpdb->users, array( 'display_name' => $row->display_name ), array( 'ID' => $user->ID ) );
			}

			clean_user_cache( $user->ID );
		}

		public static function discard() {
			global $wpdb;
			$table = self::table();
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DROP TABLE IF EXISTS {$table}_guids" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			delete_option( self::PRO_OPTION );
			delete_option( 'wpcf_growfund_was_set_up' );
		}
	}
}
