<?php
/**
 * Test-only must-use plugin for connection-policy-live.sh. Never shipped.
 *
 * - Basic auth from another plugin: signs "other-basic" in as the first administrator,
 *   the way a Basic auth plugin does, so WordPress has no Application Password to name.
 * - With the option iato_test_force_publish set, saves every post whose title holds that
 *   text as published, the way a plugin that rewrites statuses does.
 * - With the option iato_test_rest_answered set, answers rest_authentication_errors before
 *   WordPress has looked at the password, as some sign-in plugins do.
 * - POST /wp-json/iato-test/v1/token has WordPress check a user name and password sent in
 *   the body, as plugins that give out tokens do.
 * - The option iato_test_publish_on_upload, [ text, post ID ], publishes that post when a
 *   file with the text in its name has been received, as a person might at that moment.
 */
add_filter(
	'rest_authentication_errors',
	static fn( $result ) => get_option( 'iato_test_rest_answered' ) && null === $result ? true : $result,
	1
);
add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'iato-test/v1',
			'/token',
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => static function ( $request ) {
					$user = wp_authenticate( (string) $request['username'], (string) $request['password'] );
					return is_wp_error( $user ) ? new WP_Error( $user->get_error_code(), 'no token', [ 'status' => 403 ] ) : [ 'token_for' => $user->ID ];
				},
			]
		);
	}
);
add_filter(
	'wp_handle_upload',
	static function ( $upload ) {
		$on = get_option( 'iato_test_publish_on_upload' );
		if ( is_array( $on ) && str_contains( (string) $upload['file'], $on[0] ) ) {
			wp_publish_post( (int) $on[1] );
		}
		return $upload;
	}
);
add_filter(
	'determine_current_user',
	static function ( $user_id ) {
		$secret = (string) get_option( 'iato_test_other_basic', '' );
		if ( '' !== $secret && 'other-basic' === ( $_SERVER['PHP_AUTH_USER'] ?? '' ) && hash_equals( $secret, (string) ( $_SERVER['PHP_AUTH_PW'] ?? '' ) ) ) {
			return 1;
		}
		return $user_id;
	},
	10
);
add_filter(
	'wp_insert_post_data',
	static function ( $data ) {
		$marker = (string) get_option( 'iato_test_force_publish', '' );
		if ( '' !== $marker && 'post' === $data['post_type'] && str_contains( $data['post_title'], $marker ) ) {
			$data['post_status'] = 'publish';
		}
		return $data;
	}
);
