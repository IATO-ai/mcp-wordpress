<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * 1.21.0: deleting the plugin keeps page CSS and fonts, which are page content and
 * come back when the plugin is installed again, and removes what only works while it
 * runs: preview links (and, with page scripts, the scripts and their approvals).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class UninstallTest extends TestCase {

	/** @var list<string> */
	public static array $queries = [];
	/** @var list<string> */
	public static array $options_deleted = [];

	private function run_uninstall(): string {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'mcp-wordpress/iato-mcp.php' );
		}
		foreach ( [
			'delete_option'          => 'function delete_option( $o ) { UninstallTest::$options_deleted[] = $o; return true; }',
			'wp_clear_scheduled_hook' => 'function wp_clear_scheduled_hook( $h ) { return 0; }',
			'wp_upload_dir'          => 'function wp_upload_dir( $a = null, $b = true ) { return [ "basedir" => sys_get_temp_dir() . "/iato-no-such-dir-" . getmypid() ]; }',
			'delete_transient'       => 'function delete_transient( $t ) { return true; }',
			'wp_delete_file'         => 'function wp_delete_file( $f ) {}',
		] as $name => $code ) {
			if ( ! function_exists( $name ) ) {
				eval( $code );
			}
		}
		$GLOBALS['wpdb'] = new class() {
			public string $prefix   = 'wp_';
			public string $options  = 'wp_options';
			public string $postmeta = 'wp_postmeta';
			public function query( string $sql ): int {
				UninstallTest::$queries[] = $sql;
				return 0;
			}
			public function prepare( string $sql, mixed ...$args ): string {
				return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
			}
		};
		include IATO_MCP_DIR . 'uninstall.php';
		return implode( "\n", self::$queries );
	}

	public function test_connection_permissions_and_their_log_go(): void {
		// The bootstrap's delete_option() removes from this table.
		IATO_Test_Abilities_State::$options['iato_mcp_connections_seeded']       = '2026-12-20 00:00:00';
		IATO_Test_Abilities_State::$options['iato_mcp_connections_seed_pending'] = 1;
		$sql = $this->run_uninstall();
		foreach ( [ 'iato_mcp_connections', 'iato_mcp_connection_objects', 'iato_mcp_refusals' ] as $table ) {
			$this->assertStringContainsString( "DROP TABLE IF EXISTS wp_{$table}", $sql );
		}
		// Left behind, it would keep a later install from giving its connections their rows.
		$this->assertArrayNotHasKey( 'iato_mcp_connections_seeded', IATO_Test_Abilities_State::$options );
		$this->assertArrayNotHasKey( 'iato_mcp_connections_seed_pending', IATO_Test_Abilities_State::$options );
	}

	public function test_page_css_and_fonts_stay_and_preview_links_go(): void {
		$sql = $this->run_uninstall();
		$this->assertStringContainsString( "meta_key = '_iato_mcp_preview_links'", $sql );
		$this->assertStringNotContainsString( '_iato_mcp_page_css\'', $sql, 'page CSS is page content' );
		$this->assertStringNotContainsString( '_iato_mcp_page_fonts', $sql, 'page fonts are page content' );
		$this->assertStringContainsString( '_transient_iato_mcp_page_css_ok_%', $sql, 'the cache of checked CSS goes' );
	}

	public function test_the_review_request_leaves_nothing(): void {
		foreach ( IATO_MCP_Review_Request::OPTIONS as $option ) {
			IATO_Test_Abilities_State::$options[ $option ] = 'x';
		}
		$this->run_uninstall();
		foreach ( IATO_MCP_Review_Request::OPTIONS as $option ) {
			$this->assertArrayNotHasKey( $option, IATO_Test_Abilities_State::$options, $option );
		}
		$this->assertCount( 5, IATO_MCP_Review_Request::OPTIONS );
	}

	public function test_page_scripts_go_with_their_approvals_and_setting(): void {
		// The bootstrap's delete_option() removes from this table.
		IATO_Test_Abilities_State::$options['iato_mcp_page_script_approvals'] = [ 5 => [ 'sha256' => 'x' ] ];
		IATO_Test_Abilities_State::$options['iato_mcp_page_scripts_enabled'] = '1';
		$sql = $this->run_uninstall();
		$this->assertStringContainsString( "meta_key = '_iato_mcp_page_script'", $sql );
		$this->assertArrayNotHasKey( 'iato_mcp_page_script_approvals', IATO_Test_Abilities_State::$options );
		$this->assertArrayNotHasKey( 'iato_mcp_page_scripts_enabled', IATO_Test_Abilities_State::$options );
	}
}
