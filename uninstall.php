<?php
/**
 * Remove all plugin data on uninstall.
 *
 * @package MarketTempo_MCP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// MarketTempo MCP Pro includes this plugin and uses the same connections and
// settings. If it is installed, keep them.
if ( file_exists( WP_PLUGIN_DIR . '/markettempo-mcp-pro/markettempo-mcp-pro.php' ) ) {
	return;
}

global $wpdb;

foreach ( array( 'clients', 'codes', 'tokens', 'log' ) as $mtmcp_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'mtmcp_' . $mtmcp_table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange
}
delete_option( 'mtmcp_settings' );
delete_option( 'mtmcp_db_version' );
delete_option( 'mtmcp_notice_dismissed' );
delete_post_meta_by_key( '_mtmcp_draft_of' );
wp_clear_scheduled_hook( 'mtmcp_cleanup' );
