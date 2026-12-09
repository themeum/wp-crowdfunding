<?php
/**
 * Settings tab: Erase Data.
 *
 * Holds only the removal of the original WP Crowdfunding data; the migration
 * itself runs in the modal opened from the "Migrate to Growfund" admin notice.
 *
 * Rendered inside the settings page <form>, so it contains no form of its own;
 * every action is a type="button" handled by assets/js/growfund-migration.js.
 *
 * @package WPCF\Growfund_Migration
 */

defined( 'ABSPATH' ) || exit;

use WPCF\Growfund_Migration\Migration;
use WPCF\Growfund_Migration\Removal;

// Once the data is removed, only the deactivation step is left to show.
$wpcf_gf_removed = Removal::is_completed();
?>
<div id="wpcf-gf-removal" class="wpcf-gf-migration">

	<div class="wpcf-gf-feedback notice inline" role="status" aria-live="polite" hidden><p></p></div>

	<?php if ( ! Migration::is_completed() ) : ?>
		<div class="notice notice-info inline">
			<p>
				<?php esc_html_e( 'The migration to Growfund has not completed yet. Run it from the "Migrate to Growfund" notice on any other admin screen, for example the Dashboard.', 'wp-crowdfunding' ); ?>
				<a href="<?php echo esc_url( admin_url( 'index.php' ) ); ?>"><?php esc_html_e( 'Go to the Dashboard', 'wp-crowdfunding' ); ?></a>
			</p>
		</div>
	<?php endif; ?>

	<?php if ( Migration::is_completed() ) : ?>
	<!-- Bring over what was added after the migration -->
	<section class="wpcf-gf-card" aria-labelledby="wpcf-gf-sync-title" data-role="sync" <?php echo $wpcf_gf_removed ? 'hidden' : ''; ?>>
		<h2 id="wpcf-gf-sync-title"><?php esc_html_e( 'Sync new data', 'wp-crowdfunding' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Brings over campaigns, orders, comments and wallet records added to WP Crowdfunding since the migration, and carries over later status changes of migrated orders and withdrawal requests. Records already in Growfund are never copied twice.', 'wp-crowdfunding' ); ?>
		</p>

		<div class="wpcf-gf-feedback notice inline" role="status" aria-live="polite" hidden><p></p></div>

		<p class="wpcf-gf-status">
			<?php esc_html_e( 'Status:', 'wp-crowdfunding' ); ?>
			<strong data-role="sync-status"></strong>
			<span data-role="sync-pending"></span>
		</p>

		<div class="wpcf-gf-steps" data-role="sync-steps"></div>

		<p class="wpcf-gf-actions">
			<button type="button" class="button button-primary" data-action="sync" hidden><?php esc_html_e( 'Sync new data', 'wp-crowdfunding' ); ?></button>
			<button type="button" class="button button-primary" data-action="sync-resume" hidden><?php esc_html_e( 'Resume', 'wp-crowdfunding' ); ?></button>
			<button type="button" class="button" data-action="sync-pause" hidden><?php esc_html_e( 'Pause', 'wp-crowdfunding' ); ?></button>
			<button type="button" class="button" data-action="sync-retry" hidden><?php esc_html_e( 'Retry failed', 'wp-crowdfunding' ); ?></button>
		</p>

		<div class="wpcf-gf-errors" data-role="sync-errors" hidden>
			<h3><?php esc_html_e( 'Problems', 'wp-crowdfunding' ); ?></h3>
			<ul></ul>
		</div>
	</section>
	<?php endif; ?>

	<!-- Remove the original data -->
	<section class="wpcf-gf-card wpcf-gf-danger" aria-labelledby="wpcf-gf-remove-title" data-role="removal" <?php echo $wpcf_gf_removed ? 'hidden' : ''; ?>>
		<h2 id="wpcf-gf-remove-title"><?php esc_html_e( 'Remove WP Crowdfunding data', 'wp-crowdfunding' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'A separate, permanent step. Only do this after you have checked your data in Growfund and have a backup. Only records that were migrated are deleted; anything added since the migration must be synced first.', 'wp-crowdfunding' ); ?>
		</p>

		<div class="wpcf-gf-columns">
			<div>
				<h3><?php esc_html_e( 'Deleted', 'wp-crowdfunding' ); ?></h3>
				<ul class="ul-disc">
					<li><?php esc_html_e( 'The original crowdfunding orders (orders that also contain other products are kept)', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'Crowdfunding products, with their meta, reviews and term links', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'WP Crowdfunding Pro wallet deposits and withdrawal requests that were migrated', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'Loved campaigns of users, and the profile phone and photo (now in Growfund)', 'wp-crowdfunding' ); ?></li>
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
					<li><?php esc_html_e( 'Other WP Crowdfunding profile fields (bio, website, address, social links), which Growfund has no place for', 'wp-crowdfunding' ); ?></li>
					<li><?php esc_html_e( 'Crowdfunding products without a Growfund campaign, and orders that also contain other products', 'wp-crowdfunding' ); ?></li>
				</ul>
			</div>
		</div>

		<p class="wpcf-gf-removal-locked" data-role="removal-locked">
			<?php esc_html_e( 'Available once the migration has completed without failed records and everything added since has been synced.', 'wp-crowdfunding' ); ?>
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
		</p>

		<div class="wpcf-gf-errors" data-role="removal-errors" hidden>
			<h3><?php esc_html_e( 'Problems', 'wp-crowdfunding' ); ?></h3>
			<ul></ul>
		</div>
	</section>

	<!-- After the removal: only deactivation is left -->
	<section class="wpcf-gf-card" data-role="removal-done" <?php echo $wpcf_gf_removed ? '' : 'hidden'; ?>>
		<p class="wpcf-gf-actions">
			<button type="button" class="button button-primary" data-action="deactivate"><?php esc_html_e( 'Deactivate WP Crowdfunding', 'wp-crowdfunding' ); ?></button>
		</p>
	</section>
</div>
