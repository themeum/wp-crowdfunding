<?php
/**
 * Single entry point to Growfund for the migration.
 *
 * The migration is loaded after Growfund has booted (see Loader::PRIORITY) and
 * delegates to Growfund's own classes - QueryBuilder, services, DTOs,
 * supports and constants. Only the plugin basenames are literal, so the admin
 * screen can detect and activate Growfund while it is not loaded.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Growfund' ) ) {

	class Growfund {

		// Plugin basenames. Literal on purpose: they are needed to detect and
		// activate Growfund while its classes are not loaded yet.
		const PLUGIN     = 'growfund/growfund.php';
		const PRO_PLUGIN = 'growfund-pro/growfund-pro.php';

		/*
		 * Everything below is an alias of a Growfund constant. PHP resolves a
		 * class constant expression only when that constant is read, so these
		 * may only be read once Growfund is loaded (see is_loaded()).
		 */

		// Post types and taxonomies.
		const POST_CAMPAIGN      = \Growfund\PostTypes\Campaign::NAME;
		const POST_CAMPAIGN_POST = \Growfund\PostTypes\CampaignPost::NAME;
		const POST_REWARD        = \Growfund\PostTypes\Reward::NAME;
		const POST_REWARD_ITEM   = \Growfund\PostTypes\RewardItem::NAME;
		const TAX_CATEGORY       = \Growfund\Taxonomies\Category::NAME;
		const TAX_TAG            = \Growfund\Taxonomies\Tag::NAME;

		// Tables (without $wpdb->prefix).
		const TABLE_PLEDGES             = \Growfund\Constants\Tables::PLEDGES;
		const TABLE_DONATIONS           = \Growfund\Constants\Tables::DONATIONS;
		const TABLE_FUNDS               = \Growfund\Constants\Tables::FUNDS;
		const TABLE_BOOKMARKS           = \Growfund\Constants\Tables::BOOKMARKS;
		const TABLE_WALLETS             = \Growfund\Constants\Tables::WALLETS;
		const TABLE_WALLET_TRANSACTIONS = \Growfund\Constants\Tables::WALLET_TRANSACTIONS;
		const TABLE_WITHDRAWAL_REQUESTS = \Growfund\Constants\Tables::WITHDRAWAL_REQUESTS;
		const TABLE_WITHDRAWAL_ITEMS    = \Growfund\Constants\Tables::WITHDRAWAL_ITEMS;

		// Roles.
		const ROLE_FUNDRAISER = \Growfund\Constants\UserTypes\Fundraiser::ROLE;
		const ROLE_BACKER     = \Growfund\Constants\UserTypes\Backer::ROLE;
		const ROLE_DONOR      = \Growfund\Constants\UserTypes\Donor::ROLE;

		// Options.
		const OPTION_DONATION_MODE         = \Growfund\Constants\AppConfigKeys::IS_DONATION_MODE;
		const OPTION_ONBOARDING_COMPLETED  = \Growfund\Constants\AppConfigKeys::IS_ONBOARDING_COMPLETED;
		const OPTION_PAYMENT               = \Growfund\Constants\AppConfigKeys::PAYMENT;
		const OPTION_GENERAL               = \Growfund\Constants\AppConfigKeys::GENERAL;
		const OPTION_WC_PRODUCT_ID         = \Growfund\Constants\OptionKeys::WC_PRODUCT_ID;
		const OPTION_IS_MIGRATED           = \Growfund\Constants\OptionKeys::IS_MIGRATED_FROM_CROWDFUNDING;
		const OPTION_WALLET_SYNCED         = \Growfund\Constants\OptionKeys::IS_SYNCED_WALLET_TRANSACTION;
		const TRANSIENT_ACTIVATED_REDIRECT = \Growfund\Constants\TransientKeys::GROWFUND_GROWFUND_ACTIVATED;

		// Hooks.
		const HOOK_ONBOARDING_COMPLETED = \Growfund\Constants\HookNames::ONBOARDING_COMPLETED;

		// Values.
		const PAYMENT_ENGINE_WOOCOMMERCE = \Growfund\Constants\PaymentEngine::WOOCOMMERCE;

		// Growfund Pro wallet reference types (wallet_transactions.reference_type).
		// Growfund core defines no constant for these; Growfund Pro owns them.
		const WALLET_REFERENCE_PLEDGE     = 'pledge';
		const WALLET_REFERENCE_DONATION   = 'donation';
		const WALLET_REFERENCE_WITHDRAWAL = 'withdrawal_request';

		/**
		 * Order statuses (without the wc- prefix) the migration carries over.
		 */
		const WC_ORDER_STATUSES = array( 'completed', 'processing', 'on-hold', 'pending', 'cancelled', 'refunded', 'failed' );

		/**
		 * Whether Growfund's PHP classes are available (Growfund active and booted).
		 *
		 * @return bool
		 */
		public static function is_loaded() {
			return class_exists( '\\Growfund\\QueryBuilder' ) && function_exists( 'growfund_with_prefix' );
		}

		/**
		 * A new Growfund query.
		 *
		 * @return \Growfund\QueryBuilder
		 * @throws \RuntimeException When Growfund is not loaded.
		 */
		public static function query() {
			self::require_loaded();
			return \Growfund\QueryBuilder::query();
		}

		/**
		 * @throws \RuntimeException When Growfund is not loaded.
		 */
		public static function require_loaded() {
			if ( ! self::is_loaded() ) {
				throw new \RuntimeException( esc_html__( 'Growfund must be active to migrate.', 'wp-crowdfunding' ) );
			}
		}

		/**
		 * Growfund meta / user meta key for a field (growfund_with_prefix()).
		 *
		 * @param string $key Field name.
		 * @return string
		 */
		public static function key( $key ) {
			self::require_loaded();
			return growfund_with_prefix( preg_replace( '/^growfund_/', '', $key ) );
		}

		/**
		 * Full table name.
		 *
		 * @param string $table Table name without the WordPress prefix.
		 * @return string
		 */
		public static function table( $table ) {
			if ( self::is_loaded() ) {
				return \Growfund\QueryBuilder::prefix( $table );
			}
			global $wpdb;
			return $wpdb->prefix . $table;
		}

		/**
		 * Money is stored in cents (Money::prepare_for_storage()).
		 *
		 * @param mixed $amount Decimal amount.
		 * @return int
		 */
		public static function cents( $amount ) {
			self::require_loaded();
			return (int) \Growfund\Supports\Money::prepare_for_storage( $amount );
		}

		/**
		 * Dates are stored in UTC (Date::sql_safe()).
		 *
		 * @param mixed $date         Date string or timestamp.
		 * @param bool  $without_time Date only.
		 * @return string|null
		 */
		public static function sql_date( $date, $without_time = false ) {
			if ( empty( $date ) ) {
				return null;
			}
			if ( is_numeric( $date ) ) {
				$date = '@' . (int) $date;
			} elseif ( ! strtotime( (string) $date ) ) {
				return null;
			}
			self::require_loaded();
			return \Growfund\Supports\Date::sql_safe( (string) $date, (bool) $without_time );
		}

		/**
		 * Current UTC date for Growfund columns.
		 *
		 * @return string
		 */
		public static function now() {
			self::require_loaded();
			return \Growfund\Supports\Date::current_sql_safe();
		}

		public static function is_installed() {
			return file_exists( WP_PLUGIN_DIR . '/' . self::PLUGIN );
		}

		public static function is_active() {
			if ( ! function_exists( 'is_plugin_active' ) ) {
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			return is_plugin_active( self::PLUGIN ) && defined( 'GROWFUND_PREFIX' ) && self::is_loaded();
		}

		public static function is_pro_active() {
			if ( ! function_exists( 'is_plugin_active' ) ) {
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			return is_plugin_active( self::PRO_PLUGIN );
		}

		public static function is_donation_mode() {
			if ( ! self::is_loaded() ) {
				return false;
			}
			return (bool) \Growfund\Supports\Option::get( self::OPTION_DONATION_MODE );
		}

		public static function table_exists( $table ) {
			global $wpdb;
			$name = self::table( $table );
			return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		/**
		 * Whether Growfund's wallet tables exist. They are created by Growfund
		 * core, so wallet data can be migrated without Growfund Pro.
		 *
		 * @return bool
		 */
		public static function wallet_tables_exist() {
			static $exists = null;
			if ( true === $exists ) {
				return true;
			}
			foreach ( array( self::TABLE_WALLETS, self::TABLE_WALLET_TRANSACTIONS, self::TABLE_WITHDRAWAL_REQUESTS, self::TABLE_WITHDRAWAL_ITEMS ) as $table ) {
				if ( ! self::table_exists( $table ) ) {
					return false;
				}
			}
			$exists = true;
			return true;
		}

		public static function column_exists( $table, $column ) {
			global $wpdb;
			$name = self::table( $table );
			return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$name}` LIKE %s", $column ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		/**
		 * ID of Growfund's default fund (the same row FundService::get_default_fund() reads).
		 *
		 * @return int 0 when there is none.
		 */
		public static function default_fund_id() {
			if ( ! self::is_loaded() ) {
				return 0;
			}
			$fund = self::query()->table( self::TABLE_FUNDS )
				->select( array( 'ID' ) )
				->where( 'is_default', 1 )
				->order_by( 'ID', 'ASC' )
				->first();
			return $fund ? (int) $fund->ID : 0;
		}

		/**
		 * ID of Growfund's hidden WooCommerce product
		 * (Woocommerce::get_growfund_product_id()). Orders whose every line item
		 * is this product are treated by Growfund as Growfund orders.
		 *
		 * @return int
		 */
		public static function wc_product_id() {
			if ( ! self::is_loaded() ) {
				return 0;
			}
			return (int) \Growfund\Supports\Woocommerce::get_growfund_product_id();
		}

		/**
		 * Return Growfund's internal product, creating it through Growfund
		 * (Woocommerce::create_growfund_product()) when it is missing.
		 *
		 * @return int Product ID, 0 on failure.
		 */
		public static function ensure_wc_product() {
			if ( ! self::is_loaded() ) {
				return 0;
			}
			$product_id = self::wc_product_id();
			if ( $product_id ) {
				return $product_id;
			}
			try {
				return (int) \Growfund\Supports\Woocommerce::create_growfund_product();
			} catch ( \Throwable $e ) {
				return 0;
			}
		}

		/**
		 * WooCommerce status → Growfund pledge status (WoocommerceToNative::pledge_status()).
		 *
		 * @param string $status WooCommerce status, with or without the wc- prefix.
		 * @return string
		 */
		public static function pledge_status( $status ) {
			self::require_loaded();
			if ( self::is_failed_status( $status ) ) {
				return \Growfund\Constants\Status\PledgeStatus::FAILED;
			}
			return \Growfund\Supports\WoocommerceToNative::pledge_status( $status );
		}

		/**
		 * WooCommerce status → Growfund donation status (WoocommerceToNative::donation_status()).
		 *
		 * @param string $status WooCommerce status.
		 * @return string
		 */
		public static function donation_status( $status ) {
			self::require_loaded();
			if ( self::is_failed_status( $status ) ) {
				return \Growfund\Constants\Status\DonationStatus::FAILED;
			}
			return \Growfund\Supports\WoocommerceToNative::donation_status( $status );
		}

		/**
		 * WooCommerce status → Growfund payment status (WoocommerceToNative::payment_status()).
		 *
		 * @param string $status WooCommerce status.
		 * @return string
		 */
		public static function payment_status( $status ) {
			self::require_loaded();
			if ( self::is_failed_status( $status ) ) {
				return \Growfund\Constants\Status\PaymentStatus::FAILED;
			}
			return \Growfund\Supports\WoocommerceToNative::payment_status( $status );
		}

		/**
		 * WoocommerceToNative has no case for "failed" and falls back to pending;
		 * a failed historical order is carried over as failed instead.
		 */
		private static function is_failed_status( $status ) {
			return 'failed' === preg_replace( '/^wc-/', '', (string) $status );
		}

		/**
		 * Overwrite Growfund's onboarding settings from WooCommerce and the
		 * chosen mode, and mark Growfund onboarding as completed.
		 *
		 * When onboarding was not completed before, Growfund's own
		 * "onboarding completed" action runs too, exactly as after its
		 * onboarding wizard: it creates Growfund's pages and stores the default
		 * email and PDF templates. When it was completed already, those exist
		 * (and may be customised), so the action is not run again.
		 *
		 * Payment and general settings are always replaced (Growfund defaults with
		 * the WooCommerce values on top). Other Growfund settings groups are only
		 * filled with defaults when they do not exist yet, so nothing unrelated to
		 * onboarding is lost.
		 *
		 * @param string $mode 'donation' or 'pledge'.
		 * @return void
		 */
		public static function apply_settings( $mode ) {
			self::require_loaded();
			$was_completed = (bool) filter_var( get_option( self::OPTION_ONBOARDING_COMPLETED, false ), FILTER_VALIDATE_BOOLEAN );
			$defaults      = self::default_settings();

			foreach ( $defaults as $key => $value ) {
				if ( in_array( $key, array( self::OPTION_PAYMENT, self::OPTION_GENERAL ), true ) ) {
					continue;
				}
				// Raw get_option(): Option::get() reshapes some groups (e.g. email and
				// notifications) and never returns the default for them.
				if ( false === get_option( $key, false ) ) {
					\Growfund\Supports\Option::update( $key, $value );
				}
			}

			self::carry_share_buttons();

			$country = 'US';
			$store   = (string) get_option( 'woocommerce_default_country', 'US' );
			if ( '' !== $store ) {
				$parts   = explode( ':', $store );
				$country = $parts[0];
			}

			$currency_code = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
			$symbol        = function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol( $currency_code ), ENT_QUOTES, 'UTF-8' ) : '$';
			$position      = (string) get_option( 'woocommerce_currency_pos', 'left' );

			$payment = isset( $defaults[ self::OPTION_PAYMENT ] ) && is_array( $defaults[ self::OPTION_PAYMENT ] ) ? $defaults[ self::OPTION_PAYMENT ] : array();
			$payment = array_merge(
				$payment,
				array(
					'e_commerce_engine'  => self::PAYMENT_ENGINE_WOOCOMMERCE,
					'currency'           => $symbol . ':' . $currency_code,
					'currency_position'  => 0 === strpos( $position, 'left' ) ? 'before' : 'after',
					'decimal_separator'  => function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.',
					'thousand_separator' => function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ',',
					'decimal_places'     => function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2,
				)
			);

			$general            = isset( $defaults[ self::OPTION_GENERAL ] ) && is_array( $defaults[ self::OPTION_GENERAL ] ) ? $defaults[ self::OPTION_GENERAL ] : array();
			$general['country'] = $country;

			\Growfund\Supports\Option::update( self::OPTION_PAYMENT, $payment );
			\Growfund\Supports\Option::update( self::OPTION_GENERAL, $general );
			\Growfund\Supports\Option::update( self::OPTION_DONATION_MODE, 'donation' === $mode ? 1 : 0 );
			\Growfund\Supports\Option::update( self::OPTION_ONBOARDING_COMPLETED, 1 );

			if ( ! $was_completed ) {
				do_action( self::HOOK_ONBOARDING_COMPLETED ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Growfund's own hook.
			}
		}

		/**
		 * Keep the share buttons WP Crowdfunding showed. Growfund has no Pinterest or
		 * Reddit button, and a choice already made in Growfund is left alone.
		 *
		 * @return void
		 */
		private static function carry_share_buttons() {
			$key      = \Growfund\Constants\AppConfigKeys::CAMPAIGN;
			$settings = get_option( $key, array() );
			$settings = is_array( $settings ) ? $settings : array();

			if ( ! empty( $settings['social_shares'] ) || ! filter_var( get_option( 'wpcf_enable_share', false ), FILTER_VALIDATE_BOOLEAN ) ) {
				return;
			}

			$networks = str_replace( 'twitter', 'x', (array) get_option( 'wpcf_social_share', array() ) );
			$networks = array_values( array_intersect( $networks, array( 'facebook', 'x', 'linkedin', 'whatsapp', 'telegram' ) ) );

			if ( $networks ) {
				$settings['social_shares'] = $networks;
				\Growfund\Supports\Option::update( $key, $settings );
			}
		}

		/**
		 * Growfund's shipped defaults (Option::get_default_settings()).
		 *
		 * @return array
		 */
		private static function default_settings() {
			$data = \Growfund\Supports\Option::get_default_settings();
			return is_array( $data ) ? $data : array();
		}
	}
}
