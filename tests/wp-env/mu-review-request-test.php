<?php
/**
 * Test-only mu-plugin for tests/wp-env/review-request-live.sh (1.26.0). Never ships.
 *
 * Option iato_test_review_nag defines DISABLE_NAG_NOTICES, option
 * iato_test_review_filter_off makes iato_mcp_show_review_request answer false, and
 * ?iato_test_nonce on an admin page prints the logged-in user's nonce for an answer,
 * so the suite can send one as a user who never sees the request.
 *
 * @package IATO_MCP
 */

if ( get_option( 'iato_test_review_nag' ) && ! defined( 'DISABLE_NAG_NOTICES' ) ) {
	define( 'DISABLE_NAG_NOTICES', true );
}

add_filter(
	'iato_mcp_show_review_request',
	static function ( $show ) {
		return get_option( 'iato_test_review_filter_off' ) ? false : $show;
	}
);

add_action(
	'admin_footer',
	static function () {
		if ( isset( $_GET['iato_test_nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test-only.
			echo '<!-- iato-test-nonce:' . esc_html( wp_create_nonce( 'iato_mcp_review_answer' ) ) . ' -->';
		}
	}
);
