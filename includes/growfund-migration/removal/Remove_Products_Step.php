<?php
/**
 * Deletes crowdfunding products that have a Growfund campaign.
 *
 * Media is kept: the Growfund campaigns use the same attachments.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Removal;

use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Steps\Abstract_Step;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Removal\Remove_Products_Step' ) ) {

	class Remove_Products_Step extends Abstract_Step {

		public function key() {
			return 'products';
		}

		public function label() {
			return __( 'Crowdfunding products', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 20;
		}

		public function uses_transaction() {
			return false;
		}

		public function count_total() {
			return Source::count_campaigns();
		}

		public function fetch_ids( $cursor, $limit ) {
			return Source::campaign_ids( $cursor, $limit );
		}

		public function process( $product_id ) {
			$campaign_id = Id_Map::get( 'campaign', $product_id, 'campaign' );
			if ( ! $campaign_id || ! get_post( $campaign_id ) ) {
				throw new \RuntimeException( esc_html__( 'This product has no Growfund campaign, so it is kept.', 'wp-crowdfunding' ) );
			}

			$product = wc_get_product( $product_id );
			if ( $product ) {
				$product->delete( true );
			} else {
				wp_delete_post( $product_id, true );
			}

			if ( get_post( $product_id ) ) {
				throw new \RuntimeException( esc_html__( 'The product could not be deleted.', 'wp-crowdfunding' ) );
			}
			return self::RESULT_MIGRATED;
		}
	}
}
