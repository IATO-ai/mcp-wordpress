<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

/**
 * IATO_MCP_Auth::authenticate() with OAuth access tokens (1.13.0): a live
 * token runs as its approving administrator exactly like a bound site key;
 * expired, revoked, junk, user-missing and user-demoted tokens get 401, the
 * last two also revoke the grant and are logged; the site-key and
 * Application Password paths are unchanged.
 */
final class AuthOAuthTokenTest extends TestCase {

	private const KEY = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';

	private IATO_Test_OAuth_Store $store;

	protected function setUp(): void {
		IATO_Test_Abilities_State::reset();
		IATO_Test_Auth_State::reset();
		IATO_Test_OAuth_State::reset();
		$this->reset_auth_statics();
		$this->store = IATO_Test_OAuth_Store::install();
		if ( class_exists( 'IATO_Test_Roles' ) ) {
			IATO_Test_Roles::$users = [];
		}
		IATO_Test_Abilities_State::$options['iato_mcp_key'] = self::KEY;
		IATO_Test_Auth_State::$users = [
			1 => [ 'login' => 'admin',  'caps' => [ 'read' => true, 'edit_posts' => true, 'manage_options' => true, 'unfiltered_html' => true ], 'exists' => true ],
			5 => [ 'login' => 'editor', 'caps' => [ 'read' => true, 'edit_posts' => true ], 'exists' => true ],
		];
	}

	protected function tearDown(): void {
		IATO_MCP_OAuth_Store::set_instance( null );
		IATO_Test_Connection_Store::reset();
		// Or the next test file runs as this one's administrator.
		IATO_Test_Auth_State::reset();
		IATO_Test_Abilities_State::reset();
		$this->reset_auth_statics();
	}

	private function reset_auth_statics(): void {
		$ref = new ReflectionClass( IATO_MCP_Auth::class );
		foreach ( [ 'authenticated' => false, 'authenticated_user' => null, 'legacy_unbound' => false, 'kses_locked' => false, 'rejection_logged' => false, 'site_key_full_access' => false, 'credential' => [], 'token_refused' => false, 'oauth_token_cache' => [] ] as $name => $value ) {
			$ref->getProperty( $name )->setValue( null, $value );
		}
	}

