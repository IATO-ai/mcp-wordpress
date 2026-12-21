<?php
/**
 * Test-only: give Full access to every Application Password and OAuth grant on the site
 * that has no permissions yet (1.23.0), the way an update to 1.23.0 does for existing
 * ones. The live suites make their credentials straight in the database or with WP-CLI,
 * and a new connection is refused until someone chooses a preset for it.
 *
 *   wp eval-file wp-content/plugins/mcp-wordpress/tests/wp-env/allow-connections.php
 */
if ( ! class_exists( 'IATO_MCP_Connections' ) ) {
	return; // An older version of the plugin: nothing to choose.
}
global $wpdb;
$policy = IATO_MCP_Connection_Policy::make( IATO_MCP_Connection_Policy::FULL );
// Some suites use the same grant ID on every run, and the daily job ended its row since.
$wpdb->query( "DELETE c FROM {$wpdb->prefix}iato_mcp_connections c JOIN {$wpdb->prefix}iato_mcp_oauth_grants g ON c.connection_key = CONCAT( 'oauth:', g.grant_id ) WHERE c.ended_at IS NOT NULL AND g.revoked_at IS NULL" );
$made   = 0;
foreach ( IATO_MCP_Connection_Store::instance()->application_passwords() as $password ) {
	$key = IATO_MCP_Connections::key_for_password( $password['uuid'] );
	if ( null === IATO_MCP_Connection_Store::instance()->find( $key ) ) {
		$made += (int) IATO_MCP_Connections::create( $key, 'application_password', $password['user_id'], $policy, 0 );
	}
}
foreach ( $wpdb->get_results( "SELECT grant_id, user_id FROM {$wpdb->prefix}iato_mcp_oauth_grants WHERE revoked_at IS NULL" ) as $grant ) {
	$key = IATO_MCP_Connections::key_for_grant( $grant->grant_id );
	if ( null === IATO_MCP_Connection_Store::instance()->find( $key ) ) {
		$made += (int) IATO_MCP_Connections::create( $key, 'oauth', (int) $grant->user_id, $policy, 0 );
	}
}
echo "allowed {$made} connections\n";
