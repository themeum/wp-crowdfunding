<?php
/**
 * Shown once a rollback has finished.
 */
defined( 'ABSPATH' ) || exit;
?>
		<section class="gfh__card" data-role="rollback-done" hidden>
			<h2><?php esc_html_e( 'WP Crowdfunding is back', 'wp-crowdfunding' ); ?></h2>
			<p class="gfh__muted"><?php esc_html_e( 'The copies in Growfund are gone and your campaigns work as before. You can migrate again whenever you like. Growfund is still switched on; switch it off from the Plugins page if you do not need it.', 'wp-crowdfunding' ); ?></p>
			<p class="gfh__muted" data-role="rollback-pro" hidden><?php esc_html_e( 'WP Crowdfunding Pro was switched off by the migration. Switch it on again from the Plugins page.', 'wp-crowdfunding' ); ?></p>
			<p class="wpcf-gf-actions"><a class="button button-primary" data-role="rollback-home" href="<?php echo esc_url( admin_url( 'admin.php?page=wpcf-home' ) ); ?>"><?php esc_html_e( 'Open WP Crowdfunding', 'wp-crowdfunding' ); ?></a></p>
		</section>