	private static function bearer( string $token ): WP_REST_Request {
		return new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $token ] );
	}

	/** Insert a grant (access + refresh) and return the raw access token. */
	private function issue( int $user_id = 1, int $expires_in = 3600, string $grant_id = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1', int $approved_by = 0 ): string {
		$access  = IATO_MCP_Auth::OAUTH_ACCESS_PREFIX . IATO_MCP_OAuth::random_string( 32 );
		$refresh = IATO_MCP_Auth::OAUTH_REFRESH_PREFIX . IATO_MCP_OAuth::random_string( 32 );
		$base    = [ 'grant_id' => $grant_id, 'client_id' => 'client-x', 'user_id' => $user_id, 'created_at' => IATO_MCP_OAuth::ts( time() ) ];
		if ( null === $this->store->find_grant( $grant_id ) ) {
			$this->store->insert_grant( [ 'grant_id' => $grant_id, 'client_id' => 'client-x', 'user_id' => $user_id, 'approved_by' => $approved_by > 0 ? $approved_by : $user_id, 'redirect_uri' => 'https://claude.ai/cb', 'granted_at' => IATO_MCP_OAuth::ts( time() ) ] );
		}
		$this->store->insert_token( $base + [ 'kind' => 'access', 'token_hash' => IATO_MCP_OAuth::hash_token( $access ), 'expires_at' => IATO_MCP_OAuth::ts( time() + $expires_in ) ] );
		$this->store->insert_token( $base + [ 'kind' => 'refresh', 'token_hash' => IATO_MCP_OAuth::hash_token( $refresh ), 'expires_at' => IATO_MCP_OAuth::ts( time() + 86400 ) ] );
		return $access;
	}

	public function test_live_token_runs_as_the_approving_administrator(): void {
		$token = $this->issue();
		$this->assertTrue( IATO_MCP_Auth::authenticate( self::bearer( $token ) ) );
		$this->assertSame( [ 1 ], IATO_Test_Auth_State::$set_current_user_calls );
		$this->assertSame( 1, get_current_user_id() );
		$this->assertFalse( IATO_MCP_Auth::is_unbound() );
		$this->assertTrue( IATO_MCP_Auth::require_bound_user() );
		$this->assertTrue( IATO_MCP_Auth::require_cap( 'manage_options' ) );
		$this->assertInstanceOf( WP_Error::class, IATO_MCP_Auth::require_cap( 'edit_theme_options' ), 'caps are really enforced' );
		$this->assertSame( [ 'do_not_allow' ], apply_filters( 'map_meta_cap', [ 'unfiltered_html' ], 'unfiltered_html', 1, [] ), 'kses lock as for a bound key' );
		$this->assertSame( [ 'kind' => 'oauth', 'user_id' => 1, 'client_id' => 'client-x', 'grant_id' => 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1' ], IATO_MCP_Auth::credential() );
		$this->assertFalse( IATO_MCP_Auth::token_was_refused() );
		$this->assertNotNull( $this->store->row_for( $token )['last_used_at'], 'last used recorded' );
		$this->assertSame( [], IATO_Test_Auth_State::$call_log, 'a normal request is not logged by auth' );
	}

	public function test_lookup_is_memoised_and_last_used_is_throttled(): void {
		$token = $this->issue();
		IATO_MCP_Auth::authenticate( self::bearer( $token ) );
		IATO_MCP_Auth::authenticate( self::bearer( $token ) ); // WP calls permission_callback more than once
		$this->assertSame( 1, $this->store->find_calls );
		$first = $this->store->row_for( $token )['last_used_at'];
		$this->assertSame( [ 1, 1 ], IATO_Test_Auth_State::$set_current_user_calls );
		$this->assertSame( $first, $this->store->row_for( $token )['last_used_at'], 'written once within a minute' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'dead_tokens' )]
	public function test_dead_tokens_get_401_without_side_effects( string $case ): void {
		$token = $this->issue();
		switch ( $case ) {
			case 'expired':
				$this->store->set( $token, 'expires_at', IATO_MCP_OAuth::ts( time() - 1 ) );
				break;
			case 'revoked':
				$this->store->set( $token, 'revoked_at', IATO_MCP_OAuth::ts( time() - 1 ) );
				break;
			case 'junk':
				$token = IATO_MCP_Auth::OAUTH_ACCESS_PREFIX . 'not-a-real-token';
				break;
			case 'refresh-as-access':
				$this->store->set( $token, 'kind', 'refresh' );
				break;
		}
		$err = IATO_MCP_Auth::authenticate( self::bearer( $token ) );
		$this->assertInstanceOf( WP_Error::class, $err, $case );
		$this->assertSame( 'iato_mcp_unauthorized', $err->get_error_code() );
		$this->assertSame( 401, $err->get_error_data()['status'] );
		$this->assertTrue( IATO_MCP_Auth::token_was_refused() );
		$this->assertSame( [], IATO_Test_Auth_State::$set_current_user_calls );
		$this->assertSame( [], IATO_MCP_Auth::credential() );
		$this->assertInstanceOf( WP_Error::class, IATO_MCP_Auth::require_cap( 'read' ) );
		$this->assertSame( [], IATO_Test_Auth_State::$call_log, 'routine refusals are not logged' );
	}

	public static function dead_tokens(): array {
		return [ [ 'expired' ], [ 'revoked' ], [ 'junk' ], [ 'refresh-as-access' ] ];
	}

	public function test_revoked_grant_refuses_a_token_whose_own_row_is_untouched(): void {
		$token = $this->issue();
		$this->store->grants['a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1']['revoked_at'] = IATO_MCP_OAuth::ts( time() - 1 );
		$this->assertNull( $this->store->row_for( $token )['revoked_at'], 'token row itself is not marked' );
		$err = IATO_MCP_Auth::authenticate( self::bearer( $token ) );
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 401, $err->get_error_data()['status'] );
		$this->assertStringContainsString( 'revoked', $err->get_error_message() );
		$this->assertSame( [], IATO_Test_Auth_State::$set_current_user_calls );
	}

	public function test_token_without_a_grant_row_is_refused_as_revoked(): void {
		$token = $this->issue();
		unset( $this->store->grants['a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1'] );
		$err = IATO_MCP_Auth::authenticate( self::bearer( $token ) );
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 401, $err->get_error_data()['status'] );
		$this->assertStringContainsString( 'revoked', $err->get_error_message() );
		$this->assertTrue( IATO_MCP_Auth::token_was_refused() );
		$this->assertSame( [], IATO_Test_Auth_State::$set_current_user_calls );
	}

	public function test_missing_user_is_refused_and_the_grant_is_revoked(): void {
		$token = $this->issue( 42 ); // no such user
		$err   = IATO_MCP_Auth::authenticate( self::bearer( $token ) );
		$this->assertSame( 'iato_mcp_unauthorized', $err->get_error_code() );
		$this->assertSame( 401, $err->get_error_data()['status'] );
		$this->assertStringContainsString( 'no longer exists', $err->get_error_message() );
		foreach ( $this->store->tokens as $t ) {
			$this->assertNotNull( $t['revoked_at'], 'both rows of the grant revoked' );
		}
		$this->assertSame( 'user_missing', $this->store->find_grant( 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1' )['revoked_reason'] );
		$this->assertCount( 1, IATO_Test_Auth_State::$call_log );
		$log = IATO_Test_Auth_State::$call_log[0];
		$this->assertSame( [ 'auth', 'iato_mcp_token_user_missing', 42 ], [ $log['rpc_method'], $log['error_code'], $log['auth_user_id'] ] );
		$this->assertSame( 'client-x', $log['request_args']['client_id'] );
		$this->assertSame( 'iato_mcp_unauthorized', IATO_MCP_Auth::authenticate( self::bearer( $token ) )->get_error_code(), 'and stays refused' );
	}

	public function test_demoted_user_is_refused_and_the_grant_is_revoked(): void {
		$token = $this->issue( 5 ); // editor
		$err   = IATO_MCP_Auth::authenticate( self::bearer( $token ) );
		$this->assertSame( 401, $err->get_error_data()['status'] );
		$this->assertStringContainsString( 'editor', $err->get_error_message() );
		$this->assertStringContainsString( 'manage_options', $err->get_error_message() );
		$this->assertNotNull( $this->store->row_for( $token )['revoked_at'] );
		$this->assertSame( 'iato_mcp_token_user_demoted', IATO_Test_Auth_State::$call_log[0]['error_code'] );
		$this->assertSame( [], IATO_Test_Auth_State::$set_current_user_calls );
	}

	public function test_a_token_for_another_user_runs_as_that_user(): void {
		$token = $this->issue( 5, 3600, 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1', 1 );
		$this->assertTrue( IATO_MCP_Auth::authenticate( self::bearer( $token ) ) );
		$this->assertSame( [ 5 ], IATO_Test_Auth_State::$set_current_user_calls, 'the editor, not the approver' );
		$this->assertSame( 5, get_current_user_id() );
		$this->assertTrue( IATO_MCP_Auth::require_cap( 'edit_posts' ) );
		$this->assertInstanceOf( WP_Error::class, IATO_MCP_Auth::require_cap( 'manage_options' ), 'nothing of the approver\'s' );
		$this->assertSame( [ 'kind' => 'oauth', 'user_id' => 5, 'client_id' => 'client-x', 'grant_id' => 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1', 'approved_by' => 1 ], IATO_MCP_Auth::credential() );
		$this->assertSame( [], IATO_Test_Auth_State::$call_log );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'stopped_connections' )]
	public function test_a_connection_for_another_user_stops_without_falling_back( string $state, int $user, int $approver, string $words ): void {
		IATO_Test_Auth_State::$users[2] = [ 'login' => 'second-admin', 'caps' => [ 'read' => true, 'edit_posts' => true, 'manage_options' => true ], 'exists' => true ];
		switch ( $state ) {
			case 'user_demoted':
				IATO_Test_Auth_State::$users[5]['caps']['edit_posts'] = false;
				break;
			case 'approver_demoted':
				IATO_Test_Auth_State::$users[2]['caps']['manage_options'] = false;
				break;
			case 'approver_missing':
				IATO_Test_Auth_State::$users[2]['exists'] = false;
				break;
			case 'user_promoted':
				IATO_Test_Auth_State::$users[5]['caps']['manage_options'] = true;
				break;
		}
		$token = $this->issue( $user, 3600, 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1', $approver );
		$err   = IATO_MCP_Auth::authenticate( self::bearer( $token ) );
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 401, $err->get_error_data()['status'] );
		$this->assertStringContainsString( $words, $err->get_error_message() );
		$this->assertStringContainsString( 'must approve it again', $err->get_error_message() );
		$this->assertSame( [], IATO_Test_Auth_State::$set_current_user_calls, 'no user is set: neither the approver nor anyone else' );
		$this->assertSame( [], IATO_MCP_Auth::credential() );
		$this->assertInstanceOf( WP_Error::class, IATO_MCP_Auth::require_cap( 'read' ) );
		$this->assertSame( $state, $this->store->find_grant( 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1' )['revoked_reason'] );
		foreach ( $this->store->tokens as $t ) {
			$this->assertNotNull( $t['revoked_at'], 'both rows of the grant revoked' );
		}
		$this->assertSame( 'iato_mcp_token_' . $state, IATO_Test_Auth_State::$call_log[0]['error_code'] );

		// Restoring the user afterwards does not bring the connection back.
		IATO_Test_Auth_State::$users[5]['caps']['edit_posts']     = true;
		IATO_Test_Auth_State::$users[5]['caps']['manage_options'] = false;
		IATO_Test_Auth_State::$users[2]['caps']['manage_options'] = true;
		IATO_Test_Auth_State::$users[2]['exists']                 = true;
		$this->reset_auth_statics();
		$this->assertInstanceOf( WP_Error::class, IATO_MCP_Auth::authenticate( self::bearer( $token ) ) );
	}

	public static function stopped_connections(): array {
		return [
			'the user it acts as can no longer edit posts' => [ 'user_demoted', 5, 2, 'acts as (editor) can no longer edit posts' ],
			'the user it acts as is gone'                  => [ 'user_missing', 42, 2, 'acts as no longer exists' ],
			'the approver is no longer an administrator'   => [ 'approver_demoted', 5, 2, 'administrator who approved this connection (second-admin)' ],
			'the approver is gone'                         => [ 'approver_missing', 5, 2, 'administrator who approved this connection no longer exists' ],
			'the user it acts as is made an administrator' => [ 'user_promoted', 5, 2, 'acts as (editor) has been made an administrator' ],
		];
	}

	public function test_users_state_for_each_pair(): void {
		IATO_Test_Auth_State::$users[6] = [ 'login' => 'subscriber', 'caps' => [ 'read' => true ], 'exists' => true ];
		$state = static fn( int $user, int $approver ): string => IATO_MCP_Auth::oauth_users_state( $user, $approver )['state'];
		$this->assertSame( 'ok', $state( 1, 1 ) );
		$this->assertSame( 'ok', $state( 1, 0 ), 'no approver recorded: the user approved it' );
		$this->assertSame( 'ok', $state( 5, 1 ) );
		$this->assertSame( 'user_demoted', $state( 5, 5 ), 'acting as itself, an editor must still be an administrator' );
		$this->assertSame( 'user_demoted', $state( 6, 1 ) );
		$this->assertSame( 'user_missing', $state( 42, 1 ) );
		$this->assertSame( 'user_missing', $state( 42, 42 ) );
		$this->assertSame( 'approver_demoted', $state( 1, 5 ) );
		$this->assertSame( 'approver_missing', $state( 5, 42 ) );
		IATO_Test_Auth_State::$users[5]['caps']['manage_options'] = true;
		$this->assertSame( 'user_promoted', $state( 5, 1 ) );
		$this->assertSame( 'ok', $state( 5, 5 ), 'acting as itself, an administrator is fine' );
	}

	public function test_site_key_and_refresh_prefix_follow_the_site_key_path(): void {
		IATO_Test_Abilities_State::$options[ IATO_MCP_Auth::OWNER_OPTION ] = 1;
		$this->assertTrue( IATO_MCP_Auth::authenticate( self::bearer( self::KEY ) ) );
		$this->assertSame( [ 'kind' => 'site_key', 'user_id' => 1 ], IATO_MCP_Auth::credential() );
		$this->assertSame( 0, $this->store->find_calls, 'the site key never touches the OAuth store' );

		$this->reset_auth_statics();
		$err = IATO_MCP_Auth::authenticate( self::bearer( IATO_MCP_Auth::OAUTH_REFRESH_PREFIX . 'abc' ) );
		$this->assertSame( 'iato_mcp_unauthorized', $err->get_error_code(), 'a refresh token is not a bearer credential' );
		$this->assertTrue( IATO_MCP_Auth::token_was_refused() );

		$this->reset_auth_statics();
		unset( IATO_Test_Abilities_State::$options[ IATO_MCP_Auth::OWNER_OPTION ] );
		$this->assertTrue( IATO_MCP_Auth::authenticate( self::bearer( self::KEY ) ) );
		$this->assertSame( [ 'kind' => 'site_key', 'user_id' => 0 ], IATO_MCP_Auth::credential(), 'unbound legacy key' );
	}

	public function test_oauth_token_works_even_when_no_site_key_is_configured(): void {
		unset( IATO_Test_Abilities_State::$options['iato_mcp_key'] );
		$this->assertTrue( IATO_MCP_Auth::authenticate( self::bearer( $this->issue() ) ) );
		$this->reset_auth_statics();
		$this->assertSame( 'iato_mcp_not_configured', IATO_MCP_Auth::authenticate( self::bearer( 'anything' ) )->get_error_code(), 'site-key path unchanged' );
	}

	public function test_application_password_reports_its_credential_kind(): void {
		IATO_Test_Auth_State::$logged_in       = true;
		IATO_Test_Auth_State::$current_user_id = 5;
		$this->assertTrue( IATO_MCP_Auth::authenticate( new WP_REST_Request( [ 'Authorization' => 'Basic ZWRpdG9yOnB3' ] ) ) );
		$this->assertSame( [ 'kind' => 'application_password', 'user_id' => 5 ], IATO_MCP_Auth::credential() );
	}

	// ── 1.23.0 ────────────────────────────────────────────────────────────

	public function test_a_token_works_only_at_the_address_it_was_approved_for(): void {
		$plain = $this->issue();
		$agent = $this->issue( 1, 3600, 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2' );
		$this->store->grants['b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2']['label'] = 'agent';
		$at = static fn( string $token, string $route ): WP_REST_Request => new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $token ], $route );

		foreach ( [ [ $plain, '/iato-mcp/v1/message', true ], [ $agent, '/iato-mcp/v1/message/agent', true ], [ $agent, '/iato-mcp/v1/message/Agent', true ], [ $plain, '/iato-mcp/v1/message/agent', false ], [ $agent, '/iato-mcp/v1/message', false ], [ $agent, '/iato-mcp/v1/message/other', false ], [ $plain, "/iato-mcp/v1/message/agent\n", false ], [ $agent, "/iato-mcp/v1/message/agent\n", false ], [ $plain, '/iato-mcp/v1/message/not_a_label', false ], [ $plain, '/iato-mcp/v1/rollback', true ], [ $agent, '/iato-mcp/v1/rollback', true ] ] as [ $token, $route, $works ] ) {
			$this->reset_auth_statics();
			IATO_Test_Auth_State::$set_current_user_calls = [];
			$answer                                       = IATO_MCP_Auth::authenticate( $at( $token, $route ) );
			if ( $works ) {
				$this->assertTrue( $answer, $route );
				continue;
			}
			$this->assertSame( 401, $answer->get_error_data()['status'], $route );
			$this->assertTrue( IATO_MCP_Auth::token_was_refused(), 'the client is told to authorize again' );
			$this->assertSame( [], IATO_Test_Auth_State::$set_current_user_calls );
		}
		$this->assertNull( $this->store->grants['b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2']['revoked_at'], 'a mix-up does not end the connection' );
	}

	public function test_each_credential_says_which_connection_it_is(): void {
		IATO_MCP_Connections::set_current( null );
		$this->assertTrue( IATO_MCP_Auth::authenticate( self::bearer( $this->issue() ) ) );
		$this->assertSame( 'oauth:a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1', IATO_MCP_Connections::current_key() );

		$this->reset_auth_statics();
		IATO_MCP_Connections::set_current( null );
		IATO_Test_Abilities_State::$options['iato_mcp_key_owner'] = 1;
		$this->assertTrue( IATO_MCP_Auth::authenticate( self::bearer( self::KEY ) ) );
		$this->assertSame( [ 'site_key', 1 ], [ IATO_MCP_Connections::current_key(), IATO_MCP_Connections::current()['user_id'] ] );

		$this->reset_auth_statics();
		IATO_MCP_Connections::set_current( null );
		$this->assertInstanceOf( WP_Error::class, IATO_MCP_Auth::authenticate( self::bearer( 'nonsense' ) ) );
		$this->assertNull( IATO_MCP_Connections::current(), 'a refused credential is nobody' );
	}

	public function test_a_mixed_up_token_and_a_first_request_are_logged(): void {
		$agent = $this->issue( 1, 3600, 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2' );
		$this->store->grants['b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2']['label'] = 'agent';
		$this->assertInstanceOf( WP_Error::class, IATO_MCP_Auth::authenticate( new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $agent ], '/iato-mcp/v1/message' ) ) );
		$this->assertCount( 1, IATO_Test_Auth_State::$call_log );
		$row = IATO_Test_Auth_State::$call_log[0];
		$this->assertSame( [ 'auth', 'iato_mcp_token_wrong_address', 1 ], [ $row['rpc_method'], $row['error_code'], $row['auth_user_id'] ] );
		$this->assertSame( [ 'client_id' => 'client-x', 'grant_id' => 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2', 'address' => '/message', 'token_address' => '/message/agent' ], $row['request_args'] );
		$this->assertStringNotContainsString( $agent, (string) json_encode( $row ) );

		$this->reset_auth_statics();
		IATO_Test_Auth_State::$call_log = [];
		IATO_MCP_Auth::authenticate( new WP_REST_Request( [], '/iato-mcp/v1/message/agent' ) );
		$this->assertSame( [ 'iato_mcp_no_credentials', [ 'address' => '/message/agent', 'authorization' => 'none' ], '' ], [ IATO_Test_Auth_State::$call_log[0]['error_code'], IATO_Test_Auth_State::$call_log[0]['request_args'], IATO_Test_Auth_State::$call_log[0]['credential_kind'] ] );

		$this->reset_auth_statics();
		IATO_Test_Auth_State::$call_log = [];
		IATO_MCP_Auth::authenticate( new WP_REST_Request( [], '/iato-mcp/v1/message' ) );
		$this->assertSame( [], IATO_Test_Auth_State::$call_log, 'a second one within the minute is not logged, so scanners cannot fill the log' );

		$this->reset_auth_statics();
		IATO_Test_Auth_State::$log_seen = [];
		IATO_MCP_Auth::authenticate( new WP_REST_Request( [ 'Authorization' => 'Basic c2VjcmV0LXVzZXI6c2VjcmV0LXB3' ], '/iato-mcp/v1/message' ) );
		$this->assertSame( [ 'address' => '/message', 'authorization' => 'basic' ], IATO_Test_Auth_State::$call_log[0]['request_args'], 'only the scheme of a refused credential' );
		$this->assertStringNotContainsString( 'c2VjcmV0', (string) json_encode( IATO_Test_Auth_State::$call_log ) );
	}
}

