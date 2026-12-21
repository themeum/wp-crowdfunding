<?php
/**
 * WP Crowdfunding → Delete old data: bring over anything new, then delete the originals.
 *
 * The data-role and data-action attributes are read by assets/js/growfund-migration.js.
 */
defined( 'ABSPATH' ) || exit;

use WPCF\Growfund_Migration\Migration;
use WPCF\Growfund_Migration\Removal;

$removal = new Removal();
$removed = Removal::is_completed();
$left    = $removal->remaining();
$pending = $removed ? 0 : (int) Migration::pending_sync();
// The "new data" card appears only when there is something to bring over, or a run to finish.
$has_new = ! $removed && ( $pending > 0 || Migration::job_exists() );
$step    = 1;

$tiles = array(
	__( 'Campaigns', 'wp-crowdfunding' )      => isset( $left['products'] ) ? $left['products'] : 0,
	__( 'Orders', 'wp-crowdfunding' )         => isset( $left['orders'] ) ? $left['orders'] : 0,
	__( 'Wallet records', 'wp-crowdfunding' ) => isset( $left['wallet'] ) ? $left['wallet'] : 0,
	__( 'Profile fields', 'wp-crowdfunding' ) => isset( $left['user_meta'] ) ? $left['user_meta'] : 0,
);

