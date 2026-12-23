<?php
/**
 * Uninstall — clean up all plugin data when deleted via WP Admin.
 *
 * This file runs only when the plugin is deleted through the WordPress
 * Plugins screen. It removes all options and transients created by the plugin.
 *
 * @package IATO_MCP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Plugin options.
delete_option( 'iato_mcp_key' );
delete_option( 'iato_mcp_key_owner' );
delete_option( 'iato_mcp_api_key' );
delete_option( 'iato_mcp_crawl_id' );
delete_option( 'iato_mcp_tools' );
delete_option( 'iato_mcp_bridge_tools_repaired' );
delete_option( 'iato_mcp_show_wizard' );
delete_option( 'iato_mcp_wizard_dismissed' );
delete_option( 'iato_mcp_oauth_clients' ); // pre-1.13.0 storage; kept in case the migration never ran
delete_option( 'iato_mcp_oauth_legacy_notice' );
delete_option( 'iato_mcp_oauth_legacy_key' );
delete_option( 'iato_mcp_oauth_grants_backfilled' );
delete_option( 'iato_mcp_workspace_id' );
delete_option( 'iato_mcp_setup_complete' );
delete_option( 'iato_mcp_wizard_step' );
delete_option( 'iato_mcp_redirects' );
delete_option( 'iato_mcp_api_key_valid' );
delete_option( 'iato_mcp_db_version' );
delete_option( 'iato_mcp_schema_version' );
delete_option( 'iato_mcp_schema_health' );
delete_option( 'iato_mcp_receipt_failures' );
delete_option( 'iato_mcp_receipt_prune_last' );
wp_clear_scheduled_hook( 'iato_mcp_prune_receipts' );
wp_clear_scheduled_hook( 'iato_mcp_element_cache_sweep' );
wp_clear_scheduled_hook( 'iato_mcp_media_chunks_cleanup' );
wp_clear_scheduled_hook( 'iato_mcp_connections_cleanup' );
delete_option( 'iato_mcp_connections_seeded' );
delete_option( 'iato_mcp_connections_seed_pending' );
delete_option( 'iato_mcp_notice_status' ); // 1.25.0

// Chunked uploads still in progress.
$iato_mcp_uploads = wp_upload_dir( null, false );
$iato_mcp_tmp     = (string) ( $iato_mcp_uploads['basedir'] ?? '' ) . '/iato-mcp-tmp';
if ( is_dir( $iato_mcp_tmp ) ) {
	foreach ( (array) scandir( $iato_mcp_tmp ) as $iato_mcp_file ) {
		if ( is_file( $iato_mcp_tmp . '/' . $iato_mcp_file ) ) {
			wp_delete_file( $iato_mcp_tmp . '/' . $iato_mcp_file );
		}
	}
	@rmdir( $iato_mcp_tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
}
delete_option( 'iato_mcp_abilities_enabled' );
delete_option( 'iato_mcp_cache_purge_enabled' );
delete_option( 'iato_mcp_inline_markup_enabled' );
delete_option( 'iato_mcp_media_url_source_enabled' );
delete_option( 'iato_mcp_media_url_host_allowlist' );
delete_option( 'iato_mcp_media_max_upload_size' );
delete_option( 'iato_mcp_media_upload_rate_limit' );

// Transients.
delete_transient( 'iato_mcp_cache_edge' );
delete_transient( 'iato_mcp_oauth_pkce' ); // pre-1.13.0

// Drop change receipts, call log and OAuth tables.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup: drop our own custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}iato_mcp_oauth_tokens" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup: drop our own custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}iato_mcp_oauth_clients" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup: drop our own custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}iato_mcp_oauth_grants" );
// 1.23.0: connection permissions, what each connection created, and refused calls.
foreach ( [ 'iato_mcp_connections', 'iato_mcp_connection_objects', 'iato_mcp_refusals' ] as $iato_mcp_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall cleanup: drop our own custom tables.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$iato_mcp_table}" );
}
// OAuth registration rate-limit counters.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall bulk delete of our own transient keys; delete_transient() cannot do pattern matching.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_iato_mcp_oauth_reg_%' OR option_name LIKE '_transient_timeout_iato_mcp_oauth_reg_%'" );
// Call log: requests that have not signed in, logged once a minute (1.23.0).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall bulk delete of our own transient keys; delete_transient() cannot do pattern matching.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_iato_mcp_log_seen_%' OR option_name LIKE '_transient_timeout_iato_mcp_log_seen_%'" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup: drop our own custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}iato_change_receipts" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup: drop our own custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}iato_mcp_call_log" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup: drop our own custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}iato_mcp_media_phase_log" );

// Delete suggestion generation transients.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall bulk delete of our own transient keys; delete_transient() cannot do pattern matching.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_iato_suggestions_generated_%' OR option_name LIKE '_transient_timeout_iato_suggestions_generated_%'" );

// Delete structured data post meta.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall bulk cleanup of plugin-owned meta key.
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_iato_mcp_structured_data'" );
// 1.21.0: preview links go. Page CSS and fonts stay: they are page content, and
// reinstalling the plugin brings them back.
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_iato_mcp_preview_links'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
// 1.21.0: page scripts only work while the plugin runs and approves them; they go,
// with their approvals and the setting.
delete_option( 'iato_mcp_page_scripts_enabled' );
delete_option( 'iato_mcp_page_script_approvals' );
// 1.26.0: the review request's count, its dates and the answer.
delete_option( 'iato_mcp_review_changes' );
delete_option( 'iato_mcp_review_first' );
delete_option( 'iato_mcp_review_last' );
delete_option( 'iato_mcp_review_shown' );
delete_option( 'iato_mcp_review_done' );
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_iato_mcp_page_script'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
// The cache of page CSS that passed the check when printed.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_iato_mcp_page_css_ok_%' OR option_name LIKE '_transient_timeout_iato_mcp_page_css_ok_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
