<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** 1.23.0: what the Connections tab lists, and what its form can ask for. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ConnectionsAdminTest extends TestCase {

	protected function setUp(): void {
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
		require_once IATO_MCP_DIR . 'includes/class-meta-policy.php';
		IATO_Test_Abilities_State::reset();
		IATO_Test_Auth_State::reset();
	}

	private static function form( array $post ): array {
		return IATO_MCP_Connections_Admin::policy_from_form( $post );
	}

	public function test_tools_ticked_for_the_preset_on_screen(): void {
		$policy = self::form( [ 'preset' => 'drafts_only', 'shown_preset' => 'drafts_only', 'tools' => [ 'get_post', 'update_elementor_data', 'rollback', 'made_up', [ 'x' ] ], 'meta_keys' => '' ] )['policy'];
		$this->assertSame( [ 'get_post', 'update_elementor_data' ], $policy['tools'], 'one it cannot have is dropped whatever the browser sent' );
		$this->assertSame( [], self::form( [ 'preset' => 'drafts_only', 'shown_preset' => 'drafts_only' ] )['policy']['tools'], 'none ticked' );
	}

	public function test_full_access_keeps_what_was_unticked(): void {
		$known  = IATO_MCP_Connection_Policy::known_tools();
		$policy = self::form( [ 'preset' => 'full', 'shown_preset' => 'full', 'tools' => array_values( array_diff( $known, [ 'rollback' ] ) ) ] )['policy'];
		$this->assertSame( [ 'rollback' ], $policy['tools_off'] );
	}

	public function test_another_preset_starts_with_its_own_tools(): void {
		$policy = self::form( [ 'preset' => 'read_only', 'shown_preset' => 'full', 'tools' => [ 'update_post' ] ] )['policy'];
		$this->assertSame( IATO_MCP_Connection_Policy::make( 'read_only' ), $policy );
		// Full access from a limited preset: the tools that were not ticked there are not switched off here.
		$this->assertSame( [], self::form( [ 'preset' => 'full', 'shown_preset' => 'drafts_only', 'tools' => [ 'get_post' ] ] )['policy']['tools_off'] );
		foreach ( [ [], [ 'preset' => 'FULL' ], [ 'preset' => [ 'full' ] ], [ 'preset' => '' ] ] as $odd ) {
			$this->assertSame( 'drafts_only', self::form( $odd )['policy']['preset'], (string) json_encode( $odd ) );
		}
	}

	public function test_the_limit_and_the_meta_keys(): void {
		$asked = self::form( [ 'preset' => 'publish_and_lock', 'shown_preset' => 'publish_and_lock', 'daily_limit' => '7', 'meta_keys' => " subtitle \r\n\r\n_yoast_wpseo_primary_category\n_iato_mcp_connection\n_elementor_data\nmy_api_key\ncaf" . chr( 195 ) . chr( 169 ) . "\na\\b\n" . str_repeat( 'x', 300 ) ] );
		$this->assertSame( 7, $asked['policy']['daily_limit'] );
		$this->assertSame( [ 'subtitle', '_yoast_wpseo_primary_category' ], $asked['policy']['meta_keys'] );
		$this->assertCount( 6, $asked['refused_keys'], 'the administrator is told which were left out' );
		$this->assertSame( [], self::form( [ 'preset' => 'drafts_only', 'shown_preset' => 'drafts_only', 'meta_keys' => '' ] )['policy']['meta_keys'], 'an emptied list stays empty' );
		$this->assertSame( [ '_yoast_wpseo_primary_category' ], self::form( [ 'preset' => 'drafts_only', 'shown_preset' => 'read_only' ] )['policy']['meta_keys'] );
		$this->assertSame( 1, self::form( [ 'preset' => 'publish_and_lock', 'shown_preset' => 'publish_and_lock', 'daily_limit' => 'lots' ] )['policy']['daily_limit'] );
	}

	public function test_the_warning_before_a_connection_ends(): void {
		$now = 1800000000;
		$day = 86400;
		foreach ( [ [ 0, false ], [ $now + 15 * $day, false ], [ $now + 14 * $day, true ], [ $now + $day, true ], [ $now - $day, true ] ] as [ $ends, $soon ] ) {
			$this->assertSame( $soon, IATO_MCP_Connections_Admin::ends_soon( [ 'ends' => $ends ], $now ) );
		}
	}

	public function test_the_warning_says_what_the_approval_screen_will_start_on(): void {
		require_once __DIR__ . '/stubs-connection-policy.php'; // wp_date()
		$warn = static fn( ?array $policy ): string => ( new ReflectionMethod( IATO_MCP_Connections_Admin::class, 'end_warning' ) )->invoke( null, [ 'name' => 'Claude', 'label' => '', 'ends' => 1800000000, 'policy' => $policy ] );
		foreach ( [ 'read_only' => 'Read only', 'drafts_only' => 'Drafts only', 'publish_and_lock' => 'Publish and lock' ] as $preset => $name ) {
			$text = $warn( IATO_MCP_Connection_Policy::make( $preset ) );
			$this->assertStringContainsString( "the approval screen starts on $name, this connection's preset", $text, $preset );
			$this->assertStringContainsString( 'Otherwise it starts on Full access for Claude and ChatGPT and on Drafts only for other apps.', $text, $preset );
		}
		foreach ( [ IATO_MCP_Connection_Policy::make( 'full' ), null ] as $policy ) {
			$text = $warn( $policy );
			$this->assertStringContainsString( 'For Claude and ChatGPT the approval screen starts on Full access, and other apps start on Drafts only until you choose.', $text );
			$this->assertStringNotContainsString( "this connection's preset", $text );
		}
	}

	public function test_every_credential_is_listed_with_what_it_may_do(): void {
		$store = IATO_Test_Connection_Store::install( false );
		$oauth = IATO_Test_OAuth_Store::install();
		IATO_MCP_OAuth::register_response( [ 'client_name' => 'Claude', 'redirect_uris' => [ 'https://claude.ai/cb' ] ], '203.0.113.9', time() );
		$client = array_key_first( $oauth->clients );
		$now    = IATO_MCP_OAuth::ts( time() );
		$oauth->insert_grant( [ 'grant_id' => 'g1', 'client_id' => $client, 'user_id' => 1, 'redirect_uri' => 'x', 'granted_at' => $now, 'label' => 'agent' ] );
		$oauth->insert_token( [ 'kind' => 'refresh', 'token_hash' => 'h', 'grant_id' => 'g1', 'client_id' => $client, 'user_id' => 1, 'created_at' => $now, 'expires_at' => IATO_MCP_OAuth::ts( time() + 86400 ) ] );
		$store->passwords = [ [ 'uuid' => 'ABC', 'name' => 'Phone', 'user_id' => 5, 'created' => 1700000000, 'last_used' => 1700000001 ] ];
		$store->rows      = [
			'site_key' => IATO_Test_Connection_Store::row( 'site_key', 'site_key', 1, '{' ),
			'oauth:g1' => IATO_Test_Connection_Store::row( 'oauth:g1', 'oauth', 1, IATO_MCP_Connection_Policy::make( 'publish_and_lock' ) ),
		];
		$list = IATO_MCP_Connections_Admin::connections();
		$this->assertSame( [ 'site_key', 'oauth:g1', 'app:abc' ], array_keys( $list ) );
		$this->assertSame( 'damaged', $list['site_key']['problem'] );
		$this->assertSame( [ 'Claude', 'agent', 'publish_and_lock' ], [ $list['oauth:g1']['name'], $list['oauth:g1']['label'], $list['oauth:g1']['policy']['preset'] ] );
		$this->assertEqualsWithDelta( time() + 180 * 86400, $list['oauth:g1']['ends'], 5 );
		$this->assertSame( [ 'Phone', 'no_preset', 0, '' ], [ $list['app:abc']['name'], $list['app:abc']['problem'], $list['app:abc']['ends'], $list['app:abc']['last_used'] ], 'use elsewhere is not use here' );
	}
}
