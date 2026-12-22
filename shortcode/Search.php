<?php
namespace WPCF\shortcode;

defined( 'ABSPATH' ) || exit;

class Search {
	function __construct() {
		add_shortcode( 'wpcf_search', array( $this, 'search_callback' ) );
	}

	function search_callback() {
		ob_start(); ?>
		<form role="search" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>">

			<input
				type="search"
				class="search-field"
				placeholder="<?php esc_html_e( 'Search', 'wp-crowdfunding' ); ?>"
				value="<?php echo str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), esc_attr( isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped, then brackets encoded so the term is never run as a shortcode. ?>"
				name="s"
			/>
			<input type="hidden" name="post_type" value="product">
			<input type="hidden" name="product_type" value="croudfunding">
			<button type="submit"><?php esc_html_e( 'Search', 'wp-crowdfunding' ); ?></button>
		</form>
		<?php
		return ob_get_clean();
	}
}
