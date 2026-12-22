<?php
/**
 * Test-only (link-check-live.sh): every email is kept in an option of its own instead of
 * being sent, so the suite can read what the plugin sent and to whom. Never ships.
 */

add_filter(
	'pre_wp_mail',
	static function ( $sent, $atts ) {
		add_option(
			'iato_test_mail_' . str_replace( '.', '', uniqid( '', true ) ),
			[
				'to'      => is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'],
				'subject' => (string) $atts['subject'],
				'message' => (string) $atts['message'],
				'at'      => microtime( true ),
			],
			'',
			'no'
		);
		return (bool) get_option( 'iato_test_mail_works', true );
	},
	10,
	2
);
