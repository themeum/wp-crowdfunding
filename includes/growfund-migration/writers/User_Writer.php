<?php
/**
 * Growfund roles and profile meta for existing users, written in bulk with
 * SQL (no WP_User::add_role() / update_user_meta(), so no add_user_role,
 * set_user_role or updated_user_meta hooks).
 *
 * Only additive, like before: roles are added (never removed), meta is only
 * filled where empty, and no user is created or otherwise changed.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Writers;

use WPCF\Growfund_Migration\Core\Cache;
use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Growfund;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Writers\User_Writer' ) ) {

	class User_Writer {

		const OUTCOME_ADDED   = 'added';
		const OUTCOME_HAD     = 'had';
		const OUTCOME_BLOCKED = 'blocked';

		/**
		 * Existing user IDs among $ids.
		 *
		 * @param int[] $ids User IDs.
		 * @return array<int, true>
		 */
		public static function existing( array $ids ) {
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
			$out = array();
			foreach ( array_chunk( $ids, Db::MAX_ROWS ) as $chunk ) {
				foreach ( Db::int_col( 'SELECT ID FROM ' . Db::table( 'users' ) . ' WHERE ID IN (' . Db::id_list( $chunk ) . ')' ) as $id ) {
					$out[ $id ] = true;
				}
			}
			return $out;
		}

		/**
		 * Roles of existing users.
		 *
		 * @param Context $ctx Context.
		 * @param int[]   $ids User IDs (must exist).
		 * @return array<int, array{umeta_id: int, caps: array}> Users without a capabilities row have umeta_id 0.
		 */
		public static function caps( Context $ctx, array $ids ) {
			$out = array();
			foreach ( $ids as $id ) {
				$out[ (int) $id ] = array(
					'umeta_id' => 0,
					'caps'     => array(),
				);
			}
			foreach ( array_chunk( array_keys( $out ), Db::MAX_ROWS ) as $chunk ) {
				$rows = Db::select(
					'SELECT umeta_id, user_id, meta_value FROM ' . Db::table( 'usermeta' ) . ' WHERE meta_key = :key AND user_id IN (' . Db::id_list( $chunk ) . ') ORDER BY umeta_id ASC',
					array( 'key' => $ctx->caps_key() )
				);
				foreach ( $rows as $row ) {
					$id = (int) $row->user_id;
					if ( $out[ $id ]['umeta_id'] ) {
						continue; // get_user_meta( ..., true ) reads the first row.
					}
					$caps              = maybe_unserialize( $row->meta_value );
					$out[ $id ]        = array(
						'umeta_id' => (int) $row->umeta_id,
						'caps'     => is_array( $caps ) ? $caps : array(),
					);
				}
			}
			return $out;
		}

		/**
		 * @param array $caps
		 * @param string $role
		 */
		public static function has_role( array $caps, $role ) {
			return ! empty( $caps[ $role ] );
		}

		/**
		 * Add $role to users that have none of $blocking roles.
		 *
		 * @param Context  $ctx      Context.
		 * @param array    $caps     caps() of the users.
		 * @param string   $role     Role to add.
		 * @param string[] $blocking Roles that keep the user as they are.
		 * @return array<int, string> User ID => OUTCOME_*.
		 */
		public static function add_role( Context $ctx, array $caps, $role, array $blocking ) {
			$outcome = array();
			$updates = array();
			$inserts = array();
			foreach ( $caps as $user_id => $entry ) {
				foreach ( $blocking as $blocker ) {
					if ( self::has_role( $entry['caps'], $blocker ) ) {
						$outcome[ $user_id ] = self::OUTCOME_BLOCKED;
						continue 2;
					}
				}
				if ( self::has_role( $entry['caps'], $role ) ) {
					$outcome[ $user_id ] = self::OUTCOME_HAD;
					continue;
				}
				$new          = $entry['caps'];
				$new[ $role ] = true;
				if ( $entry['umeta_id'] ) {
					$updates[ $entry['umeta_id'] ] = serialize( $new ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				} else {
					$inserts[] = array( $user_id, $ctx->caps_key(), $new );
				}
				$outcome[ $user_id ] = self::OUTCOME_ADDED;
			}
			Db::update_by_key( 'usermeta', 'umeta_id', 'meta_value', $updates );
			Meta_Writer::insert( 'usermeta', $inserts );
			Cache::users( array_keys( $outcome ) );
			return $outcome;
		}

		/**
		 * Fill Growfund user meta where the user has no value yet.
		 *
		 * @param array<int, array<string, mixed>> $values User ID => Growfund field (unprefixed) => value.
		 * @return void
		 */
		public static function fill_meta( array $values ) {
			if ( ! $values ) {
				return;
			}
			$keys = array();
			foreach ( $values as $fields ) {
				foreach ( array_keys( $fields ) as $field ) {
					$keys[ Growfund::key( $field ) ] = $field;
				}
			}
			if ( ! $keys ) {
				return;
			}

			// Current values: user => key => [umeta_id => raw value].
			$current = array();
			foreach ( array_chunk( array_keys( $values ), Db::MAX_ROWS ) as $chunk ) {
				list( $in, $bindings ) = Db::in_list( array_keys( $keys ), 'k' );
				$rows                  = Db::select(
					'SELECT umeta_id, user_id, meta_key, meta_value FROM ' . Db::table( 'usermeta' ) . ' WHERE user_id IN (' . Db::id_list( $chunk ) . ") AND meta_key IN ({$in}) ORDER BY umeta_id ASC",
					$bindings
				);
				foreach ( $rows as $row ) {
					$current[ (int) $row->user_id ][ (string) $row->meta_key ][ (int) $row->umeta_id ] = $row->meta_value;
				}
			}

			$inserts = array();
			$updates = array();
			foreach ( $values as $user_id => $fields ) {
				foreach ( $fields as $field => $value ) {
					if ( null === $value ) {
						continue;
					}
					$key = Growfund::key( $field );
					if ( empty( $current[ $user_id ][ $key ] ) ) {
						$inserts[] = array( $user_id, $key, $value );
						continue;
					}
					$rows  = $current[ $user_id ][ $key ];
					$first = reset( $rows );
					if ( Meta_Writer::is_empty( $first ) ) {
						// update_user_meta() rewrites every row of the key.
						foreach ( array_keys( $rows ) as $umeta_id ) {
							$updates[ $umeta_id ] = Meta_Writer::value( $value );
						}
					}
				}
			}
			Meta_Writer::insert( 'usermeta', $inserts );
			Db::update_by_key( 'usermeta', 'umeta_id', 'meta_value', $updates );
			Cache::users( array_keys( $values ) );
		}
	}
}
