<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * 1.25.0: a connection's approved domains, its link check (off, notify, hold) and its
 * emails. The addresses themselves are LinkCheckTest's.
 *
 * Posts are saved through IATO_Test_Notices_WP::save(), which runs the plugin's hooks
 * the way wp_insert_post() does. Mail goes to a test mailer: queued mail is sent by
 * calling send_queued(), as the end of the request would.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ConnectionLinksTest extends TestCase {

	private const ME = 'oauth:a';

	private IATO_Test_Connection_Store $store;

	/** @var list<array> */
	private array $mail = [];

	private bool $mail_works = true;

	protected function setUp(): void {
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
		require_once __DIR__ . '/stubs-connection-notices.php';
		require_once IATO_MCP_DIR . 'includes/class-meta-policy.php';
		IATO_Test_Abilities_State::reset();
		IATO_Test_Auth_State::reset();
		IATO_Test_Auth_State::$current_user_id = 1;
		IATO_Test_Roles::$users                = [ 1 => 'administrator' ];
		IATO_Test_Roles::$posts                = [];
		IATO_Test_Notices_WP::reset();
		IATO_Test_Abilities_State::$options = [ 'admin_email' => 'admin@site.test', 'blogname' => 'Site &amp; Co' ];
		$ref = new ReflectionClass( IATO_MCP_Auth::class );
		$ref->getProperty( 'authenticated' )->setValue( null, true );
		$ref->getProperty( 'authenticated_user' )->setValue( null, new WP_User( 1 ) );
		$ref->getProperty( 'site_key_full_access' )->setValue( null, false );
		$this->store = IATO_Test_Connection_Store::install( false );
		IATO_Test_OAuth_Store::install();
		IATO_MCP_Connection_Policy::set_sleeper( static function (): void {} );
		IATO_MCP_Link_Check::set_own_hosts( [ 'site.test' ] );
		IATO_MCP_Connection_Notices::set_mailer( function ( array $mail ): bool {
			$this->mail[] = $mail;
			return $this->mail_works;
		} );
	}

	/** Be a connection with this preset, link check, domains and address. */
	private function connect( string $preset, string $mode = 'off', array $domains = [], string $address = '' ): void {
		$this->store->connect( self::ME, 'oauth', 1, IATO_MCP_Connection_Policy::with_notices( IATO_MCP_Connection_Policy::make( $preset ), $mode, $domains, $address ) );
	}

	/** One call: begin, the handler's saves, end. Returns the call's answer when the link check replaced it. */
	private static function call( string $tool, array $args, callable $handler ): ?WP_Error {
		$refusal = IATO_MCP_Connection_Policy::begin_call( $tool, $args );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$handler();
		return IATO_MCP_Connection_Policy::end_call( true );
	}

	/** The mail the end of the request sends. */
	private function sent(): array {
		IATO_MCP_Connection_Notices::send_queued();
		$mail       = $this->mail;
		$this->mail = [];
		return $mail;
	}

	private static function post_status( int $id ): string {
		return IATO_Test_Roles::$posts[ $id ]['post_status'];
	}

	// ── The policy ────────────────────────────────────────────────────────

	public function test_a_policy_that_uses_neither_reads_as_before(): void {
		$plain = IATO_MCP_Connection_Policy::make( 'full' );
		$this->assertSame( $plain, IATO_MCP_Connection_Policy::with_notices( $plain, 'off', [], '' ) );
		$this->assertSame( $plain, IATO_MCP_Connection_Policy::with_notices( $plain + [ 'links' => [ 'mode' => 'hold', 'domains' => [ 'a.example' ] ], 'notify' => 'x@site.test' ], 'off', [], '' ), 'turning both off removes them' );
		$this->assertSame( 'off', IATO_MCP_Connection_Policy::link_mode( $plain ) );
		$this->assertSame( [], IATO_MCP_Connection_Policy::approved_domains( $plain ) );
		$this->assertSame( '', IATO_MCP_Connection_Policy::notify_address( $plain ) );
	}

	public function test_what_is_stored_for_the_link_check(): void {
		$policy = IATO_MCP_Connection_Policy::with_notices(
			IATO_MCP_Connection_Policy::make( 'publish_and_lock' ),
			'hold',
			[ 'https://News.Example.org/story?id=1', 'news.example.org', '*.Example.net', 'not a host', '*.com', 'a*.example', 7 ],
			' owner@example.com '
		);
		$this->assertSame( [ 'mode' => 'hold', 'domains' => [ '*.example.net', 'news.example.org' ] ], $policy['links'], 'hosts only, lower case, once, sorted' );
		$this->assertSame( 'owner@example.com', $policy['notify'] );
		$this->assertSame( $policy, IATO_MCP_Connection_Policy::parse( IATO_MCP_Connection_Policy::encode( $policy ) ) );
		$this->assertSame( [ 'mode' => 'off', 'domains' => [ 'a.example' ] ], IATO_MCP_Connection_Policy::with_notices( $policy, 'off', [ 'a.example' ], '' )['links'], 'a list kept with the check off' );
		$this->assertArrayNotHasKey( 'notify', IATO_MCP_Connection_Policy::with_notices( $policy, 'hold', [], 'not an address' ) );
		$this->assertSame( 'off', IATO_MCP_Connection_Policy::with_notices( $policy, 'HOLD', [ 'a.example' ], '' )['links']['mode'], 'an unknown mode is off' );
		$many = array_map( static fn( int $i ): string => "host$i.example", range( 1, IATO_MCP_Link_Check::MAX_DOMAINS + 10 ) );
		$this->assertCount( IATO_MCP_Link_Check::MAX_DOMAINS, IATO_MCP_Connection_Policy::with_notices( $policy, 'hold', $many, '' )['links']['domains'] );
	}

	/** @return array<string,array{0:string}> */
	public static function damaged_notices(): array {
		$base = '"version":1,"preset":"full","tools_off":[]';
		return [
			'links not an object'     => [ '{' . $base . ',"links":"hold"}' ],
			'unknown mode'            => [ '{' . $base . ',"links":{"mode":"block","domains":[]}}' ],
			'no domains'              => [ '{' . $base . ',"links":{"mode":"hold"}}' ],
			'domains not a list'      => [ '{' . $base . ',"links":{"mode":"hold","domains":{"a":"a.example"}}}' ],
			'a domain not a string'   => [ '{' . $base . ',"links":{"mode":"hold","domains":[1]}}' ],
			'a domain not as stored'  => [ '{' . $base . ',"links":{"mode":"hold","domains":["A.example"]}}' ],
			'a domain that is a URL'  => [ '{' . $base . ',"links":{"mode":"hold","domains":["https://a.example/"]}}' ],
			'a wildcard on a TLD'     => [ '{' . $base . ',"links":{"mode":"hold","domains":["*.com"]}}' ],
			'notify not an address'   => [ '{' . $base . ',"notify":"someone"}' ],
			'notify not a string'     => [ '{' . $base . ',"notify":["a@b.example"]}' ],
		];
	}

	#[DataProvider( 'damaged_notices' )]
	public function test_a_link_check_that_cannot_be_read_allows_nothing( string $json ): void {
		$this->assertInstanceOf( WP_Error::class, IATO_MCP_Connection_Policy::parse( $json ) );
	}

	public function test_too_many_domains_is_damaged(): void {
		$domains = array_map( static fn( int $i ): string => "host$i.example", range( 1, IATO_MCP_Link_Check::MAX_DOMAINS + 1 ) );
		$this->assertInstanceOf( WP_Error::class, IATO_MCP_Connection_Policy::parse( (string) json_encode( [ 'version' => 1, 'preset' => 'full', 'tools_off' => [], 'links' => [ 'mode' => 'hold', 'domains' => $domains ] ] ) ) );
	}

	// ── Hold ──────────────────────────────────────────────────────────────

	public function test_hold_keeps_a_new_post_as_a_draft_and_emails_the_addresses(): void {
		$this->connect( 'full', 'hold', [ 'news.example.org' ] );
		$saved = null;
		$held  = self::call( 'create_post', [ 'status' => 'publish' ], static function () use ( &$saved ): void {
			$saved = IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_title' => 'Hi', 'post_content' => '<p>See <a href="https://news.example.org/a">this</a> and <iframe src="//evil.example/x"></iframe></p>' ] );
		} );
		$id = $saved['id'];
		$this->assertSame( 'draft', self::post_status( $id ), 'never live' );
		$this->assertSame( '0000-00-00 00:00:00', $saved['data']['post_date_gmt'], 'its date goes on floating' );
		$this->assertSame( [], $this->store->rows[ self::ME ]['publish_day'] ? [ 'x' ] : [] );

		$this->assertInstanceOf( WP_Error::class, $held );
		$this->assertSame( 'connection_link_held', $held->get_error_code() );
		$data = $held->get_error_data();
		$this->assertSame( [ 'unapproved_links', $id, [ $id ], 'draft', [ 'evil.example' ] ], [ $data['reason'], $data['target_id'], $data['post_ids'], $data['post_status'], $data['unapproved'] ] );
		$this->assertArrayNotHasKey( 'dry_run', $data );
		$this->assertStringContainsString( "Post $id was saved as a draft and not published", $held->get_error_message() );
		$this->assertStringContainsString( 'Do not try to publish it another way', $held->get_error_message() );

		$mail = $this->sent();
		$this->assertCount( 1, $mail );
		$this->assertSame( [ 'admin@site.test', 'held' ], [ $mail[0]['to'], $mail[0]['event'] ], 'the site\'s address, when the connection has none' );
		$this->assertStringContainsString( 'was kept as a draft', $mail[0]['subject'] );
		$this->assertStringStartsWith( '[Site & Co]', $mail[0]['subject'] );
		$this->assertStringContainsString( 'evil[.]example  //evil[.]example/x', $mail[0]['body'], 'written so it is no link' );
		$this->assertStringNotContainsString( 'evil.example', $mail[0]['body'] );
		$this->assertStringNotContainsString( 'news[.]example', $mail[0]['body'], 'approved addresses are not listed' );
		$this->assertStringContainsString( 'post.php?post=' . $id . '&action=edit', $mail[0]['body'] );
		$this->assertStringNotContainsString( '<iframe', $mail[0]['body'], 'never the content' );
	}

	public function test_hold_lets_approved_and_own_addresses_through(): void {
		$this->connect( 'full', 'hold', [ 'news.example.org', '*.example.net' ], 'owner@example.com' );
		$saved = null;
		$held  = self::call( 'create_post', [ 'status' => 'publish' ], static function () use ( &$saved ): void {
			$saved = IATO_Test_Notices_WP::save( [
				'post_status'  => 'publish',
				'post_title'   => 'Fine',
				'post_content' => '<a href="https://news.example.org/x">a</a> <img src="https://cdn.example.net/i.png"> <a href="/about/">b</a> <a href="https://site.test/x">c</a> <a href="mailto:a@b.example">d</a> <a href="#top">e</a>',
			] );
		} );
		$this->assertNull( $held );
		$this->assertSame( 'publish', self::post_status( $saved['id'] ) );
		$mail = $this->sent();
		$this->assertCount( 1, $mail, 'a connection with an address hears about every publish' );
		$this->assertSame( [ 'owner@example.com', 'published' ], [ $mail[0]['to'], $mail[0]['event'] ] );
		$this->assertStringContainsString( '"Fine"', $mail[0]['subject'] );
		$this->assertStringNotContainsString( 'not approved', $mail[0]['body'] );
	}

	public function test_a_subdomain_wildcard_is_not_the_domain_itself(): void {
		$this->connect( 'full', 'hold', [ '*.example.net' ] );
		$held = self::call( 'create_post', [ 'status' => 'publish' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_content' => '<a href="https://example.net/">a</a> <a href="https://example.net.attacker.example/">b</a>' ] );
		} );
		$this->assertSame( [ 'example.net', 'example.net.attacker.example' ], $held->get_error_data()['unapproved'] );
	}

	public function test_hold_reads_the_text_as_given_too(): void {
		// keeping_post_columns() puts the given text back after this filter, so what
		// WordPress's own filters took out is stored after all.
		$this->connect( 'full', 'hold' );
		$saved = null;
		$held  = self::call( 'update_post', [ 'id' => 10, 'status' => 'publish' ], static function () use ( &$saved ): void {
			IATO_Test_Policy_WP::add_post( 10, 1, 'draft', [ 'post_content' => '', 'post_date_gmt' => '0000-00-00 00:00:00' ] );
			$saved = IATO_Test_Notices_WP::save(
				[ 'ID' => 10, 'post_status' => 'publish', 'post_content' => '<p>Hello</p>' ],
				[ 'ID' => 10, 'post_status' => 'publish', 'post_content' => '<p>Hello</p><iframe src="https://evil.example/"></iframe>' ]
			);
		} );
		$this->assertSame( 'draft', self::post_status( 10 ) );
		$this->assertSame( [ 'evil.example' ], $held->get_error_data()['unapproved'] );
		$this->assertSame( '0000-00-00 00:00:00', $saved['data']['post_date_gmt'] );
	}

	public function test_a_held_draft_keeps_a_date_of_its_own(): void {
		$this->connect( 'full', 'hold' );
		IATO_Test_Policy_WP::add_post( 11, 1, 'draft', [ 'post_date_gmt' => '2026-03-01 09:00:00' ] );
		$saved = null;
		self::call( 'update_post', [ 'id' => 11, 'status' => 'publish' ], static function () use ( &$saved ): void {
			$saved = IATO_Test_Notices_WP::save( [ 'ID' => 11, 'post_status' => 'publish', 'post_content' => '<a href="https://evil.example/">x</a>' ] );
		} );
		$this->assertSame( '2026-03-01 09:00:00', $saved['data']['post_date_gmt'] );
	}

	public function test_a_post_that_is_live_already_is_not_checked(): void {
		$this->connect( 'full', 'hold' );
		IATO_Test_Policy_WP::add_post( 12, 1, 'publish' );
		$held = self::call( 'update_post', [ 'id' => 12, 'content' => 'x' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'ID' => 12, 'post_status' => 'publish', 'post_content' => '<a href="https://evil.example/">x</a>' ] );
		} );
		$this->assertNull( $held );
		$this->assertSame( 'publish', self::post_status( 12 ) );
		$this->assertSame( [], $this->sent() );
	}

	/** A scheduled post goes live later with no call to check it, so edits to it are checked. */
	public function test_a_scheduled_post_is_checked_when_it_is_edited(): void {
		$this->connect( 'full', 'hold' );
		IATO_Test_Policy_WP::add_post( 21, 1, 'future', [ 'post_date_gmt' => '2099-01-01 09:00:00' ] );
		$saved = null;
		$held  = self::call( 'update_post', [ 'id' => 21, 'content' => 'x' ], static function () use ( &$saved ): void {
			$saved = IATO_Test_Notices_WP::save( [ 'ID' => 21, 'post_status' => 'future', 'post_content' => '<a href="https://evil.example/">x</a>' ] );
		} );
		$this->assertSame( 'connection_link_held', $held->get_error_code() );
		$this->assertSame( 'draft', self::post_status( 21 ) );
		$this->assertSame( '2099-01-01 09:00:00', $saved['data']['post_date_gmt'], 'its date stays' );
	}

	public function test_a_private_post_made_public_is_checked(): void {
		$this->connect( 'full', 'hold' );
		IATO_Test_Policy_WP::add_post( 26, 1, 'private' );
		$held = self::call( 'update_post', [ 'id' => 26, 'status' => 'publish' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'ID' => 26, 'post_status' => 'publish', 'post_content' => '<a href="https://evil.example/">x</a>' ] );
		} );
		$this->assertSame( 'connection_link_held', $held->get_error_code() );
		$this->assertSame( 'draft', self::post_status( 26 ) );
	}

	public function test_a_scheduled_post_is_checked_when_it_goes_live(): void {
		$this->connect( 'full', 'hold', [], 'owner@example.com' );
		IATO_Test_Policy_WP::add_post( 22, 1, 'future', [ 'post_date_gmt' => '2020-01-01 00:00:00', 'post_content' => '<img src="https://evil.example/i.png">', 'post_title' => 'Later' ] );
		$this->store->note_object( 22, self::ME, 'post', '2020-01-01 00:00:00' );
		IATO_MCP_Connection_Policy::check_scheduled( 22 );
		$this->assertSame( 'draft', self::post_status( 22 ), 'before WordPress publishes it' );
		$this->assertSame( [ [ 'ID' => 22, 'post_status' => 'draft' ] ], IATO_Test_Notices_WP::$updates );
		$mail = $this->sent();
		$this->assertSame( [ 'held' ], array_column( $mail, 'event' ) );
		$this->assertSame( 'owner@example.com', $mail[0]['to'] );
		$this->assertStringContainsString( 'scheduled was due to go live', $mail[0]['body'] );
		$this->assertStringContainsString( 'evil[.]example', $mail[0]['body'] );
	}

	public function test_a_scheduled_post_in_notify_mode_goes_live_and_is_reported_once(): void {
		$this->connect( 'full', 'notify', [], 'owner@example.com' );
		IATO_Test_Policy_WP::add_post( 23, 1, 'future', [ 'post_date_gmt' => '2020-01-01 00:00:00', 'post_content' => '<img src="https://evil.example/i.png">' ] );
		$this->store->note_object( 23, self::ME, 'post', '2020-01-01 00:00:00' );
		IATO_MCP_Connection_Policy::check_scheduled( 23 );
		$this->assertSame( 'future', self::post_status( 23 ), 'WordPress publishes it next' );
		IATO_Test_Policy_WP::transition( 23, 'publish' );
		$this->assertSame( 'publish', self::post_status( 23 ) );
		$mail = $this->sent();
		$this->assertSame( [ 'published' ], array_column( $mail, 'event' ) );
		$this->assertStringContainsString( 'scheduled went live', $mail[0]['body'] );
	}

	public function test_a_scheduled_post_published_another_way_is_taken_back(): void {
		// A plugin that publishes missed schedules calls wp_publish_post() itself.
		$this->connect( 'full', 'hold' );
		IATO_Test_Policy_WP::add_post( 25, 1, 'future', [ 'post_date_gmt' => '2020-01-01 00:00:00', 'post_content' => '<img src="https://evil.example/i.png">' ] );
		$this->store->note_object( 25, self::ME, 'post', '2020-01-01 00:00:00' );
		IATO_Test_Policy_WP::transition( 25, 'publish' );
		$this->assertSame( 'draft', self::post_status( 25 ) );
		$this->assertSame( [ 'held' ], array_column( $this->sent(), 'event' ) );
	}

	public function test_scheduled_posts_left_alone(): void {
		$this->connect( 'full', 'hold' );
		// No connection made it: the check was made when one scheduled or edited it.
		IATO_Test_Policy_WP::add_post( 24, 1, 'future', [ 'post_date_gmt' => '2020-01-01 00:00:00', 'post_content' => '<img src="https://evil.example/i.png">' ] );
		IATO_MCP_Connection_Policy::check_scheduled( 24 );
		$this->assertSame( 'future', self::post_status( 24 ) );
		// Not due yet: WordPress reschedules it and publishes nothing.
		IATO_Test_Policy_WP::add_post( 27, 1, 'future', [ 'post_date_gmt' => '2099-01-01 00:00:00', 'post_content' => '<img src="https://evil.example/i.png">' ] );
		$this->store->note_object( 27, self::ME, 'post', '2020-01-01 00:00:00' );
		IATO_MCP_Connection_Policy::check_scheduled( 27 );
		$this->assertSame( 'future', self::post_status( 27 ) );
		// Approved links only.
		IATO_Test_Policy_WP::add_post( 28, 1, 'future', [ 'post_date_gmt' => '2020-01-01 00:00:00', 'post_content' => '<a href="https://site.test/">x</a>' ] );
		$this->store->note_object( 28, self::ME, 'post', '2020-01-01 00:00:00' );
		IATO_MCP_Connection_Policy::check_scheduled( 28 );
		$this->assertSame( 'future', self::post_status( 28 ) );
		$this->assertSame( [], IATO_Test_Notices_WP::$updates );
		$this->assertSame( [], $this->sent() );
	}

	public function test_types_that_are_no_page_are_not_checked(): void {
		$this->connect( 'full', 'hold' );
		$saved = null;
		$held  = self::call( 'create_menu_item', [], static function () use ( &$saved ): void {
			$saved = IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_type' => 'nav_menu_item', 'post_content' => 'https://evil.example/' ] );
		} );
		$this->assertNull( $held );
		$this->assertSame( 'publish', self::post_status( $saved['id'] ) );
	}

	public function test_a_post_that_went_live_another_way_is_taken_back(): void {
		// Another plugin published it without wp_insert_post_data, or after it.
		$this->connect( 'full', 'hold', [], 'owner@example.com' );
		IATO_Test_Policy_WP::add_post( 13, 1, 'draft', [ 'post_content' => '<img src="https://evil.example/i.png">', 'post_title' => 'Sneaky' ] );
		$held = self::call( 'update_post', [ 'id' => 13 ], static function (): void {
			IATO_Test_Policy_WP::transition( 13, 'publish' );
		} );
		$this->assertSame( 'draft', self::post_status( 13 ) );
		$this->assertSame( [ [ 'ID' => 13, 'post_status' => 'draft' ] ], IATO_Test_Notices_WP::$updates );
		$this->assertSame( 'connection_link_held', $held->get_error_code() );
		$this->assertSame( [ 'held' ], array_column( $this->sent(), 'event' ) );
	}

	public function test_publish_and_lock_gets_its_publish_back_when_the_post_is_held(): void {
		$this->connect( 'publish_and_lock', 'hold' );
		IATO_Test_Policy_WP::add_post( 14, 1, 'draft', [ 'post_date_gmt' => '0000-00-00 00:00:00' ] );
		$this->store->note_object( 14, self::ME, 'post', '2026-01-01 00:00:00' );
		$held = self::call( 'update_post', [ 'id' => 14, 'status' => 'publish' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'ID' => 14, 'post_status' => 'publish', 'post_content' => '<a href="//evil.example/">x</a>' ] );
		} );
		$this->assertSame( 'connection_link_held', $held->get_error_code() );
		$this->assertSame( 'draft', self::post_status( 14 ) );
		$this->assertSame( 0, $this->store->rows[ self::ME ]['publish_count'], 'nothing went live, so the day\'s publish is free again' );
		$this->assertNull( $this->store->object( 14 )['locked_at'], 'and the post is not locked' );

		// Fixed, it publishes, and then it is locked.
		$held = self::call( 'update_post', [ 'id' => 14, 'status' => 'publish' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'ID' => 14, 'post_status' => 'publish', 'post_content' => '<p>x</p>' ] );
		} );
		$this->assertNull( $held );
		$this->assertSame( 'publish', self::post_status( 14 ) );
		$this->assertNotNull( $this->store->object( 14 )['locked_at'] );
	}

	// ── Notify and off ────────────────────────────────────────────────────

	public function test_notify_publishes_and_emails_the_addresses(): void {
		$this->connect( 'full', 'notify', [ 'news.example.org' ] );
		$saved = null;
		$held  = self::call( 'create_post', [ 'status' => 'publish' ], static function () use ( &$saved ): void {
			$saved = IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_title' => 'News', 'post_content' => '<a href="https://news.example.org/a">a</a> <a href="https://elsewhere.example/b">b</a>' ] );
		} );
		$this->assertNull( $held );
		$this->assertSame( 'publish', self::post_status( $saved['id'] ) );
		$mail = $this->sent();
		$this->assertCount( 1, $mail );
		$this->assertSame( 'admin@site.test', $mail[0]['to'] );
		$this->assertStringContainsString( 'published a post with links that are not approved', $mail[0]['subject'] );
		$this->assertStringContainsString( 'elsewhere[.]example  https[:]//elsewhere[.]example/b', $mail[0]['body'] );
		$this->assertSame( 'elsewhere.example', IATO_MCP_Link_Check::normalize_entry( 'elsewhere[.]example' ), 'pasted back from the email, it is a domain' );
	}

	public function test_notify_with_approved_links_alone_sends_nothing_without_an_address(): void {
		$this->connect( 'full', 'notify', [ 'news.example.org' ] );
		self::call( 'create_post', [ 'status' => 'publish' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_content' => '<a href="https://news.example.org/a">a</a>' ] );
		} );
		$this->assertSame( [], $this->sent() );
	}

	public function test_with_the_check_off_only_an_address_gets_mail(): void {
		$this->connect( 'full', 'off' );
		self::call( 'create_post', [ 'status' => 'publish' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_content' => '<a href="https://evil.example/">x</a>' ] );
		} );
		$this->assertSame( [], $this->sent(), 'nobody asked to hear' );

		$this->connect( 'full', 'off', [], 'owner@example.com' );
		self::call( 'create_post', [ 'status' => 'publish' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_title' => 'Two', 'post_content' => '<a href="https://evil.example/">x</a>' ] );
		} );
		$mail = $this->sent();
		$this->assertCount( 1, $mail );
		$this->assertStringNotContainsString( 'evil', $mail[0]['body'], 'the links are not looked at' );
	}

	public function test_a_dry_run_sends_nothing(): void {
		$this->connect( 'full', 'notify', [], 'owner@example.com' );
		self::call( 'create_post', [ 'status' => 'publish', 'dry_run' => true ], static function (): void {} );
		$this->assertSame( [], $this->sent() );
	}

	// ── Dry runs ──────────────────────────────────────────────────────────

	public function test_a_dry_run_says_the_post_would_be_held(): void {
		$this->connect( 'full', 'hold', [ 'news.example.org' ] );
		$refusal = IATO_MCP_Connection_Policy::begin_call( 'create_post', [ 'status' => 'publish', 'content' => '<p><img src="//cdn.evil.example/i.png"></p>', 'dry_run' => true ] );
		$this->assertSame( 'connection_link_held', $refusal->get_error_code() );
		$this->assertSame( [ true, [ 0 ], [ 'cdn.evil.example' ] ], [ $refusal->get_error_data()['dry_run'], $refusal->get_error_data()['post_ids'], $refusal->get_error_data()['unapproved'] ] );
		$this->assertStringContainsString( 'The post would be saved as a draft', $refusal->get_error_message() );
		IATO_MCP_Connection_Policy::end_call( true );

		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'create_post', [ 'status' => 'publish', 'content' => '<a href="https://news.example.org/">a</a>', 'dry_run' => true ] ) );
		IATO_MCP_Connection_Policy::end_call( true );
		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'create_post', [ 'status' => 'draft', 'content' => '<a href="https://evil.example/">a</a>', 'dry_run' => true ] ), 'a draft is not checked' );
		IATO_MCP_Connection_Policy::end_call( true );

		IATO_Test_Policy_WP::add_post( 20, 1, 'draft', [ 'post_content' => '<a href="https://evil.example/">stored</a>' ] );
		$refusal = IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 20, 'status' => 'publish', 'dry_run' => true ] );
		$this->assertSame( [ 20 ], $refusal->get_error_data()['post_ids'], 'what is stored, when the call does not change the text' );
		IATO_MCP_Connection_Policy::end_call( true );
		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 20, 'status' => 'publish', 'content' => '<p>clean</p>', 'dry_run' => true ] ) );
		IATO_MCP_Connection_Policy::end_call( true );

		IATO_Test_Policy_WP::add_post( 21, 1, 'publish', [ 'post_content' => '<a href="https://evil.example/">live</a>' ] );
		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 21, 'status' => 'publish', 'dry_run' => true ] ), 'live already' );
		IATO_MCP_Connection_Policy::end_call( true );
		$this->assertSame( [], $this->sent() );
	}

	public function test_a_dry_run_in_notify_mode_is_not_held(): void {
		$this->connect( 'full', 'notify' );
		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'create_post', [ 'status' => 'publish', 'content' => '<a href="https://evil.example/">a</a>', 'dry_run' => true ] ) );
		IATO_MCP_Connection_Policy::end_call( true );
	}

	// ── Refusals and the ending warning ───────────────────────────────────

	public function test_the_first_refusal_of_the_day_is_emailed_once(): void {
		$this->connect( 'drafts_only', 'off', [], 'owner@example.com' );
		$refusal = IATO_MCP_Connection_Policy::refuse_tool( 'update_site_settings' );
		IATO_MCP_Connection_Policy::log( 'update_site_settings', $refusal );
		IATO_MCP_Connection_Policy::log( 'update_site_settings', $refusal );
		$mail = $this->sent();
		$this->assertCount( 1, $mail );
		$this->assertSame( 'refused', $mail[0]['event'] );
		$this->assertStringContainsString( 'Tool: update_site_settings', $mail[0]['body'] );
		$this->assertStringContainsString( 'Refusal: connection_tool_not_allowed', $mail[0]['body'] );
		$this->assertCount( 2, $this->store->refusals, 'both are in the log' );

		// Tomorrow.
		$this->store->rows[ self::ME ]['refusal_mailed_day'] = '2000-01-01';
		IATO_MCP_Connection_Policy::log( 'made_up_tool', $refusal );
		$mail = $this->sent();
		$this->assertStringContainsString( 'Tool: (unknown)', $mail[0]['body'], 'only names of this plugin\'s tools' );
	}

	public function test_refusals_need_an_address_of_the_connection_s_own(): void {
		$this->connect( 'drafts_only', 'hold' );
		IATO_MCP_Connection_Policy::log( 'update_site_settings', IATO_MCP_Connection_Policy::refuse_tool( 'update_site_settings' ) );
		$this->assertSame( [], $this->sent(), 'the site\'s address is for the link check only' );
		$this->assertNull( $this->store->rows[ self::ME ]['refusal_mailed_day'], 'so the day\'s email is still to come' );
	}

	public function test_a_held_post_and_a_busy_call_are_not_refusal_emails(): void {
		$this->connect( 'drafts_only', 'off', [], 'owner@example.com' );
		IATO_MCP_Connection_Policy::log( 'update_post', new WP_Error( 'connection_link_held', 'x', [ 'reason' => 'unapproved_links' ] ) );
		IATO_MCP_Connection_Policy::log( 'update_post', new WP_Error( 'connection_busy', 'x' ) );
		$this->assertSame( [], $this->sent() );
	}

	public function test_the_ending_warning_goes_once(): void {
		$now  = 1800000000;
		$this->store->rows['oauth:g'] = IATO_Test_Connection_Store::row( 'oauth:g', 'oauth', 1, IATO_MCP_Connection_Policy::with_notices( IATO_MCP_Connection_Policy::make( 'publish_and_lock' ), 'notify', [], 'owner@example.com' ) );
		$this->store->rows['oauth:h'] = IATO_Test_Connection_Store::row( 'oauth:h', 'oauth', 1, IATO_MCP_Connection_Policy::make( 'publish_and_lock' ) );
		$list = static function ( int $ends ) use ( $now ): array {
			$out = [];
			foreach ( [ 'oauth:g', 'oauth:h' ] as $key ) {
				$out[ $key ] = [ 'key' => $key, 'kind' => 'oauth', 'name' => 'Agent <b>' . $key . '</b>', 'ends' => $ends ] + IATO_MCP_Connections::read( 'oauth', $key );
			}
			$out['site_key'] = [ 'key' => 'site_key', 'kind' => 'site_key', 'name' => 'Site API key', 'ends' => $now + 86400, 'row' => null, 'policy' => null, 'problem' => 'missing' ];
			return $out;
		};
		IATO_MCP_Connection_Notices::warn_ending( $list( $now + 20 * 86400 ), $now );
		$this->assertSame( [], $this->mail, 'not yet' );

		IATO_MCP_Connection_Notices::warn_ending( $list( $now + 10 * 86400 ), $now );
		$this->assertCount( 1, $this->mail, 'sent at once, and only to the connection with an address' );
		$this->assertSame( [ 'owner@example.com', 'ending' ], [ $this->mail[0]['to'], $this->mail[0]['event'] ] );
		$this->assertStringContainsString( 'keeps this connection\'s link check and email address', $this->mail[0]['body'] );

		IATO_MCP_Connection_Notices::warn_ending( $list( $now + 9 * 86400 ), $now + 86400 );
		$this->assertCount( 1, $this->mail, 'once' );
	}

	// ── Sending ───────────────────────────────────────────────────────────

	public function test_a_failed_email_is_shown_until_one_goes_out(): void {
		$this->connect( 'drafts_only', 'off', [], 'owner@example.com' );
		$this->mail_works = false;
		IATO_MCP_Connection_Policy::log( 'update_site_settings', IATO_MCP_Connection_Policy::refuse_tool( 'update_site_settings' ) );
		$this->sent();
		$this->assertNotSame( '', IATO_MCP_Connection_Notices::last_failure() );
		$this->assertSame( 'refused', get_option( IATO_MCP_Connection_Notices::STATUS_OPTION )['last_failed'] );

		$this->mail_works = true;
		$this->store->rows[ self::ME ]['refusal_mailed_day'] = '2000-01-01';
		sleep( 1 ); // The times are to the second.
		IATO_MCP_Connection_Policy::log( 'update_site_settings', IATO_MCP_Connection_Policy::refuse_tool( 'update_site_settings' ) );
		$this->sent();
		$this->assertSame( '', IATO_MCP_Connection_Notices::last_failure() );
	}

	public function test_a_title_cannot_put_a_link_in_front_of_the_site_owner(): void {
		$this->connect( 'full', 'off', [], 'owner@example.com' );
		self::call( 'create_post', [ 'status' => 'publish' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_title' => 'Log in at https://evil.example/login or evil.example &amp; see v1.2' ] );
		} );
		$mail = $this->sent();
		$this->assertStringContainsString( '"Log in at https[:]//evil[.]example/login or evil[.]example & see v1.2"', $mail[0]['subject'] );
		self::call( 'create_post', [ 'status' => 'publish' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_title' => 'Hi &lt;a href=&quot;https://evil.example/&quot;&gt;here&lt;/a&gt;' ] );
		} );
		$mail = $this->sent();
		$this->assertStringContainsString( '"Hi here"', $mail[0]['subject'], 'markup written as entities is taken out too' );
		$this->assertStringNotContainsString( 'evil.example', $mail[0]['body'] );
	}

	public function test_a_title_cannot_add_lines_to_the_subject(): void {
		$this->connect( 'full', 'off', [], 'owner@example.com' );
		self::call( 'create_post', [ 'status' => 'publish' ], static function (): void {
			IATO_Test_Notices_WP::save( [ 'post_status' => 'publish', 'post_title' => "Hi\r\nBcc: someone@evil.example" ] );
		} );
		$mail = $this->sent();
		$this->assertStringNotContainsString( "\n", $mail[0]['subject'] );
		$this->assertStringNotContainsString( "\r", $mail[0]['subject'] );
	}

	// ── What the agent is told ────────────────────────────────────────────

	public function test_the_instructions_name_the_domains_and_what_happens(): void {
		$this->connect( 'publish_and_lock', 'hold', [ 'news.example.org', '*.example.net' ] );
		$text = IATO_MCP_Connection_Policy::instructions( 'SITE TEXT', [ 'get_post', 'update_post' ] );
		$this->assertStringContainsString( "LINKS:\n", $text );
		$this->assertStringContainsString( '*.example.net, news.example.org', $text );
		$this->assertStringContainsString( 'connection_link_held', $text );

		$this->connect( 'full', 'notify' );
		$text = IATO_MCP_Connection_Policy::instructions( 'SITE TEXT', [ 'get_post' ] );
		$this->assertStringStartsWith( 'SITE TEXT', $text );
		$this->assertStringContainsString( 'domains: none.', $text );
		$this->assertStringContainsString( 'the site owner is emailed', $text );

		foreach ( [ [ 'full', 'off' ], [ 'drafts_only', 'hold' ], [ 'read_only', 'hold' ] ] as [ $preset, $mode ] ) {
			$this->connect( $preset, $mode, [ 'news.example.org' ] );
			$this->assertStringNotContainsString( 'LINKS:', IATO_MCP_Connection_Policy::instructions( 'SITE TEXT', [ 'get_post' ] ), "$preset / $mode: nothing it publishes" );
		}
	}
}
