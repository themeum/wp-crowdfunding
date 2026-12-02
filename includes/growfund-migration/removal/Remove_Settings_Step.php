<?php
/**
 * Trashes the WP Crowdfunding pages and removes the Campaign Creator role and
 * capability. Runs last.
 *
 * Done with SQL as WordPress would store it (trash meta and "__trashed" slug
 * for pages; the roles option for roles), without wp_trash_post() or
 * remove_role() and their hooks.
 *
 * WP Crowdfunding's settings are kept, so the plugin keeps working while it
 * stays active, and the migration's own options still record that the
 * migration and removal completed.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Removal;

use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Cache;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Writers\Meta_Writer;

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
			return 'settings';
		}

		public function label() {
			return __( 'Pages & roles', 'wp-crowdfunding' );
		}

		public function count_total() {
			return 1;
		}

		public function next_ids( $cursor, $limit ) {
			return $cursor < 1 ? array( 1 ) : array();
		}

		public function tables() {
			return array( 'posts', 'postmeta', 'options' );
		}

		public function process( array $ids ) {
			$options = Db::table( 'options' );
			$posts   = Db::table( 'posts' );

			// The pages.
			list( $in, $bindings ) = Db::in_list( self::PAGE_OPTIONS, 'o' );
			$page_ids              = array_values( array_filter( array_map( 'intval', Db::col( "SELECT option_value FROM {$options} WHERE option_name IN ({$in})", $bindings ) ) ) );
			if ( $page_ids ) {
				$pages = Db::select(
					"SELECT ID, post_status, post_name FROM {$posts} WHERE ID IN (" . Db::id_list( $page_ids ) . ') AND post_type = :type AND post_status <> :trash',
					array(
						'type'  => 'page',
						'trash' => 'trash',
					)
				);
				$meta  = array();
				$names = array();
				foreach ( $pages as $page ) {
					$meta[] = array( (int) $page->ID, '_wp_trash_meta_status', (string) $page->post_status );
					$meta[] = array( (int) $page->ID, '_wp_trash_meta_time', time() );
					if ( '' !== (string) $page->post_name && false === strpos( (string) $page->post_name, '__trashed' ) ) {
						$meta[]                     = array( (int) $page->ID, '_wp_desired_post_slug', (string) $page->post_name );
						$names[ (int) $page->ID ] = _truncate_post_slug( (string) $page->post_name, 191 ) . '__trashed';
					}
				}
				if ( $pages ) {
					$ids_list = Db::id_list( wp_list_pluck( $pages, 'ID' ) );
					Db::execute( "UPDATE {$posts} SET post_status = :trash WHERE ID IN ({$ids_list})", array( 'trash' => 'trash' ) );
					Db::update_by_key( 'posts', 'ID', 'post_name', $names );
					Meta_Writer::insert( 'postmeta', $meta );
					Cache::posts( wp_list_pluck( $pages, 'ID' ) );
				}
			}

			// The Campaign Creator role and the capability, in the roles option.
			$key   = Db::wpdb()->get_blog_prefix() . 'user_roles';
			$raw   = Db::scalar( "SELECT option_value FROM {$options} WHERE option_name = :name", array( 'name' => $key ) );
			$roles = null === $raw ? null : maybe_unserialize( $raw );
			if ( is_array( $roles ) ) {
				unset( $roles['campaign_creator'] );
				foreach ( $roles as $name => $role ) {
					if ( isset( $role['capabilities']['campaign_form_submit'] ) ) {
						unset( $roles[ $name ]['capabilities']['campaign_form_submit'] );
					}
				}
				Db::execute(
					"UPDATE {$options} SET option_value = :value WHERE option_name = :name",
					array(
						'value' => serialize( $roles ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
						'name'  => $key,
					)
				);
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( $key, 'options' );
			}

			$result = new Batch_Result();
			return $result->migrated();
		}
	}
}
