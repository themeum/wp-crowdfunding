<?php
/**
 * Settings tab: Growfund Migration.
 *
 * Rendered inside the settings page <form>, so it contains no form of its own;
 * every action is a type="button" handled by assets/js/growfund-migration.js.
 *
 * @package WPCF\Growfund_Migration
 */

defined( 'ABSPATH' ) || exit;

use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Migration;
use WPCF\Growfund_Migration\Removal;

$wpcf_gf_migration = new Migration();
$wpcf_gf_status    = $wpcf_gf_migration->status();
$wpcf_gf_notice    = isset( $_GET['wpcf_gf_notice'] ) ? sanitize_key( wp_unslash( $_GET['wpcf_gf_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
$wpcf_gf_notices   = array(
	'install_failed'  => __( 'Growfund could not be installed automatically. Install it from Plugins → Add New, then come back here.', 'wp-crowdfunding' ),
	'activate_failed' => __( 'Growfund could not be activated. Activate it from the Plugins page, then come back here.', 'wp-crowdfunding' ),
);
$wpcf_gf_success   = array(
	'growfund_ready' => __( 'Growfund is installed and active. Choose the Growfund mode below and start the migration.', 'wp-crowdfunding' ),
);

// Growfund missing or inactive: offer to install / activate it right here.
$wpcf_gf_installed  = Growfund::is_installed();
$wpcf_gf_needs_gf   = ! Growfund::is_active();
$wpcf_gf_can_setup  = current_user_can( 'activate_plugins' ) && ( $wpcf_gf_installed || current_user_can( 'install_plugins' ) );
?>
<div id="wpcf-gf-migration" class="wpcf-gf-migration">

	<?php if ( isset( $wpcf_gf_notices[ $wpcf_gf_notice ] ) ) : ?>
		<div class="notice notice-error inline"><p><?php echo esc_html( $wpcf_gf_notices[ $wpcf_gf_notice ] ); ?></p></div>
	<?php endif; ?>
	<?php if ( isset( $wpcf_gf_success[ $wpcf_gf_notice ] ) && ! $wpcf_gf_needs_gf ) : ?>
		<div class="notice notice-success inline"><p><?php echo esc_html( $wpcf_gf_success[ $wpcf_gf_notice ] ); ?></p></div>
	<?php endif; ?>

	<?php if ( $wpcf_gf_needs_gf ) : ?>
		<div class="notice notice-warning inline wpcf-gf-setup">
			<p>
				<strong>
					<?php
					echo esc_html(
						$wpcf_gf_installed
							? __( 'Growfund is installed but not active.', 'wp-crowdfunding' )
							: __( 'Growfund is not installed.', 'wp-crowdfunding' )
					);
					?>
				</strong>
				<?php esc_html_e( 'The migration needs Growfund to be installed and active.', 'wp-crowdfunding' ); ?>
			</p>
			<p>
				<?php if ( $wpcf_gf_can_setup ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( \WPCF\MigrateIntoGrowfund::setup_url() ); ?>">
						<?php echo esc_html( $wpcf_gf_installed ? __( 'Activate Growfund', 'wp-crowdfunding' ) : __( 'Install & activate Growfund', 'wp-crowdfunding' ) ); ?>
					</a>
				<?php else : ?>
					<?php esc_html_e( 'Ask a site administrator to install and activate Growfund.', 'wp-crowdfunding' ); ?>
				<?php endif; ?>
			</p>
		</div>
	<?php endif; ?>

	<div class="wpcf-gf-feedback notice inline" role="status" aria-live="polite" hidden><p></p></div>

	<!-- Section 1: migrate -->
	<section class="wpcf-gf-card" aria-labelledby="wpcf-gf-migrate-title">
		<h2 id="wpcf-gf-migrate-title"><?php esc_html_e( 'Migrate to Growfund', 'wp-crowdfunding' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Copies your campaigns, rewards, updates, comments, contributions and bookmarks into Growfund. Nothing is changed or deleted in your WP Crowdfunding data, so you can review everything in Growfund first.', 'wp-crowdfunding' ); ?>
		</p>

		<h3><?php esc_html_e( 'Checks', 'wp-crowdfunding' ); ?></h3>
		<ul class="wpcf-gf-checks" data-role="checks">
			<?php foreach ( $wpcf_gf_status['checks'] as $wpcf_gf_check ) : ?>
				<li class="wpcf-gf-check is-<?php echo esc_attr( $wpcf_gf_check['status'] ); ?>">
					<strong><?php echo esc_html( $wpcf_gf_check['label'] ); ?>:</strong>
					<?php echo esc_html( $wpcf_gf_check['message'] ); ?>
				</li>
			<?php endforeach; ?>
		</ul>

		<fieldset class="wpcf-gf-mode" data-role="mode">
			<legend><strong><?php esc_html_e( 'Growfund mode', 'wp-crowdfunding' ); ?></strong></legend>
			<label>
				<input type="radio" name="wpcf_gf_mode" value="pledge" <?php checked( in_array( $wpcf_gf_status['mode'], array( '', 'pledge' ), true ) ); ?> <?php disabled( ! empty( $wpcf_gf_status['mode_locked'] ) ); ?> />
				<?php esc_html_e( 'Reward-based (pledges with rewards)', 'wp-crowdfunding' ); ?>
			</label>
			<label>
				<input type="radio" name="wpcf_gf_mode" value="donation" <?php checked( 'donation', $wpcf_gf_status['mode'] ); ?> <?php disabled( ! empty( $wpcf_gf_status['mode_locked'] ) ); ?> />
				<?php esc_html_e( 'Donation-based', 'wp-crowdfunding' ); ?>
			</label>
			<p class="description" data-role="mode-locked" <?php echo empty( $wpcf_gf_status['mode_locked'] ) ? 'hidden' : ''; ?>>
				<?php esc_html_e( 'The mode was chosen when the migration was first started and cannot be changed.', 'wp-crowdfunding' ); ?>
			</p>
			<p class="description wpcf-gf-warning" data-role="mode-warning" <?php echo empty( $wpcf_gf_status['mode_locked'] ) ? '' : 'hidden'; ?>>
				<?php esc_html_e( 'Choose carefully: the mode can only be chosen once. Starting the migration overwrites Growfund\'s payment, general and mode settings with your WooCommerce store settings and the mode chosen here.', 'wp-crowdfunding' ); ?>
			</p>
		</fieldset>

		<p class="wpcf-gf-status">
			<?php esc_html_e( 'Status:', 'wp-crowdfunding' ); ?>
			<strong data-role="status"></strong>
		</p>

		<div class="wpcf-gf-steps" data-role="steps"></div>

		<p class="wpcf-gf-actions">
			<button type="button" class="button button-primary" data-action="start"><?php esc_html_e( 'Start migration', 'wp-crowdfunding' ); ?></button>
			<button type="button" class="button button-primary" data-action="resume" hidden><?php esc_html_e( 'Resume', 'wp-crowdfunding' ); ?></button>
			<button type="button" class="button" data-action="pause" hidden><?php esc_html_e( 'Pause', 'wp-crowdfunding' ); ?></button>
			<button type="button" class="button" data-action="retry" hidden><?php esc_html_e( 'Retry failed records', 'wp-crowdfunding' ); ?></button>
		</p>

		<div class="wpcf-gf-errors" data-role="errors" hidden>
			<h3><?php esc_html_e( 'Problems', 'wp-crowdfunding' ); ?></h3>
			<ul></ul>
		</div>

		<div class="wpcf-gf-verify" data-role="verification" hidden>
			<h3><?php esc_html_e( 'Verify the result', 'wp-crowdfunding' ); ?></h3>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Data', 'wp-crowdfunding' ); ?></th>
						<th scope="col"><?php esc_html_e( 'In WP Crowdfunding', 'wp-crowdfunding' ); ?></th>
						<th scope="col"><?php esc_html_e( 'In Growfund', 'wp-crowdfunding' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Skipped', 'wp-crowdfunding' ); ?></th>
					</tr>
				</thead>
				<tbody></tbody>
			</table>
			<p class="description">
				<?php esc_html_e( 'Skipped records are ones that cannot be migrated: refunds, orders in other statuses such as drafts or trash, and records whose campaign no longer exists.', 'wp-crowdfunding' ); ?>
			</p>
		</div>
	</section>

	<!-- Section 2: remove the original data -->
	<section class="wpcf-gf-card wpcf-gf-danger" aria-labelledby="wpcf-gf-remove-title" data-role="removal">
		<h2 id="wpcf-gf-remove-title"><?php esc_html_e( 'Remove WP Crowdfunding data', 'wp-crowdfunding' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'A separate, permanent step. Only do this after you have checked your data in Growfund and have a backup. Only records that were migrated are deleted.', 'wp-crowdfunding' ); ?>
		</p>

		<div class="wpcf-gf-columns">
			<div>
				<h3><?php esc_html_e( 'Deleted', 'wp-crowdfunding' ); ?></h3>
				<ul class="ul-disc">
					<li><?php esc_html_e( 'The original crowdfunding orders (orders that also contain other products are kept)', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'Crowdfunding products, with their meta, reviews and term links', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'WP Crowdfunding Pro wallet deposits and withdrawal requests', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'WP Crowdfunding profile fields and loved campaigns of users', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'WP Crowdfunding pages (moved to the trash) and the Campaign Creator role', 'wp-crowdfunding' ); ?></li>
				</ul>
			</div>
			<div>
				<h3><?php esc_html_e( 'Kept', 'wp-crowdfunding' ); ?></h3>
				<ul class="ul-disc">
					<li><?php esc_html_e( 'Everything in Growfund, including the new Growfund orders', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'WP Crowdfunding settings', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'Media files (Growfund campaigns use them)', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'User accounts, and product categories and tags shared with your shop', 'wp-crowdfunding' ); ?></li>
				</ul>
			</div>
		</div>

		<p class="wpcf-gf-removal-locked" data-role="removal-locked">
			<?php esc_html_e( 'Available once the migration has completed without failed records.', 'wp-crowdfunding' ); ?>
		</p>

		<div data-role="removal-form" hidden>
			<p>
				<label>
					<input type="checkbox" data-role="removal-ack" />
					<?php esc_html_e( 'I have verified my data in Growfund and I have a backup of my site.', 'wp-crowdfunding' ); ?>
				</label>
			</p>
			<p>
				<label for="wpcf-gf-removal-confirm">
					<?php
					/* translators: %s: confirmation word */
					printf( esc_html__( 'Type %s to confirm:', 'wp-crowdfunding' ), '<code>' . esc_html( Removal::CONFIRM_WORD ) . '</code>' );
					?>
				</label>
				<input type="text" id="wpcf-gf-removal-confirm" class="regular-text" data-role="removal-confirm" autocomplete="off" />
			</p>
		</div>

		<p class="wpcf-gf-status">
			<?php esc_html_e( 'Status:', 'wp-crowdfunding' ); ?>
			<strong data-role="removal-status"></strong>
		</p>

		<div class="wpcf-gf-steps" data-role="removal-steps"></div>

		<p class="wpcf-gf-actions">
			<button type="button" class="button button-link-delete" data-action="removal-start" disabled><?php esc_html_e( 'Remove data', 'wp-crowdfunding' ); ?></button>
			<button type="button" class="button" data-action="deactivate" hidden><?php esc_html_e( 'Deactivate WP Crowdfunding', 'wp-crowdfunding' ); ?></button>
		</p>

		<div class="wpcf-gf-errors" data-role="removal-errors" hidden>
			<h3><?php esc_html_e( 'Problems', 'wp-crowdfunding' ); ?></h3>
			<ul></ul>
		</div>
	</section>
</div>
