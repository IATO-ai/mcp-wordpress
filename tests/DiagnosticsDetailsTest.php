<?php
/**
 * The Details column of Diagnostics' call log (1.23.0): sign-in rows only.
 *
 * @package IATO_MCP
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/class-diagnostics.php';

class DiagnosticsDetailsTest extends TestCase {

	public function test_a_sign_in_row_shows_its_address_and_where_it_came_from(): void {
		$row = [
			'rpc_method'   => 'oauth',
			'tool_name'    => 'register',
			'request_args' => json_encode( [ 'client_name' => 'Claude', 'limit' => 'ip', 'retry_after' => 412, 'client_id' => 'abc' ] ),
			'ip_address'   => '160.79.104.10',
			'user_agent'   => 'Claude-User',
		];
		$this->assertSame( 'client: Claude · limit reached: ip · seconds left: 412 · from 160.79.104.10 (Claude-User)', IATO_MCP_Diagnostics::describe_details( $row ) );

		$row['rpc_method']   = 'auth';
		$row['request_args'] = json_encode( [ 'address' => '/message/agent', 'authorization' => 'none' ] );
		$row['user_agent']   = '';
		$this->assertSame( 'address: /message/agent · credentials sent: none · from 160.79.104.10', IATO_MCP_Diagnostics::describe_details( $row ) );
	}

	public function test_a_tool_call_shows_nothing_of_its_arguments(): void {
		$row = [ 'rpc_method' => 'tools/call', 'tool_name' => 'update_post', 'request_args' => json_encode( [ 'address' => 'x', 'content' => 'private draft' ] ), 'ip_address' => '1.2.3.4' ];
		$this->assertSame( '', IATO_MCP_Diagnostics::describe_details( $row ) );
	}
}
