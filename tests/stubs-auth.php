<?php
/**
 * WordPress stubs for the token-binding tests (IATO_MCP_Auth). Loaded by
 * tests/bootstrap.php after stubs-abilities.php. Capturing fakes only.
 */

declare( strict_types=1 );

final class IATO_Test_Auth_State {
	/** @var array<int,array{login:string,caps:array<string,bool>,exists:bool}> */
	public static array $users = [];
	public static int $current_user_id = 0;
	/** @var int[] every wp_set_current_user() call */
	public static array $set_current_user_calls = [];
	/** @var array<string,mixed> capability resolution per cap for the current user */
	public static array $call_log = [];
	public static array $log_seen = [];
	public static bool $logged_in = false;
	/** How often wp_get_current_user() was called: that is when WordPress checks a password. */
	public static int $asked_for_user = 0;

	public static function reset(): void {
		self::$users                  = [];
		self::$current_user_id        = 0;
		self::$set_current_user_calls = [];
		self::$call_log               = [];
		self::$log_seen               = [];
		self::$logged_in              = false;
		self::$asked_for_user         = 0;
	}
}

if ( ! class_exists( 'WP_User' ) ) {
	class WP_User {
		public int $ID = 0;
		public string $user_login = '';
		public string $display_name = '';
		public function __construct( int $id = 0 ) {
			$this->ID = $id;
			if ( isset( IATO_Test_Auth_State::$users[ $id ] ) ) {
				$this->user_login   = IATO_Test_Auth_State::$users[ $id ]['login'];
				$this->display_name = ucfirst( $this->user_login );
			}
		}
		public function exists(): bool {
			if ( class_exists( 'IATO_Test_Roles' ) && isset( IATO_Test_Roles::$users[ $this->ID ] ) ) {
				return true; // role-model user (rollback / require_cap tests)
			}
			return $this->ID > 0 && ( IATO_Test_Auth_State::$users[ $this->ID ]['exists'] ?? false );
		}
	}
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private array $headers;
		private string $route;
		public function __construct( array $headers = [], string $route = '/iato-mcp/v1/message' ) {
			$this->headers = array_change_key_case( $headers, CASE_LOWER );
			$this->route   = $route;
		}
		public function get_header( string $name ): ?string {
			return $this->headers[ strtolower( $name ) ] ?? null;
		}
		public function get_route(): string {
			return $this->route;
		}
	}
}
if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( string $field, mixed $value ): WP_User|false {
		$id = (int) $value;
		if ( 'login' === strtolower( $field ) ) {
			// 1.24.0: the approval form looks a typed user name up.
			$id = 0;
			foreach ( IATO_Test_Auth_State::$users as $uid => $u ) {
				if ( ( $u['login'] ?? null ) === (string) $value ) {
					$id = (int) $uid;
				}
			}
			$field = 'id';
		}
		if ( 'id' !== strtolower( $field ) || ! ( IATO_Test_Auth_State::$users[ $id ]['exists'] ?? false ) ) {
			return false;
		}
		return new WP_User( $id );
	}
}
if ( ! function_exists( 'user_can' ) ) {
	function user_can( mixed $user, string $cap, mixed ...$args ): bool {
		$id = $user instanceof WP_User ? $user->ID : (int) $user;
		// Users registered in the role/meta-cap model (tests/stubs-rollback.php)
		// are resolved there, including object-level meta capabilities.
		if ( class_exists( 'IATO_Test_Roles' ) && isset( IATO_Test_Roles::$users[ $id ] ) ) {
			return IATO_Test_Roles::has( $id, $cap, $args );
		}
		return (bool) ( IATO_Test_Auth_State::$users[ $id ]['caps'][ $cap ] ?? false );
	}
}
if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( int $id, string $name = '' ): WP_User {
		IATO_Test_Auth_State::$set_current_user_calls[] = $id;
		IATO_Test_Auth_State::$current_user_id          = $id;
		IATO_Test_Abilities_State::$caps                = IATO_Test_Auth_State::$users[ $id ]['caps'] ?? [];
		return new WP_User( $id );
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return IATO_Test_Auth_State::$current_user_id;
	}
}
if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user(): WP_User {
		++IATO_Test_Auth_State::$asked_for_user;
		return new WP_User( IATO_Test_Auth_State::$current_user_id );
	}
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in(): bool {
		return IATO_Test_Auth_State::$logged_in;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
		$old = IATO_Test_Abilities_State::$options[ $name ] ?? false;
		if ( $old === $value ) {
			return false; // as core: no write, no hooks
		}
		IATO_Test_Abilities_State::$options[ $name ] = $value;
		foreach ( $GLOBALS['wp_filter'][ 'update_option_' . $name ]->callbacks ?? [] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				( $callback['function'] )( $old, $value, $name ); // as core: after the value is stored
			}
		}
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( string $name ): bool {
		unset( IATO_Test_Abilities_State::$options[ $name ] );
		return true;
	}
}
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( int $length = 12, bool $special = true, bool $extra = false ): string {
		return substr( str_repeat( 'k', $length ), 0, $length );
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( mixed $s ): string {
		return htmlspecialchars( (string) $s, ENT_QUOTES );
	}
}
if ( ! function_exists( '__return_false' ) ) {
	function __return_false(): bool {
		return false;
	}
}
if ( ! function_exists( '__return_true' ) ) {
	function __return_true(): bool {
		return true;
	}
}
if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( string $hook, callable $cb, int $priority = 10 ): bool {
		if ( class_exists( 'IATO_Test_Abilities_State' ) && isset( IATO_Test_Abilities_State::$filters[ $hook ] ) ) {
			IATO_Test_Abilities_State::$filters[ $hook ] = array_values( array_filter( IATO_Test_Abilities_State::$filters[ $hook ], static fn( $added ) => $added !== $cb ) );
		}
		foreach ( ( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ?? [] ) as $id => $entry ) {
			if ( $entry['function'] === $cb ) {
				unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ $id ] );
				return true;
			}
		}
		return true;
	}
}
/** Stand-in for the call log; records auth rejections in tests. */
if ( ! class_exists( 'IATO_MCP_Call_Log' ) ) {
	class IATO_MCP_Call_Log {
		public static function record( array $fields ): void {
			IATO_Test_Auth_State::$call_log[] = $fields;
		}
		public static function count(): int {
			return count( IATO_Test_Auth_State::$call_log );
		}
		/** Same rule as the real one, keyed without the address (tests have none). */
		public static function once_a_minute( string $event ): bool {
			if ( isset( IATO_Test_Auth_State::$log_seen[ $event ] ) ) {
				return false;
			}
			IATO_Test_Auth_State::$log_seen[ $event ] = true;
			return true;
		}
	}
}
