<?php
/**
 * Removes everything the WP Crowdfunding → Growfund migration created and
 * resets its state, so the migration can be started fresh (development only).
 *
 * Only targets recorded in the migration's ID map are deleted. WP Crowdfunding
 * data and users are never touched. Every option and transient the migration
 * wrote is removed, including Growfund's settings (so Growfund asks for
 * onboarding again), its migrated/wallet-synced flags and the ID map table.
 * Growfund's page and integration settings are kept: the migration never writes them.
 * Growfund roles/user meta given to users and categories/tags created by the
 * migration are left in place: a new run reuses or reapplies them.
 *
 * @package WPCF\Dev
 */

namespace WPCF\Dev;

use WPCF\Growfund_Migration\EraseCrowdfundingData;
use WPCF\Growfund_Migration\Count_Cache;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Lock;
use WPCF\Growfund_Migration\Mail_Guard;
use WPCF\Growfund_Migration\Migration;
use WPCF\Growfund_Migration\Removal;
use WPCF\Growfund_Migration\Wallet;

defined( 'ABSPATH' ) || exit;

class Migration_Reset {

	/**
	 * Whether the migration code is loaded and there is something to reset.
	 */
	public static function available() {
		if ( ! class_exists( '\WPCF\Growfund_Migration\Migration' ) || ! Growfund::is_loaded() ) {
			return false;
		}
		return Id_Map::exists() || false !== get_option( Migration::STATE_OPTION );
	}

