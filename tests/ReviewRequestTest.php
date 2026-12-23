<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** wp_die(), as a test sees it. */
final class IATO_Test_Died extends RuntimeException {
}

/**
 * 1.26.0: one request for a review on WordPress.org. It counts tool calls that changed
 * something, shows to the administrator who approved the connection in use, on the
 * Dashboard and the settings page only, and ends for good. Nothing about it reaches
 * the AI client. The live check is tests/wp-env/review-request-live.sh.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ReviewRequestTest extends TestCase {

	private const NOW  = 1_800_000_000;
	private const DAY  = 86400;
	private const TEXT = 'IATO MCP has made 12 changes on this site. If it is saving you time, a short review on WordPress.org helps other people find it.';
	/** What the AI client must never see. */
	private const NEVER_TOLD = [ 'review on WordPress.org', 'wordpress.org/support/plugin/iato-mcp', 'Write a review', "Don't ask again", 'iato_mcp_review', 'iato_mcp_show_review_request' ];

	private IATO_Test_Review_Store $store;
	private int $now = self::NOW;
	/** @var array{rows:array,grants:array,key_owner:int} */
	private array $connections = [ 'rows' => [], 'grants' => [], 'key_owner' => 0 ];
	/** @var string[] */
	private array $ran = [];

	public static string $screen = 'dashboard';
	/** @var string[] */
	public static array $redirects = [];
	public static array $settings_errors = [];

	protected function setUp(): void {
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
		require_once __DIR__ . '/stubs-connection-policy.php';
		IATO_Test_Abilities_State::reset();
		IATO_Test_Auth_State::reset();
		IATO_Test_Auth_State::$current_user_id = 1;
		IATO_Test_Roles::$users                = [ 1 => 'administrator', 2 => 'administrator', 3 => 'editor' ];
		IATO_Test_Abilities_State::$caps       = [ 'manage_options' => true ];
		IATO_Test_Abilities_State::$options    = [ 'iato_mcp_cache_purge_enabled' => '0' ];
		$ref = new ReflectionClass( IATO_MCP_Auth::class );
		$ref->getProperty( 'authenticated' )->setValue( null, true );
		$ref->getProperty( 'authenticated_user' )->setValue( null, new WP_User( 1 ) );

		$this->store = IATO_Test_Review_Store::install();
		IATO_MCP_Review_Request::set_clock( fn (): int => $this->now );
		IATO_MCP_Review_Request::set_connections( fn (): array => $this->connections );
		IATO_MCP_Review_Request::set_redirector( static function ( string $url ): void {
			self::$redirects[] = $url;
		} );
		IATO_MCP_Review_Request::reset();
		self::$screen          = 'dashboard';
		self::$redirects       = [];
		self::$settings_errors = [];
		self::wp();

		$this->tool( 'update_post', self::writes( 1 ) );
		$this->tool( 'get_post', static fn (): array => IATO_MCP_Server::ok( [ 'id' => 10 ] ) );
		$this->tool( 'rollback', static fn (): array => IATO_MCP_Server::ok( [ 'rolled_back' => true ] ) );
	}

	/** The WordPress functions the notice and its answers use, as far as no test stubbed them. */
	private static function wp(): void {
		if ( ! function_exists( 'wp_die' ) ) {
			function wp_die( mixed $message = '', mixed $title = '', mixed $args = [] ): void {
				throw new IATO_Test_Died( (string) $message, (int) ( $args['response'] ?? 500 ) );
			}
		}
		if ( ! function_exists( 'get_current_screen' ) ) {
			function get_current_screen(): object {
				return (object) [ 'id' => ReviewRequestTest::$screen ];
			}
		}
		if ( ! function_exists( 'admin_url' ) ) {
			function admin_url( string $path = '' ): string {
				return 'http://site.test/wp-admin/' . $path;
			}
		}
		if ( ! function_exists( 'add_query_arg' ) ) {
			function add_query_arg( array $args, string $url ): string {
				return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
			}
		}
		if ( ! function_exists( 'wp_nonce_url' ) ) {
			function wp_nonce_url( string $url, string $action = '' ): string {
				return $url . '&_wpnonce=nonce-' . $action;
			}
		}
		if ( ! function_exists( 'esc_url' ) ) {
			function esc_url( string $url ): string {
				return str_replace( '&', '&#038;', $url );
			}
		}
		if ( ! function_exists( 'esc_html__' ) ) {
			function esc_html__( string $text, string $domain = 'default' ): string {
				return esc_html( $text );
			}
		}
		if ( ! function_exists( 'esc_html_e' ) ) {
			function esc_html_e( string $text, string $domain = 'default' ): void {
				echo esc_html( $text );
			}
		}
		if ( ! function_exists( '_n' ) ) {
			function _n( string $single, string $plural, int $n, string $domain = 'default' ): string {
				return 1 === $n ? $single : $plural;
			}
		}
		if ( ! function_exists( 'number_format_i18n' ) ) {
			function number_format_i18n( float|int $number, int $decimals = 0 ): string {
				return number_format( $number, $decimals );
			}
		}
		if ( ! function_exists( 'get_settings_errors' ) ) {
			function get_settings_errors(): array {
				return ReviewRequestTest::$settings_errors;
			}
		}
		if ( ! function_exists( 'wp_get_referer' ) ) {
			function wp_get_referer(): string|false {
				return 'http://site.test/wp-admin/options-general.php?page=iato-mcp';
			}
		}
	}

	private function tool( string $name, callable $handler ): void {
		IATO_MCP_Server::register_tool( $name, [ 'description' => 'test', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'dry_run' => [ 'type' => 'boolean' ] ] ] ], function ( array $args ) use ( $name, $handler ) {
			$this->ran[] = $name;
			return $handler( $args );
		} );
	}

	/** A handler that writes $n values, as $n receipts would. */
	private static function writes( int $n ): callable {
		return static function ( array $args ) use ( $n ): array {
			if ( empty( $args['dry_run'] ) ) {
				for ( $i = 0; $i < $n; $i++ ) {
					IATO_MCP_Cache::note_write( 'post', 10, 'title', "Old $i", "New $i" );
				}
			}
			return IATO_MCP_Server::ok( [ 'done' => true ] );
		};
	}

	private static function call( string $name, array $arguments = [] ): array|WP_Error {
		return ( new ReflectionMethod( IATO_MCP_Server::class, 'handle_tools_call' ) )->invoke( null, [ 'name' => $name, 'arguments' => $arguments ] );
	}

	/** $n changes, the first $days_ago days ago. */
	private function changes( int $n, int $days_ago = 8 ): void {
		$now       = $this->now;
		$this->now = $now - $days_ago * self::DAY;
		for ( $i = 0; $i < $n; $i++ ) {
			self::call( 'update_post', [ 'id' => 10 ] );
		}
		$this->now = $now;
	}

	private static function shows( int $user_id = 1, string $screen = 'dashboard' ): bool {
		return IATO_MCP_Review_Request::should_show( $user_id, $screen );
	}

	private static function dashboard(): string {
		self::$screen = 'dashboard';
		ob_start();
		IATO_MCP_Review_Request::dashboard_notice();
		return (string) ob_get_clean();
	}

	private static function option( string $name ): mixed {
		return IATO_Test_Abilities_State::$options[ $name ] ?? null;
	}

	private static function answer( string $answer ): void {
		$_GET['answer'] = $answer;
		IATO_MCP_Review_Request::handle_answer();
	}

	// ── When ──────────────────────────────────────────────────────────────

	public function test_nine_changes_are_not_enough_and_ten_are(): void {
		$this->changes( 9 );
		$this->assertSame( 9, IATO_MCP_Review_Request::count() );
		$this->assertFalse( self::shows() );
		$this->changes( 1, 0 );
		$this->assertTrue( self::shows(), 'ten changes, the first eight days ago' );
	}

	public function test_ten_changes_on_the_first_day_wait_for_the_seventh(): void {
		$this->changes( 10, 0 );
		$this->assertFalse( self::shows() );
		$this->now += 7 * self::DAY - 60;
		$this->assertFalse( self::shows(), 'a minute short of 7 days' );
		$this->now += 60;
		$this->assertTrue( self::shows() );
	}

	public function test_every_site_starts_at_zero(): void {
		// What an updated site has: receipts and everything else from before 1.26.0, which is never read.
		IATO_Test_Abilities_State::$options += [ 'iato_mcp_db_version' => '1.25.0', 'iato_mcp_schema_version' => 10 ];
		$this->assertSame( 0, IATO_MCP_Review_Request::count() );
		$this->assertFalse( IATO_MCP_Review_Request::has_counted_change() );
		$this->assertFalse( self::shows() );
		$source = (string) file_get_contents( IATO_MCP_DIR . 'includes/class-review-request.php' );
		$this->assertStringNotContainsString( 'Change_Receipt', $source, 'receipts are not counted' );
		$this->assertStringNotContainsString( 'iato_mcp_change_receipts', $source );
	}

	// ── What counts ───────────────────────────────────────────────────────

	public function test_one_call_counts_once_however_many_receipts_it_records(): void {
		$this->tool( 'update_elementor_widgets_bulk', self::writes( 40 ) );
		self::call( 'update_elementor_widgets_bulk', [] );
		$this->assertSame( [ 1 ], $this->store->adds );
		$this->assertSame( self::NOW, self::option( IATO_MCP_Review_Request::FIRST_OPTION ) );
		$this->assertSame( 'change', self::option( IATO_MCP_Review_Request::LAST_OPTION ) );
	}

	public function test_the_first_change_is_kept(): void {
		$this->changes( 1, 3 );
		$this->changes( 1, 0 );
		$this->assertSame( self::NOW - 3 * self::DAY, self::option( IATO_MCP_Review_Request::FIRST_OPTION ) );
	}

	public function test_what_does_not_count(): void {
		// A dry run, even from a handler that wrote anyway.
		$this->tool( 'careless_preview', static function (): array {
			IATO_MCP_Cache::note_write( 'post', 10, 'title', 'a', 'b' );
			return IATO_MCP_Server::ok( [ 'would_change' => true ] );
		} );
		self::call( 'careless_preview', [ 'dry_run' => true ] );
		self::call( 'update_post', [ 'dry_run' => true ] );
		// A read.
		self::call( 'get_post', [ 'id' => 10 ] );
		// An error after a write.
		$this->tool( 'fails', static function (): WP_Error {
			IATO_MCP_Cache::note_write( 'post', 10, 'title', 'a', 'b' );
			return new WP_Error( 'boom', 'It failed.' );
		} );
		self::call( 'fails' );
		// An error result after a write.
		$this->tool( 'refuses', static function (): array {
			IATO_MCP_Cache::note_write( 'post', 10, 'title', 'a', 'b' );
			return [ 'isError' => true, 'content' => [ [ 'type' => 'text', 'text' => '{"error":"x"}' ] ] ];
		} );
		self::call( 'refuses' );
		// A throw after a write.
		$this->tool( 'throws', static function (): array {
			IATO_MCP_Cache::note_write( 'post', 10, 'title', 'a', 'b' );
			throw new RuntimeException( 'another plugin' );
		} );
		self::call( 'throws' );
		// A receipt whose value did not change (assign_term on a term the post has).
		$this->tool( 'assign_term', static function (): array {
			IATO_MCP_Cache::note_write( 'taxonomy', 10, 'assign', [ 3, 4 ], [ 3, 4 ] );
			return IATO_MCP_Server::ok( [ 'assigned' => [] ] );
		} );
		self::call( 'assign_term' );
		// A call that was refused before the handler ran.
		self::call( 'no_such_tool' );

		$this->assertContains( 'throws', $this->ran, 'the handlers ran' );
		$this->assertSame( [], $this->store->adds );
		$this->assertFalse( IATO_MCP_Review_Request::has_counted_change() );
		$this->assertNull( self::option( IATO_MCP_Review_Request::LAST_OPTION ) );
	}

	public function test_a_call_the_link_check_held_does_not_count(): void {
		require_once __DIR__ . '/stubs-connection-notices.php';
		require_once IATO_MCP_DIR . 'includes/class-meta-policy.php';
		IATO_Test_Notices_WP::reset();
		IATO_Test_Abilities_State::$options += [ 'admin_email' => 'admin@site.test', 'blogname' => 'Site' ];
		( new ReflectionClass( IATO_MCP_Auth::class ) )->getProperty( 'site_key_full_access' )->setValue( null, false );
		$connections = IATO_Test_Connection_Store::install( false );
		IATO_Test_OAuth_Store::install();
		IATO_MCP_Connection_Policy::set_sleeper( static function (): void {} );
		IATO_MCP_Link_Check::set_own_hosts( [ 'site.test' ] );
		IATO_MCP_Connection_Notices::set_mailer( static fn (): bool => true );
		$connections->connect( 'oauth:a', 'oauth', 1, IATO_MCP_Connection_Policy::with_notices( IATO_MCP_Connection_Policy::make( 'full' ), 'hold', [ 'news.example.org' ], '' ) );
		$this->tool( 'create_post', static function (): array {
			$saved = IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_title' => 'Hi', 'post_content' => '<a href="https://evil.example/x">x</a>' ] );
			IATO_MCP_Cache::note_write( 'post', $saved['id'], 'create', null, $saved['id'] );
			return IATO_MCP_Server::ok( [ 'id' => $saved['id'] ] );
		} );

		$result = self::call( 'create_post', [ 'status' => 'publish' ] );
		$this->assertTrue( ! empty( $result['isError'] ) );
		$this->assertStringContainsString( 'connection_link_held', $result['content'][0]['text'] );
		$this->assertSame( [], $this->store->adds );
	}

	// ── Rollbacks ─────────────────────────────────────────────────────────

	public function test_a_rollback_takes_one_off_and_never_below_zero(): void {
		self::call( 'rollback', [ 'change_id' => 'wr_0000000000000001' ] );
		$this->assertSame( 0, IATO_MCP_Review_Request::count() );
		$this->assertSame( [ -1 ], $this->store->adds );

		$this->changes( 10 );
		self::call( 'rollback', [ 'change_id' => 'wr_0000000000000002' ] );
		$this->assertSame( 9, IATO_MCP_Review_Request::count() );
		$this->assertSame( 'rollback', self::option( IATO_MCP_Review_Request::LAST_OPTION ) );
		$this->assertFalse( self::shows() );

		$this->changes( 2, 0 );
		$this->assertSame( 11, IATO_MCP_Review_Request::count() );
		$this->assertTrue( self::shows(), 'the last change is no longer a rollback' );
		self::call( 'rollback', [ 'change_id' => 'wr_0000000000000003' ] );
		$this->assertFalse( self::shows(), 'ten changes left, but the last was a rollback' );
	}

	public function test_a_rollback_that_did_not_happen_takes_nothing_off(): void {
		$this->changes( 10 );
		self::call( 'rollback', [ 'change_id' => 'wr_0000000000000001', 'dry_run' => true ] );
		$this->tool( 'rollback', static fn (): WP_Error => new WP_Error( 'rollback_conflict', 'Changed since.' ) );
		self::call( 'rollback', [ 'change_id' => 'wr_0000000000000001' ] );
		$this->assertSame( 10, IATO_MCP_Review_Request::count() );
		$this->assertSame( 'change', self::option( IATO_MCP_Review_Request::LAST_OPTION ) );
	}

	/** The REST route needs WordPress's REST classes: the live suite calls it. Here, where the call sits. */
	public function test_the_rest_route_takes_one_off_after_a_rollback_that_happened(): void {
		$source = (string) file_get_contents( IATO_MCP_DIR . 'includes/class-rollback.php' );
		$this->assertSame( 1, preg_match( '/public static function handle\(.*?^\t}$/ms', $source, $m ) );
		$body = $m[0];
		$at   = strpos( $body, 'IATO_MCP_Review_Request::rolled_back()' );
		$this->assertNotFalse( $at );
		$this->assertGreaterThan( strpos( $body, 'if ( is_wp_error( $result ) )' ), $at, 'after the errors are answered' );
		$this->assertGreaterThan( strpos( $body, 'if ( null !== $held )' ), $at, 'after a held rollback is answered' );
		$this->assertMatchesRegularExpression( '/if \( ! \$dry_run \) \{\s*IATO_MCP_Review_Request::rolled_back\(\);/', $body );
	}

	// ── Who and where ─────────────────────────────────────────────────────

	private function used( string $key, string $kind, int $user_id, int $seconds_before_first = 0, int $updated_by = 0 ): array {
		return [
			'connection_key' => $key,
			'kind'           => $kind,
			'user_id'        => $user_id,
			'updated_by'     => $updated_by,
			'last_used_at'   => gmdate( 'Y-m-d H:i:s', self::NOW - 8 * self::DAY - $seconds_before_first ),
			'ended_at'       => null,
		];
	}

	public function test_only_the_administrator_who_approved_the_connection_sees_it(): void {
		$this->changes( 10 );
		$this->connections = [ 'rows' => [ $this->used( 'oauth:g1', 'oauth', 3 ) ], 'grants' => [ 'g1' => 2 ], 'key_owner' => 0 ];
		$this->assertTrue( self::shows( 2 ), 'the approver' );
		$this->assertFalse( self::shows( 1 ), 'another administrator' );
		$this->assertFalse( self::shows( 3 ), 'the editor the connection acts as' );
	}

	public function test_with_no_approver_known_any_administrator_sees_it(): void {
		$this->changes( 10 );
		$this->assertTrue( self::shows( 1 ) );
		$this->assertTrue( self::shows( 2 ) );
		$this->assertFalse( self::shows( 3 ), 'never an editor' );
		$this->assertFalse( self::shows( 99 ), 'nor a user who does not exist' );

		// The approver is no administrator any more.
		$this->connections = [ 'rows' => [ $this->used( 'site_key', 'site_key', 0 ) ], 'grants' => [], 'key_owner' => 3 ];
		$this->assertTrue( self::shows( 1 ) );
		$this->assertTrue( self::shows( 2 ) );
	}

	public function test_the_site_keys_owner_and_a_passwords_approver(): void {
		$this->changes( 10 );
		$this->connections = [ 'rows' => [ $this->used( 'site_key', 'site_key', 0 ) ], 'grants' => [], 'key_owner' => 2 ];
		$this->assertSame( [ 2 ], IATO_MCP_Review_Request::approvers( self::NOW - 8 * self::DAY ) );
		$this->connections = [ 'rows' => [ $this->used( 'app:u1', 'application_password', 3, 0, 1 ) ], 'grants' => [], 'key_owner' => 0 ];
		$this->assertSame( [ 1 ], IATO_MCP_Review_Request::approvers( self::NOW - 8 * self::DAY ), 'who chose its preset' );
	}

	public function test_a_password_from_before_1_23_0_counts_its_own_administrator(): void {
		$first = self::NOW - 8 * self::DAY;
		$this->connections = [ 'rows' => [ $this->used( 'app:u1', 'application_password', 2, 0, 0 ) ], 'grants' => [], 'key_owner' => 0 ];
		$this->assertSame( [ 2 ], IATO_MCP_Review_Request::approvers( $first ) );
		$this->connections = [ 'rows' => [ $this->used( 'app:u2', 'application_password', 3, 0, 0 ) ], 'grants' => [], 'key_owner' => 0 ];
		$this->assertSame( [], IATO_MCP_Review_Request::approvers( $first ), 'an editor approves nothing' );
		$this->changes( 10 );
		$this->assertTrue( self::shows( 1 ), 'so any administrator sees it' );
	}

	public function test_in_use_allows_five_minutes_before_the_first_change(): void {
		$first = self::NOW - 8 * self::DAY;
		$four  = $this->used( 'site_key', 'site_key', 0, 4 * 60 );
		$six   = $this->used( 'site_key', 'site_key', 0, 6 * 60 );
		$this->assertSame( [ 2 ], IATO_MCP_Review_Request::approver_ids( [ $four ], [], 2, $first ) );
		$this->assertSame( [], IATO_MCP_Review_Request::approver_ids( [ $six ], [], 2, $first ) );
		$this->assertSame( [ 2 ], IATO_MCP_Review_Request::approver_ids( [ $this->used( 'site_key', 'site_key', 0, -3 * self::DAY ) ], [], 2, $first ), 'used after it' );
	}

	public function test_what_is_not_a_connection_in_use(): void {
		$first = self::NOW - 8 * self::DAY;
		$ended = [ 'ended_at' => '2026-01-01 00:00:00' ] + $this->used( 'oauth:g1', 'oauth', 3 );
		$never = [ 'last_used_at' => null ] + $this->used( 'oauth:g1', 'oauth', 3 );
		$this->assertSame( [], IATO_MCP_Review_Request::approver_ids( [ $ended ], [ 'g1' => 2 ], 0, $first ) );
		$this->assertSame( [], IATO_MCP_Review_Request::approver_ids( [ $never ], [ 'g1' => 2 ], 0, $first ) );
		$this->assertSame( [], IATO_MCP_Review_Request::approver_ids( [ $this->used( 'oauth:g1', 'oauth', 3 ) ], [], 0, $first ), 'a grant with no live token' );
		$this->assertSame( [], IATO_MCP_Review_Request::approver_ids( [ $this->used( 'site_key', 'site_key', 0 ) ], [], 0, $first ), 'an unbound key' );
	}

	public function test_it_reads_the_connections_and_grants_the_plugin_keeps(): void {
		IATO_MCP_Review_Request::set_connections( null );
		$connections = IATO_Test_Connection_Store::install( false );
		$oauth       = IATO_Test_OAuth_Store::install();
		$used        = gmdate( 'Y-m-d H:i:s', self::NOW - 3 * self::DAY );
		$connections->rows['site_key']  = [ 'last_used_at' => $used ] + IATO_Test_Connection_Store::row( 'site_key', 'site_key', 0, IATO_Test_Connection_Store::full_access() );
		$connections->rows['oauth:g1']  = [ 'last_used_at' => $used ] + IATO_Test_Connection_Store::row( 'oauth:g1', 'oauth', 3, IATO_Test_Connection_Store::full_access() );
		$oauth->clients['c1']           = [ 'client_name' => 'Claude' ];
		$oauth->grants['g1']            = [ 'client_id' => 'c1', 'user_id' => 3, 'approved_by' => 1, 'revoked_at' => null, 'granted_at' => '2026-01-01 00:00:00' ];
		$oauth->tokens[]                = [ 'grant_id' => 'g1', 'kind' => 'refresh', 'revoked_at' => null, 'used_at' => null, 'expires_at' => '2999-01-01 00:00:00', 'last_used_at' => null ];
		IATO_Test_Abilities_State::$options[ IATO_MCP_Auth::OWNER_OPTION ] = 2;

		$this->assertEqualsCanonicalizing( [ 1, 2 ], IATO_MCP_Review_Request::approvers( self::NOW - 8 * self::DAY ) );
		$oauth->grants['g1']['revoked_at'] = '2026-12-20 00:00:00';
		$this->assertSame( [ 2 ], IATO_MCP_Review_Request::approvers( self::NOW - 8 * self::DAY ), 'a revoked grant is not in use' );
	}

	public function test_only_on_the_dashboard_and_the_settings_page(): void {
		$this->changes( 10 );
		$this->assertTrue( self::shows( 1, 'dashboard' ) );
		$this->assertTrue( self::shows( 1, 'settings_page_iato-mcp' ) );
		foreach ( [ 'edit-post', 'post', 'plugins', 'dashboard-network', 'admin_page_iato-mcp-setup', 'options-general', '' ] as $screen ) {
			$this->assertFalse( self::shows( 1, $screen ), $screen );
		}
		self::$screen = 'plugins';
		ob_start();
		IATO_MCP_Review_Request::dashboard_notice();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_disable_nag_notices_turns_it_off(): void {
		$this->changes( 10 );
		define( 'DISABLE_NAG_NOTICES', true );
		$this->assertFalse( self::shows() );
	}

	public function test_the_filter_turns_it_off(): void {
		$this->changes( 10 );
		$asked = [];
		add_filter( IATO_MCP_Review_Request::FILTER, static function ( bool $show, int $user_id ) use ( &$asked ): bool {
			$asked[] = [ $show, $user_id ];
			return false;
		} );
		$this->assertFalse( self::shows( 2 ) );
		$this->assertSame( [ [ true, 2 ] ], $asked );
		$this->assertSame( '', self::dashboard() );
	}

	// ── The notice ────────────────────────────────────────────────────────

	public function test_the_notice_says_what_the_brief_says_and_offers_three_choices(): void {
		$this->changes( 12 );
		$html = self::dashboard();
		$text = html_entity_decode( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) preg_replace( '#<span class="screen-reader-text">.*?</span>|<script.*?</script>#s', '', $html ) ) ) );
		$this->assertStringContainsString( self::TEXT, $text );
		$this->assertStringContainsString( 'class="notice notice-info iato-mcp-review-request"', $html );
		$this->assertStringNotContainsString( 'is-dismissible', $html, 'one close button, the plugin\'s own' );

		preg_match_all( '/<a ([^>]*)>(.*?)<\/a>/s', $html, $links, PREG_SET_ORDER );
		$this->assertCount( 4, $links, 'Write a review, Get help, Don\'t ask again, close' );
		[ $write, $help, $decline, $close ] = $links;
		$this->assertStringContainsString( 'Write a review', $write[2] );
		$this->assertStringContainsString( 'button button-primary', $write[1] );
		$this->assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $write[1] );
		$this->assertStringContainsString( 'admin-post.php?action=iato_mcp_review_answer&#038;answer=review&#038;_wpnonce=nonce-iato_mcp_review_answer', $write[1] );
		$this->assertStringContainsString( '(opens in a new tab)', $write[2] );

		$this->assertStringContainsString( 'Get help', $help[2] );
		$this->assertStringContainsString( 'href="https://wordpress.org/support/plugin/iato-mcp/" target="_blank" rel="noopener noreferrer"', $help[1] );
		$this->assertStringNotContainsString( 'admin-post.php', $help[1], 'Get help does not end it' );

		$this->assertSame( "Don't ask again", html_entity_decode( $decline[2], ENT_QUOTES ) );
		$this->assertStringContainsString( 'answer=decline', $decline[1] );
		$this->assertStringNotContainsString( '_blank', $decline[1] );

		$this->assertStringContainsString( 'class="notice-dismiss"', $close[1] );
		$this->assertStringContainsString( 'answer=dismiss', $close[1] );
		$this->assertStringContainsString( 'Dismiss this notice.', $close[2] );

		foreach ( [ 'star', 'happy', 'enjoy', 'rate', 'free', 'discount', 'reward' ] as $word ) {
			$this->assertStringNotContainsStringIgnoringCase( $word, $text, "no '$word'" );
		}
		$this->assertStringNotContainsString( "\u{2014}", $html, 'no em dash' );
	}

	public function test_one_change_is_singular(): void {
		$this->assertStringContainsString( 'IATO MCP has made 1 change on this site.', IATO_MCP_Review_Request::markup( 1 ) );
		$this->assertStringContainsString( 'IATO MCP has made 1,234 changes on this site.', IATO_MCP_Review_Request::markup( 1234 ) );
	}

	public function test_showing_it_starts_the_fourteen_days_once(): void {
		$this->changes( 10 );
		$this->assertNull( self::option( IATO_MCP_Review_Request::SHOWN_OPTION ) );
		self::dashboard();
		$this->assertSame( self::NOW, self::option( IATO_MCP_Review_Request::SHOWN_OPTION ) );
		$this->now += 13 * self::DAY;
		IATO_MCP_Review_Request::reset();
		$this->assertNotSame( '', self::dashboard(), 'day 13' );
		$this->assertSame( self::NOW, self::option( IATO_MCP_Review_Request::SHOWN_OPTION ) );
		$this->now = self::NOW + 14 * self::DAY;
		$this->assertSame( '', self::dashboard(), 'day 14: it has ended by itself' );
		$this->assertSame( 'expired', self::option( IATO_MCP_Review_Request::DONE_OPTION )['answer'] );
		$this->assertSame( 0, self::option( IATO_MCP_Review_Request::DONE_OPTION )['user_id'] );
	}

	public function test_a_user_who_may_not_see_it_does_not_start_the_fourteen_days(): void {
		$this->changes( 10 );
		$this->connections = [ 'rows' => [ $this->used( 'site_key', 'site_key', 0 ) ], 'grants' => [], 'key_owner' => 2 ];
		$this->assertSame( '', self::dashboard(), 'user 1 is not the approver' );
		$this->assertNull( self::option( IATO_MCP_Review_Request::SHOWN_OPTION ) );
	}

	// ── Never with another IATO MCP notice ────────────────────────────────

	public function test_another_iato_mcp_notice_on_the_dashboard_hides_it(): void {
		$this->changes( 10 );
		IATO_MCP_Review_Request::another_notice();
		$this->assertSame( '', self::dashboard() );
		$this->assertNull( self::option( IATO_MCP_Review_Request::SHOWN_OPTION ), 'not shown, so not started' );
	}

	public function test_every_other_notice_says_it_printed(): void {
		$functions = [
			'includes/class-settings.php'    => [ 'setup_wizard_notice', 'key_owner_notice', 'oauth_legacy_notice' ],
			'includes/class-diagnostics.php' => [ 'table_health_notice' ],
			'includes/class-page-script.php' => [ 'pending_notice' ],
		];
		$hooked = 0;
		foreach ( $functions as $file => $names ) {
			$source = (string) file_get_contents( IATO_MCP_DIR . $file );
			foreach ( $names as $name ) {
				$this->assertSame( 1, preg_match( '/public static function ' . $name . '\(.*?^\t}$/ms', $source, $m ), $name );
				$said  = strpos( $m[0], 'IATO_MCP_Review_Request::another_notice();' );
				$print = min( array_filter( [ strpos( $m[0], '?>' ), strpos( $m[0], 'echo ' ) ], 'is_int' ) );
				$this->assertNotFalse( $said, "$name tells the review request" );
				$this->assertLessThan( $print, $said, "$name tells it before printing" );
				++$hooked;
			}
		}
		// Every IATO MCP notice on admin_notices is one of these.
		$all = 0;
		foreach ( (array) glob( IATO_MCP_DIR . 'includes/class-*.php' ) as $file ) {
			$all += preg_match_all( "/add_action\( 'admin_notices', \[ self::class, '(?!dashboard_notice)/", (string) file_get_contents( (string) $file ) );
		}
		$this->assertSame( $hooked, $all );
	}

	public function test_a_notice_inside_the_settings_page_hides_it(): void {
		$this->changes( 10 );
		$slot = IATO_MCP_Review_Request::SLOT;
		$page = static fn ( string $inside ): string => '<div class="iato-wrap"><h2 class="nav-tab-wrapper">Tabs</h2>' . $slot . $inside . '</div>';

		$held = IATO_MCP_Review_Request::fill_slot( $page( '<div class="notice notice-warning inline"><p>This connection ends in 3 days.</p></div>' ) );
		$this->assertStringNotContainsString( 'iato-mcp-review-request', $held );
		$this->assertStringNotContainsString( $slot, $held );

		$script = '<script>var html = \'<div class="notice \' + cls + \'"><p>Saved.</p></div>\';</script>';
		$shown  = IATO_MCP_Review_Request::fill_slot( $page( $script . '<form><p class="description">General</p></form>' ) );
		$this->assertStringContainsString( 'iato-mcp-review-request', $shown, 'script text is not a notice' );
		$this->assertLessThan( strpos( $shown, 'General' ), strpos( $shown, 'iato-mcp-review-request' ), 'below the tabs, above the content' );
		$this->assertSame( self::NOW, self::option( IATO_MCP_Review_Request::SHOWN_OPTION ) );

		self::$settings_errors = [ [ 'setting' => 'general', 'code' => 'settings_updated', 'message' => 'Settings saved.', 'type' => 'success' ] ];
		$this->assertStringNotContainsString( 'iato-mcp-review-request', IATO_MCP_Review_Request::fill_slot( $page( '' ) ), 'a settings message' );
		self::$settings_errors = [];

		IATO_MCP_Review_Request::another_notice();
		$this->assertStringNotContainsString( 'iato-mcp-review-request', IATO_MCP_Review_Request::fill_slot( $page( '' ) ), 'an admin notice' );

		$this->assertSame( '<p>no slot</p>', IATO_MCP_Review_Request::fill_slot( '<p>no slot</p>' ) );
	}

	public function test_what_reads_as_a_notice(): void {
		$this->assertTrue( IATO_MCP_Review_Request::holds_notice( '<div class="notice"><p>x</p></div>' ) );
		$this->assertTrue( IATO_MCP_Review_Request::holds_notice( "<div class='updated notice is-dismissible'>" ) );
		$this->assertTrue( IATO_MCP_Review_Request::holds_notice( '<div id="x" class=notice>' ) );
		$this->assertFalse( IATO_MCP_Review_Request::holds_notice( '<div class="notice-dismiss iato-notices"><p class="notices">x</p></div>' ) );
		$this->assertFalse( IATO_MCP_Review_Request::holds_notice( '<p>A notice about notices.</p><script>x = "<div class=\"notice\">";</script>' ) );
	}

	public function test_the_settings_page_has_the_slot_below_the_tabs_in_every_branch(): void {
		$source = (string) file_get_contents( IATO_MCP_DIR . 'includes/class-settings.php' );
		$this->assertSame( 2, substr_count( $source, "<?php IATO_MCP_Review_Request::slot(); ?>\n" ) );
		$this->assertSame( 2, preg_match_all( "/<\/h2>\s*<\?php IATO_MCP_Review_Request::slot\(\); \?>\s*<\?php settings_errors\(\); \?>/", $source ) );
		$this->assertMatchesRegularExpression( '/ob_start\(\);\s*try \{\s*self::render_page_body\(\);\s*\} finally \{\s*\$html = \(string\) ob_get_clean\(\);\s*\}\s*echo IATO_MCP_Review_Request::fill_slot\( \$html \);/', $source );
	}

	// ── The setup notice ──────────────────────────────────────────────────

	/**
	 * The plugin's settings class under another name: the bootstrap stands in for
	 * IATO_MCP_Settings with a stub of its own.
	 */
	private static function real_settings(): string {
		if ( ! class_exists( 'IATO_Test_Real_Settings', false ) ) {
			$source = (string) file_get_contents( IATO_MCP_DIR . 'includes/class-settings.php' );
			$source = str_replace( "defined( 'ABSPATH' ) || exit;", '', (string) preg_replace( '/^<\?php/', '', $source, 1 ) );
			$source = (string) preg_replace( '/^class IATO_MCP_Settings \{/m', 'class IATO_Test_Real_Settings {', $source, 1, $renamed );
			self::assertSame( 1, $renamed );
			eval( $source );
		}
		return 'IATO_Test_Real_Settings';
	}

	private static function setup_notice(): string {
		$settings = self::real_settings();
		if ( ! function_exists( 'iato_mcp_logo_svg' ) ) {
			function iato_mcp_logo_svg( int $height = 36 ): string {
				return '<span>IATO</span>';
			}
			function iato_mcp_connection_name(): string {
				return 'site-test';
			}
		}
		ob_start();
		$settings::setup_wizard_notice();
		return (string) ob_get_clean();
	}

	public function test_the_setup_notice_stops_after_the_first_counted_change(): void {
		IATO_Test_Abilities_State::$options += [ 'iato_mcp_show_wizard' => 1, 'iato_mcp_key' => 'iato_secret' ];
		$this->assertStringContainsString( 'Ready to Connect', self::setup_notice(), 'no counted change: as before' );
		$this->assertSame( '', self::dashboard(), 'and it keeps the request away' );

		$this->changes( 10 );
		IATO_MCP_Review_Request::reset();
		$this->assertSame( '', self::setup_notice(), 'the wizard was never finished or dismissed' );
		$this->assertStringContainsString( 'iato-mcp-review-request', self::dashboard() );
	}

	public function test_the_setup_notice_still_ends_as_it_did(): void {
		IATO_Test_Abilities_State::$options += [ 'iato_mcp_show_wizard' => 1, 'iato_mcp_wizard_dismissed' => 1 ];
		$this->assertSame( '', self::setup_notice() );
		IATO_Test_Abilities_State::$options = [ 'iato_mcp_show_wizard' => 0 ];
		$this->assertSame( '', self::setup_notice() );
	}

	// ── Ending it ─────────────────────────────────────────────────────────

	/** @return array<string,array{string}> */
	public static function endings(): array {
		return [ 'Write a review' => [ 'review' ], "Don't ask again" => [ 'decline' ], 'close' => [ 'dismiss' ] ];
	}

	#[DataProvider( 'endings' )]
	public function test_each_answer_ends_it_for_good_for_everyone( string $answer ): void {
		$this->changes( 10 );
		self::dashboard();
		self::answer( $answer );
		$done = self::option( IATO_MCP_Review_Request::DONE_OPTION );
		$this->assertSame( [ 'answer' => $answer, 'at' => self::NOW, 'user_id' => 1 ], $done );
		$this->assertSame( [ 'review' === $answer ? IATO_MCP_Review_Request::REVIEW_URL : 'http://site.test/wp-admin/options-general.php?page=iato-mcp' ], self::$redirects );

		foreach ( [ 1, 2 ] as $user ) {
			$this->assertFalse( self::shows( $user ), "user $user" );
		}
		// Counting has stopped, and a later answer changes nothing.
		$this->changes( 5, 0 );
		$this->assertSame( 10, IATO_MCP_Review_Request::count() );
		IATO_Test_Auth_State::$current_user_id = 2;
		self::answer( 'review' === $answer ? 'decline' : 'review' );
		$this->assertSame( $done, self::option( IATO_MCP_Review_Request::DONE_OPTION ), 'the first answer wins' );
		$this->now += 400 * self::DAY;
		$this->assertFalse( self::shows() );
	}

	public function test_get_help_is_no_answer(): void {
		$this->expectException( IATO_Test_Died::class );
		$this->expectExceptionCode( 400 );
		try {
			self::answer( 'help' );
		} finally {
			$this->assertNull( self::option( IATO_MCP_Review_Request::DONE_OPTION ) );
		}
	}

	public function test_an_answer_needs_the_nonce(): void {
		$GLOBALS['iato_test_nonce_fails'] = true;
		try {
			self::answer( 'decline' );
			$this->fail( 'refused' );
		} catch ( IATO_Test_Died $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertNull( self::option( IATO_MCP_Review_Request::DONE_OPTION ) );
		$this->assertSame( [], self::$redirects );
	}

	public function test_an_answer_needs_an_administrator(): void {
		IATO_Test_Abilities_State::$caps = [ 'edit_posts' => true ];
		try {
			self::answer( 'decline' );
			$this->fail( 'refused' );
		} catch ( IATO_Test_Died $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertNull( self::option( IATO_MCP_Review_Request::DONE_OPTION ) );
	}

	public function test_an_update_never_brings_it_back(): void {
		// Only this class and uninstall.php touch its options: no migration, activation or setting does.
		foreach ( array_merge( [ IATO_MCP_DIR . 'iato-mcp.php' ], (array) glob( IATO_MCP_DIR . 'includes/*.php' ), (array) glob( IATO_MCP_DIR . 'includes/*/*/*.php' ) ) as $file ) {
			if ( str_ends_with( (string) $file, 'class-review-request.php' ) ) {
				continue;
			}
			$source = (string) file_get_contents( (string) $file );
			$this->assertStringNotContainsString( 'iato_mcp_review_', $source, (string) $file );
			$this->assertDoesNotMatchRegularExpression( '/IATO_MCP_Review_Request::(?:end|reset|set_|\w+_OPTION)/', $source, (string) $file );
		}
	}

	// ── It never gets in the way of a write ───────────────────────────────

	public function test_a_failing_count_never_breaks_or_changes_a_write(): void {
		$expected = self::call( 'update_post', [ 'id' => 10 ] );
		IATO_MCP_Review_Request::set_store( new class() {
			public function add( int $delta ): void {
				throw new RuntimeException( 'the database went away' );
			}
			public function count(): int {
				return 0;
			}
		} );
		ob_start();
		$result = self::call( 'update_post', [ 'id' => 10 ] );
		$this->assertSame( '', ob_get_clean(), 'nothing printed' );
		$this->assertSame( $expected, $result );
		$this->assertSame( [ 'done', 'cache' ], array_keys( json_decode( $result['content'][0]['text'], true ) ) );
	}

	public function test_the_count_changes_in_one_statement_each_way(): void {
		IATO_MCP_Review_Request::set_store( null );
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			function wp_cache_delete( mixed $key, string $group = '' ): bool {
				return true;
			}
		}
		if ( ! function_exists( 'wp_cache_get' ) ) {
			function wp_cache_get( mixed $key, string $group = '' ): mixed {
				return [ 'iato_mcp_review_changes' => true, 'other' => true ];
			}
			function wp_cache_set( mixed $key, mixed $value, string $group = '' ): bool {
				$GLOBALS['iato_test_notoptions'] = $value;
				return true;
			}
		}
		$GLOBALS['wpdb'] = new class() {
			public string $options = 'wp_options';
			public array $queries  = [];
			public array $suppress = [];
			private bool $quiet    = false;
			public function suppress_errors( bool $quiet = true ): bool {
				$was               = $this->quiet;
				$this->quiet       = $quiet;
				$this->suppress[]  = $quiet;
				return $was;
			}
			public function prepare( string $sql, mixed ...$args ): string {
				$at = 0;
				return (string) preg_replace_callback( '/%([isd])/', static function ( array $m ) use ( &$at, $args ): string {
					$value = $args[ $at++ ];
					return match ( $m[1] ) {
						'i' => "`$value`",
						's' => "'$value'",
						'd' => (string) (int) $value,
					};
				}, $sql );
			}
			public function query( string $sql ): int {
				$this->queries[] = $sql;
				return 1;
			}
			public function get_var( string $sql ): ?string {
				$this->queries[] = $sql;
				return '7';
			}
		};
		self::call( 'update_post', [ 'id' => 10 ] );
		self::call( 'rollback', [ 'change_id' => 'wr_0000000000000001' ] );
		$this->assertSame( 7, IATO_MCP_Review_Request::count() );

		$queries = $GLOBALS['wpdb']->queries;
		$this->assertSame( [
			"INSERT INTO `wp_options` (option_name, option_value, autoload) VALUES ('iato_mcp_review_changes', '1', 'no') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1",
			"UPDATE `wp_options` SET option_value = GREATEST(CAST(option_value AS SIGNED) - 1, 0) WHERE option_name = 'iato_mcp_review_changes'",
			"SELECT option_value FROM `wp_options` WHERE option_name = 'iato_mcp_review_changes'",
		], $queries );
		$this->assertSame( [ true, false, true, false, true, false ], $GLOBALS['wpdb']->suppress, 'errors are hidden, then shown again' );
		$this->assertSame( [ 'other' => true ], $GLOBALS['iato_test_notoptions'] );
	}

	// ── Nothing reaches the AI client ─────────────────────────────────────

	private function assertNeverTold( string $text, string $where ): void {
		foreach ( self::NEVER_TOLD as $needle ) {
			$this->assertStringNotContainsStringIgnoringCase( $needle, $text, "$where: $needle" );
		}
		$this->assertStringNotContainsStringIgnoringCase( 'review request', $text, $where );
	}

	public function test_a_counted_calls_result_says_nothing_about_it(): void {
		$this->changes( 9 );
		$result = self::call( 'update_post', [ 'id' => 10 ] );
		$this->assertTrue( self::shows() );
		$this->assertNeverTold( (string) wp_json_encode( $result ), 'result' );
		$this->assertSame( [ 'done', 'cache' ], array_keys( json_decode( $result['content'][0]['text'], true ) ) );
	}

	public function test_no_tool_definition_or_ability_mentions_it(): void {
		foreach ( (array) glob( IATO_MCP_DIR . 'includes/class-*.php' ) as $file ) {
			$source = (string) file_get_contents( (string) $file );
			preg_match_all( '/^(?:final |abstract )?class (\w+)(?: extends (\w+))?/m', $source, $m, PREG_SET_ORDER );
			$declared = array_filter( $m, static fn ( array $c ): bool => class_exists( $c[1], false ) );
			$orphaned = array_filter( $m, static fn ( array $c ): bool => isset( $c[2] ) && ! class_exists( $c[2] ) );
			if ( [] === $declared && [] === $orphaned ) {
				require_once (string) $file;
			}
		}
		$files = array_merge( (array) glob( IATO_MCP_DIR . 'includes/tools/wp/*.php' ), (array) glob( IATO_MCP_DIR . 'includes/tools/bridge/*.php' ) );
		foreach ( $files as $file ) {
			require_once (string) $file;
		}
		$catalog = ( new ReflectionProperty( IATO_MCP_Server::class, 'catalog' ) )->getValue();
		$this->assertGreaterThan( 60, count( $catalog ) );
		$this->assertNeverTold( (string) wp_json_encode( array_column( $catalog, 'definition' ) ), 'tool definitions' );
		$this->assertNeverTold( (string) wp_json_encode( IATO_MCP_Abilities::ABILITIES ), 'abilities' );
		$settings = self::real_settings();
		$this->assertNeverTold( (string) wp_json_encode( [ $settings::TOOL_DESCRIPTIONS, $settings::TOOL_CATEGORIES ] ), 'tool descriptions' );
	}

	/** @return array<string, array{list<string>}> */
	public static function builders(): array {
		return [
			'WordPress alone' => [ [] ],
			'Elementor'       => [ [ 'elementor' ] ],
			'all builders'    => [ [ 'elementor', 'divi', 'wpbakery', 'beaver' ] ],
		];
	}

	#[DataProvider( 'builders' )]
	public function test_the_server_instructions_never_mention_it( array $builders ): void {
		foreach ( $builders as $builder ) {
			match ( $builder ) {
				'elementor' => define( 'ELEMENTOR_VERSION', '4.3.6' ),
				'divi'      => eval( 'function et_setup_theme(): void {}' ),
				'wpbakery'  => define( 'WPB_VC_VERSION', '8.0' ),
				'beaver'    => eval( 'class FLBuilder {}' ),
			};
		}
		$source = (string) file_get_contents( IATO_MCP_DIR . 'iato-mcp.php' );
		foreach ( [ 'iato_mcp_detect_active_builders', 'iato_mcp_build_server_instructions' ] as $function ) {
			$this->assertSame( 1, preg_match( '/^function ' . $function . '\(.*?^}$/ms', $source, $m ) );
			eval( $m[0] );
		}
		$this->changes( 12 );
		$this->assertNeverTold( iato_mcp_build_server_instructions(), 'instructions' );
	}

	public function test_only_the_notice_holds_its_words(): void {
		$files = array_merge( [ IATO_MCP_DIR . 'iato-mcp.php' ], (array) glob( IATO_MCP_DIR . 'includes/*.php' ), (array) glob( IATO_MCP_DIR . 'includes/*/*/*.php' ) );
		foreach ( $files as $file ) {
			if ( str_ends_with( (string) $file, 'class-review-request.php' ) ) {
				continue;
			}
			$source = (string) file_get_contents( (string) $file );
			foreach ( [ 'review on WordPress.org', 'support/plugin/iato-mcp', 'Write a review', "Don't ask again" ] as $needle ) {
				$this->assertStringNotContainsString( $needle, $source, (string) $file );
			}
		}
		// Its code, without comments: it sends nothing and adds nothing to a tool result.
		$code = '';
		foreach ( token_get_all( (string) file_get_contents( IATO_MCP_DIR . 'includes/class-review-request.php' ) ) as $token ) {
			$code .= is_array( $token ) ? ( in_array( $token[0], [ T_COMMENT, T_DOC_COMMENT ], true ) ? '' : $token[1] ) : $token;
		}
		foreach ( [ 'wp_mail', 'wp_remote_', 'IATO_MCP_Client', 'IATO_MCP_Server', 'curl', 'fsockopen', 'file_get_contents' ] as $call ) {
			$this->assertStringNotContainsString( $call, $code, "no $call" );
		}
	}
}
