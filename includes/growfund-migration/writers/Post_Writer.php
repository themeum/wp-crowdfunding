<?php
/**
 * Bulk insert of wp_posts rows.
 *
 * Every row is inserted with a unique marker in guid, read back by primary
 * key range + marker (IDs of a multi-row INSERT are not assumed contiguous),
 * and then given its final guid in one UPDATE. No wp_insert_post(), so no
 * save_post / transition_post_status / wp_insert_post hooks run.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Writers;

use WPCF\Growfund_Migration\Core\Cache;
use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Writers\Post_Writer' ) ) {

	class Post_Writer {

		const COLUMNS = array( 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status', 'comment_status', 'ping_status', 'post_password', 'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_content_filtered', 'post_parent', 'guid', 'menu_order', 'post_type', 'post_mime_type', 'comment_count' );

		/** @var int */
		protected static $seq = 0;

		/** @var string|null */
		protected static $token = null;

		/**
		 * @param Context $ctx   Context (home URL and current time).
		 * @param array   $posts Key => column values (missing columns get WordPress' defaults).
		 * @param bool    $guid  Give the rows a permalink-style guid; false leaves it empty (order placeholders).
		 * @return array Key => new post ID.
		 */
		public static function insert( Context $ctx, array $posts, $guid = true ) {
			if ( ! $posts ) {
				return array();
			}
			$now       = $ctx->now();
			$now_local = $ctx->now_local();
			$defaults  = array(
				'post_author'           => 0,
				'post_date'             => $now_local,
				'post_date_gmt'         => $now,
				'post_content'          => '',
				'post_title'            => '',
				'post_excerpt'          => '',
				'post_status'           => 'publish',
				'comment_status'        => 'closed',
				'ping_status'           => 'closed',
				'post_password'         => '',
				'post_name'             => '',
				'to_ping'               => '',
				'pinged'                => '',
				'post_modified'         => null,
				'post_modified_gmt'     => null,
				'post_content_filtered' => '',
				'post_parent'           => 0,
				'guid'                  => '',
				'menu_order'            => 0,
				'post_type'             => 'post',
				'post_mime_type'        => '',
				'comment_count'         => 0,
			);

			$rows    = array();
			$markers = array();
			foreach ( $posts as $key => $post ) {
				$row = array_merge( $defaults, array_intersect_key( $post, $defaults ) );
				// wp_insert_post(): a new post's modified date is its post date.
				if ( null === $row['post_modified'] ) {
					$row['post_modified'] = $row['post_date'];
				}
				if ( null === $row['post_modified_gmt'] ) {
					$row['post_modified_gmt'] = $row['post_date_gmt'];
				}
				$marker          = self::marker();
				$row['guid']     = $marker;
				$markers[ $key ] = $marker;
				$rows[ $marker ] = array();
				foreach ( self::COLUMNS as $column ) {
					$rows[ $marker ][] = $row[ $column ];
				}
			}

			$found = Db::insert_with_markers( 'posts', 'ID', 'guid', self::COLUMNS, $rows );

			$ids = array();
			foreach ( $markers as $key => $marker ) {
				$ids[ $key ] = $found[ $marker ];
			}

			// Final guid: "{home}?post_type={type}&p={ID}" (or empty), in one statement.
			foreach ( array_chunk( array_values( $ids ), Db::MAX_ROWS ) as $chunk ) {
				if ( $guid ) {
					Db::execute(
						'UPDATE ' . Db::table( 'posts' ) . ' SET guid = CONCAT(:home, :q, post_type, :p, ID) WHERE ID IN (' . Db::id_list( $chunk ) . ')',
						array(
							'home' => $ctx->home_url(),
							'q'    => '?post_type=',
							'p'    => '&p=',
						)
					);
				} else {
					Db::execute( 'UPDATE ' . Db::table( 'posts' ) . ' SET guid = :empty WHERE ID IN (' . Db::id_list( $chunk ) . ')', array( 'empty' => '' ) );
				}
			}

			Cache::new_posts();
			return $ids;
		}

		protected static function marker() {
			if ( null === self::$token ) {
				self::$token = bin2hex( random_bytes( 6 ) );
			}
			return 'wpcf-gf-' . self::$token . '-' . ( ++self::$seq );
		}

		/**
		 * Slug as sanitize_title() makes it by default, without its filter.
		 *
		 * @param string $title Title.
		 * @return string
		 */
		public static function slug( $title ) {
			return sanitize_title_with_dashes( remove_accents( (string) $title ), '', 'save' );
		}

		/**
		 * Make slugs unique among existing posts of a type (and parent, for
		 * hierarchical types) and among themselves, the way wp_unique_post_slug()
		 * does: "slug", then "slug-2", "slug-3"...
		 *
		 * Collisions with existing posts are found with one query per batch
		 * (post_name index). Only a slug that is already taken gets an aggregate
		 * query for the highest numeric suffix in use. Children of parents created
		 * in this batch cannot collide with existing posts and are not looked up.
		 *
		 * @param string $post_type     Post type.
		 * @param array  $wanted        Key => [slug, parent].
		 * @param bool   $hierarchical  Whether uniqueness is per parent.
		 * @param int[]  $fresh_parents Parent IDs created in this batch.
		 * @return array Key => unique slug.
		 */
		public static function unique_slugs( $post_type, array $wanted, $hierarchical, array $fresh_parents = array() ) {
			$groups = array();
			foreach ( $wanted as $key => $pair ) {
				$slug                         = '' !== (string) $pair[0] ? (string) $pair[0] : 'untitled';
				$parent                       = $hierarchical ? (int) $pair[1] : 0;
				$groups[ $slug ][ $parent ][] = $key;
			}

			$fresh = array_flip( array_map( 'intval', $fresh_parents ) );
			$posts = Db::table( 'posts' );

			// Which (slug, parent) pairs exist already: one query for the batch.
			$taken   = array();
			$lookups = array();
			foreach ( $groups as $slug => $by_parent ) {
				foreach ( array_keys( $by_parent ) as $parent ) {
					if ( ! isset( $fresh[ $parent ] ) ) {
						$lookups[ $slug ] = true;
					}
				}
			}
			foreach ( array_chunk( array_keys( $lookups ), Db::MAX_ROWS ) as $chunk ) {
				list( $in, $bindings ) = Db::in_list( $chunk, 's' );
				$bindings['type']      = $post_type;
				foreach ( Db::select( "SELECT post_name, post_parent FROM {$posts} WHERE post_type = :type AND post_name IN ({$in})", $bindings ) as $row ) {
					$taken[ (string) $row->post_name ][ $hierarchical ? (int) $row->post_parent : 0 ] = true;
				}
			}

			$out = array();
			foreach ( $groups as $slug => $by_parent ) {
				foreach ( $by_parent as $parent => $keys ) {
					$exists = isset( $taken[ $slug ][ $parent ] );
					if ( ! $exists && ( 1 === count( $keys ) || isset( $fresh[ $parent ] ) ) ) {
						// Free: the first keeps the slug, duplicates within the batch count up.
						foreach ( $keys as $i => $key ) {
							$out[ $key ] = 0 === $i ? $slug : self::with_suffix( $slug, $i + 1 );
						}
						continue;
					}
					$bindings = array(
						'type' => $post_type,
						'slug' => $slug,
						'like' => Db::wpdb()->esc_like( $slug ) . '-%',
						'len'  => strlen( $slug ) + 2,
					);
					$where    = '';
					if ( $hierarchical ) {
						$where              = ' AND post_parent = :parent';
						$bindings['parent'] = (int) $parent;
					}
					$row = Db::select(
						"SELECT SUM(post_name = :slug) AS exact, MAX(CASE WHEN post_name LIKE :like THEN CAST(SUBSTRING(post_name, :len) AS UNSIGNED) ELSE 0 END) AS suffix
						FROM {$posts} WHERE post_type = :type{$where} AND ( post_name = :slug OR post_name LIKE :like )",
						array_merge( $bindings, array() )
					);
					$exact  = $row ? (int) $row[0]->exact : 0;
					$suffix = $row ? (int) $row[0]->suffix : 0;
					$next   = max( 2, $suffix + 1 );
					foreach ( $keys as $i => $key ) {
						if ( 0 === $i && 0 === $exact ) {
							$out[ $key ] = $slug;
							continue;
						}
						$out[ $key ] = self::with_suffix( $slug, $next++ );
					}
				}
			}
			return $out;
		}

		protected static function with_suffix( $slug, $n ) {
			$suffix = '-' . $n;
			return _truncate_post_slug( $slug, 200 - strlen( $suffix ) ) . $suffix;
		}
	}
}
