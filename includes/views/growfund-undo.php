<?php
/**
 * Undoing a migration that did not finish. Read by assets/js/growfund-migration.js.
 */
defined( 'ABSPATH' ) || exit;

$removed = false;
?>
<div class="wrap gfh">
	<h1 class="gfh__title"><?php esc_html_e( 'Undo the migration', 'wp-crowdfunding' ); ?></h1>
	<p class="gfh__lead"><?php esc_html_e( 'The migration has not finished. You can continue it, or remove what it copied so far.', 'wp-crowdfunding' ); ?></p>
	<hr class="wp-header-end" />

	<div id="wpcf-gf-removal" class="wpcf-gf-migration">
		<div class="wpcf-gf-feedback notice inline" role="status" aria-live="polite" hidden><p></p></div>
		<?php
		include __DIR__ . '/growfund-rollback-card.php';
		include __DIR__ . '/growfund-rollback-done.php';
		?>
	</div>
</div>
