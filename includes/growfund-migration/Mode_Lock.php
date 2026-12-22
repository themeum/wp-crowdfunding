<?php
/**
 * Keeps Growfund's mode fixed once the migration has chosen it.
 *
 * The mode decides where contributions live (pledges or donations), so after
 * the migration is first started it cannot be switched, neither on the
 * migration screen nor in Growfund's own settings. Growfund stores the mode in
 * one option; any update to a different value is refused at the option level,
 * whichever Growfund screen or API makes it.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Mode_Lock' ) ) {

	class Mode_Lock {

		/** Growfund's mode option (AppConfigKeys::IS_DONATION_MODE). Literal: Growfund may not be loaded. */
		const OPTION = 'growfund_is_donation_mode';

		/** Set when a change was refused, to explain it on the next admin page. */
		const NOTICE_TRANSIENT = 'wpcf_gf_mode_change_blocked';

		public static function register() {
			add_filter( 'pre_update_option_' . self::OPTION, array( __CLASS__, 'keep_mode' ), PHP_INT_MAX, 2 );
			add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		}

		/**
		 * @param mixed $value     New value.
		 * @param mixed $old_value Current value.
		 * @return mixed The value to store: the old one when the change is refused.
		 */
		public static function keep_mode( $value, $old_value ) {
			$mode = Migration::locked_mode();
			if ( '' === $mode ) {
				return $value; // Not chosen yet (e.g. the migration's own first start).
			}

			$wants_donation = filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			if ( $wants_donation === ( 'donation' === $mode ) ) {
				return $value; // Same mode: allowed.
			}

			set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), 1, MINUTE_IN_SECONDS * 10 );

			// Keep the stored value, or write the locked mode if it went missing.
			return false === $old_value ? ( 'donation' === $mode ? 1 : 0 ) : $old_value;
		}

		public static function render_notice() {
			$key = self::NOTICE_TRANSIENT . get_current_user_id();
			if ( ! get_transient( $key ) ) {
				return;
			}
			delete_transient( $key );

			$label = 'donation' === Migration::locked_mode()
				? __( 'Donation-based', 'wp-crowdfunding' )
				: __( 'Reward-based (pledges with rewards)', 'wp-crowdfunding' );
			?>
			<div class="notice notice-warning is-dismissible">
				<p>
					<?php
					/* translators: %s: Growfund mode */
					echo esc_html( sprintf( __( 'The Growfund mode was not changed. It was set to "%s" when the WP Crowdfunding migration started and cannot be changed afterwards.', 'wp-crowdfunding' ), $label ) );
					?>
				</p>
			</div>
			<?php
		}
	}
}
