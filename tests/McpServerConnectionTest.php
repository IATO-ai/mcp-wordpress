<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * 1.23.0: the dispatcher and a connection's permissions. What is allowed is tested in
 * ConnectionPolicyTest; here, that nothing runs without asking, and how it is answered.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class McpServerConnectionTest extends TestCase {

	private IATO_Test_Connection_Store $store;
	/** @var string[] Tools whose handler ran. */
	private array $ran = [];

	protected function setUp(): void {
		require_once __DIR__ . '/stubs-connection-policy.php';
		IATO_Test_Abilities_State::reset();
		IATO_Test_Auth_State::reset();
		IATO_Test_Auth_State::$current_user_id = 1;
		IATO_Test_Roles::$users                = [ 1 => 'administrator' ];
		$ref = new ReflectionClass( IATO_MCP_Auth::class );
		$ref->getProperty( 'authenticated' )->setValue( null, true );
		$ref->getProperty( 'authenticated_user' )->setValue( null, new WP_User( 1 ) );
		$this->store = IATO_Test_Connection_Store::install( false );
		foreach ( [ 'get_post', 'update_post', 'create_post', 'update_custom_css', 'a_new_tool' ] as $name ) {
			$this->register( $name, fn( array $args ): array => IATO_MCP_Server::ok( [ 'ran' => $name ] ) );
		}
		IATO_Test_Policy_WP::add_post( 10, 1 );
		$this->store->note_object( 10, 'oauth:a', 'post', '2026-01-01 00:00:00' );
		IATO_Test_Policy_WP::add_post( 12, 1 );
	}

	private function register( string $name, callable $handler ): void {
		IATO_MCP_Server::register_tool( $name, [ 'description' => 'test', 'inputSchema' => [ 'type' => 'object', 'properties' => [ 'dry_run' => [ 'type' => 'boolean' ] ] ] ], function ( array $args ) use ( $name, $handler ) {
			$this->ran[] = $name;
			return $handler( $args );
		} );
	}

	private function connect( string $preset ): void {
		$this->store->connect( 'oauth:a', 'oauth', 1, IATO_MCP_Connection_Policy::make( $preset ) );
	}

	/** @return array{0:bool,1:mixed} Whether it was an error, and what it said. */
	private static function call( string $name, mixed $arguments = [] ): array {
		$r = ( new ReflectionMethod( IATO_MCP_Server::class, 'handle_tools_call' ) )->invoke( null, [ 'name' => $name, 'arguments' => $arguments ] );
		return [ ! empty( $r['isError'] ), json_decode( $r['content'][0]['text'], true ) ?? $r['content'][0]['text'] ];
	}

	private static function listed(): array {
		return array_column( ( new ReflectionMethod( IATO_MCP_Server::class, 'handle_tools_list' ) )->invoke( null )['tools'], 'name' );
	}

	public function test_the_list_holds_the_connections_tools(): void {
		$this->connect( 'full' );
		$this->assertSame( [ 'get_post', 'update_post', 'create_post', 'update_custom_css', 'a_new_tool' ], self::listed() );
		$this->connect( 'drafts_only' );
		$this->assertSame( [ 'get_post', 'update_post', 'create_post' ], self::listed() );
		$this->connect( 'read_only' );
		$this->assertSame( [ 'get_post' ], self::listed() );
	}

	public function test_a_tool_called_by_name_without_being_listed_does_not_run(): void {
		$this->connect( 'read_only' );
		[ $error, $body ] = self::call( 'update_post', [ 'id' => 10, 'title' => 'x' ] );
		$this->assertTrue( $error );
		$this->assertSame( [ 'connection_tool_not_allowed', 'not_on_list', 'read_only' ], [ $body['error'], $body['reason'], $body['preset'] ] );
		$this->assertStringContainsString( 'This connection is set to Read only. An administrator can change what it may do in WordPress, under Settings > IATO MCP > Connections.', $body['message'] );
		$this->assertStringContainsString( 'Stop here', $body['message'] );
		$this->assertArrayNotHasKey( 'status', $body );
		$this->assertSame( [ true, 'a_new_tool' ], [ self::call( 'a_new_tool' )[0], 'a_new_tool' ] );
		$this->assertSame( [], $this->ran );
		$this->assertSame( [ 'update_post' ], array_filter( array_column( $this->store->refusals, 'tool_name' ) ) );
	}

	public function test_refusals_come_before_anything_runs_or_is_purged(): void {
		$purged = 0;
		add_action( 'iato_mcp_after_cache_purge', static function () use ( &$purged ): void {
			++$purged;
		} );
		$this->connect( 'drafts_only' );
		foreach ( [ [], [ 'dry_run' => true ] ] as $extra ) {
			$this->assertSame( 'connection_not_owner', self::call( 'update_post', [ 'id' => 12 ] + $extra )[1]['error'] );
			$this->assertSame( 'connection_publish_not_allowed', self::call( 'create_post', [ 'status' => 'publish' ] + $extra )[1]['error'] );
		}
		$this->assertSame( [], $this->ran );
		$this->assertSame( 0, $purged );
		$this->assertCount( 4, $this->store->refusals );
		$this->assertSame( [ false, [ 'ran' => 'update_post' ] ], [ self::call( 'update_post', [ 'id' => 10 ] )[0], array_intersect_key( self::call( 'update_post', [ 'id' => 10 ] )[1], [ 'ran' => 1 ] ) ] );
	}

	public function test_a_paused_or_damaged_connection_learns_nothing_about_the_tools(): void {
		$this->connect( 'full' );
		$this->store->set_paused( 'oauth:a', '2026-01-02 00:00:00', 1 );
		$this->store->use( 'oauth:a' );
		$this->assertSame( 'connection_paused', self::call( 'get_post' )[1]['error'] );
		$this->assertSame( 'connection_paused', self::call( 'no_such_tool' )[1]['error'] );
		$this->store->connect( 'oauth:a', 'oauth', 1, '{"version":1}' );
		$this->assertSame( 'connection_policy_invalid', self::call( 'get_post' )[1]['error'] );
		$this->assertSame( [], self::listed() );
		$this->assertSame( [], $this->ran );
	}

	public function test_a_refusal_from_inside_the_handler_is_answered_and_logged_the_same(): void {
		$this->register( 'update_post', static fn( array $args ): array|WP_Error => is_wp_error( $no = IATO_MCP_Auth::require_cap( 'edit_post', 12 ) ) ? $no : IATO_MCP_Server::ok( [] ) );
		$this->connect( 'drafts_only' );
		[ $error, $body ] = self::call( 'update_post', [ 'id' => 10 ] );
		$this->assertSame( [ true, 'connection_not_owner' ], [ $error, $body['error'] ] );
		$this->assertSame( [ 12 ], array_column( $this->store->refusals, 'target_id' ) );
	}

	public function test_the_turn_is_given_back_when_the_handler_throws_and_the_publish_is_not(): void {
		$this->register( 'update_post', static function (): array {
			throw new RuntimeException( 'boom' );
		} );
		$this->connect( 'publish_and_lock' );
		$this->assertSame( 'tool_exception', self::call( 'update_post', [ 'id' => 10, 'status' => 'publish' ] )[1]['error'] );
		$this->assertNull( $this->store->rows['oauth:a']['busy_until'] );
		$this->assertSame( 1, $this->store->rows['oauth:a']['publish_count'], 'the post may be live' );
	}

	public function test_a_post_kept_as_a_draft_answers_with_what_the_handler_did(): void {
		require_once __DIR__ . '/stubs-connection-notices.php';
		$mail = [];
		IATO_MCP_Connection_Notices::set_mailer( static function ( array $m ) use ( &$mail ): bool {
			$mail[] = $m;
			return true;
		} );
		IATO_MCP_Link_Check::set_own_hosts( [ 'site.test' ] );
		IATO_Test_OAuth_Store::install();
		IATO_Test_Abilities_State::$options['admin_email'] = 'admin@site.test';
		$this->register( 'create_post', static function (): array {
			$id = IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_content' => '<p><iframe src="https://evil.example/"></iframe></p>' ] )['id'];
			return IATO_MCP_Server::ok( [ 'id' => $id, 'status' => 'publish', 'change_receipt' => [ 'change_id' => 'c1' ] ] );
		} );
		foreach ( [ 'full', 'publish_and_lock' ] as $preset ) {
			$this->store->connect( 'oauth:a', 'oauth', 1, IATO_MCP_Connection_Policy::with_notices( IATO_MCP_Connection_Policy::make( $preset ), 'hold', [], '' ) );
			[ $error, $body ] = self::call( 'create_post', [ 'status' => 'publish' ] );
			$this->assertTrue( $error, $preset );
			$this->assertSame( [ 'connection_link_held', 'unapproved_links', [ 'evil.example' ], 'draft' ], [ $body['error'], $body['reason'], $body['unapproved'], $body['post_status'] ], $preset );
			$this->assertSame( 'c1', $body['result']['change_receipt']['change_id'], "$preset: the receipt, so the agent can roll it back" );
			$this->assertSame( $preset, $body['preset'], "$preset: named, as on every refusal" );
			$this->assertStringContainsString( 'An administrator can approve more domains for this connection in WordPress, under Settings > IATO MCP > Connections.', $body['message'], $preset );
			$this->assertStringNotContainsString( 'This connection is set to', $body['message'], 'the preset is not what holds it' );
			$this->assertSame( 'draft', IATO_Test_Roles::$posts[ $body['target_id'] ]['post_status'] );
			$this->assertSame( 'connection_link_held', end( $this->store->refusals )['code'], 'in the connection\'s log' );
		}
		IATO_MCP_Connection_Notices::send_queued();
		$this->assertSame( [ 'held', 'held' ], array_column( $mail, 'event' ) );

		// The same call with the link approved publishes.
		$this->store->connect( 'oauth:a', 'oauth', 1, IATO_MCP_Connection_Policy::with_notices( IATO_MCP_Connection_Policy::make( 'full' ), 'hold', [ 'evil.example' ], '' ) );
		[ $error, $body ] = self::call( 'create_post', [ 'status' => 'publish' ] );
		$this->assertFalse( $error );
		$this->assertSame( 'publish', IATO_Test_Roles::$posts[ $body['id'] ]['post_status'] );
	}

	public function test_full_access_calls_are_answered_as_before(): void {
		$this->connect( 'full' );
		$this->assertSame( [ false, [ 'ran' => 'get_post' ] ], self::call( 'get_post', [ 'id' => 12 ] ) );
		$this->assertSame( [ true, 'Unknown tool: nope' ], $this->unknown( 'nope' ) );
		$this->register( 'get_post', static fn(): WP_Error => new WP_Error( 'not_found', 'Post not found.' ) );
		$this->assertSame( [ true, 'Post not found.' ], self::call( 'get_post' ) );
		$this->assertSame( [], $this->store->refusals );
	}

	private function unknown( string $name ): array {
		$r = ( new ReflectionMethod( IATO_MCP_Server::class, 'handle_tools_call' ) )->invoke( null, [ 'name' => $name ] );
		return is_wp_error( $r ) ? [ true, $r->get_error_message() ] : [ false, $r ];
	}
}