$checks = array(
	'campaigns' => __( 'Campaigns and rewards', 'wp-crowdfunding' ),
	'pledges'   => __( 'Pledges and totals', 'wp-crowdfunding' ),
	'backers'   => __( 'Backers', 'wp-crowdfunding' ),
);
?>
<div class="wrap gfh">
	<h1 class="gfh__title"><?php esc_html_e( 'After the migration', 'wp-crowdfunding' ); ?></h1>
	<p class="gfh__lead"><?php esc_html_e( 'Look around in Growfund first. Happy with it? Delete the old data. Not happy? Roll back. Nothing changes until you choose.', 'wp-crowdfunding' ); ?></p>
	<hr class="wp-header-end" />

	<div id="wpcf-gf-removal" class="wpcf-gf-migration">
		<div class="wpcf-gf-feedback notice inline" role="status" aria-live="polite" hidden><p></p></div>

		<?php if ( ! $removed ) : ?>
			<section class="gfh__card" aria-labelledby="gfh-check" data-role="check">
				<h2 id="gfh-check"><?php echo (int) $step++; ?>. <?php esc_html_e( 'Check Growfund first', 'wp-crowdfunding' ); ?></h2>
				<p class="gfh__muted"><?php esc_html_e( 'Open each of these and make sure it looks as you expect.', 'wp-crowdfunding' ); ?></p>
				<p class="gfh__links">
					<?php foreach ( $checks as $route => $label ) : ?>
						<a class="gfh__link" href="<?php echo esc_url( admin_url( 'admin.php?page=growfund#/' . $route ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $label ); ?> <span aria-hidden="true">&#8599;</span></a>
					<?php endforeach; ?>
				</p>
			</section>
		<?php endif; ?>

		<?php if ( $has_new ) : ?>
		<section class="gfh__card" aria-labelledby="wpcf-gf-sync-title" data-role="sync">
			<h2 id="wpcf-gf-sync-title"><?php echo (int) $step++; ?>. <?php esc_html_e( 'New since the migration', 'wp-crowdfunding' ); ?></h2>
			<p class="gfh__muted"><?php esc_html_e( 'Campaigns, orders and comments added to WP Crowdfunding after the move. Nothing is copied twice.', 'wp-crowdfunding' ); ?></p>
			<div class="wpcf-gf-feedback notice inline" role="status" aria-live="polite" hidden><p></p></div>
			<p class="wpcf-gf-status"><strong data-role="sync-status"></strong> <span data-role="sync-pending"></span></p>
			<div class="wpcf-gf-steps" data-role="sync-steps"></div>
			<p class="wpcf-gf-actions">
				<button type="button" class="button button-primary" data-action="sync" hidden><?php esc_html_e( 'Bring it over', 'wp-crowdfunding' ); ?></button>
				<button type="button" class="button button-primary" data-action="sync-resume" hidden><?php esc_html_e( 'Resume', 'wp-crowdfunding' ); ?></button>
				<button type="button" class="button" data-action="sync-pause" hidden><?php esc_html_e( 'Pause', 'wp-crowdfunding' ); ?></button>
				<button type="button" class="button" data-action="sync-retry" hidden><?php esc_html_e( 'Retry failed', 'wp-crowdfunding' ); ?></button>
			</p>
			<div class="wpcf-gf-errors" data-role="sync-errors" hidden><ul></ul></div>
		</section>
		<?php endif; ?>

		<div class="gfh__decide">
		<h2 class="gfh__choose"><?php echo (int) $step; ?>. <?php esc_html_e( 'Choose what happens next', 'wp-crowdfunding' ); ?></h2>
		<div class="gfh__choices">
		<section class="gfh__card gfh__card--danger gfh__choice" aria-labelledby="wpcf-gf-remove-title" data-role="removal" <?php echo $removed ? 'hidden' : ''; ?>>
			<span class="gfh__tag gfh__tag--keep"><?php esc_html_e( 'Keep Growfund', 'wp-crowdfunding' ); ?></span>
			<h2 id="wpcf-gf-remove-title"><?php esc_html_e( 'Delete the old data', 'wp-crowdfunding' ); ?></h2>
			<p class="gfh__muted"><?php esc_html_e( 'This is permanent. Back up your site first.', 'wp-crowdfunding' ); ?></p>

			<ul class="gfh__tiles">
				<?php foreach ( $tiles as $label => $count ) : ?>
					<li><strong><?php echo esc_html( number_format_i18n( $count ) ); ?></strong><span><?php echo esc_html( $label ); ?></span></li>
				<?php endforeach; ?>
			</ul>

			<details class="gfh__details">
				<summary><?php esc_html_e( 'What is deleted and what stays', 'wp-crowdfunding' ); ?></summary>
				<div class="gfh__columns">
					<div>
						<h3><?php esc_html_e( 'Deleted', 'wp-crowdfunding' ); ?></h3>
						<ul>
							<li><?php esc_html_e( 'The original contribution orders (their refunds and notes move to the Growfund copy)', 'wp-crowdfunding' ); ?></li>
							<li><?php esc_html_e( 'Crowdfunding products and their reviews', 'wp-crowdfunding' ); ?></li>
							<li><?php esc_html_e( 'Migrated wallet deposits and withdrawal requests', 'wp-crowdfunding' ); ?></li>
							<li><?php esc_html_e( 'Loved campaigns, profile phone and photo', 'wp-crowdfunding' ); ?></li>
							<li><?php esc_html_e( 'WP Crowdfunding pages (to the trash) and the Campaign Creator role', 'wp-crowdfunding' ); ?></li>
						</ul>
					</div>
					<div>
						<h3><?php esc_html_e( 'Stays', 'wp-crowdfunding' ); ?></h3>
						<ul>
							<li><?php esc_html_e( 'Everything in Growfund, including its copies of the orders', 'wp-crowdfunding' ); ?></li>
							<li><?php esc_html_e( 'User accounts, media files and shop categories', 'wp-crowdfunding' ); ?></li>
							<li><?php esc_html_e( 'Orders that also contain other products', 'wp-crowdfunding' ); ?></li>
							<li><?php esc_html_e( 'WP Crowdfunding settings', 'wp-crowdfunding' ); ?></li>
						</ul>
					</div>
				</div>
			</details>

			<p class="gfh__muted" data-role="removal-locked"><?php esc_html_e( 'Available once everything added since the migration has been brought over and no record has failed.', 'wp-crowdfunding' ); ?></p>

			<div data-role="removal-form" hidden>
				<label class="gfh__ack"><input type="checkbox" data-role="removal-ack" /> <?php esc_html_e( 'I have checked my data in Growfund and I have a backup of my site.', 'wp-crowdfunding' ); ?></label>
				<div class="gfh__fields">
					<p>
						<label for="wpcf-gf-removal-confirm">
							<?php
							/* translators: %s: confirmation word */
							printf( esc_html__( 'Type %s', 'wp-crowdfunding' ), '<code>' . esc_html( Removal::CONFIRM_WORD ) . '</code>' );
							?>
						</label>
						<input type="text" id="wpcf-gf-removal-confirm" data-role="removal-confirm" autocomplete="off" />
					</p>
				</div>
			</div>

			<p class="wpcf-gf-status gfh__muted"><?php esc_html_e( 'Status:', 'wp-crowdfunding' ); ?> <strong data-role="removal-status"></strong></p>
			<div class="wpcf-gf-steps" data-role="removal-steps"></div>
			<p class="wpcf-gf-actions">
				<button type="button" class="button gfh__delete" data-action="removal-start" disabled><?php esc_html_e( 'Delete old data permanently', 'wp-crowdfunding' ); ?></button>
			</p>
			<div class="wpcf-gf-errors" data-role="removal-errors" hidden><ul></ul></div>
		</section>

		<?php include __DIR__ . '/growfund-rollback-card.php'; ?>
		</div>
		</div>

		<?php include __DIR__ . '/growfund-rollback-done.php'; ?>

		<section class="gfh__card" data-role="removal-done" <?php echo $removed ? '' : 'hidden'; ?>>
			<h2><?php esc_html_e( 'All tidy', 'wp-crowdfunding' ); ?></h2>
			<p class="gfh__muted"><?php esc_html_e( 'The old data is gone. You can now switch off and delete WP Crowdfunding.', 'wp-crowdfunding' ); ?></p>
			<p class="wpcf-gf-actions"><button type="button" class="button button-primary" data-action="deactivate"><?php esc_html_e( 'Deactivate WP Crowdfunding', 'wp-crowdfunding' ); ?></button></p>
		</section>
	</div>
</div>
