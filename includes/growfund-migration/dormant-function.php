<?php
/**
 * wpcf_function() for a site that has moved to Growfund, while WP Crowdfunding Pro is still being
 * started in the same request. Loaded by Dormant::retire_pro() only when nothing defines it.
 *
 * @package WPCF\Growfund_Migration
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wpcf_function' ) ) {
	function wpcf_function() {
		return class_exists( '\Growfund\Supports\LegacyFunctions' ) ? new \Growfund\Supports\LegacyFunctions() : new \WPCF\Growfund_Migration\Dormant_Functions();
	}
}
