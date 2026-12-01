<?php
/**
 * Campaign comments and reviews → comments on the Growfund campaign.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use Growfund\DTO\Comment\CommentDTO;
use Growfund\PostTypes\Campaign;
use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Source;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Comment_Step' ) ) {

	class Comment_Step extends Abstract_Step {

		public function key() {
			return 'comments';
		}

		public function label() {
			return __( 'Comments & reviews', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 100;
		}

		public function count_total() {
			return Source::count_comments();
		}

		public function fetch_ids( $cursor, $limit ) {
			return Source::comment_ids( $cursor, $limit );
		}

		public function map_keys() {
			return array( 'comment', 'comment' );
		}

		public function count_migrated() {
			return Id_Map::count( 'comment', 'comment' );
		}

		public function process( $comment_id ) {
			if ( Id_Map::get( 'comment', $comment_id, 'comment' ) ) {
				return self::RESULT_SKIPPED;
			}

			$comment = get_comment( $comment_id );
			if ( ! $comment ) {
				return self::RESULT_SKIPPED;
			}

			$campaign_id = Id_Map::get( 'campaign', $comment->comment_post_ID, 'campaign' );
			if ( ! $campaign_id ) {
				// Only comments of existing campaigns are selected, so the campaign
				// failed to migrate; retry once it is in.
				/* translators: %d: product ID */
				throw new \RuntimeException( sprintf( esc_html__( 'Campaign #%d has not been migrated yet.', 'wp-crowdfunding' ), esc_html($comment->comment_post_ID) ) );
			}

			// Parents have lower IDs, so they are migrated first.
			$parent = $comment->comment_parent ? Id_Map::get( 'comment', $comment->comment_parent, 'comment' ) : 0;

			$dto = CommentDTO::from_array(
				array(
					'post_id'          => $campaign_id,
					'comment_parent'   => $parent,
					'author_id'        => (int) $comment->user_id,
					'author_name'      => $comment->comment_author,
					'content'          => $comment->comment_content,
					'comment_type'     => Campaign::COMMENT_TYPE,
					'comment_approved' => $comment->comment_approved,
					'created_at'       => $comment->comment_date_gmt,
				)
			);

			// CommentDTO has no email, URL, IP or agent; those are copied from the
			// original comment as they are.
			$new_id = wp_insert_comment(
				wp_slash(
					array(
						'comment_post_ID'      => (int) $dto->post_id,
						'comment_author'       => $dto->author_name,
						'comment_author_email' => $comment->comment_author_email,
						'comment_author_url'   => $comment->comment_author_url,
						'comment_author_IP'    => $comment->comment_author_IP,
						'comment_content'      => $dto->content,
						'comment_type'         => $dto->comment_type,
						'comment_parent'       => (int) $dto->comment_parent,
						'user_id'              => (int) $dto->author_id,
						'comment_agent'        => $comment->comment_agent,
						'comment_date'         => get_date_from_gmt( $dto->created_at ),
						'comment_date_gmt'     => $dto->created_at,
						'comment_approved'     => $dto->comment_approved,
					)
				)
			);

			if ( ! $new_id ) {
				throw new \RuntimeException( 'The comment could not be copied.' );
			}

			add_comment_meta( $new_id, '_wpcf_source_id', $comment_id, true );
			Id_Map::add( 'comment', $comment_id, 'comment', $new_id );

			return self::RESULT_MIGRATED;
		}
	}
}
