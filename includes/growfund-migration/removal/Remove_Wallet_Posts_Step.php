<?php
/**
 * Deletes WP Crowdfunding Pro wallet deposits and withdrawal requests.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Removal;

use WPCF\Growfund_Migration\Source;
use Growfund\Constants\WP;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Steps\Abstract_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal\Remove_Wallet_Posts_Step' ) ) {

	class Remove_Wallet_Posts_Step extends Abstract_Step {

		public function key() {
			return 'wallet_posts';
		}

		public function label() {
			return __( 'Wallet deposits & withdrawals', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 100;
		}

		public function count_total() {
			return Source::count_wallet_posts( Source::DEPOSIT_POST_TYPE ) + Source::count_wallet_posts( Source::WITHDRAW_POST_TYPE );
		}

		public function fetch_ids( $cursor, $limit ) {
			$rows = Growfund::query()->table( WP::POSTS_TABLE )
				->select( array( 'ID' ) )
				->where_in( 'post_type', array( Source::DEPOSIT_POST_TYPE, Source::WITHDRAW_POST_TYPE ) )
				->where( 'ID', '>', (int) $cursor )
				->order_by( 'ID', 'ASC' )
				->limit( (int) $limit )
				->get();
			return array_map(
				function ( $row ) {
					return (int) $row->ID;
				},
				(array) $rows
			);
		}

		public function process( $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post || ! in_array( $post->post_type, array( Source::DEPOSIT_POST_TYPE, Source::WITHDRAW_POST_TYPE ), true ) ) {
				return self::RESULT_SKIPPED;
			}
			if ( ! wp_delete_post( $post_id, true ) ) {
				throw new \RuntimeException( esc_html__( 'The wallet record could not be deleted.', 'wp-crowdfunding' ) );
			}
			return self::RESULT_MIGRATED;
		}
	}
}
