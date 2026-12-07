<?php
/**
 * Plugin Name:       MarketTempo MCP – AI Site Editor
 * Plugin URI:        https://www.markettempo.ai/digital-products/markettempo-mcp/
 * Description:       Connect your site to AI assistants like Claude and ChatGPT over the Model Context Protocol (MCP). Ask the AI to write pages, update content, upload images and reply to comments in your site's own style, with revisions, an activity log and safety modes you control.
 * Version:           0.2.9
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            MarketTempo
 * Author URI:        https://www.markettempo.ai/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       markettempo-mcp
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

// Another copy of the core (for example inside MarketTempo MCP Pro) is already loaded.
if ( defined( 'MTMCP_VERSION' ) ) {
	return;
}

require_once __DIR__ . '/includes/bootstrap.php';
mtmcp_bootstrap( __FILE__ );

register_activation_hook( __FILE__, array( 'MTMCP_DB', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'MTMCP_DB', 'deactivate' ) );
