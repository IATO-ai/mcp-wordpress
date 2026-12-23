<?php
/**
 * WordPress stubs for the link check tests (1.25.0), which run in processes of their own.
 * Meta comes from the bootstrap's get_post_meta(): all of a post's meta under the key ''.
 */

declare( strict_types=1 );

final class IATO_Test_Link_WP {
	/** @var array<int,object> */
	public static array $posts = [];

	/** All of a post's meta, as get_post_meta( $id ) returns it. */
	public static function set_meta( int $id, array $meta ): void {
		IATO_Test_WP::$meta[ $id ][''] = $meta;
	}
}

/** Fails a test if unserializing makes one. */
final class IATO_Test_Wakeup {
	public static bool $woken = false;
	public string $url        = '';
	public function __wakeup() {
		self::$woken = true;
	}
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( int $id ): ?object {
		return IATO_Test_Link_WP::$posts[ $id ] ?? null;
	}
}
if ( ! function_exists( '_n' ) ) {
	function _n( string $single, string $plural, int $n, string $domain = 'default' ): string {
		return 1 === $n ? $single : $plural;
	}
}
if ( ! function_exists( 'is_serialized' ) ) {
	function is_serialized( mixed $data ): bool {
		return is_string( $data ) && 1 === preg_match( '/^(?:[aOs]:\d+:|[bid]:[^;]*;|N;)/', trim( $data ) );
	}
}
if ( ! function_exists( 'parse_blocks' ) ) {
	/** Block comments and their attributes; enough for the collector. */
	function parse_blocks( string $content ): array {
		preg_match_all( '/<!--\s+wp:([a-z0-9\/-]+)\s+(\{.*?\})?\s*\/?-->/s', $content, $m, PREG_SET_ORDER );
		return array_map( static fn( array $b ): array => [ 'blockName' => $b[1], 'attrs' => isset( $b[2] ) ? (array) json_decode( $b[2], true ) : [], 'innerBlocks' => [] ], $m );
	}
}
if ( ! function_exists( 'get_post_types' ) ) {
	function get_post_types( array $args = [], string $output = 'names' ): array {
		return [ 'post' => 'post', 'page' => 'page', 'attachment' => 'attachment' ];
	}
}
if ( ! function_exists( 'site_url' ) ) {
	function site_url( string $path = '' ): string {
		return home_url( $path );
	}
}
