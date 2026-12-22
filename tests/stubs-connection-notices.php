<?php
/**
 * WordPress stubs for the link check's hold and its emails (1.25.0), on top of the
 * connection policy stubs. Tests that load this run in processes of their own.
 */

declare( strict_types=1 );

require_once __DIR__ . '/stubs-connection-policy.php';
require_once __DIR__ . '/stubs-link-check.php';

final class IATO_Test_Notices_WP {
	/** @var list<array> What wp_update_post() was given. */
	public static array $updates = [];

	private static int $next_id = 500;

	public static function reset(): void {
		self::$updates = [];
		self::$next_id = 500;
	}

	/**
	 * What wp_insert_post() does with the plugin's hooks: wp_insert_post_data with the
	 * filtered data, the post as given and the post as given unfiltered, then the status
	 * change, then wp_insert_post.
	 *
	 * @param array $postarr ID for an update; post_status, post_type, post_content, post_excerpt, post_date_gmt
	 * @param array|null $given What the caller sent, before WordPress's own filters: $postarr when null.
	 * @return array{id:int,data:array}
	 */
	public static function save( array $postarr, ?array $given = null ): array {
		$id     = (int) ( $postarr['ID'] ?? 0 );
		$update = $id > 0;
		$before = $update ? ( IATO_Test_Roles::$posts[ $id ] ?? [] ) : [];
		$data   = [
			'post_status'   => (string) ( $postarr['post_status'] ?? $before['post_status'] ?? 'draft' ),
			'post_type'     => (string) ( $postarr['post_type'] ?? $before['post_type'] ?? 'post' ),
			'post_content'  => (string) ( $postarr['post_content'] ?? $before['post_content'] ?? '' ),
			'post_excerpt'  => (string) ( $postarr['post_excerpt'] ?? $before['post_excerpt'] ?? '' ),
			'post_title'    => (string) ( $postarr['post_title'] ?? $before['post_title'] ?? '' ),
			'post_date_gmt' => (string) ( $postarr['post_date_gmt'] ?? $before['post_date_gmt'] ?? '0000-00-00 00:00:00' ),
		];
		if ( in_array( $data['post_status'], [ 'publish', 'future', 'private' ], true ) && '0000-00-00 00:00:00' === $data['post_date_gmt'] ) {
			$data['post_date_gmt'] = '2026-12-21 10:00:00'; // As WordPress: a post going live gets a date.
		}
		$data = apply_filters( 'wp_insert_post_data', $data, $postarr, $given ?? $postarr );
		if ( ! $update ) {
			$id = self::$next_id++;
		}
		$old = $before['post_status'] ?? 'new';
		IATO_Test_Roles::$posts[ $id ] = array_merge( $before + [ 'post_author' => 1, 'post_password' => '', 'post_parent' => 0 ], $data, [ 'post_status' => $old ] );
		IATO_Test_Policy_WP::transition( $id, $data['post_status'] );
		apply_filters( 'wp_insert_post', $id, get_post( $id ), $update );
		return [ 'id' => $id, 'data' => $data ];
	}
}

if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( array $postarr, bool $wp_error = false ): int|WP_Error {
		IATO_Test_Notices_WP::$updates[] = $postarr;
		return IATO_Test_Notices_WP::save( $postarr )['id'];
	}
}
if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( mixed $value ): mixed {
		return $value;
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( string $text ): string {
		return trim( strip_tags( $text ) );
	}
}
if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	function wp_specialchars_decode( string $text, int $quotes = ENT_NOQUOTES ): string {
		return htmlspecialchars_decode( $text, $quotes );
	}
}
if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( int $id ): string {
		return (string) ( IATO_Test_Roles::$posts[ $id ]['post_title'] ?? '' );
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( string $path = '' ): string {
		return 'https://site.test/wp-admin/' . $path;
	}
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( array $args, string $url ): string {
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
	}
}