	/**
	 * @return array<string, int> Deleted record counts.
	 * @throws \RuntimeException When the migration is running or not loaded.
	 */
	public function run() {
		if ( ! class_exists( '\WPCF\Growfund_Migration\Migration' ) || ! Growfund::is_loaded() ) {
			throw new \RuntimeException( 'Growfund or the migration code is not loaded.' );
		}
		if ( ( new Lock( Migration::LOCK_OPTION ) )->is_locked() ) {
			throw new \RuntimeException( 'A migration or removal batch is running. Pause it and wait a moment first.' );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		Mail_Guard::enable();

		$counts = array(
			'orders'        => 0,
			'contributions' => 0,
			'withdrawals'   => 0,
			'transactions'  => 0,
			'wallets'       => 0,
			'bookmarks'     => 0,
			'comments'      => 0,
			'posts'         => 0,
			'campaigns'     => 0,
			'product'       => 0,
		);

		try {
			// Mapped order copies plus any copy the map missed (e.g. a batch that died mid-item).
			$order_ids        = Id_Map::exists() ? $this->targets( 'order', 'wc_order' ) : array();
			$counts['orders'] = $this->delete_orders( array_unique( array_merge( $order_ids, $this->created_order_ids() ) ) );

			// Growfund's internal product, used by every migrated order. Growfund
			// recreates it (and the migration's Start ensures it) when missing.
			$counts['product'] = $this->delete_growfund_product();

			if ( Id_Map::exists() ) {
				$campaign_ids = $this->targets( 'campaign', 'campaign' );

				$counts['contributions'] = $this->delete_contributions( $this->targets( 'order', 'contribution' ) );
				$this->delete_wallet_data( $campaign_ids, $counts );
				$counts['bookmarks'] = $this->delete_rows( Growfund::TABLE_BOOKMARKS, 'ID', $this->targets( 'bookmark', 'bookmark' ) );

				foreach ( $this->targets( 'comment', 'comment' ) as $id ) {
					if ( wp_delete_comment( $id, true ) ) {
						$counts['comments']++;
					}
				}

				$child_posts = array_merge(
					$this->targets( 'update', 'campaign_post' ),
					$this->targets( 'reward', 'reward' ),
					$this->targets( 'reward', 'reward_item' )
				);
				foreach ( $child_posts as $id ) {
					if ( wp_delete_post( $id, true ) ) {
						$counts['posts']++;
					}
				}
				foreach ( $campaign_ids as $id ) {
					if ( wp_delete_post( $id, true ) ) {
						$counts['campaigns']++;
					}
				}

				// Drops the table and its version option; Migration::start reinstalls it.
				Id_Map::drop();
			}

			$this->reset_state();
		} finally {
			Mail_Guard::disable();
		}

		return $counts;
	}

	/**
	 * Distinct target IDs recorded in the map for a kind.
	 *
	 * @return int[]
	 */
	protected function targets( $source_type, $target_type ) {
		global $wpdb;
		$table = Id_Map::table();
		$ids   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT target_id FROM `{$table}` WHERE source_type = %s AND target_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$source_type,
				$target_type
			)
		);
		return array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	}

	protected function delete_orders( array $ids ) {
		$deleted = 0;
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order ) {
				continue;
			}
			foreach ( $order->get_refunds() as $refund ) {
				$refund->delete( true );
			}
			if ( $order->delete( true ) ) {
				$deleted++;
			}
		}
		return $deleted;
	}

	/**
	 * Every order the migration created (Order_Writer::CREATED_VIA), HPOS or legacy.
	 *
	 * @return int[]
	 */
	protected function created_order_ids() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$ids = wc_get_orders(
			array(
				'created_via' => \WPCF\Growfund_Migration\Order_Writer::CREATED_VIA,
				'type'        => 'shop_order',
				'status'      => 'any',
				'limit'       => -1,
				'return'      => 'ids',
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * @return int 1 when Growfund's internal WooCommerce product was deleted.
	 */
	protected function delete_growfund_product() {
		$product_id = Growfund::wc_product_id();
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		$deleted    = $product && $product->delete( true ) ? 1 : 0;
		\Growfund\Supports\Option::delete( Growfund::OPTION_WC_PRODUCT_ID );
		return $deleted;
	}

	protected function delete_contributions( array $ids ) {
		$state = get_option( Migration::STATE_OPTION, array() );
		$mode  = is_array( $state ) && ! empty( $state['mode'] ) ? $state['mode'] : (string) get_option( Migration::SETTINGS_OPTION );
		$table = 'donation' === $mode ? Growfund::TABLE_DONATIONS : Growfund::TABLE_PLEDGES;
		return $this->delete_rows( $table, 'ID', $ids );
	}

	protected function delete_wallet_data( array $campaign_ids, array &$counts ) {
		global $wpdb;

		$request_ids = $this->targets( 'withdrawal', 'withdrawal_request' );

		if ( Growfund::table_exists( Growfund::TABLE_WITHDRAWAL_ITEMS ) ) {
			$this->delete_rows( Growfund::TABLE_WITHDRAWAL_ITEMS, 'withdrawal_request_id', $request_ids );
		}
		if ( Growfund::table_exists( Growfund::TABLE_WITHDRAWAL_REQUESTS ) ) {
			$counts['withdrawals'] = $this->delete_rows( Growfund::TABLE_WITHDRAWAL_REQUESTS, 'ID', $request_ids );
		}

		if ( ! Growfund::table_exists( Growfund::TABLE_WALLET_TRANSACTIONS ) ) {
			return;
		}

		$tx = Growfund::table( Growfund::TABLE_WALLET_TRANSACTIONS );

		$counts['transactions'] += $this->delete_rows( Growfund::TABLE_WALLET_TRANSACTIONS, 'ID', $this->targets( 'deposit', 'wallet_transaction' ) );

		if ( $request_ids ) {
			$counts['transactions'] += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"DELETE FROM `{$tx}` WHERE reference_type = %s AND reference_id IN (" . $this->id_list( $request_ids ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					Growfund::WALLET_REFERENCE_WITHDRAWAL
				)
			);
		}
		if ( $campaign_ids ) {
			$counts['transactions'] += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				"DELETE FROM `{$tx}` WHERE type = 'platform_fee' AND campaign_id IN (" . $this->id_list( $campaign_ids ) . ')' // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		}

		if ( ! Growfund::table_exists( Growfund::TABLE_WALLETS ) ) {
			return;
		}

		// A wallet with transactions left existed before the migration: keep it, recalculated.
		foreach ( $this->targets( 'wallet_user', 'wallet' ) as $wallet_id ) {
			$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$tx}` WHERE wallet_id = %d", $wallet_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $left ) {
				Wallet::recalculate( $wallet_id );
			} else {
				$counts['wallets'] += $this->delete_rows( Growfund::TABLE_WALLETS, 'ID', array( $wallet_id ) );
			}
		}
	}

	/**
	 * @param string $table  Growfund table name without prefix.
	 * @param string $column Integer column.
	 * @param int[]  $ids    Values.
	 * @return int Rows deleted.
	 */
	protected function delete_rows( $table, $column, array $ids ) {
		global $wpdb;
		if ( ! $ids || ! Growfund::table_exists( $table ) ) {
			return 0;
		}
		$name    = Growfund::table( $table );
		$column  = preg_replace( '/[^A-Za-z0-9_]/', '', $column );
		$deleted = 0;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$deleted += (int) $wpdb->query( "DELETE FROM `{$name}` WHERE `{$column}` IN (" . $this->id_list( $chunk ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $deleted;
	}

	protected function id_list( array $ids ) {
		$ids = array_filter( array_map( 'absint', $ids ) );
		return $ids ? implode( ',', $ids ) : '0';
	}

	protected function reset_state() {
		global $wpdb;

		// Migration state first, so Mode_Lock sees no locked mode afterwards.
		foreach ( array(
			Migration::STATE_OPTION,
			Migration::LOCK_OPTION,
			Migration::COMPLETED_OPTION,
			Migration::SETTINGS_OPTION,
			Removal::STATE_OPTION,
			Removal::LOCK_OPTION,
			Removal::COMPLETED_OPTION,
			Id_Map::VERSION_OPTION,
			EraseCrowdfundingData::AGREED_OPTION,
			'wpcf_last_checked_info_for_growfund_migration',
		) as $option ) {
			delete_option( $option );
		}

		// Growfund settings written by Growfund::apply_settings() and the migration's flags.
		// Pages and integrations are Growfund's own (the migration never writes them):
		// growfund_page holds the IDs of the pages Growfund created.
		$keep = array( \Growfund\Constants\AppConfigKeys::PAGE, \Growfund\Constants\AppConfigKeys::INTEGRATIONS );
		\Growfund\Supports\Option::delete_all_settings( array_diff( \Growfund\Constants\AppConfigKeys::all(), $keep ) );
		\Growfund\Supports\Option::delete( Growfund::OPTION_IS_MIGRATED );
		\Growfund\Supports\Option::delete( Growfund::OPTION_WALLET_SYNCED );

		// Per-user transients (suffixed with the user ID).
		foreach ( array( \WPCF\Growfund_Migration\Mode_Lock::NOTICE_TRANSIENT ) as $prefix ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
					$wpdb->esc_like( '_transient_' . $prefix ) . '%',
					$wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%'
				)
			);
		}

		Count_Cache::flush();
		wp_cache_flush();
	}
}
