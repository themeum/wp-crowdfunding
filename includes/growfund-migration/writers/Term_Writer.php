<?php
/**
 * Finds or creates destination terms with SQL (no wp_insert_term(), so no
 * created_term / edited_term hooks) and links objects to them.
 *
 * A source term is matched to a destination term of the same name in the
 * destination taxonomy, as the previous migration did; missing ones are
 * created, parents first.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Writers;

use WPCF\Growfund_Migration\Core\Cache;
use WPCF\Growfund_Migration\Core\Db;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Writers\Term_Writer' ) ) {

	class Term_Writer {

		/**
		 * Source terms (by term_id) of a source taxonomy for a set of objects,
		 * with every ancestor (for hierarchical taxonomies).
		 *
		 * @param int[]  $object_ids Source object IDs.
		 * @param string $taxonomy   Source taxonomy.
		 * @return array{links: array<int, int[]>, terms: array<int, object>} Object => source term IDs; term_id => {term_id, name, slug, parent}.
		 */
		public static function source_terms( array $object_ids, $taxonomy ) {
			$links = array();
			$terms = array();
			if ( ! $object_ids ) {
				return array(
					'links' => $links,
					'terms' => $terms,
				);
			}
			$rows = Db::select(
				'SELECT tr.object_id, t.term_id, t.name, t.slug, tt.parent
				FROM ' . Db::table( 'term_relationships' ) . ' tr
				INNER JOIN ' . Db::table( 'term_taxonomy' ) . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = :tax
				INNER JOIN ' . Db::table( 'terms' ) . ' t ON t.term_id = tt.term_id
				WHERE tr.object_id IN (' . Db::id_list( $object_ids ) . ')
				ORDER BY tr.object_id, t.name',
				array( 'tax' => $taxonomy )
			);
			foreach ( $rows as $row ) {
				$links[ (int) $row->object_id ][] = (int) $row->term_id;
				$terms[ (int) $row->term_id ]     = $row;
			}

			// Ancestors, one level per query (category trees are shallow).
			$missing = self::missing_parents( $terms );
			while ( $missing ) {
				$rows = Db::select(
					'SELECT t.term_id, t.name, t.slug, tt.parent FROM ' . Db::table( 'term_taxonomy' ) . ' tt
					INNER JOIN ' . Db::table( 'terms' ) . ' t ON t.term_id = tt.term_id
					WHERE tt.taxonomy = :tax AND tt.term_id IN (' . Db::id_list( $missing ) . ')',
					array( 'tax' => $taxonomy )
				);
				if ( ! $rows ) {
					break;
				}
				foreach ( $rows as $row ) {
					$terms[ (int) $row->term_id ] = $row;
				}
				$next    = self::missing_parents( $terms );
				$missing = array_diff( $next, $missing ) ? $next : array();
			}

			return array(
				'links' => $links,
				'terms' => $terms,
			);
		}

		protected static function missing_parents( array $terms ) {
			$missing = array();
			foreach ( $terms as $term ) {
				$parent = (int) $term->parent;
				if ( $parent && ! isset( $terms[ $parent ] ) ) {
					$missing[] = $parent;
				}
			}
			return array_values( array_unique( $missing ) );
		}

		/**
		 * Destination term_taxonomy_id for each source term, creating missing terms.
		 *
		 * @param array  $terms    Source term_id => {term_id, name, slug, parent}.
		 * @param string $taxonomy Destination taxonomy.
		 * @return array<int, int> Source term_id => destination term_taxonomy_id.
		 */
		public static function resolve( array $terms, $taxonomy ) {
			$tt_ids   = array();
			$term_ids = array();

			// Parents before children.
			$depth = array();
			foreach ( $terms as $id => $term ) {
				$d = 0;
				$p = (int) $term->parent;
				while ( $p && isset( $terms[ $p ] ) && $d < 20 ) {
					++$d;
					$p = (int) $terms[ $p ]->parent;
				}
				$depth[ $d ][] = $id;
			}
			ksort( $depth );

			foreach ( $depth as $ids ) {
				$names = array();
				foreach ( $ids as $id ) {
					$names[] = self::name( $terms[ $id ]->name );
				}
				$existing = self::by_name( array_unique( $names ), $taxonomy );

				$create = array();
				foreach ( $ids as $id ) {
					$name = self::name( $terms[ $id ]->name );
					if ( isset( $existing[ $name ] ) ) {
						$tt_ids[ $id ]   = $existing[ $name ]['tt'];
						$term_ids[ $id ] = $existing[ $name ]['term'];
					} else {
						$create[ $name ][] = $id;
					}
				}
				if ( ! $create ) {
					continue;
				}

				// One new term per distinct name.
				$wanted = array();
				foreach ( array_keys( $create ) as $name ) {
					// wp_insert_term() without a slug: the slug is made from the name.
					$wanted[ $name ] = Post_Writer::slug( $name );
				}
				$slugs = self::unique_slugs( $wanted, $taxonomy );

				$rows    = array();
				$markers = array();
				foreach ( $create as $name => $source_ids ) {
					$marker            = 'wpcf-gf-term-' . bin2hex( random_bytes( 6 ) );
					$markers[ $name ]  = $marker;
					$rows[ $marker ]   = array( $name, $marker, 0 );
				}
				$found = Db::insert_with_markers( 'terms', 'term_id', 'slug', array( 'name', 'slug', 'term_group' ), $rows );

				$final = array();
				$tt    = array();
				foreach ( $create as $name => $source_ids ) {
					$term_id           = $found[ $markers[ $name ] ];
					$final[ $term_id ] = $slugs[ $name ];
					$source_parent     = (int) $terms[ $source_ids[0] ]->parent;
					$parent            = $source_parent && isset( $term_ids[ $source_parent ] ) ? $term_ids[ $source_parent ] : 0;
					$tt[]              = array( $term_id, $taxonomy, '', $parent, 0 );
					foreach ( $source_ids as $id ) {
						$term_ids[ $id ] = $term_id;
					}
				}
				Db::update_by_key( 'terms', 'term_id', 'slug', $final );
				Db::insert_rows( 'term_taxonomy', array( 'term_id', 'taxonomy', 'description', 'parent', 'count' ), $tt );

				$rows = Db::select(
					'SELECT term_id, term_taxonomy_id FROM ' . Db::table( 'term_taxonomy' ) . ' WHERE taxonomy = :tax AND term_id IN (' . Db::id_list( array_keys( $final ) ) . ')',
					array( 'tax' => $taxonomy )
				);
				$by_term = array();
				foreach ( $rows as $row ) {
					$by_term[ (int) $row->term_id ] = (int) $row->term_taxonomy_id;
				}
				foreach ( $create as $source_ids ) {
					foreach ( $source_ids as $id ) {
						$tt_ids[ $id ] = $by_term[ $term_ids[ $id ] ];
					}
				}
				Cache::terms( array_keys( $final ) );
			}

			return $tt_ids;
		}

		/**
		 * A term name as wp_insert_term() stores it (its default pre_term_name
		 * sanitizing: plain text, special characters encoded once), without filters.
		 *
		 * @param string $name Source name.
		 * @return string
		 */
		public static function name( $name ) {
			return _wp_specialchars( trim( wp_strip_all_tags( (string) $name, true ) ) );
		}

		/**
		 * @return array<string, array{term: int, tt: int}> Name => IDs (first match).
		 */
		protected static function by_name( array $names, $taxonomy ) {
			if ( ! $names ) {
				return array();
			}
			list( $in, $bindings ) = Db::in_list( array_values( $names ), 'n' );
			$bindings['tax']       = $taxonomy;
			$rows                  = Db::select(
				'SELECT t.term_id, t.name, tt.term_taxonomy_id FROM ' . Db::table( 'terms' ) . ' t
				INNER JOIN ' . Db::table( 'term_taxonomy' ) . " tt ON tt.term_id = t.term_id AND tt.taxonomy = :tax
				WHERE t.name IN ({$in}) ORDER BY t.term_id ASC",
				$bindings
			);
			$out = array();
			foreach ( $rows as $row ) {
				if ( ! isset( $out[ (string) $row->name ] ) ) {
					$out[ (string) $row->name ] = array(
						'term' => (int) $row->term_id,
						'tt'   => (int) $row->term_taxonomy_id,
					);
				}
			}
			return $out;
		}

		/**
		 * Slugs unused in the destination taxonomy ("slug", "slug-2", ...).
		 *
		 * @param array  $wanted   Name => wanted slug.
		 * @param string $taxonomy Destination taxonomy.
		 * @return array Name => slug.
		 */
		protected static function unique_slugs( array $wanted, $taxonomy ) {
			$out  = array();
			$used = array();
			foreach ( $wanted as $name => $slug ) {
				$base = '' !== $slug ? $slug : sanitize_title_with_dashes( (string) $name, '', 'save' );
				$try  = $base;
				$n    = 1;
				while ( isset( $used[ $try ] ) || self::slug_taken( $try, $taxonomy ) ) {
					$try = $base . '-' . ( ++$n );
				}
				$used[ $try ] = true;
				$out[ $name ] = $try;
			}
			return $out;
		}

		protected static function slug_taken( $slug, $taxonomy ) {
			return (bool) Db::scalar(
				'SELECT COUNT(*) FROM ' . Db::table( 'terms' ) . ' t INNER JOIN ' . Db::table( 'term_taxonomy' ) . ' tt ON tt.term_id = t.term_id AND tt.taxonomy = :tax WHERE t.slug = :slug',
				array(
					'tax'  => $taxonomy,
					'slug' => $slug,
				)
			);
		}

		/**
		 * Link objects to destination terms.
		 *
		 * @param array<int, int[]> $links Object ID => term_taxonomy_ids.
		 * @return void
		 */
		public static function link( array $links ) {
			$rows = array();
			foreach ( $links as $object_id => $tt_ids ) {
				foreach ( array_unique( $tt_ids ) as $tt_id ) {
					$rows[] = array( (int) $object_id, (int) $tt_id, 0 );
				}
			}
			Db::insert_rows( 'term_relationships', array( 'object_id', 'term_taxonomy_id', 'term_order' ), $rows, true );
		}

		/**
		 * Recount terms of destination taxonomies, counting published objects of
		 * $post_type (what _update_post_term_count() counts).
		 *
		 * @param string[] $taxonomies Destination taxonomies.
		 * @param string   $post_type  Object post type.
		 * @return void
		 */
		public static function recount( array $taxonomies, $post_type ) {
			list( $in, $bindings ) = Db::in_list( $taxonomies, 'x' );
			$bindings['type']      = $post_type;
			$bindings['status']    = 'publish';
			Db::execute(
				'UPDATE ' . Db::table( 'term_taxonomy' ) . ' tt SET tt.count = (
					SELECT COUNT(*) FROM ' . Db::table( 'term_relationships' ) . ' tr
					INNER JOIN ' . Db::table( 'posts' ) . " p ON p.ID = tr.object_id AND p.post_type = :type AND p.post_status = :status
					WHERE tr.term_taxonomy_id = tt.term_taxonomy_id
				) WHERE tt.taxonomy IN ({$in})",
				$bindings
			);
			Cache::terms( array() );
		}
	}
}
