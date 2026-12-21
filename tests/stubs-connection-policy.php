<?php
/**
 * WordPress stubs for the connection policy tests (1.23.0), which run in processes of
 * their own. Posts are the role model's (tests/stubs-rollback.php), with the columns the
 * policy reads filled in.
 */

declare( strict_types=1 );

require_once __DIR__ . '/stubs-rollback.php';
require_once __DIR__ . '/stubs-post-date.php';

final class IATO_Test_Policy_WP {
	/** @var array<int,array<string,string>> post meta */
	public static array $meta = [];

	public static function add_post( int $id, int $author, string $status = 'draft', array $more = [] ): void {
		IATO_Test_Roles::$posts[ $id ] = $more + [
			'post_type'     => 'post',
			'post_author'   => $author,
			'post_status'   => $status,
			'post_password' => '',
			'post_parent'   => 0,
			'post_date_gmt' => '2026-01-01 00:00:00',
		];
	}

	/** What WordPress does when a post's status changes. */
	public static function transition( int $id, string $status ): void {
		$old = IATO_Test_Roles::$posts[ $id ]['post_status'] ?? 'new';
		IATO_Test_Roles::$posts[ $id ]['post_status'] = $status;
		IATO_MCP_Connection_Policy::on_status_change( $status, $old, get_post( $id ) );
	}
}

if ( ! class_exists( 'WP_Query' ) ) {
	/** Keeps what it was asked, and what plugins made of its WHERE. */
	class WP_Query {
		public string $where;
		public function __construct( public array $args = [] ) {
			$this->where = apply_filters( 'posts_where', 'WHERE x' );
		}
	}
}
if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( int $id ): string|false {
		return IATO_Test_Roles::$posts[ $id ]['post_type'] ?? false;
	}
}
if ( ! function_exists( 'get_post_status' ) ) {
	function get_post_status( int $id ): string|false {
		return IATO_Test_Roles::$posts[ $id ]['post_status'] ?? false;
	}
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( int $id, string $key = '', bool $single = false ): mixed {
		return IATO_Test_Policy_WP::$meta[ $id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'get_post_status_object' ) ) {
	function get_post_status_object( string $status ): ?object {
		return [
			'publish'  => (object) [ 'public' => true, 'private' => false ],
			'private'  => (object) [ 'public' => false, 'private' => true ],
			'future'   => (object) [ 'public' => false, 'private' => false ],
			'draft'    => (object) [ 'public' => false, 'private' => false ],
			'pending'  => (object) [ 'public' => false, 'private' => false ],
			'trash'    => (object) [ 'public' => false, 'private' => false ],
			'inherit'  => (object) [ 'public' => false, 'private' => false ],
			'archived' => (object) [ 'public' => true, 'private' => false ], // another plugin's, and visitors see it
		][ $status ] ?? null;
	}
}
if ( ! function_exists( 'is_post_type_viewable' ) ) {
	function is_post_type_viewable( string $type ): bool {
		return in_array( $type, [ 'post', 'page', 'attachment' ], true );
	}
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( string $format, ?int $time = null ): string {
		return gmdate( $format, ( $time ?? time() ) - 5 * 3600 );
	}
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string(): string {
		return '-05:00';
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
	}
}
