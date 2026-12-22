<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * 1.23.0: the life of a connection's policy row: which connection a request is, the rows
 * made at the upgrade, Application Passwords outside the MCP address, and the cleanup.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ConnectionsTest extends TestCase {

	private const UUID = '0f0f0f0f-1111-4222-8333-444444444444';

	public static ?string $password_used = null;

	private IATO_Test_Connection_Store $store;
	private IATO_Test_OAuth_Store $oauth;

	protected function setUp(): void {
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
		require_once __DIR__ . '/stubs-cron.php';
		if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			eval( 'function rest_get_authenticated_app_password() { return ConnectionsTest::$password_used; }' );
		}
		IATO_Test_Abilities_State::reset();
		IATO_Test_Auth_State::reset();
		IATO_Test_Cron::reset();
		self::$password_used = null;
		$this->store         = IATO_Test_Connection_Store::install( false );
		$this->oauth         = IATO_Test_OAuth_Store::install();
		IATO_MCP_Connections::set_current( null );
	}

	private function preset( string $key ): ?string {
		return isset( $this->store->rows[ $key ] ) ? json_decode( $this->store->rows[ $key ]['policy'], true )['preset'] : null;
	}

	private function password( string $uuid, int $created = 1700000000 ): void {
		$this->store->passwords[] = [ 'uuid' => $uuid, 'name' => 'x', 'user_id' => 5, 'created' => $created, 'last_used' => 0 ];
	}

	// ── Which connection ──────────────────────────────────────────────────

	public function test_keys(): void {
		$this->assertSame( 'oauth:abc', IATO_MCP_Connections::key_for_grant( 'abc' ) );
		$this->assertSame( 'app:abc-d', IATO_MCP_Connections::key_for_password( 'ABC-D' ), 'one spelling' );
	}

	public function test_a_request_is_read_once_and_last_use_is_kept_by_the_minute(): void {
		$this->store->rows['oauth:a'] = IATO_Test_Connection_Store::row( 'oauth:a', 'oauth', 1, IATO_MCP_Connection_Policy::make( 'full' ) );
		IATO_MCP_Connections::identify( 'oauth', 1, 'oauth:a' );
		$used = $this->store->rows['oauth:a']['last_used_at'];
		$this->assertNotNull( $used );
		$this->assertSame( 'full', IATO_MCP_Connections::current()['policy']['preset'] );

		$this->store->rows['oauth:a']['last_used_at'] = null;
		IATO_MCP_Connections::identify( 'oauth', 1, 'oauth:a' ); // WordPress asks more than once.
		$this->assertNull( $this->store->rows['oauth:a']['last_used_at'] );

		IATO_MCP_Connections::set_current( null );
		$this->store->rows['oauth:a']['last_used_at'] = $used;
		$this->store->fail_writes                     = true; // would be noticed if it wrote
		IATO_MCP_Connections::identify( 'oauth', 1, 'oauth:a' );
		$this->assertSame( $used, $this->store->rows['oauth:a']['last_used_at'] );
	}

	public function test_another_credential_is_another_connection(): void {
		$this->store->rows['oauth:a'] = IATO_Test_Connection_Store::row( 'oauth:a', 'oauth', 1, IATO_MCP_Connection_Policy::make( 'full' ) );
		IATO_MCP_Connections::identify( 'oauth', 1, 'oauth:a' );
		IATO_MCP_Connections::identify( 'application_password', 1, 'app:b' );
		$this->assertNull( IATO_MCP_Connections::current()['policy'] );
		$this->assertSame( 'no_preset', IATO_MCP_Connections::current()['problem'] );
	}

	// ── The upgrade ───────────────────────────────────────────────────────

	public function test_the_upgrade_gives_what_exists_full_access_once(): void {
		update_option( 'iato_mcp_db_version', '1.22.0' );
		update_option( 'iato_mcp_key_owner', 1 );
		$this->oauth->insert_grant( [ 'grant_id' => 'live', 'client_id' => 'c', 'user_id' => 1, 'redirect_uri' => 'x', 'granted_at' => '2026-10-01 00:00:00' ] );
		$this->oauth->insert_grant( [ 'grant_id' => 'gone', 'client_id' => 'c', 'user_id' => 1, 'redirect_uri' => 'x', 'granted_at' => '2026-10-01 00:00:00' ] );
		$this->oauth->grants['gone']['revoked_at'] = '2026-10-02 00:00:00';
		$this->password( self::UUID );

		$this->assertTrue( IATO_MCP_Connections::seed() );
		$this->assertEqualsCanonicalizing( [ 'site_key', 'oauth:live', 'app:' . self::UUID ], array_keys( $this->store->rows ) );
		foreach ( array_keys( $this->store->rows ) as $key ) {
			$this->assertSame( 'full', $this->preset( $key ), $key );
		}
		$this->assertSame( 5, $this->store->rows[ 'app:' . self::UUID ]['user_id'] );

		// Restrict one, lose another's row, add a password: a replay changes none of it.
		$this->store->update_policy( 'oauth:live', IATO_MCP_Connection_Policy::encode( IATO_MCP_Connection_Policy::make( 'read_only' ) ), 1, '2026-12-20 00:00:00' );
		unset( $this->store->rows['site_key'] );
		$this->password( '9f0f0f0f-1111-4222-8333-444444444444' );
		$this->assertTrue( IATO_MCP_Connections::seed() );
		$this->assertSame( 'read_only', $this->preset( 'oauth:live' ) );
		$this->assertNull( $this->preset( 'site_key' ), 'missing stays refused' );
		$this->assertNull( $this->preset( 'app:9f0f0f0f-1111-4222-8333-444444444444' ) );
	}

	public function test_a_new_install_gives_only_its_own_key_access(): void {
		$this->password( self::UUID );
		IATO_MCP_Connections::seed();
		$this->assertSame( [ 'site_key' ], array_keys( $this->store->rows ) );
		$this->assertSame( 'full', $this->preset( 'site_key' ) );
	}

	public function test_a_site_whose_version_is_lost_is_still_an_upgrade_when_calls_were_logged(): void {
		$this->password( self::UUID );
		IATO_Test_Auth_State::$call_log[] = [ 'rpc_method' => 'tools/list' ];
		IATO_MCP_Connections::seed();
		$this->assertArrayHasKey( 'app:' . self::UUID, $this->store->rows );
	}

	public function test_seeding_that_could_not_finish_is_tried_again_for_what_existed_then(): void {
		update_option( 'iato_mcp_db_version', '1.22.0' );
		$this->password( self::UUID );
		$this->store->fail_writes = true;
		IATO_MCP_Connections::seed_or_wait();
		$this->assertFalse( get_option( IATO_MCP_Connections::SEEDED_OPTION ) );
		$pending = get_option( IATO_MCP_Connections::SEED_PENDING_OPTION );
		$this->assertGreaterThan( 0, $pending['since'] );
		$this->assertFalse( $pending['new_install'] );
		IATO_MCP_Connections::seed_or_wait();
		$this->assertSame( $pending, get_option( IATO_MCP_Connections::SEED_PENDING_OPTION ), 'the first time is kept' );

		$this->store->fail_writes = false;
		$this->password( '9f0f0f0f-1111-4222-8333-444444444444', time() + 3600 ); // made after the upgrade
		IATO_MCP_Connections::retry_seed();
		$this->assertEqualsCanonicalizing( [ 'site_key', 'app:' . self::UUID ], array_keys( $this->store->rows ) );
		$this->assertFalse( get_option( IATO_MCP_Connections::SEED_PENDING_OPTION ) );
		$this->assertNotFalse( get_option( IATO_MCP_Connections::SEEDED_OPTION ) );
	}

	public function test_a_new_install_is_still_one_when_seeding_is_tried_again(): void {
		$this->password( self::UUID );
		$this->store->fail_writes = true;
		IATO_MCP_Connections::seed_or_wait();
		$this->assertTrue( get_option( IATO_MCP_Connections::SEED_PENDING_OPTION )['new_install'] );

		$this->store->fail_writes = false;
		update_option( 'iato_mcp_db_version', '1.23.0' ); // stored at the end of that first request
		IATO_Test_Auth_State::$call_log[] = [ 'rpc_method' => 'tools/list' ];
		IATO_MCP_Connections::retry_seed();
		$this->assertSame( [ 'site_key' ], array_keys( $this->store->rows ), 'a password from before the plugin was here gets nothing' );
		$this->assertFalse( get_option( IATO_MCP_Connections::SEED_PENDING_OPTION ) );
	}

	public function test_grants_that_could_not_be_read_are_not_forgotten(): void {
		update_option( 'iato_mcp_db_version', '1.22.0' );
		$this->oauth->fail_reads = true;
		$this->assertFalse( IATO_MCP_Connections::seed() );
		$this->assertFalse( get_option( IATO_MCP_Connections::SEEDED_OPTION ) );
	}

	// ── Application Passwords elsewhere ───────────────────────────────────

	private function elsewhere( string $route ): mixed {
		self::$password_used = strtoupper( self::UUID );
		$GLOBALS['wp']       = (object) [ 'query_vars' => [ 'rest_route' => $route ] ];
		return IATO_MCP_Connections::contain_rest( true );
	}

	public function test_a_password_with_limits_works_with_this_plugin_only(): void {
		$key  = 'app:' . self::UUID;
		$xml  = static function (): array {
			$error = new WP_Error();
			$error = new class() extends WP_Error {
				public array $added = [];
				public function add( string $code, mixed $message, mixed $data = '' ): void {
					$this->added[] = $code;
				}
			};
			IATO_MCP_Connections::contain_elsewhere( $error, null, [ 'uuid' => ConnectionsTest::$password_used ] );
			return $error->added;
		};
		$this->assertTrue( $this->elsewhere( '/wp/v2/posts' ), 'no preset yet: WordPress decides, as before' );
		$this->assertSame( [], $xml() );

		$this->store->rows[ $key ] = IATO_Test_Connection_Store::row( $key, 'application_password', 5, IATO_MCP_Connection_Policy::make( 'full' ) );
		$this->assertTrue( $this->elsewhere( '/wp/v2/posts' ) );
		$this->assertSame( [], $xml() );

		foreach ( [ 'read_only', 'drafts_only', 'publish_and_lock', 'damaged' ] as $preset ) {
			$this->store->rows[ $key ]['policy'] = 'damaged' === $preset ? '{' : IATO_MCP_Connection_Policy::encode( IATO_MCP_Connection_Policy::make( $preset ) );
			foreach ( [ '/wp/v2/posts', '/batch/v1', '/', '', '/wp-abilities/v1/abilities', '/iato-mcp/v10/x', '/x/iato-mcp/v1/message' ] as $route ) {
				$refusal = $this->elsewhere( $route );
				$this->assertInstanceOf( WP_Error::class, $refusal, "$preset $route" );
				$this->assertSame( 403, $refusal->get_error_data()['status'] );
			}
			$this->assertTrue( $this->elsewhere( '/iato-mcp/v1/message' ) );
			$this->assertTrue( $this->elsewhere( '/iato-mcp/v1/message/agent' ) );
			$this->assertSame( [ 'iato_mcp_password_restricted' ], $xml(), $preset );
		}
	}

	/** Full access with the link check on: WordPress's own REST API would publish without it. */
	public function test_a_full_access_password_with_the_link_check_works_with_this_plugin_only(): void {
		$key = 'app:' . self::UUID;
		foreach ( [ 'off' => false, 'notify' => true, 'hold' => true ] as $mode => $contained ) {
			$policy                    = IATO_MCP_Connection_Policy::with_notices( IATO_MCP_Connection_Policy::make( 'full' ), $mode, [ 'example.com' ], '' );
			$this->store->rows[ $key ] = IATO_Test_Connection_Store::row( $key, 'application_password', 5, $policy );
			$this->assertSame( $contained, IATO_MCP_Connections::is_contained( self::UUID ), $mode );
			$result = $this->elsewhere( '/wp/v2/posts' );
			$this->assertSame( $contained, $result instanceof WP_Error, $mode );
			$this->assertTrue( $this->elsewhere( '/iato-mcp/v1/message' ), $mode );
		}
	}

	/**
	 * A plugin that gives out tokens takes a user name and password on a REST route of its
	 * own and has WordPress check them there.
	 */
	public function test_a_rest_route_that_checks_the_password_itself(): void {
		define( 'REST_REQUEST', true );
		$key                       = 'app:' . self::UUID;
		$this->store->rows[ $key ] = IATO_Test_Connection_Store::row( $key, 'application_password', 5, IATO_MCP_Connection_Policy::make( 'read_only' ) );
		foreach ( [ '/jwt-auth/v1/token' => 1, '/wp/v2/posts' => 1, '/iato-mcp/v1/message' => 0, '/iato-mcp/v1/rollback' => 0 ] as $route => $refused ) {
			$this->elsewhere( $route );
			$error = new class() extends WP_Error {
				public int $added = 0;
				public function add( string $code, mixed $message, mixed $data = '' ): void {
					++$this->added;
				}
			};
			IATO_MCP_Connections::contain_elsewhere( $error, null, [ 'uuid' => self::UUID ] );
			$this->assertSame( $refused, $error->added, $route );
		}
	}

	/** Refused while WordPress checks it, a password is no longer named: the caller is still told why. */
	public function test_a_password_turned_away_on_the_rest_api_gets_the_reason(): void {
		$key                       = 'app:' . self::UUID;
		$this->store->rows[ $key ] = IATO_Test_Connection_Store::row( $key, 'application_password', 5, IATO_MCP_Connection_Policy::make( 'read_only' ) );
		$GLOBALS['wp']             = (object) [ 'query_vars' => [ 'rest_route' => '/wp/v2/posts' ] ];
		$this->assertNull( IATO_MCP_Connections::contain_rest( null ) );
		$error = new class() extends WP_Error {
			public function add( string $code, mixed $message, mixed $data = '' ): void {}
		};
		IATO_MCP_Connections::contain_elsewhere( $error, null, [ 'uuid' => self::UUID ] );
		$refusal = IATO_MCP_Connections::contain_rest( null );
		$this->assertSame( [ 'iato_mcp_password_restricted', 403 ], [ $refusal->get_error_code(), $refusal->get_error_data()['status'] ] );
	}

	/** WordPress checks the password when something first asks for the user. */
	public function test_the_password_is_looked_at_though_another_plugin_answered_first(): void {
		$key                       = 'app:' . self::UUID;
		$this->store->rows[ $key ] = IATO_Test_Connection_Store::row( $key, 'application_password', 5, IATO_MCP_Connection_Policy::make( 'read_only' ) );
		$before                    = IATO_Test_Auth_State::$asked_for_user;
		$this->assertInstanceOf( WP_Error::class, $this->elsewhere( '/wp/v2/posts' ) );
		$this->assertGreaterThan( $before, IATO_Test_Auth_State::$asked_for_user );
	}

	public function test_other_requests_are_left_alone(): void {
		$GLOBALS['wp'] = (object) [ 'query_vars' => [ 'rest_route' => '/wp/v2/posts' ] ];
		$this->assertNull( IATO_MCP_Connections::contain_rest( null ), 'no Application Password was used' );
		$error = new WP_Error( 'x', 'y' );
		$this->assertSame( $error, IATO_MCP_Connections::contain_rest( $error ) );
	}

	// ── Ending ────────────────────────────────────────────────────────────

	public function test_deleting_a_password_ends_its_connection(): void {
		$key                       = 'app:' . self::UUID;
		$this->store->rows[ $key ] = IATO_Test_Connection_Store::row( $key, 'application_password', 5, IATO_MCP_Connection_Policy::make( 'full' ) );
		IATO_MCP_Connections::on_password_deleted( 5, [ 'uuid' => strtoupper( self::UUID ) ] );
		$this->assertNotNull( $this->store->rows[ $key ]['ended_at'] );
		$this->assertSame( 'ended', IATO_MCP_Connections::read( 'application_password', $key )['problem'] );
		IATO_MCP_Connections::on_password_deleted( 5, null ); // another plugin's odd call
	}

	public function test_the_daily_cleanup(): void {
		$row  = static fn( string $key, string $kind = 'application_password' ): array => IATO_Test_Connection_Store::row( $key, $kind, 5, IATO_MCP_Connection_Policy::make( 'full' ) );
		$this->password( self::UUID );
		$this->store->rows = [
			'site_key'          => $row( 'site_key', 'site_key' ),
			'app:' . self::UUID => $row( 'app:' . self::UUID ),
			'app:of-a-deleted-user' => $row( 'app:of-a-deleted-user' ),
			'app:ended-long-ago' => [ 'ended_at' => '2020-01-01 00:00:00' ] + $row( 'app:ended-long-ago' ),
		];
		$this->store->refusals = [ [ 'created_at' => '2020-01-01 00:00:00' ], [ 'created_at' => IATO_MCP_Connections::now() ] ];
		IATO_MCP_Connections::clean_up();
		$this->assertSame( [ 'site_key', 'app:' . self::UUID, 'app:of-a-deleted-user' ], array_keys( $this->store->rows ) );
		$this->assertNull( $this->store->rows['site_key']['ended_at'] );
		$this->assertNull( $this->store->rows[ 'app:' . self::UUID ]['ended_at'] );
		$this->assertNotNull( $this->store->rows['app:of-a-deleted-user']['ended_at'] );
		$this->assertCount( 1, $this->store->refusals );
	}

	public function test_a_cleanup_that_cannot_read_the_passwords_ends_nothing(): void {
		$this->store->rows       = [ 'app:x' => IATO_Test_Connection_Store::row( 'app:x', 'application_password', 5, IATO_MCP_Connection_Policy::make( 'full' ) ) ];
		$this->store->fail_reads = true;
		IATO_MCP_Connections::clean_up();
		$this->assertNull( $this->store->rows['app:x']['ended_at'] );
	}

	public function test_the_cleanup_is_scheduled_once(): void {
		IATO_MCP_Connections::ensure_scheduled();
		$event = IATO_Test_Cron::$events[ IATO_MCP_Connections::CRON_HOOK ];
		$this->assertSame( 'daily', $event['recurrence'] );
		IATO_MCP_Connections::ensure_scheduled();
		$this->assertSame( $event, IATO_Test_Cron::$events[ IATO_MCP_Connections::CRON_HOOK ] );
		IATO_MCP_Connections::unschedule();
		$this->assertSame( [], IATO_Test_Cron::$events );
	}
}
