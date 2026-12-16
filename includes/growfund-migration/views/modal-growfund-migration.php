<?php
/**
 * Progress view of the "Migrate to Growfund" modal (opened from the admin notice).
 *
 * Shown after the mode is chosen, or straight away when a run already exists.
 * Everything is filled in by assets/js/growfund-migration.js from the
 * wpcf_gf_migration_status response; every action is a type="button".
 *
 * @package WPCF\Growfund_Migration
 */

defined( 'ABSPATH' ) || exit;

?>
<div id="wpcf-gf-migration" class="wpcf-gf-migration wpcf-gf-migration-modal" data-view="progress" hidden>
	<h2 id="wpcf-gf-migrate-title" class="wpcf-migration-modal-title"><?php esc_html_e( 'Migrate to Growfund', 'wp-crowdfunding' ); ?></h2>
	<p class="wpcf-migration-modal-text">
		<?php esc_html_e( 'Copies your campaigns, rewards, updates, comments, contributions and bookmarks into Growfund. Nothing is changed or deleted in your WP Crowdfunding data, so you can review everything in Growfund first.', 'wp-crowdfunding' ); ?>
	</p>

	<div class="wpcf-gf-feedback notice inline" role="status" aria-live="polite" hidden><p></p></div>

	<h3><?php esc_html_e( 'Checks', 'wp-crowdfunding' ); ?></h3>
	<ul class="wpcf-gf-checks" data-role="checks"></ul>

	<p class="wpcf-gf-status">
		<?php esc_html_e( 'Status:', 'wp-crowdfunding' ); ?>
		<strong data-role="status"></strong>
	</p>

	<div class="wpcf-gf-steps" data-role="steps"></div>

	<p class="wpcf-gf-actions">
		<button type="button" class="button button-primary" data-action="start" hidden><?php esc_html_e( 'Start migration', 'wp-crowdfunding' ); ?></button>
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

	<div class="wpcf-gf-next" data-role="completed-next" hidden>
		<p>
			<?php esc_html_e( 'Check your campaigns in Growfund. Once everything looks right, you can remove the original WP Crowdfunding data from Crowdfunding → Settings → Erase Data.', 'wp-crowdfunding' ); ?>
		</p>
	</div>

	<div class="wpcf-migration-modal-btn-wrapper">
		<button type="button" class="wpcf-migration-cancel-btn" data-modal-close><?php esc_html_e( 'Close', 'wp-crowdfunding' ); ?></button>
	</div>
</div>
