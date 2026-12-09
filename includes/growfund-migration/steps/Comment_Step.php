<?php
/**
 * Campaign comments and reviews → comments on the Growfund campaign.
 *
 * Fully set-based: the batch is copied with one INSERT ... SELECT joined to
 * the campaign map, mapped with one INSERT ... SELECT into the ID map, and
 * finished (original agent, mapped parent) with one UPDATE ... JOIN. A fixed
 * number of statements per batch, whatever its size; no comment is loaded
 * into PHP. Comment counts are recomputed once, when the step completes.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use Growfund\PostTypes\Campaign;
use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Cache;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Source;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Comment_Step' ) ) {

	class Comment_Step extends Abstract_Step {

		/** Temporary comment_agent prefix that identifies this batch's new rows. */
		const MARKER = 'wpcf-gf-comment:';

		public function key() {
			return 'comments';
		}

		public function label() {
			return __( 'Comments & reviews', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 500;
		}

		public function count_total() {
			return Source::count_comments();
		}

		public function next_ids( $cursor, $limit ) {
			return Source::comment_ids( $cursor, $limit );
		}

		public function tables() {
			return array( 'comments', 'commentmeta', 'posts' );
		}

		public function map_entity() {
			return Id_Map::COMMENT;
		}

		public function process( array $ids ) {
			$result   = new Batch_Result();
			$comments = Db::table( 'comments' );
			$map      = Id_Map::table();
			// Already in Growfund (a sync run, or a retry after a lost response).
			$done = Id_Map::targets( Id_Map::COMMENT, $ids );
			if ( $done ) {
				$ids = array_values( array_diff( $ids, array_keys( $done ) ) );
				if ( ! $ids ) {
					return $result->skipped( count( $done ) );
				}
			}
			$list     = Db::id_list( $ids );

			// Comments whose campaign is not in Growfund (its migration failed):
			// reported, so a retry picks them up once the campaign is in.
			$missing = Db::select(
				"SELECT c.comment_ID, c.comment_post_ID FROM {$comments} c
				LEFT JOIN {$map} m ON m.entity = :entity AND m.source_id = c.comment_post_ID AND m.source_sub = 0
				WHERE c.comment_ID IN ({$list}) AND m.target_id IS NULL",
				array( 'entity' => Id_Map::CAMPAIGN )
			);
			foreach ( $missing as $row ) {
				/* translators: %d: product ID */
				$result->fail( (int) $row->comment_ID, sprintf( __( 'Campaign #%d has not been migrated yet.', 'wp-crowdfunding' ), (int) $row->comment_post_ID ) );
			}

			$floor = (int) Db::scalar( "SELECT COALESCE(MAX(comment_ID), 0) FROM {$comments}" );

			// 1. Copy. comment_agent temporarily carries the source ID; parents are set in step 3.
			$inserted = Db::execute(
				"INSERT INTO {$comments} (comment_post_ID, comment_author, comment_author_email, comment_author_url, comment_author_IP,
					comment_date, comment_date_gmt, comment_content, comment_karma, comment_approved, comment_agent, comment_type, comment_parent, user_id)
				SELECT m.target_id, c.comment_author, c.comment_author_email, c.comment_author_url, c.comment_author_IP,
					c.comment_date, c.comment_date_gmt, c.comment_content, 0, c.comment_approved, CONCAT(:marker, c.comment_ID), :type, 0, c.user_id
				FROM {$comments} c
				INNER JOIN {$map} m ON m.entity = :entity AND m.source_id = c.comment_post_ID AND m.source_sub = 0
				WHERE c.comment_ID IN ({$list})
				ORDER BY c.comment_ID ASC",
				array(
					'marker' => self::MARKER,
					'type'   => Campaign::COMMENT_TYPE,
					'entity' => Id_Map::CAMPAIGN,
				)
			);
			if ( ! $inserted ) {
				return $result->skipped( count( $done ) + max( 0, count( $ids ) - count( $result->failed ) ) );
			}

			// 2. Map source → new comment.
			$prefix_len = strlen( self::MARKER ) + 1;
			Db::execute(
				"INSERT INTO {$map} (entity, source_id, source_sub, target_id, target_sub, payload)
				SELECT :entity, CAST(SUBSTRING(n.comment_agent, :len) AS UNSIGNED), 0, n.comment_ID, 0, NULL
				FROM {$comments} n WHERE n.comment_ID > :floor AND n.comment_agent LIKE :like",
				array(
					'entity' => Id_Map::COMMENT,
					'len'    => $prefix_len,
					'floor'  => $floor,
					'like'   => Db::wpdb()->esc_like( self::MARKER ) . '%',
				)
			);

			// 3. Restore the agent and point replies at the migrated parent
			//    (parents have lower IDs, so they are mapped already).
			Db::execute(
				"UPDATE {$comments} n
				INNER JOIN {$map} m ON m.entity = :entity AND m.target_id = n.comment_ID
				INNER JOIN {$comments} s ON s.comment_ID = m.source_id
				LEFT JOIN {$map} pm ON pm.entity = :entity2 AND pm.source_id = s.comment_parent AND s.comment_parent > 0
				SET n.comment_agent = s.comment_agent, n.comment_parent = COALESCE(pm.target_id, 0)
				WHERE n.comment_ID > :floor AND m.source_id IN ({$list})",
				array(
					'entity'  => Id_Map::COMMENT,
					'entity2' => Id_Map::COMMENT,
					'floor'   => $floor,
				)
			);

			// 4. Source reference, as before.
			Db::execute(
				'INSERT INTO ' . Db::table( 'commentmeta' ) . " (comment_id, meta_key, meta_value)
				SELECT m.target_id, :key, m.source_id FROM {$map} m WHERE m.entity = :entity AND m.source_id IN ({$list})",
				array(
					'key'    => '_wpcf_source_id',
					'entity' => Id_Map::COMMENT,
				)
			);

			Cache::comments();
			$result->migrated( $inserted );
			$result->skipped( count( $done ) + max( 0, count( $ids ) - $inserted - count( $result->failed ) ) );
			return $result;
		}

		/**
		 * Campaign comment counts (approved comments), as wp_update_comment_count() computes them.
		 */
		public function complete() {
			$posts = Db::table( 'posts' );
			Db::execute(
				"UPDATE {$posts} p INNER JOIN " . Id_Map::table() . ' m ON m.entity = :entity AND m.target_id = p.ID
				SET p.comment_count = ( SELECT COUNT(*) FROM ' . Db::table( 'comments' ) . ' c WHERE c.comment_post_ID = p.ID AND c.comment_approved = :approved )',
				array(
					'entity'   => Id_Map::CAMPAIGN,
					'approved' => '1',
				)
			);
			Cache::new_posts();
		}

		public function validate() {
			$progress = $this->ctx->job->step( $this->key() );
			if ( Id_Map::count( Id_Map::COMMENT ) !== (int) $progress['migrated'] ) {
				return array( __( 'The number of migrated comments does not match the comments recorded by the migration.', 'wp-crowdfunding' ) );
			}
			return array();
		}

		public function verification() {
			$progress = $this->ctx->job->step( $this->key() );
			return array(
				'label'    => $this->label(),
				'source'   => Source::count_comments(),
				'migrated' => Id_Map::count( Id_Map::COMMENT ),
				'skipped'  => (int) $progress['skipped'],
			);
		}
	}
}
