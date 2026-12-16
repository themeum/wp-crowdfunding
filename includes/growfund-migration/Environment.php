<?php
/**
 * Pre-flight checks shown before (and enforced at) the start of a migration.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Environment' ) ) {

	class Environment {

		const PASS = 'pass';
		const WARN = 'warn';
		const FAIL = 'fail';
		const INFO = 'info';

		/** Tables the migration writes (without prefix). */
		const WRITTEN_TABLES = array( 'posts', 'postmeta', 'comments', 'commentmeta', 'terms', 'term_taxonomy', 'term_relationships', 'usermeta', 'options', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data', 'growfund_pledges', 'growfund_donations', 'growfund_bookmarks', 'growfund_wallets', 'growfund_wallet_transactions', 'growfund_withdrawal_requests', 'growfund_withdrawal_items' );

		/**
		 * @return array<int, array{key: string, label: string, status: string, message: string}>
		 */
		public static function checks() {
			$checks = array();

			$wc_active = class_exists( 'WooCommerce' ) && function_exists( 'WC' );
			$checks[]  = self::check(
				'woocommerce',
				__( 'WooCommerce', 'wp-crowdfunding' ),
				$wc_active ? self::PASS : self::FAIL,
				$wc_active
					/* translators: %s: WooCommerce version */
					? sprintf( __( 'Active (version %s).', 'wp-crowdfunding' ), WC()->version )
					: __( 'WooCommerce must be active.', 'wp-crowdfunding' )
			);

			if ( $wc_active ) {
				$env      = ( new \WPCF\Growfund_Migration\Orders\Order_Storage_Strategy_Resolver() )->environment();
				$checks[] = self::check(
					'order_storage',
					__( 'Order storage', 'wp-crowdfunding' ),
					$env['error'] ? self::FAIL : self::INFO,
					$env['error'] ? $env['error'] : $env['label'] . '.'
				);
			}

			$installed = Growfund::is_installed();
			$active    = Growfund::is_active();
			$checks[]  = self::check(
				'growfund',
				__( 'Growfund', 'wp-crowdfunding' ),
				$active ? self::PASS : self::FAIL,
				$active
					? __( 'Installed and active.', 'wp-crowdfunding' )
					: ( $installed ? __( 'Growfund is installed but not active.', 'wp-crowdfunding' ) : __( 'Growfund is not installed.', 'wp-crowdfunding' ) )
			);

			if ( $active ) {
				$missing = array();
				foreach ( array( Growfund::TABLE_PLEDGES, Growfund::TABLE_DONATIONS, Growfund::TABLE_FUNDS, Growfund::TABLE_BOOKMARKS ) as $table ) {
					if ( ! Growfund::table_exists( $table ) ) {
						$missing[] = Growfund::table( $table );
					}
				}
				if ( ! $missing ) {
					foreach ( array( Growfund::TABLE_PLEDGES, Growfund::TABLE_DONATIONS ) as $table ) {
						if ( ! Growfund::column_exists( $table, 'email' ) ) {
							$missing[] = Growfund::table( $table ) . '.email';
						}
					}
				}
				$checks[] = self::check(
					'growfund_tables',
					__( 'Growfund database', 'wp-crowdfunding' ),
					$missing ? self::FAIL : self::PASS,
					$missing
						/* translators: %s: list of missing tables/columns */
						? sprintf( __( 'Missing: %s. Update Growfund, then deactivate and reactivate it to create its tables.', 'wp-crowdfunding' ), implode( ', ', $missing ) )
						: __( 'All required tables are present.', 'wp-crowdfunding' )
				);
			}

			if ( $active ) {
				// Batches are committed atomically only on transactional tables.
				$plain = \WPCF\Growfund_Migration\Core\Schema::non_transactional( self::WRITTEN_TABLES );
				if ( $plain ) {
					$checks[] = self::check(
						'transactions',
						__( 'Database engine', 'wp-crowdfunding' ),
						self::WARN,
						/* translators: %s: list of tables */
						sprintf( __( 'These tables do not support transactions, so an interrupted batch cannot be rolled back on them: %s. Back up the database before migrating.', 'wp-crowdfunding' ), implode( ', ', $plain ) )
					);
				}
			}

			if ( $active && Source::has_wallet_data() ) {
				$wallet_ready = Growfund::wallet_tables_exist();
				$checks[]     = self::check(
					'wallet',
					__( 'Wallet data', 'wp-crowdfunding' ),
					$wallet_ready ? self::PASS : self::WARN,
					$wallet_ready
						? __( 'WP Crowdfunding Pro wallet data will be migrated when Growfund Pro is available.', 'wp-crowdfunding' )
						: __( 'Wallet deposits or withdrawals exist but Growfund\'s wallet tables are missing. Deactivate and reactivate Growfund to create them; until then the wallet steps will need attention.', 'wp-crowdfunding' )
				);
			}

			return $checks;
		}

		/**
		 * @param array|null $checks checks(), when already computed.
		 * @return bool True when nothing blocks a migration.
		 */
		public static function can_start( $checks = null ) {
			foreach ( null === $checks ? self::checks() : $checks as $check ) {
				if ( self::FAIL === $check['status'] ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Number of contributions Growfund already holds in the mode that is
		 * NOT selected; switching mode would hide them.
		 *
		 * @param string $mode 'donation' or 'pledge'.
		 * @return int
		 */
		public static function other_mode_contributions( $mode ) {
			$table = 'donation' === $mode ? Growfund::TABLE_PLEDGES : Growfund::TABLE_DONATIONS;
			if ( ! Growfund::table_exists( $table ) ) {
				return 0;
			}
			return (int) \WPCF\Growfund_Migration\Core\Db::scalar( 'SELECT COUNT(*) FROM ' . \WPCF\Growfund_Migration\Core\Db::table( $table ) );
		}

		protected static function check( $key, $label, $status, $message ) {
			return array(
				'key'     => $key,
				'label'   => $label,
				'status'  => $status,
				'message' => $message,
			);
		}
	}
}
