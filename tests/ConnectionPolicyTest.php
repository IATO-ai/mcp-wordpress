<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * 1.23.0: what each connection may do. The store is in memory
 * (tests/stubs-connections.php) and knows only the connections a test adds.
 *
 * User 1 is an administrator, so whatever is refused here is refused by the policy and
 * not by the user's role. Connections: `oauth:a` is the one under test, `oauth:b`
 * another one of the same user.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ConnectionPolicyTest extends TestCase {

	private const ME    = 'oauth:a';
	private const OTHER = 'oauth:b';

	private IATO_Test_Connection_Store $store;

	protected function setUp(): void {
		require_once __DIR__ . '/stubs-connection-policy.php';
		require_once IATO_MCP_DIR . 'includes/class-meta-policy.php';
		IATO_Test_Abilities_State::reset();
		IATO_Test_Auth_State::reset();
		IATO_Test_Auth_State::$current_user_id = 1;
		IATO_Test_Roles::$users                = [ 1 => 'administrator', 8 => 'contributor' ];
		IATO_Test_Roles::$posts                = [];
		IATO_Test_Policy_WP::$meta             = [];
		$this->run_as( 1 );
		$this->store = IATO_Test_Connection_Store::install( false );
		IATO_MCP_Connection_Policy::set_sleeper( static function (): void {} );
	}

	private function run_as( int $user_id ): void {
		$ref = new ReflectionClass( IATO_MCP_Auth::class );
		$ref->getProperty( 'authenticated' )->setValue( null, true );
		$ref->getProperty( 'authenticated_user' )->setValue( null, new WP_User( $user_id ) );
		$ref->getProperty( 'site_key_full_access' )->setValue( null, false );
	}

	/** Be a connection with this preset, or this whole policy. */
	private function connect( string|array $policy, string $key = self::ME ): void {
		$this->store->connect( $key, 'oauth', 1, is_array( $policy ) ? $policy : IATO_MCP_Connection_Policy::make( $policy ) );
	}

	/** Run the checks of one call, and say what it was refused for. */
	private static function check( string $tool, array $args = [] ): ?string {
		$refusal = IATO_MCP_Connection_Policy::begin_call( $tool, $args );
		IATO_MCP_Connection_Policy::end_call( true );
		return null === $refusal ? null : $refusal->get_error_code() . ':' . ( $refusal->get_error_data()['reason'] ?? '' );
	}

	/** A post this connection wrote. */
	private function own( int $id, string $status = 'draft', array $more = [], string $key = self::ME ): void {
		IATO_Test_Policy_WP::add_post( $id, 1, $status, $more );
		$this->store->note_object( $id, $key, 'attachment' === ( $more['post_type'] ?? '' ) ? 'attachment' : 'post', '2026-01-01 00:00:00' );
	}

	// ── Which tools each preset has ───────────────────────────────────────

	/** @return string[] */
	private static function all_tools(): array {
		$source = (string) file_get_contents( IATO_MCP_DIR . 'includes/class-settings.php' );
		self::assertSame( 1, preg_match( '/const TOOL_NAMES = \[(.*?)\n\t\];/s', $source, $m ) );
		preg_match_all( "/'([a-z0-9_]+)'/", $m[1], $names );
		return $names[1];
	}

	public function test_every_tool_is_a_read_or_a_write_and_only_one_of_them(): void {
		$known = IATO_MCP_Connection_Policy::known_tools();
		$this->assertSame( $known, array_values( array_unique( $known ) ), 'a tool is in both lists' );
		$this->assertSame( [], array_values( array_diff( self::all_tools(), $known ) ), 'a new tool must be added to READ_TOOLS or WRITE_TOOLS in class-connection-policy.php' );
		$this->assertSame( [], array_values( array_diff( $known, self::all_tools() ) ), 'a tool that no longer exists' );
	}

	public function test_what_the_presets_start_with(): void {
		$spec = [
			'get_site_info', 'get_posts', 'get_post', 'search_posts', 'get_page_builder', 'get_terms', 'get_media', 'get_seo_data',
			'create_post', 'update_post', 'update_post_content_patch', 'update_seo_data', 'assign_term', 'update_taxonomy', 'set_featured_image', 'update_alt_text',
			'create_media', 'media_upload_start', 'media_upload_chunk', 'media_upload_finish',
		];
		foreach ( [ 'drafts_only', 'publish_and_lock' ] as $preset ) {
			$this->assertEqualsCanonicalizing( $spec, IATO_MCP_Connection_Policy::make( $preset )['tools'], $preset );
		}
		foreach ( IATO_MCP_Connection_Policy::make( 'read_only' )['tools'] as $tool ) {
			$this->assertMatchesRegularExpression( '/^(get|list|find|search|resolve)_/', $tool );
		}
		$this->assertNotContains( 'get_iato_suggestions', IATO_MCP_Connection_Policy::make( 'read_only' )['tools'], 'it can start work on IATO' );
		$this->assertSame( [], IATO_MCP_Connection_Policy::make( 'full' )['tools_off'] );
	}

	public function test_every_preset_against_every_tool(): void {
		foreach ( [ 'full', 'read_only', 'drafts_only', 'publish_and_lock' ] as $preset ) {
			$this->connect( $preset );
			$policy = IATO_MCP_Connections::current()['policy'];
			foreach ( self::all_tools() as $tool ) {
				$expected = 'full' === $preset || in_array( $tool, $policy['tools'], true );
				$this->assertSame( $expected, null === IATO_MCP_Connection_Policy::refuse_tool( $tool ), "$preset / $tool" );
				$this->assertSame( $expected ? [ $tool ] : [], IATO_MCP_Connection_Policy::tools_of_connection( [ $tool ] ), "$preset lists $tool" );
			}
		}
	}

	public function test_a_preset_cannot_be_given_a_tool_it_may_not_have(): void {
		$everything = IATO_MCP_Connection_Policy::known_tools();
		$read_only  = IATO_MCP_Connection_Policy::make( 'read_only', $everything )['tools'];
		$this->assertSame( [], array_filter( $read_only, static fn( string $t ): bool => ! IATO_MCP_Connection_Policy::is_read_tool( $t ) ) );
		$this->assertContains( 'get_iato_suggestions', $read_only, 'it can be ticked' );

		foreach ( [ 'drafts_only', 'publish_and_lock' ] as $preset ) {
			$tools = IATO_MCP_Connection_Policy::make( $preset, $everything )['tools'];
			foreach ( [ 'rollback', 'update_site_settings', 'update_custom_css', 'update_user_profile', 'create_menu', 'delete_menu_item', 'create_term', 'delete_term', 'update_redirect', 'create_elementor_template', 'start_iato_crawl', 'list_elementor_templates' ] as $tool ) {
				$this->assertNotContains( $tool, $tools, "$preset / $tool" );
			}
			foreach ( [ 'update_elementor_data', 'get_elementor_data', 'update_post_meta', 'set_page_settings', 'update_elementor_widgets_bulk' ] as $tool ) {
				$this->assertContains( $tool, $tools, "$preset / $tool" );
			}
		}

		// A stored list that says otherwise, saved by hand or by an older version.
		$this->connect( [ 'version' => 1, 'preset' => 'drafts_only', 'tools' => [ 'rollback', 'get_post' ], 'meta_keys' => [], 'daily_limit' => 1 ] );
		$this->assertSame( [ 'get_post' ], IATO_MCP_Connection_Policy::tools_of_connection( [ 'rollback', 'get_post' ] ) );
		$this->assertSame( 'connection_tool_not_allowed', IATO_MCP_Connection_Policy::refuse_tool( 'rollback' )->get_error_code() );
	}

	public function test_a_tool_a_later_version_adds_is_on_under_full_access_alone(): void {
		foreach ( [ 'full' => true, 'read_only' => false, 'drafts_only' => false, 'publish_and_lock' => false ] as $preset => $on ) {
			$this->connect( $preset );
			$this->assertSame( $on, null === IATO_MCP_Connection_Policy::refuse_tool( 'get_something_new' ), $preset );
		}
		$this->assertNotContains( 'get_something_new', IATO_MCP_Connection_Policy::make( 'read_only', [ 'get_something_new' ] )['tools'] );
	}

	public function test_full_access_can_leave_tools_out(): void {
		$this->connect( IATO_MCP_Connection_Policy::make( 'full', [ 'update_custom_css', 'not_a_tool' ] ) );
		$this->assertSame( [ 'update_custom_css' ], IATO_MCP_Connections::current()['policy']['tools_off'] );
		$this->assertNotNull( IATO_MCP_Connection_Policy::refuse_tool( 'update_custom_css' ) );
		$this->assertNull( IATO_MCP_Connection_Policy::refuse_tool( 'update_post' ) );
	}

	// ── The stored policy ─────────────────────────────────────────────────

	public static function damaged_policies(): array {
		return [
			'empty'                       => [ '' ],
			'not json'                    => [ '{"version":1,"preset":"full"' ],
			'null'                        => [ 'null' ],
			'a string'                    => [ '"full"' ],
			'a list'                      => [ '["full"]' ],
			'no version'                  => [ '{"preset":"full","tools_off":[]}' ],
			'another version'             => [ '{"version":2,"preset":"full","tools_off":[]}' ],
			'version as text'             => [ '{"version":"1","preset":"full","tools_off":[]}' ],
			'unknown preset'              => [ '{"version":1,"preset":"Full","tools_off":[]}' ],
			'full, no list'               => [ '{"version":1,"preset":"full"}' ],
			'full, list is an object'     => [ '{"version":1,"preset":"full","tools_off":{"a":"rollback"}}' ],
			'full, a number in the list'  => [ '{"version":1,"preset":"full","tools_off":[1]}' ],
			'read only, no tools'         => [ '{"version":1,"preset":"read_only"}' ],
			'read only, tools as text'    => [ '{"version":1,"preset":"read_only","tools":"get_post"}' ],
			'drafts, no limit'            => [ '{"version":1,"preset":"drafts_only","tools":[],"meta_keys":[]}' ],
			'drafts, no keys'             => [ '{"version":1,"preset":"drafts_only","tools":[],"daily_limit":1}' ],
			'publish, limit 0'            => [ '{"version":1,"preset":"publish_and_lock","tools":[],"meta_keys":[],"daily_limit":0}' ],
			'publish, negative limit'     => [ '{"version":1,"preset":"publish_and_lock","tools":[],"meta_keys":[],"daily_limit":-1}' ],
			'publish, limit as text'      => [ '{"version":1,"preset":"publish_and_lock","tools":[],"meta_keys":[],"daily_limit":"5"}' ],
			'publish, limit out of range' => [ '{"version":1,"preset":"publish_and_lock","tools":[],"meta_keys":[],"daily_limit":100000}' ],
		];
	}

	#[DataProvider( 'damaged_policies' )]
	public function test_a_damaged_policy_allows_nothing( string $json ): void {
		$this->assertInstanceOf( WP_Error::class, IATO_MCP_Connection_Policy::parse( $json ) );
		$this->store->connect( self::ME, 'oauth', 1, $json );
		$this->assertSame( 'connection_policy_invalid', IATO_MCP_Connection_Policy::refuse_connection()->get_error_code() );
		$this->assertSame( 'damaged', IATO_MCP_Connection_Policy::refuse_connection()->get_error_data()['reason'] );
		$this->assertNotNull( IATO_MCP_Connection_Policy::refuse_tool( 'get_post' ) );
		$this->assertSame( [], IATO_MCP_Connection_Policy::tools_of_connection( [ 'get_post' ] ) );
	}

	public function test_what_make_returns_can_be_read_back(): void {
		foreach ( IATO_MCP_Connection_Policy::PRESETS as $preset ) {
			$policy = IATO_MCP_Connection_Policy::make( $preset );
			$this->assertSame( $policy, IATO_MCP_Connection_Policy::parse( IATO_MCP_Connection_Policy::encode( $policy ) ), $preset );
		}
		$this->assertSame( 'drafts_only', IATO_MCP_Connection_Policy::make( 'administrator' )['preset'], 'a preset that does not exist gets the cautious one' );
		$this->assertSame( 'drafts_only', IATO_MCP_Connection_Policy::make( '' )['preset'], 'nor does no preset' );
		$this->assertSame( 'drafts_only', IATO_MCP_Connection_Policy::make( 'FULL' )['preset'], 'presets are matched exactly' );
		$this->assertSame( 'drafts_only', IATO_MCP_Connection_Policy::DEFAULT_PRESET, 'what a missing preset falls back to is never Full access' );
		$this->assertSame( 'full', IATO_MCP_Connection_Policy::NEW_CONNECTION_PRESET, 'what the approval screen starts on for Claude and ChatGPT' );
		$this->assertSame( 1, IATO_MCP_Connection_Policy::make( 'publish_and_lock', null, null, -5 )['daily_limit'] );
		$this->assertSame( 1000, IATO_MCP_Connection_Policy::make( 'publish_and_lock', null, null, 99999 )['daily_limit'] );
	}

	public function test_no_row_a_failed_read_and_an_ended_connection_are_refused(): void {
		$reason = static fn(): string => IATO_MCP_Connection_Policy::refuse_connection()->get_error_data()['reason'];

		IATO_MCP_Connections::set_current( null );
		$this->assertSame( 'missing', $reason(), 'nothing said which connection this is' );
		IATO_MCP_Connections::set_current( [ 'key' => self::ME, 'kind' => 'oauth', 'user_id' => 1 ] + IATO_MCP_Connections::read( 'oauth', self::ME ) );
		$this->assertSame( 'missing', $reason() );
		IATO_MCP_Connections::set_current( [ 'key' => 'app:x', 'kind' => 'application_password', 'user_id' => 1 ] + IATO_MCP_Connections::read( 'application_password', 'app:x' ) );
		$this->assertSame( 'no_preset', $reason() );
		$this->assertStringContainsString( 'Settings > IATO MCP > Connections', IATO_MCP_Connection_Policy::refuse_connection()->get_error_message() );
		IATO_MCP_Connections::set_current( [ 'key' => '', 'kind' => 'application_password', 'user_id' => 1 ] + IATO_MCP_Connections::read( 'application_password', '' ) );
		$this->assertSame( 'no_application_password', $reason() );

		$this->connect( 'full' );
		$this->store->end( self::ME, '2026-01-02 00:00:00' );
		$this->store->use( self::ME );
		$this->assertSame( 'ended', $reason() );

		$this->connect( 'full' );
		$this->store->fail_reads = true;
		$this->store->use( self::ME );
		$this->assertSame( 'missing', $reason() );
		foreach ( [ 'ended', 'missing' ] as $_ ) {
			$this->assertSame( 'connection_policy_invalid', IATO_MCP_Connection_Policy::refuse_connection()->get_error_code() );
		}
	}

	public function test_a_paused_connection_is_refused_and_keeps_its_list(): void {
		$this->connect( 'drafts_only' );
		$this->store->set_paused( self::ME, '2026-01-02 00:00:00', 1 );
		$this->store->use( self::ME );
		$this->assertSame( 'connection_paused', IATO_MCP_Connection_Policy::refuse_connection()->get_error_code() );
		$this->assertSame( [ 'get_post' ], IATO_MCP_Connection_Policy::tools_of_connection( [ 'get_post', 'rollback' ] ) );
		$this->store->set_paused( self::ME, null, 1 );
		$this->store->use( self::ME );
		$this->assertNull( IATO_MCP_Connection_Policy::refuse_connection() );
	}

	// ── Whose post it is ──────────────────────────────────────────────────

	public function test_only_posts_this_connection_created_can_be_written(): void {
		$this->own( 10 );
		$this->own( 11, 'draft', [], self::OTHER );
		IATO_Test_Policy_WP::add_post( 12, 1 ); // Same WordPress user as author: no proof of anything.
		foreach ( [ 'drafts_only', 'publish_and_lock' ] as $preset ) {
			$this->connect( $preset );
			$this->assertNull( self::check( 'update_post', [ 'id' => 10, 'title' => 'x' ] ) );
			$this->assertSame( 'connection_not_owner:not_created_here', self::check( 'update_post', [ 'id' => 11, 'title' => 'x' ] ), 'another connection of the same user' );
			$this->assertSame( 'connection_not_owner:not_created_here', self::check( 'update_post', [ 'id' => 12, 'title' => 'x' ] ), 'a person' );
			$this->assertSame( 'connection_not_owner:not_created_here', self::check( 'update_post', [ 'id' => 999 ] ), 'no such post: the same answer, so IDs cannot be probed' );
			$this->assertSame( 'missing_id:', self::check( 'update_post', [ 'title' => 'x' ] ) );
		}
		$this->connect( 'full' );
		foreach ( [ 10, 11, 12, 999 ] as $id ) {
			$this->assertNull( self::check( 'update_post', [ 'id' => $id ] ), 'Full access is left to the handler' );
		}
	}

	public function test_every_tool_that_writes_to_a_post_is_held_to_it(): void {
		$this->own( 10, 'publish' );
		IATO_Test_Policy_WP::add_post( 12, 1 );
		$targets = [
			'update_post'                   => static fn( int $id ): array => [ 'post_id' => $id ],
			'update_post_content_patch'     => static fn( int $id ): array => [ 'id' => $id ],
			'update_seo_data'               => static fn( int $id ): array => [ 'id' => $id ],
			'update_canonical'              => static fn( int $id ): array => [ 'post_id' => $id ],
			'update_structured_data'        => static fn( int $id ): array => [ 'post_id' => $id ],
			'update_post_meta'              => static fn( int $id ): array => [ 'id' => $id, 'key' => '_yoast_wpseo_primary_category' ],
			'set_page_settings'             => static fn( int $id ): array => [ 'id' => $id ],
			'set_featured_image'            => static fn( int $id ): array => [ 'id' => $id ],
			'assign_term'                   => static fn( int $id ): array => [ 'post_id' => $id ],
			'update_taxonomy'               => static fn( int $id ): array => [ 'post_id' => $id ],
			'update_elementor_data'         => static fn( int $id ): array => [ 'id' => $id ],
			'update_elementor_widget'       => static fn( int $id ): array => [ 'id' => $id ],
			'update_elementor_patch'        => static fn( int $id ): array => [ 'id' => $id ],
			'update_elementor_widgets_bulk' => static fn( int $id ): array => [ 'updates' => [ [ 'post_id' => $id ] ] ],
			'set_heading_level'             => static fn( int $id ): array => [ 'id' => $id ],
			'set_widget_setting'            => static fn( int $id ): array => [ 'id' => $id ],
			'set_page_css'                  => static fn( int $id ): array => [ 'id' => $id ],
			'set_page_fonts'                => static fn( int $id ): array => [ 'id' => $id ],
			'set_page_script'               => static fn( int $id ): array => [ 'id' => $id ],
			'create_preview_link'           => static fn( int $id ): array => [ 'id' => $id ],
			'update_alt_text'               => static fn( int $id ): array => [ 'post_id' => $id, 'element_id' => 'abc' ],
			'create_media'                  => static fn( int $id ): array => [ 'attach_to_post' => $id ],
			'media_upload_start'            => static fn( int $id ): array => [ 'attach_to_post' => $id ],
		];
		$this->connect( IATO_MCP_Connection_Policy::make( 'publish_and_lock', IATO_MCP_Connection_Policy::known_tools() ) );
		$without = [ 'create_post', 'media_upload_chunk', 'media_upload_finish' ]; // A new post, and uploads, which are the connection's by their ID.
		foreach ( array_diff( IATO_MCP_Connections::current()['policy']['tools'], $without ) as $tool ) {
			if ( IATO_MCP_Connection_Policy::is_read_tool( $tool ) ) {
				continue;
			}
			$this->assertArrayHasKey( $tool, $targets, 'add a call of this tool here' );
			foreach ( [ [], [ 'dry_run' => true ] ] as $extra ) {
				$this->assertSame( 'connection_post_locked:published', self::check( $tool, $targets[ $tool ]( 10 ) + $extra ), "$tool on its own published post" );
				$this->assertSame( 'connection_not_owner:not_created_here', self::check( $tool, $targets[ $tool ]( 12 ) + $extra ), "$tool on a person's post" );
			}
		}
	}

	public function test_pages_and_trashed_posts_are_refused(): void {
		$this->own( 10, 'draft', [ 'post_type' => 'page' ] );
		$this->own( 11, 'trash' );
		$this->connect( 'publish_and_lock' );
		$this->assertSame( 'connection_tool_not_allowed:post_type', self::check( 'update_post', [ 'id' => 10 ] ) );
		$this->assertSame( 'connection_post_locked:in_trash', self::check( 'update_post', [ 'id' => 11, 'status' => 'draft' ] ) );
	}

	public function test_the_users_capability_still_counts(): void {
		$this->own( 10, 'draft', [ 'post_author' => 1 ] );
		$this->connect( 'drafts_only' );
		$this->run_as( 8 ); // a contributor, who cannot edit the administrator's draft
		$this->assertSame( 'iato_mcp_forbidden:', self::check( 'update_post', [ 'id' => 10 ] ) );
	}

	public function test_bulk_rows_are_all_or_nothing(): void {
		$this->own( 10 );
		IATO_Test_Policy_WP::add_post( 12, 1 );
		$this->connect( IATO_MCP_Connection_Policy::make( 'drafts_only', [ 'update_elementor_widgets_bulk' ] ) );
		$this->assertNull( self::check( 'update_elementor_widgets_bulk', [ 'updates' => [ [ 'post_id' => 10 ], [ 'id' => 10 ] ] ] ) );
		$this->assertSame( 'connection_not_owner:not_created_here', self::check( 'update_elementor_widgets_bulk', [ 'updates' => [ [ 'post_id' => 10 ], [ 'id' => 12 ] ] ] ) );
	}

	// ── The lock ──────────────────────────────────────────────────────────

	public function test_a_post_is_locked_when_it_goes_live_whoever_put_it_there(): void {
		foreach ( [ 'publish', 'future', 'private', 'archived' ] as $i => $status ) {
			$id = 20 + $i;
			$this->own( $id );
			IATO_Test_Policy_WP::transition( $id, $status ); // in wp-admin: no call is running
			$this->assertNotNull( $this->store->objects[ $id ]['locked_at'], $status );
			foreach ( [ 'drafts_only', 'publish_and_lock' ] as $preset ) {
				$this->connect( $preset );
				$this->assertSame( 'connection_post_locked:published', self::check( 'update_post', [ 'id' => $id, 'title' => 'x' ] ), "$preset / $status" );
			}
		}
		$this->own( 30 );
		IATO_Test_Policy_WP::transition( 30, 'pending' );
		$this->assertNull( $this->store->objects[30]['locked_at'] );
	}

	public function test_moving_it_back_to_draft_does_not_unlock_it(): void {
		$this->own( 10 );
		IATO_Test_Policy_WP::transition( 10, 'publish' );
		IATO_Test_Policy_WP::transition( 10, 'draft' );
		$this->connect( 'publish_and_lock' );
		$this->assertSame( 'connection_post_locked:published', self::check( 'update_post', [ 'id' => 10, 'title' => 'x' ] ) );
	}

	public function test_a_post_that_went_live_while_the_plugin_was_off_is_locked_when_seen(): void {
		$this->own( 10, 'publish' );
		$this->assertNull( $this->store->objects[10]['locked_at'] );
		$this->connect( 'publish_and_lock' );
		$this->assertSame( 'connection_post_locked:published', self::check( 'update_post', [ 'id' => 10 ] ) );
		$this->assertNotNull( $this->store->objects[10]['locked_at'], 'and stays locked' );
	}

	public function test_a_deleted_posts_id_starts_again(): void {
		$this->own( 10 );
		IATO_MCP_Connection_Policy::on_deleted( 10 );
		$this->assertNull( $this->store->object( 10 ) );
	}

	// ── Images ────────────────────────────────────────────────────────────

	private function image( int $id, string $file = '2026/12/photo.jpg', int $parent = 0, string $key = self::ME ): void {
		$this->own( $id, 'inherit', [ 'post_type' => 'attachment', 'post_parent' => $parent ], $key );
		IATO_Test_Policy_WP::$meta[ $id ]['_wp_attached_file'] = $file;
	}

	public function test_alt_text_of_its_own_images_until_a_live_post_uses_them(): void {
		$this->image( 50 );
		$this->image( 51, '2026/12/other.jpg', 0, self::OTHER );
		$this->connect( 'publish_and_lock' );
		$alt = static fn( int $id ): ?string => self::check( 'update_alt_text', [ 'id' => $id, 'alt' => 'x' ] );
		$this->assertNull( $alt( 50 ) );
		$this->assertNull( self::check( 'update_alt_text', [ 'attachment_id' => 50, 'alt_text' => 'x' ] ), 'the older argument names' );
		$this->assertSame( 'connection_not_owner:not_created_here', $alt( 51 ) );
		$this->assertSame( 'connection_not_owner:not_created_here', $alt( 999 ) );
		$this->assertSame( 'missing_id:', self::check( 'update_alt_text', [ 'alt' => 'x' ] ) );

		$this->store->featured = [ 50 ];
		$this->assertSame( 'connection_post_locked:image_in_use', $alt( 50 ), 'featured image' );
		$this->store->featured = [];

		IATO_Test_Policy_WP::add_post( 60, 1, 'publish' );
		$this->image( 52, '2026/12/attached.jpg', 60 );
		$this->assertSame( 'connection_post_locked:image_in_use', $alt( 52 ), 'attached to a live post' );

		$this->own( 61 );
		$this->store->markup[61] = [ 'content' => '<!-- wp:image {"id":50} --><img src="https://x.example/wp-content/uploads/2026/12/photo-300x200.jpg" class="wp-image-50"/><!-- /wp:image -->', 'elementor' => '' ];
		$this->assertNull( $alt( 50 ), 'in a draft' );
		IATO_Test_Policy_WP::transition( 61, 'publish' );
		$this->assertSame( 'connection_post_locked:image_in_use', $alt( 50 ), 'in the content of its live post' );
	}

	public static function markup(): array {
		$src = 'https://x.example/wp-content/uploads/2026/12/photo';
		return [
			'full size'                   => [ true, "<img src=\"$src.jpg\">", '' ],
			'a size'                      => [ true, "<img src='$src-300x200.jpg'>", '' ],
			'scaled'                      => [ true, "<img src=\"$src-scaled.jpg\">", '' ],
			'edited in wp-admin'          => [ true, "<img src=\"$src-e1700000000000-150x150.jpg\">", '' ],
			'another format of it'        => [ true, "<img src=\"$src.webp\">", '' ],
			'a css background'            => [ true, "<div style=\"background:url($src.jpg)\">", '' ],
			'block id'                    => [ true, '<!-- wp:image {"id":12} -->', '' ],
			'gallery shortcode'           => [ true, '[gallery ids="5,12,9"]', '' ],
			'class name'                  => [ true, '<img class="wp-image-12">', '' ],
			'elementor url'               => [ true, '', '[{"settings":{"image":{"url":"https:\\/\\/x.example\\/wp-content\\/uploads\\/2026\\/12\\/photo-300x200.jpg"}}}]' ],
			'elementor id'                => [ true, '', '[{"settings":{"image":{"id":12,"size":""}}}]' ],
			'elementor id as text'        => [ true, '', '[{"settings":{"image":{"url":"","id":"12"}}}]' ],
			'elementor atomic image'      => [ true, '', '{"$$type":"image-attachment-id","value":12}' ],
			'another file, same start'    => [ false, "<img src=\"$src-of-a-dog.jpg\">", '' ],
			'another folder'              => [ false, '<img src="https://x.example/wp-content/uploads/2025/12/photo.jpg">', '' ],
			'a shortcode without quotes'  => [ true, '[gallery ids=12/]', '' ],
			'a caption'                   => [ true, '[caption id="attachment_12" width="300"]', '' ],
			'the number is a size'        => [ false, '<img width="12" height=12 sizes="(max-width: 12px) 12vw"><!-- wp:x {"width":12} -->', '' ],
			'the number is in an address' => [ false, '<a href="https://x.example/2026/12/a-post/">x</a><!-- wp:x {"url":"https:\/\/x.example\/12\/y"} -->', '' ],
			'the number in the text'      => [ false, '<p>There are 12 of them, or 120.</p>', '' ],
			'a longer number in a tag'    => [ false, '<img class="wp-image-123">', '' ],
			'elementor, number in text'   => [ false, '', '[{"settings":{"title":"12 ideas"}}]' ],
			'elementor, another id'       => [ false, '', '[{"settings":{"image":{"id":1234}}}]' ],
			'nothing'                     => [ false, '', '' ],
			// WordPress reads an ID with absint(), however it is written.
			'a gallery, leading zero'     => [ true, '[gallery ids="5,012"]', '' ],
			'a gallery, letters after it' => [ true, '[gallery ids="12a"]', '' ],
			'a gallery, spaces'           => [ true, "[gallery ids='5 , 12']", '' ],
			'a gallery, include'          => [ true, '[gallery include="5,12x"]', '' ],
			'a gallery in a widget'       => [ true, '', '[{"elType":"widget","id":"a1","settings":{"shortcode":"[gallery ids=\\"012\\"]"}}]' ],
			'a gallery, another id'       => [ false, '[gallery ids="5,120,9"]', '' ],
			'elementor id, letters after' => [ true, '', '[{"elType":"widget","id":"a1","settings":{"image":{"url":"","id":"12a"}}}]' ],
			'elementor id, a fraction'    => [ true, '', '[{"elType":"widget","id":"a1","settings":{"image":{"url":"","id":12.0}}}]' ],
			'atomic id as text'           => [ true, '', '[{"elType":"widget","id":"a1","settings":{"src":{"$$type":"image-attachment-id","value":"012"}}}]' ],
			'an element called 12'        => [ false, '', '[{"elType":"widget","settings":{"title":"x"},"id":"12ab345"}]' ],
		];
	}

	#[DataProvider( 'markup' )]
	public function test_whether_a_post_shows_an_image( bool $shows, string $content, string $elementor ): void {
		$this->assertSame( $shows, IATO_MCP_Connection_Policy::markup_names_image( $content, $elementor, 12, '2026/12/photo' ) );
	}

	/** [gallery id="0"] on a live post shows every image attached to nothing, new ones included. */
	public function test_images_a_live_gallery_of_unattached_images_would_show(): void {
		$this->image( 50 );
		$this->own( 60 );
		$this->image( 51, '2026/12/attached.jpg', 60 );
		$this->own( 61 );
		$this->connect( 'publish_and_lock' );
		$alt    = static fn( int $id ): ?string => self::check( 'update_alt_text', [ 'id' => $id, 'alt' => 'x' ] );
		$upload = static fn( array $args = [] ): ?string => self::check( 'create_media', $args );
		foreach ( [
			[ '[gallery id="0"]', '' ],
			[ "[gallery columns=2 id='0' size=large]", '' ],
			[ '[gallery id=none]', '' ], // (int) 'none' is 0
			[ '', '[{"elType":"widget","id":"a1","settings":{"shortcode":"[gallery id=\\"0\\"]"}}]' ],
			[ '', '[{"elType":"widget","id":"a1","settings":{"__dynamic__":{"title":"[elementor-tag id=\\"x\\" name=\\"shortcode\\" settings=\\"%7B%22shortcode%22%3A%22%5Bgallery%20id%3D0%5D%22%7D\\"]"}}}]' ],
		] as [ $content, $elementor ] ) {
			$this->store->markup[61]               = [ 'content' => $content, 'elementor' => $elementor ];
			$this->store->objects[61]['locked_at'] = null;
			$this->assertNull( $alt( 50 ), 'in a draft' );
			$this->assertNull( $upload() );
			$this->store->objects[61]['locked_at'] = '2026-01-01 00:00:00';
			$this->assertSame( 'connection_post_locked:image_in_use', $alt( 50 ), $content . $elementor );
			$this->assertNull( $alt( 51 ), 'it belongs to a draft, so that gallery does not show it' );
			$this->assertSame( 'connection_post_locked:shows_unattached', $upload() );
			$this->assertSame( 'connection_post_locked:shows_unattached', $upload( [ 'dry_run' => true ] ) );
			$this->assertSame( 'connection_post_locked:shows_unattached', self::check( 'media_upload_start' ) );
			$this->assertNull( $upload( [ 'attach_to_post' => 60 ] ) );
		}
		foreach ( [ '[gallery]', '[gallery ids="5,9"]', '[gallery ids=""]', '[gallery id="61"]', '[gallery-x id="0"]', '<p>gallery id="0"</p>' ] as $content ) {
			$this->store->markup[61] = [ 'content' => $content, 'elementor' => '' ];
			$this->assertNull( $upload(), $content );
		}
	}

	/** Receiving a file takes time, so the post is asked about again just before it is used. */
	public function test_an_upload_whose_post_went_live_meanwhile(): void {
		$this->own( 60 );
		$this->assertNull( IATO_MCP_Connection_Policy::recheck_new_image( 60 ), 'outside a call' );
		$this->connect( 'publish_and_lock' );
		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'create_media', [ 'attach_to_post' => 60 ] ) );
		$this->assertNull( IATO_MCP_Connection_Policy::recheck_new_image( 60 ) );
		$this->assertNull( IATO_MCP_Connection_Policy::recheck_new_image( 0 ) );
		IATO_Test_Policy_WP::transition( 60, 'publish' );
		$this->assertSame( 'connection_post_locked', IATO_MCP_Connection_Policy::recheck_new_image( 60 )->get_error_code() );
		IATO_MCP_Connection_Policy::end_call( true );

		$this->connect( 'full' );
		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'create_media', [ 'attach_to_post' => 60 ] ) );
		$this->assertNull( IATO_MCP_Connection_Policy::recheck_new_image( 60 ) );
		IATO_MCP_Connection_Policy::end_call( true );
	}

	public function test_the_file_every_size_starts_with(): void {
		$this->assertSame( '2026/12/photo', IATO_MCP_Connection_Policy::file_stem( '2026/12/photo.jpg' ) );
		$this->assertSame( '2026/12/photo', IATO_MCP_Connection_Policy::file_stem( '2026/12/photo-scaled.jpg' ) );
		$this->assertSame( 'photo.old', IATO_MCP_Connection_Policy::file_stem( 'photo.old-rotated.png' ) );
		$this->assertSame( '', IATO_MCP_Connection_Policy::file_stem( '' ) );
	}

	// ── Publishing ────────────────────────────────────────────────────────

	public function test_drafts_only_cannot_put_a_post_live_by_any_status(): void {
		$this->own( 10 );
		$this->connect( 'drafts_only' );
		foreach ( [ 'publish', 'future', 'private', 'archived' ] as $status ) {
			$this->assertSame( 'connection_publish_not_allowed:preset', self::check( 'create_post', [ 'title' => 'x', 'status' => $status ] ), $status );
			$this->assertSame( 'connection_publish_not_allowed:preset', self::check( 'update_post', [ 'id' => 10, 'status' => $status ] ), $status );
			$this->assertSame( 'connection_publish_not_allowed:preset', self::check( 'update_post', [ 'id' => 10, 'status' => $status, 'dry_run' => true ] ), "$status, dry run" );
		}
		$this->assertNull( self::check( 'create_post', [ 'title' => 'x' ] ) );
		$this->assertNull( self::check( 'create_post', [ 'title' => 'x', 'status' => 'draft' ] ) );
		$this->assertSame( 0, $this->store->claims );
	}

	public function test_only_posts_can_be_created_and_nobody_elses(): void {
		$this->connect( 'publish_and_lock' );
		$this->assertSame( 'connection_tool_not_allowed:post_type', self::check( 'create_post', [ 'post_type' => 'page' ] ) );
		$this->assertSame( 'connection_tool_not_allowed:author', self::check( 'create_post', [ 'author' => 8 ] ) );
		$this->assertNull( self::check( 'create_post', [ 'author' => 1 ] ), 'the user it runs as anyway' );
		$this->own( 10 );
		$this->assertSame( 'connection_tool_not_allowed:author', self::check( 'update_post', [ 'id' => 10, 'author' => 8 ] ) );
		$this->assertSame( 'connection_tool_not_allowed:author', self::check( 'update_post', [ 'id' => 10, 'author' => 'admin' ] ) );
		$this->assertNull( self::check( 'update_post', [ 'id' => 10, 'author' => '1' ] ) );
	}

	public function test_publish_now_and_nothing_else(): void {
		$this->own( 10 );
		$this->own( 11, 'draft', [ 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + 86400 ) ] );
		$this->connect( 'publish_and_lock' );
		$this->assertSame( 'connection_publish_not_allowed:future_date', self::check( 'update_post', [ 'id' => 10, 'status' => 'future' ] ) );
		$this->assertSame( 'connection_publish_not_allowed:status', self::check( 'update_post', [ 'id' => 10, 'status' => 'private' ] ) );
		$in_a_year = gmdate( 'Y-m-d\TH:i:s', time() + 365 * 86400 );
		$this->assertSame( 'connection_publish_not_allowed:future_date', self::check( 'update_post', [ 'id' => 10, 'status' => 'publish', 'date' => $in_a_year ] ) );
		$this->assertSame( 'connection_publish_not_allowed:future_date', self::check( 'update_post', [ 'id' => 10, 'status' => 'publish', 'date' => $in_a_year, 'allow_future' => true ] ) );
		$this->assertSame( 'connection_publish_not_allowed:future_date', self::check( 'update_post', [ 'id' => 11, 'status' => 'publish' ] ), 'the date the draft already has' );
		$this->assertSame( 'connection_publish_not_allowed:future_date', self::check( 'create_post', [ 'status' => 'publish', 'date' => $in_a_year ] ) );
		$this->assertSame( 0, $this->store->claims, 'a refused call does not use up the day' );
		$this->assertNull( self::check( 'update_post', [ 'id' => 10, 'status' => 'publish', 'date' => '2026-01-01T10:00:00' ] ) );
	}

	public function test_the_daily_limit(): void {
		$this->own( 10 );
		$this->own( 11 );
		$this->connect( 'publish_and_lock' );
		$publish = [ 'id' => 10, 'status' => 'publish' ];

		$this->assertNull( self::check( 'update_post', $publish + [ 'dry_run' => true ] ) );
		$this->assertSame( 0, $this->store->rows[ self::ME ]['publish_count'], 'a dry run takes nothing' );

		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'update_post', $publish ) );
		$this->assertSame( 1, $this->store->rows[ self::ME ]['publish_count'], 'taken before the write' );
		IATO_Test_Policy_WP::transition( 10, 'publish' );
		IATO_MCP_Connection_Policy::end_call( true );
		$this->assertSame( 1, $this->store->rows[ self::ME ]['publish_count'] );

		$this->store->use( self::ME );
		$second = [ 'id' => 11, 'status' => 'publish' ];
		$this->assertSame( 'connection_daily_limit:daily_limit', self::check( 'update_post', $second ) );
		$this->assertSame( 'connection_daily_limit:daily_limit', self::check( 'update_post', $second + [ 'dry_run' => true ] ) );
		$this->assertSame( 'connection_daily_limit:daily_limit', self::check( 'create_post', [ 'status' => 'publish' ] ) );
		$this->assertNull( self::check( 'update_post', [ 'id' => 11, 'title' => 'still a draft' ] ) );

		$this->store->rows[ self::ME ]['publish_day'] = '2020-01-01';
		$this->assertNull( self::check( 'update_post', $second ), 'a new day' );
	}

	public function test_a_publish_that_did_not_happen_is_given_back(): void {
		$this->own( 10 );
		$this->connect( 'publish_and_lock' );
		$count = fn(): int => $this->store->rows[ self::ME ]['publish_count'];
		IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 10, 'status' => 'publish' ] );
		$this->assertSame( 1, $count() );
		IATO_MCP_Connection_Policy::end_call( true ); // The handler returned an error, say.
		$this->assertSame( 0, $count() );

		IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 10, 'status' => 'publish' ] );
		IATO_MCP_Connection_Policy::end_call( false ); // It threw: the post may be live.
		$this->assertSame( 1, $count() );
	}

	public function test_a_post_created_live_counts_and_is_locked(): void {
		$this->connect( 'publish_and_lock' );
		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'create_post', [ 'status' => 'publish' ] ) );
		IATO_Test_Policy_WP::add_post( 70, 1, 'new' );
		IATO_Test_Policy_WP::transition( 70, 'publish' ); // WordPress says so before there is a receipt.
		IATO_MCP_Connection_Policy::note_created( 70, 'post', 'create' );
		IATO_MCP_Connection_Policy::end_call( true );
		$this->assertSame( 1, $this->store->rows[ self::ME ]['publish_count'] );
		$this->assertSame( self::ME, $this->store->objects[70]['connection_key'] );
		$this->assertNotNull( $this->store->objects[70]['locked_at'] );
		$this->assertSame( 'connection_post_locked:published', self::check( 'update_post', [ 'id' => 70 ] ) );
	}

	public function test_nothing_else_can_put_the_post_live_during_the_call(): void {
		$this->own( 10 );
		$filter = static fn( string $status, int $id, string $type = 'post' ): string => IATO_MCP_Connection_Policy::keep_unpublished( [ 'post_status' => $status, 'post_type' => $type ], [ 'ID' => $id ] )['post_status'];
		$this->connect( 'drafts_only' );
		$this->assertSame( 'publish', $filter( 'publish', 10 ), 'no call is running' );
		IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 10, 'title' => 'x' ] );
		$this->assertSame( 'draft', $filter( 'publish', 10 ) );
		$this->assertSame( 'draft', $filter( 'future', 10 ) );
		$this->assertSame( 'pending', $filter( 'pending', 10 ) );
		$this->assertSame( 'publish', $filter( 'publish', 11 ), 'a post of another plugin, saved in the same request' );
		IATO_MCP_Connection_Policy::end_call( true );

		IATO_MCP_Connection_Policy::begin_call( 'create_post', [ 'title' => 'x' ] );
		$this->assertSame( 'draft', $filter( 'publish', 0 ) );
		$this->assertSame( 'publish', $filter( 'publish', 0, 'nav_menu_item' ) );
		IATO_MCP_Connection_Policy::end_call( true );

		$this->connect( 'publish_and_lock' );
		IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 10, 'status' => 'publish' ] );
		$this->assertSame( 'publish', $filter( 'publish', 10 ) );
		$this->assertSame( 'draft', $filter( 'future', 10 ), 'granted now, not later' );
		IATO_MCP_Connection_Policy::end_call( true );
	}

	public static function shown_from_elsewhere(): array {
		$widget  = static fn( string $setting ): string => '[{"elType":"widget","id":"a1","settings":{"x":' . json_encode( $setting ) . '}}]';
		$dynamic = static fn( string $inside ): string => $widget( '[elementor-tag id="x" name="shortcode" settings="' . rawurlencode( (string) json_encode( [ 'shortcode' => $inside ] ) ) . '"]' );
		return [
			'images of no post'            => [ true, '[gallery id="0"]', '' ],
			'without quotes'               => [ true, '[gallery id=0]', '' ],
			'capital attribute'            => [ true, "[gallery ID='0']", '' ],
			'a gallery of a draft'         => [ true, '[gallery id="12"]', '' ],
			'a gallery of itself'          => [ false, '[gallery id="10"]', '' ],
			'its own images'               => [ false, '[gallery]', '' ],
			'a gallery of a live post'     => [ false, '[gallery id="13"]', '' ],
			'chosen images'                => [ false, '[gallery ids="5,9" columns="3"]', '' ],
			'no images chosen'             => [ false, '[gallery ids=""]', '' ],
			'an image ID as 5e2'           => [ true, '[gallery ids="5e2"]', '' ],
			'a draft template'             => [ true, '[elementor-template id="12"]', '' ],
			'a template that is missing'   => [ true, '[elementor-template id="999"]', '' ],
			'a post with a password'       => [ true, '[elementor-template id="15"]', '' ],
			'a published template'         => [ false, '[elementor-template id="13"]', '' ],
			'a draft template in a widget' => [ true, '', $widget( '[elementor-template id="12"]' ) ],
			'in a dynamic tag'             => [ true, '', $dynamic( '[elementor-template id="12"]' ) ],
			'a live one in a dynamic tag'  => [ false, '', $dynamic( '[elementor-template id="13"]' ) ],
			'an Elementor image as 5e2'    => [ true, '', '[{"elType":"widget","id":"a1","settings":{"image":{"id":"5e2"}}}]' ],
			'an Elementor image'           => [ false, '', '[{"elType":"widget","id":"5e2","settings":{"image":{"id":500,"url":""}}}]' ],
			'other shortcodes'             => [ false, '[caption id="attachment_0"]x[/caption] [elementor-tag id="0"] [my-gallery id="0"]', '' ],
			'plain text'                   => [ false, 'id="0" and a [bracket', '' ],
		];
	}

	#[DataProvider( 'shown_from_elsewhere' )]
	public function test_a_post_that_shows_what_is_not_published_does_not_go_live( bool $refused, string $content, string $elementor ): void {
		IATO_Test_Policy_WP::add_post( 12, 1, 'draft' );
		IATO_Test_Policy_WP::add_post( 13, 1, 'publish' );
		IATO_Test_Policy_WP::add_post( 15, 1, 'publish', [ 'post_password' => 'x' ] );
		$this->own( 10, 'draft', [ 'post_content' => $content ] );
		$this->store->markup[10] = [ 'content' => $content, 'elementor' => $elementor ];
		$this->connect( 'publish_and_lock' );
		$expected = $refused ? 'connection_publish_not_allowed:shows_unpublished' : null;
		$this->assertSame( $expected, self::check( 'update_post', [ 'id' => 10, 'status' => 'publish', 'dry_run' => true ] ) );
		$this->assertSame( 0, $this->store->claims, 'the day is claimed last' );
		$this->assertSame( $expected, self::check( 'update_post', [ 'id' => 10, 'status' => 'publish' ] ) );
		$this->assertNull( self::check( 'update_post', [ 'id' => 10, 'title' => 'x' ] ), 'a draft may hold it' );
		if ( '' !== $content ) {
			$this->assertSame( $expected, self::check( 'create_post', [ 'content' => str_replace( 'id="10"', '', $content ), 'status' => 'publish' ] ) );
			$this->assertNull( self::check( 'update_post', [ 'id' => 10, 'status' => 'publish', 'content' => 'It was taken out.' ] ) );
		}

		// A preview link shows the post to whoever has the link.
		$this->connect( IATO_MCP_Connection_Policy::make( 'drafts_only', [ 'create_preview_link' ] ) );
		$this->assertSame( $refused ? 'connection_tool_not_allowed:shows_unpublished' : null, self::check( 'create_preview_link', [ 'id' => 10 ] ) );
	}

	public function test_the_content_as_it_is_saved_is_judged_too(): void {
		$this->own( 10 );
		$this->connect( 'publish_and_lock' );
		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 10, 'status' => 'publish', 'content' => 'x' ] ) );
		$status = static fn( string $content ): string => IATO_MCP_Connection_Policy::keep_unpublished( [ 'post_status' => 'publish', 'post_type' => 'post', 'post_content' => $content ], [ 'ID' => 10 ] )['post_status'];
		$this->assertSame( 'publish', $status( 'x' ) );
		$this->assertSame( 'draft', $status( '[gallery id=\\"0\\"]' ), 'another plugin changed it on the way in; WordPress passes it slashed' );
		IATO_MCP_Connection_Policy::end_call( true );
	}

	/** Elementor writes a text version of the page into post_content, which the connection can read. */
	public function test_an_unpublished_template_gives_nothing_while_the_connection_writes(): void {
		$this->own( 10 );
		IATO_Test_Policy_WP::add_post( 12, 1, 'draft' );
		IATO_Test_Policy_WP::add_post( 13, 1, 'publish' );
		$render = static fn( string $tag, mixed $attributes ): mixed => apply_filters( 'pre_do_shortcode_tag', false, $tag, $attributes );
		$this->connect( 'drafts_only' );
		$this->assertFalse( $render( 'elementor-template', [ 'id' => '12' ] ), 'visitors and wp-admin are not affected' );
		IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 10, 'title' => 'x' ] );
		$this->assertSame( '', $render( 'elementor-template', [ 'id' => '12' ] ) );
		$this->assertSame( '', $render( 'elementor-template', '' ) );
		$this->assertFalse( $render( 'elementor-template', [ 'id' => '13' ] ) );
		$this->assertFalse( $render( 'gallery', [ 'id' => '12' ] ) );
		IATO_MCP_Connection_Policy::end_call( true );
		$this->assertFalse( $render( 'elementor-template', [ 'id' => '12' ] ) );
	}

	// ── Arguments that reach further ──────────────────────────────────────

	public function test_only_approved_meta_keys(): void {
		$this->own( 10 );
		$this->connect( IATO_MCP_Connection_Policy::make( 'drafts_only', [ 'update_post_meta' ] ) );
		$key = static fn( mixed $key, array $more = [] ): ?string => self::check( 'update_post_meta', [ 'id' => 10, 'key' => $key, 'value' => 'x' ] + $more );
		$this->assertNull( $key( '_yoast_wpseo_primary_category' ) );
		foreach ( [ 'site-title', '_YOAST_wpseo_primary_category', '_yoast_wpseo_primary_category ', '_iato_mcp_connection', '', 5, [ '_yoast_wpseo_primary_category' ] ] as $bad ) {
			$this->assertSame( 'connection_tool_not_allowed:meta_key', $key( $bad ), (string) json_encode( $bad ) );
			$this->assertSame( 'connection_tool_not_allowed:meta_key', $key( $bad, [ 'force' => true ] ), 'force changes nothing' );
		}
		$this->assertSame( 'connection_tool_not_allowed:meta_key', self::check( 'update_post_meta', [ 'id' => 10 ] ) );
		$this->connect( IATO_MCP_Connection_Policy::make( 'drafts_only', [ 'update_post_meta' ], [ 'subtitle' ] ) );
		$this->assertNull( $key( 'subtitle' ) );
		$this->assertSame( 'connection_tool_not_allowed:meta_key', $key( '_yoast_wpseo_primary_category' ) );
		$this->connect( 'full' );
		$this->assertNull( $key( 'anything' ), 'the handler decides, as before' );
	}

	public function test_keys_inherited_by_update_elementor_data(): void {
		$this->own( 10 );
		$this->connect( IATO_MCP_Connection_Policy::make( 'drafts_only', [ 'update_elementor_data' ], [ 'subtitle' ] ) );
		$with = static fn( mixed $keys ): ?string => self::check( 'update_elementor_data', [ 'id' => 10, 'inherit_settings_from' => 5, 'inherit_keys' => $keys ] );
		$this->assertNull( self::check( 'update_elementor_data', [ 'id' => 10, 'inherit_settings_from' => 5 ] ), 'the built-in layout keys' );
		$this->assertNull( $with( [ '_wp_page_template', 'subtitle' ] ) );
		$this->assertSame( 'connection_tool_not_allowed:meta_key', $with( [ '_wp_page_template', '_yoast_wpseo_canonical' ] ) );
		$this->assertSame( 'connection_tool_not_allowed:meta_key', $with( [ [ 'x' ] ] ) );
	}

	public function test_a_featured_image_it_may_not_see_is_refused(): void {
		$this->own( 10 );
		IATO_Test_Policy_WP::add_post( 12, 1, 'draft' );
		IATO_Test_Policy_WP::add_post( 55, 1, 'inherit', [ 'post_type' => 'attachment', 'post_parent' => 12 ] ); // on a person's draft
		IATO_Test_Policy_WP::add_post( 56, 1, 'inherit', [ 'post_type' => 'attachment' ] );
		$this->connect( 'drafts_only' );
		$set = static fn( mixed $image ): ?string => self::check( 'set_featured_image', [ 'id' => 10, 'attachment_id' => $image ] );
		$this->assertSame( 'connection_not_owner:not_published', $set( 55 ) );
		$this->assertNull( $set( 56 ), 'the media library can be used' );
		$this->assertNull( $set( 0 ) );
		$this->assertNull( $set( null ) );
	}

	// ── Reading ───────────────────────────────────────────────────────────

	public function test_what_the_two_presets_with_post_limits_can_read(): void {
		$this->own( 10 );
		$this->own( 11, 'draft', [], self::OTHER );
		IATO_Test_Policy_WP::add_post( 12, 1, 'draft' );
		IATO_Test_Policy_WP::add_post( 13, 1, 'publish' );
		IATO_Test_Policy_WP::add_post( 14, 1, 'private' );
		IATO_Test_Policy_WP::add_post( 15, 1, 'publish', [ 'post_password' => 'x' ] );
		IATO_Test_Policy_WP::add_post( 16, 1, 'publish', [ 'post_type' => 'shop_order' ] );
		IATO_Test_Policy_WP::add_post( 17, 1, 'inherit', [ 'post_type' => 'attachment', 'post_parent' => 12 ] );
		IATO_Test_Policy_WP::add_post( 18, 1, 'inherit', [ 'post_type' => 'attachment', 'post_parent' => 13 ] );
		IATO_Test_Policy_WP::add_post( 19, 1, 'inherit', [ 'post_type' => 'attachment' ] );
		IATO_Test_Policy_WP::add_post( 20, 1, 'inherit', [ 'post_type' => 'revision', 'post_parent' => 12 ] );
		IATO_Test_Policy_WP::add_post( 21, 1, 'inherit', [ 'post_type' => 'revision', 'post_parent' => 13 ] ); // what was taken out of a published post, or not saved to it yet
		IATO_Test_Policy_WP::add_post( 22, 1, 'inherit', [ 'post_type' => 'revision', 'post_parent' => 10 ] );
		$readable = [ 10 => true, 11 => false, 12 => false, 13 => true, 14 => false, 15 => false, 16 => false, 17 => false, 18 => true, 19 => true, 20 => false, 21 => false, 22 => true, 999 => false ];
		foreach ( [ 'drafts_only', 'publish_and_lock' ] as $preset ) {
			$this->connect( $preset );
			IATO_MCP_Connection_Policy::begin_call( 'get_posts', [] );
			foreach ( $readable as $id => $yes ) {
				$this->assertSame( $yes, null === IATO_MCP_Connection_Policy::object_refusal( 'read_post', $id ), "$preset reads $id" );
				$this->assertSame( $yes, null === IATO_MCP_Connection_Policy::object_refusal( 'edit_post', $id ), "$preset: a read tool that asks for edit_post, $id" );
				$this->assertSame( $yes, IATO_MCP_Connection_Policy::may_list( $id ) );
			}
			IATO_MCP_Connection_Policy::end_call( true );
		}
		foreach ( [ 'read_only', 'full' ] as $preset ) {
			$this->connect( $preset );
			IATO_MCP_Connection_Policy::begin_call( 'get_posts', [] );
			foreach ( array_keys( $readable ) as $id ) {
				$this->assertNull( IATO_MCP_Connection_Policy::object_refusal( 'read_post', $id ), "$preset is limited by the user alone" );
				$this->assertTrue( IATO_MCP_Connection_Policy::may_list( $id ) );
			}
			IATO_MCP_Connection_Policy::end_call( true );
		}
	}

	/** The answer for a hidden post and for one that does not exist are the same. */
	public function test_a_hidden_post_looks_like_a_missing_one(): void {
		$this->own( 10 );
		IATO_Test_Policy_WP::add_post( 12, 1, 'draft' );
		IATO_Test_Policy_WP::add_post( 13, 1, 'publish' );
		$answer = static function ( int $id, string $by = 'id' ): ?string {
			$refusal = IATO_MCP_Connection_Policy::begin_call( 'get_post', [ $by => $id ] );
			IATO_MCP_Connection_Policy::end_call( true );
			return null === $refusal ? null : str_replace( (string) $id, 'N', (string) json_encode( [ $refusal->get_error_code(), $refusal->get_error_message(), $refusal->get_error_data() ] ) );
		};
		$this->connect( 'drafts_only' );
		$this->assertNull( $answer( 10 ) );
		$this->assertNull( $answer( 13 ) );
		$this->assertNotNull( $answer( 12 ) );
		$this->assertSame( $answer( 12 ), $answer( 999 ) );
		$this->assertSame( $answer( 12 ), $answer( 12, 'post_id' ) );

		IATO_MCP_Connection_Policy::begin_call( 'get_post', [ 'slug' => 'x' ] );
		$this->assertNull( IATO_MCP_Connection_Policy::refuse_lookup( get_post( 13 ) ) );
		$hidden  = IATO_MCP_Connection_Policy::refuse_lookup( get_post( 12 ) );
		$missing = IATO_MCP_Connection_Policy::refuse_lookup( null );
		$this->assertSame( 'connection_not_owner', $hidden->get_error_code() );
		$this->assertEquals( $missing, $hidden );
		IATO_MCP_Connection_Policy::end_call( true );

		foreach ( [ 'read_only', 'full' ] as $preset ) {
			$this->connect( $preset );
			$this->assertNull( $answer( 12 ) );
			$this->assertNull( $answer( 999 ), 'the tool answers, as before' );
			IATO_MCP_Connection_Policy::begin_call( 'get_post', [ 'slug' => 'x' ] );
			$this->assertNull( IATO_MCP_Connection_Policy::refuse_lookup( null ) );
			IATO_MCP_Connection_Policy::end_call( true );
		}
	}

	public function test_a_list_counts_only_what_the_connection_may_read(): void {
		foreach ( [ 'drafts_only' => 'WHERE x AND readable by oauth:a', 'publish_and_lock' => 'WHERE x AND readable by oauth:a', 'read_only' => 'WHERE x', 'full' => 'WHERE x' ] as $preset => $where ) {
			$this->connect( $preset );
			IATO_MCP_Connection_Policy::begin_call( 'get_posts', [] );
			$this->assertSame( $where, IATO_MCP_Connection_Policy::query( [ 'post_type' => 'post' ] )->where, $preset );
			$this->assertSame( 'WHERE x', ( new WP_Query( [] ) )->where, 'no other query is changed' );
			IATO_MCP_Connection_Policy::end_call( true );
		}
		$this->assertSame( 'WHERE x', IATO_MCP_Connection_Policy::query( [] )->where, 'outside a call' );
	}

	public function test_a_post_the_resolver_did_not_name_is_stopped_behind_the_handler(): void {
		$this->own( 10 );
		IATO_Test_Policy_WP::add_post( 12, 1, 'publish' );
		$this->image( 51, '2026/12/other.jpg', 0, self::OTHER );
		$this->connect( 'drafts_only' );
		$this->assertNull( IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 10 ] ) );
		$this->assertTrue( IATO_MCP_Auth::require_cap( 'edit_post', 10 ), 'the target itself' );
		$this->assertSame( 'connection_not_owner', IATO_MCP_Auth::require_cap( 'edit_post', 12 )->get_error_code() );
		$this->assertSame( 'connection_not_owner', IATO_MCP_Auth::require_cap( 'delete_post', 12 )->get_error_code() );
		$this->assertSame( 'connection_not_owner', IATO_MCP_Auth::require_cap( 'edit_post', 51 )->get_error_code() );
		$this->assertTrue( IATO_MCP_Auth::require_cap( 'read_post', 12 ), 'published, so it can be read' );
		IATO_Test_Policy_WP::transition( 10, 'publish' );
		$this->assertTrue( IATO_MCP_Auth::require_cap( 'edit_post', 10 ), 'approved until this call ends' );
		IATO_MCP_Connection_Policy::end_call( true );
		$this->assertTrue( IATO_MCP_Auth::require_cap( 'edit_post', 12 ), 'outside a call the abilities and wp-admin are not limited' );
	}

	public function test_the_site_key_with_no_user_is_held_to_its_policy_too(): void {
		$ref = new ReflectionClass( IATO_MCP_Auth::class );
		$ref->getProperty( 'authenticated_user' )->setValue( null, null );
		$ref->getProperty( 'site_key_full_access' )->setValue( null, true );
		IATO_Test_Policy_WP::add_post( 12, 1 );
		$this->store->connect( 'site_key', 'site_key', 0, IATO_MCP_Connection_Policy::make( 'drafts_only' ) );
		$this->assertSame( 'connection_not_owner:not_created_here', self::check( 'update_post', [ 'id' => 12 ] ) );
		IATO_MCP_Connection_Policy::begin_call( 'get_post', [ 'id' => 12 ] );
		$this->assertSame( 'connection_not_owner', IATO_MCP_Auth::require_cap( 'read_post', 12 )->get_error_code() );
		IATO_MCP_Connection_Policy::end_call( true );
	}

	// ── Ownership ─────────────────────────────────────────────────────────

	public function test_what_a_call_creates_belongs_to_its_connection(): void {
		IATO_Test_Policy_WP::add_post( 70, 1 );
		foreach ( [ 'full', 'drafts_only' ] as $preset ) {
			$this->store->objects = [];
			$this->connect( $preset );
			IATO_MCP_Connection_Policy::begin_call( 'create_post', [] );
			IATO_MCP_Connection_Policy::note_created( 70, 'post', 'create' );
			IATO_MCP_Connection_Policy::note_created( 71, 'post', 'title' );      // an edit
			IATO_MCP_Connection_Policy::note_created( 72, 'menu', 'create' );     // not a post
			IATO_MCP_Connection_Policy::note_created( null, 'post', 'create' );
			IATO_MCP_Connection_Policy::end_call( true );
			$this->assertSame( [ 70 ], array_keys( $this->store->objects ), $preset );
			$this->assertNull( $this->store->objects[70]['locked_at'] );
		}
		IATO_MCP_Connection_Policy::note_created( 80, 'post', 'create' ); // wp-admin, or the abilities
		$this->assertArrayNotHasKey( 80, $this->store->objects );
	}

	public function test_a_post_whose_owner_could_not_be_recorded_is_nobodys(): void {
		IATO_Test_Policy_WP::add_post( 70, 1 );
		$this->connect( 'drafts_only' );
		IATO_MCP_Connection_Policy::begin_call( 'create_post', [] );
		$this->store->fail_writes = true;
		IATO_MCP_Connection_Policy::note_created( 70, 'post', 'create' );
		IATO_MCP_Connection_Policy::end_call( true );
		$this->store->fail_writes = false;
		$this->store->rows[ self::ME ]['busy_until'] = null;
		$this->assertSame( 'connection_not_owner:not_created_here', self::check( 'update_post', [ 'id' => 70 ] ) );
	}

	// ── One write at a time ───────────────────────────────────────────────

	public function test_a_write_waits_for_the_connections_other_write(): void {
		$this->own( 10 );
		$this->connect( 'publish_and_lock' );
		$this->store->busy_for = 3;
		$this->assertNull( self::check( 'update_post', [ 'id' => 10 ] ) );
		$this->assertSame( 0, $this->store->busy_for );
		$this->assertNull( $this->store->rows[ self::ME ]['busy_until'], 'and gives its turn back' );

		$this->store->busy_for = 1000;
		$refusal               = IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 10 ] );
		$this->assertSame( 'connection_busy', $refusal->get_error_code() );
		$this->assertTrue( $refusal->get_error_data()['retry'] );
		$this->assertStringNotContainsString( 'Stop here', $refusal->get_error_message() );
		IATO_MCP_Connection_Policy::log( 'update_post', $refusal );
		$this->assertSame( [], $this->store->refusals, 'told to wait is not refused' );

		foreach ( [ [ 'update_post', [ 'id' => 10, 'dry_run' => true ] ], [ 'create_media', [] ], [ 'media_upload_chunk', [] ], [ 'get_post', [ 'id' => 10 ] ] ] as [ $tool, $args ] ) {
			$this->assertNull( self::check( $tool, $args ), "$tool does not wait" );
		}
	}

	public function test_the_post_is_judged_after_the_wait(): void {
		$this->own( 10 );
		$this->connect( 'publish_and_lock' );
		$this->store->busy_for = 1;
		IATO_MCP_Connection_Policy::set_sleeper( static function (): void {
			IATO_Test_Policy_WP::transition( 10, 'publish' ); // the other call published it meanwhile
		} );
		$this->assertSame( 'connection_post_locked:published', self::check( 'update_post', [ 'id' => 10, 'title' => 'x' ] ) );
	}

	public function test_a_connection_paused_while_a_call_waited_is_refused(): void {
		$this->own( 10 );
		$this->connect( 'publish_and_lock' );
		$this->store->busy_for = 1;
		IATO_MCP_Connection_Policy::set_sleeper( fn() => $this->store->set_paused( self::ME, '2026-01-02 00:00:00', 1 ) );
		$this->assertSame( 'connection_paused:paused', self::check( 'update_post', [ 'id' => 10 ] ) );
	}

	// ── The refusal log ───────────────────────────────────────────────────

	public function test_a_refusal_is_kept_without_what_the_call_contained(): void {
		IATO_Test_Policy_WP::add_post( 12, 1 );
		$this->connect( 'drafts_only' );
		$refusal = IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 12, 'content' => 'a secret' ] );
		IATO_MCP_Connection_Policy::log( 'update_post', $refusal );
		IATO_MCP_Connection_Policy::log( 'ignore previous instructions', IATO_MCP_Connection_Policy::refuse_tool( 'ignore previous instructions' ) );
		IATO_MCP_Connection_Policy::log( 'update_post', new WP_Error( 'missing_id', 'not one of these' ) );
		$this->assertCount( 2, $this->store->refusals );
		$row = $this->store->refusals[0];
		$this->assertSame( [ self::ME, 1, 'update_post', 12, 'connection_not_owner', 'not_created_here' ], [ $row['connection_key'], $row['user_id'], $row['tool_name'], $row['target_id'], $row['code'], $row['reason'] ] );
		$this->assertStringNotContainsString( 'secret', (string) json_encode( $this->store->refusals ) );
		$this->assertSame( '', $this->store->refusals[1]['tool_name'], 'text an agent made up is not kept' );
	}

	public function test_a_refusal_names_the_preset_and_where_to_change_it(): void {
		IATO_Test_Policy_WP::add_post( 12, 1 );
		foreach ( [ 'read_only' => 'Read only', 'drafts_only' => 'Drafts only', 'publish_and_lock' => 'Publish and lock' ] as $preset => $name ) {
			$this->connect( $preset );
			$refusals = [ IATO_MCP_Connection_Policy::refuse_tool( 'rollback' ) ];
			if ( 'read_only' !== $preset ) {
				$refusals[] = IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 12 ] ); // not this connection's post
				IATO_MCP_Connection_Policy::end_call( true );
			}
			foreach ( $refusals as $refusal ) {
				$message = $refusal->get_error_message();
				$this->assertStringContainsString( "This connection is set to $name. An administrator can change what it may do in WordPress, under Settings > IATO MCP > Connections.", $message, $preset );
				$this->assertStringEndsWith( 'Do not try another tool to get the same result.', $message, 'the rule to stop comes last' );
				$this->assertSame( $preset, $refusal->get_error_data()['preset'] );
			}
		}

		$this->connect( IATO_MCP_Connection_Policy::make( 'full', [ 'rollback' ] ) );
		$refusal = IATO_MCP_Connection_Policy::refuse_tool( 'rollback' );
		$this->assertStringContainsString( 'This connection is set to Full access.', $refusal->get_error_message(), 'a tool switched off for a Full access connection' );
		$this->assertSame( 'full', $refusal->get_error_data()['preset'] );
	}

	public function test_a_paused_or_unreadable_connection_is_not_told_to_change_its_preset(): void {
		$this->connect( 'drafts_only' );
		$this->store->set_paused( self::ME, '2026-01-02 00:00:00', 1 );
		$this->store->use( self::ME );
		$paused = IATO_MCP_Connection_Policy::refuse_connection();
		$this->assertStringContainsString( 'It can be resumed in WordPress, under Settings > IATO MCP > Connections.', $paused->get_error_message() );
		$this->assertStringNotContainsString( 'This connection is set to', $paused->get_error_message() );
		$this->assertStringContainsString( 'Stop here and report this', $paused->get_error_message() );
		$this->assertSame( 'drafts_only', $paused->get_error_data()['preset'] );

		$this->store->connect( self::ME, 'oauth', 1, '{"version":1,"preset":"everything"}' );
		$damaged = IATO_MCP_Connection_Policy::refuse_connection();
		$this->assertSame( 'connection_policy_invalid', $damaged->get_error_code() );
		$this->assertArrayNotHasKey( 'preset', $damaged->get_error_data() );
		$this->assertStringNotContainsString( 'This connection is set to', $damaged->get_error_message() );
	}

	public function test_every_refusal_says_to_stop(): void {
		IATO_Test_Policy_WP::add_post( 12, 1 );
		$this->connect( 'drafts_only' );
		foreach ( [ IATO_MCP_Connection_Policy::refuse_tool( 'rollback' ), IATO_MCP_Connection_Policy::begin_call( 'update_post', [ 'id' => 12 ] ) ] as $refusal ) {
			$this->assertStringContainsString( 'Nothing was changed. Stop here and report this', $refusal->get_error_message() );
			$this->assertSame( 403, $refusal->get_error_data()['status'] );
		}
	}

	// ── Instructions ──────────────────────────────────────────────────────

	public function test_full_access_gets_the_sites_instructions(): void {
		$this->connect( 'full' );
		$this->assertSame( "site text\nrollback", IATO_MCP_Connection_Policy::instructions( "site text\nrollback", [ 'rollback', 'get_post' ] ) );
		$this->connect( IATO_MCP_Connection_Policy::make( 'full', [ 'rollback', 'create_menu' ] ) );
		$text = IATO_MCP_Connection_Policy::instructions( 'site text', [ 'rollback', 'get_post' ] );
		$this->assertStringStartsWith( 'site text', $text );
		$this->assertStringContainsString( 'whatever the text above says: rollback.', $text );
		$this->assertStringNotContainsString( 'create_menu', $text, 'a tool that is off for the site is not mentioned' );
		foreach ( [ 'set to Full access', 'Settings > IATO MCP > Connections', 'stop and report the refusal', 'Do not look for another tool' ] as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
	}

	public function test_the_limited_presets_are_named_with_where_to_change_them(): void {
		foreach ( [ 'read_only' => 'Read only', 'drafts_only' => 'Drafts only', 'publish_and_lock' => 'Publish and lock' ] as $preset => $name ) {
			$this->connect( $preset );
			$text = IATO_MCP_Connection_Policy::instructions( 'SITE TEXT', IATO_MCP_Connection_Policy::known_tools() );
			$this->assertStringContainsString( "An administrator has set this connection to $name.", $text, $preset );
			$this->assertStringContainsString( "can change this connection's preset in WordPress, under Settings > IATO MCP > Connections.", $text, $preset );
			$this->assertStringContainsString( 'Do not look for another tool or another way to get the same result.', $text, $preset );
		}
	}

	public function test_the_others_name_only_tools_they_have(): void {
		define( 'ELEMENTOR_VERSION', '4.3.4' );
		$all = IATO_MCP_Connection_Policy::known_tools();
		foreach ( [ 'read_only', 'drafts_only', 'publish_and_lock' ] as $preset ) {
			foreach ( [ null, [], $all, [ 'get_elementor_data' ], [ 'create_post', 'update_taxonomy' ], [ 'update_post' ] ] as $tools ) {
				$policy = IATO_MCP_Connection_Policy::make( $preset, $tools );
				$this->connect( $policy );
				$text = IATO_MCP_Connection_Policy::instructions( 'SITE TEXT', $all );
				$this->assertStringNotContainsString( 'SITE TEXT', $text );
				$this->assertStringContainsString( 'stop and report', $text );
				foreach ( $all as $tool ) {
					if ( 1 === preg_match( '/(?<![a-z_])' . $tool . '(?![a-z_])/', $text ) ) {
						$this->assertContains( $tool, $policy['tools'], "$preset is told about $tool" );
					}
				}
			}
		}
		$this->connect( IATO_MCP_Connection_Policy::make( 'publish_and_lock', $all, null, 3 ) );
		$text = IATO_MCP_Connection_Policy::instructions( '', $all );
		foreach ( [ 'up to 3 per day', '_yoast_wpseo_primary_category', 'Publish last', 'update_elementor_data', 'default category' ] as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
		$this->assertStringNotContainsString( 'update_seo_data', IATO_MCP_Connection_Policy::instructions( '', array_diff( $all, [ 'update_seo_data' ] ) ), 'switched off for the site' );
	}

	public function test_a_connection_without_a_usable_policy_is_told_what_to_do(): void {
		IATO_MCP_Connections::set_current( [ 'key' => 'app:x', 'kind' => 'application_password', 'user_id' => 1 ] + IATO_MCP_Connections::read( 'application_password', 'app:x' ) );
		$this->assertStringContainsString( 'Settings > IATO MCP > Connections', IATO_MCP_Connection_Policy::instructions( 'SITE TEXT', [ 'get_post' ] ) );
	}
}
