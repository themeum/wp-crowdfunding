<?php
/**
 * The "Rollback" card. Expects $removed.
 */
defined( 'ABSPATH' ) || exit;
?>
		<section class="gfh__card gfh__choice" aria-labelledby="wpcf-gf-rollback-title" data-role="rollback" <?php echo $removed ? 'hidden' : ''; ?>>
			<span class="gfh__tag"><?php esc_html_e( 'Something not working?', 'wp-crowdfunding' ); ?></span>
			<h2 id="wpcf-gf-rollback-title"><?php esc_html_e( 'Rollback', 'wp-crowdfunding' ); ?></h2>
			<p class="gfh__muted"><?php esc_html_e( 'If a campaign, order or total looks broken or missing in Growfund, go back to WP Crowdfunding. The copies the migration made are removed and your campaigns work as before.', 'wp-crowdfunding' ); ?></p>
			<ul class="gfh__facts">
				<li><?php esc_html_e( 'Your original data was never touched, so nothing is lost.', 'wp-crowdfunding' ); ?></li>
				<li><?php esc_html_e( 'Changes made in Growfund since the migration are discarded.', 'wp-crowdfunding' ); ?></li>
				<li><?php esc_html_e( 'Available until you delete the old data.', 'wp-crowdfunding' ); ?></li>
			</ul>
			<div class="notice notice-warning inline" data-role="rollback-blocked" hidden><p></p></div>
			<div class="wpcf-gf-steps" data-role="rollback-steps"></div>
			<p class="wpcf-gf-actions">
				<button type="button" class="button" data-action="rollback-start" hidden><?php esc_html_e( 'Roll back to WP Crowdfunding', 'wp-crowdfunding' ); ?></button>
			</p>
		</section>
