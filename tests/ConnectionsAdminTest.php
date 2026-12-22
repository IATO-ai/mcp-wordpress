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

	public function test_the_link_check_and_the_email_address(): void {
		$asked = self::form( [
			'preset'        => 'publish_and_lock',
			'shown_preset'  => 'publish_and_lock',
			'link_mode'     => 'hold',
			'domains'       => "News.Example.org, https://cdn.example.net/x.png\n  *.example.com \t\nbad..host\nnot a domain\n\nevil[.]example",
			'domains_found' => [ 'found.example', [ 'not', 'a', 'string' ] ],
			'notify_email'  => ' owner@example.com ',
		] );
		$this->assertSame( [ 'mode' => 'hold', 'domains' => [ '*.example.com', 'cdn.example.net', 'evil.example', 'found.example', 'news.example.org' ] ], $asked['policy']['links'] );
		$this->assertSame( 'owner@example.com', $asked['policy']['notify'] );
		$this->assertSame( [ 'bad..host', 'not a domain' ], $asked['refused_domains'], 'the administrator is told which were left out; a line with spaces is one entry' );
		$this->assertFalse( $asked['bad_email'] );
		$this->assertFalse( $asked['too_many_domains'] );
		$many = implode( "\n", array_map( static fn( int $i ): string => "host$i.example", range( 1, IATO_MCP_Link_Check::MAX_DOMAINS ) ) );
		$this->assertFalse( self::form( [ 'preset' => 'full', 'link_mode' => 'hold', 'domains' => $many . "\nHOST1.example" ] )['too_many_domains'], 'the same host twice is one' );
		$this->assertTrue( self::form( [ 'preset' => 'full', 'link_mode' => 'hold', 'domains' => $many . "\nmore.example" ] )['too_many_domains'] );
		$this->assertSame( $asked['policy'], IATO_MCP_Connection_Policy::parse( IATO_MCP_Connection_Policy::encode( $asked['policy'] ) ) );

		$bad = self::form( [ 'preset' => 'full', 'shown_preset' => 'full', 'tools' => IATO_MCP_Connection_Policy::known_tools(), 'link_mode' => 'off', 'domains' => '', 'notify_email' => 'nobody' ] );
		$this->assertTrue( $bad['bad_email'] );
		$this->assertSame( IATO_MCP_Connection_Policy::make( 'full' ), $bad['policy'], 'nothing stored for what is not used' );
		$current = IATO_MCP_Connection_Policy::with_notices( IATO_MCP_Connection_Policy::make( 'full' ), 'off', [], 'owner@example.com' );
		$kept    = IATO_MCP_Connections_Admin::policy_from_form( [ 'preset' => 'full', 'shown_preset' => 'full', 'link_mode' => 'off', 'domains' => '', 'notify_email' => 'owner@example' ], $current );
		$this->assertTrue( $kept['bad_email'] );
		$this->assertSame( 'owner@example.com', $kept['policy']['notify'], 'a mistyped address leaves the stored one' );
		$this->assertSame( 'off', self::form( [ 'preset' => 'full', 'shown_preset' => 'full', 'link_mode' => 'block' ] )['policy']['links']['mode'] ?? 'off', 'an unknown mode is off' );
	}

	public function test_a_form_without_the_link_fields_keeps_the_stored_ones(): void {
		$current = IATO_MCP_Connection_Policy::with_notices( IATO_MCP_Connection_Policy::make( 'drafts_only' ), 'notify', [ 'a.example' ], 'owner@example.com' );
		$kept    = IATO_MCP_Connections_Admin::policy_from_form( [ 'preset' => 'publish_and_lock', 'shown_preset' => 'drafts_only' ], $current )['policy'];
		$this->assertSame( [ 'publish_and_lock', 'notify', [ 'a.example' ], 'owner@example.com' ], [ $kept['preset'], $kept['links']['mode'], $kept['links']['domains'], $kept['notify'] ] );
		$this->assertArrayNotHasKey( 'links', self::form( [ 'preset' => 'drafts_only', 'shown_preset' => 'drafts_only' ] )['policy'], 'a new connection starts without' );
	}

	public function test_the_scan_counts_the_posts_that_link_to_each_domain(): void {
		require_once __DIR__ . '/stubs-link-check.php';
		$store            = IATO_Test_Connection_Store::install( false );
		$store->published = [ 3, 5, 7, 9 ];
		IATO_MCP_Link_Check::set_own_hosts( [ 'site.test' ] );
		IATO_Test_Link_WP::$posts = [
			3 => (object) [ 'ID' => 3, 'post_content' => '<a href="https://a.example/1">x</a> <a href="https://a.example/2">y</a> <img src="//b.example/i.png">', 'post_excerpt' => '' ],
			5 => (object) [ 'ID' => 5, 'post_content' => '<a href="https://a.example/">x</a> <a href="/about/">own</a> <a href="https://site.test/">own</a>', 'post_excerpt' => '' ],
			7 => (object) [ 'ID' => 7, 'post_content' => '<a href="javascript:alert(1)">x</a>', 'post_excerpt' => '' ],
			9 => (object) [ 'ID' => 9, 'post_content' => '', 'post_excerpt' => '' ],
		];
		$first = IATO_MCP_Connections_Admin::scan( 0, 3 );
		$this->assertSame( [ 'hosts' => [ 'a.example' => 2, 'b.example' => 1 ], 'unreadable' => 1, 'scanned' => 3, 'next' => 7 ], $first, 'a domain counts once per post' );
		$this->assertSame( [ 'hosts' => [], 'unreadable' => 0, 'scanned' => 1, 'next' => 0 ], IATO_MCP_Connections_Admin::scan( 7, 3 ), 'the last batch says there is no next' );
	}

	public function test_the_warning_before_a_connection_ends(): void {
		$now = 1800000000;
		$day = 86400;
		foreach ( [ [ 0, false ], [ $now + 15 * $day, false ], [ $now + 14 * $day, true ], [ $now + $day, true ], [ $now - $day, true ] ] as [ $ends, $soon ] ) {
			$this->assertSame( $soon, IATO_MCP_Connections_Admin::ends_soon( [ 'ends' => $ends ], $now ) );
		}
	}

	public function test_the_count_leaves_out_the_iato_tools_without_an_api_key(): void {
		require_once IATO_MCP_DIR . 'includes/tools-selection.php';
		if ( ! function_exists( '_n' ) ) {
			function _n( string $single, string $plural, int $n, string $domain = 'default' ): string { // phpcs:ignore
				return 1 === $n ? $single : $plural;
			}
		}
		$count = static function ( string $preset ): int {
			$html = ( new ReflectionMethod( IATO_MCP_Connections_Admin::class, 'preset_html' ) )->invoke( null, [ 'policy' => IATO_MCP_Connection_Policy::make( $preset ) ] );
			return preg_match( '/(\d+) tools?/', $html, $m ) ? (int) $m[1] : -1;
		};
		$bridge = iato_mcp_bridge_tool_names();
		$this->assertCount( 12, $bridge );
		$this->assertFalse( IATO_MCP_Connections_Admin::site_offers( 'get_iato_sitemap' ), 'no key' );
		$this->assertTrue( IATO_MCP_Connections_Admin::site_offers( 'get_post' ) );
		$without = $count( 'full' );

		IATO_Test_Abilities_State::$options['iato_mcp_api_key'] = 'key';
		$this->assertTrue( IATO_MCP_Connections_Admin::site_offers( 'get_iato_sitemap' ), 'with a key' );
		$this->assertSame( $without + 12, $count( 'full' ), 'Full access counts the 12 IATO tools only with a key' );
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
		$this->assertSame( 1, $list['oauth:g1']['approved_by'], 'acts as its approver' );
		$this->assertSame( 5, $list['app:abc']['approved_by'] );
	}

	public function test_a_connection_for_another_user_names_its_approver(): void {
		$store = IATO_Test_Connection_Store::install( false );
		$oauth = IATO_Test_OAuth_Store::install();
		IATO_MCP_OAuth::register_response( [ 'client_name' => 'Claude', 'redirect_uris' => [ 'https://claude.ai/cb' ] ], '203.0.113.9', time() );
		$client = array_key_first( $oauth->clients );
		$now    = IATO_MCP_OAuth::ts( time() );
		$oauth->insert_grant( [ 'grant_id' => 'g2', 'client_id' => $client, 'user_id' => 5, 'approved_by' => 1, 'redirect_uri' => 'x', 'granted_at' => $now ] );
		$oauth->insert_token( [ 'kind' => 'refresh', 'token_hash' => 'h2', 'grant_id' => 'g2', 'client_id' => $client, 'user_id' => 5, 'created_at' => $now, 'expires_at' => IATO_MCP_OAuth::ts( time() + 86400 ) ] );
		$store->rows = [ 'oauth:g2' => IATO_Test_Connection_Store::row( 'oauth:g2', 'oauth', 5, IATO_MCP_Connection_Policy::make( 'drafts_only' ) ) ];
		$list = IATO_MCP_Connections_Admin::connections();
		$this->assertSame( [ 5, 1 ], [ $list['oauth:g2']['user_id'], $list['oauth:g2']['approved_by'] ] );
	}

	public function test_a_connection_that_will_stop_says_why(): void {
		IATO_Test_Auth_State::$users = [
			1 => [ 'login' => 'admin', 'caps' => [ 'read' => true, 'edit_posts' => true, 'manage_options' => true ], 'exists' => true ],
			5 => [ 'login' => 'author', 'caps' => [ 'read' => true, 'edit_posts' => true ], 'exists' => true ],
		];
		$problem = static fn( string $kind, int $user, int $approver ): string => IATO_MCP_Connections_Admin::users_problem( [ 'kind' => $kind, 'user_id' => $user, 'approved_by' => $approver ] );
		$this->assertSame( '', $problem( 'oauth', 1, 1 ) );
		$this->assertSame( '', $problem( 'oauth', 5, 1 ) );
		$this->assertSame( '', $problem( 'app', 42, 42 ), 'only OAuth connections are checked here' );
		$this->assertStringContainsString( 'the user it acts as no longer exists', $problem( 'oauth', 42, 1 ) );
		$this->assertStringContainsString( 'the administrator who approved it no longer exists', $problem( 'oauth', 5, 42 ) );
		$this->assertStringContainsString( 'the administrator who approved it no longer exists', $problem( 'oauth', 42, 42 ) );
		$this->assertStringContainsString( 'is no longer an administrator', $problem( 'oauth', 1, 5 ) );
		$this->assertStringContainsString( 'is no longer an administrator', $problem( 'oauth', 5, 5 ), 'acting as itself, an author never qualified' );
		IATO_Test_Auth_State::$users[5]['caps']['manage_options'] = true;
		$this->assertStringContainsString( 'the user it acts as has been made an administrator', $problem( 'oauth', 5, 1 ) );
		IATO_Test_Auth_State::$users[5]['caps']['manage_options'] = false;
		IATO_Test_Auth_State::$users[5]['caps']['edit_posts'] = false;
		$this->assertStringContainsString( 'the user it acts as can no longer edit posts', $problem( 'oauth', 5, 1 ) );
		$this->assertStringStartsWith( 'Stops on its next request', $problem( 'oauth', 5, 1 ) );
	}
}
