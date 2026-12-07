<?php
/**
 * Loads the MarketTempo MCP core: constants, classes and hooks.
 *
 * Shared by the plugin file and by any build that ships this core inside another
 * plugin file, so the core is defined once per request.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'mtmcp_bootstrap' ) ) {
	/**
	 * Load the core once.
	 *
	 * @param string $main_file Plugin file the core belongs to (for action links).
	 * @return bool False if a core was already loaded.
	 */
	function mtmcp_bootstrap( $main_file ) {
		if ( defined( 'MTMCP_VERSION' ) ) {
			return false;
		}
		$dir = trailingslashit( dirname( __DIR__ ) );

		define( 'MTMCP_VERSION', '0.2.9' );
		define( 'MTMCP_DB_VERSION', '1' );
		define( 'MTMCP_FILE', $main_file );
		define( 'MTMCP_DIR', $dir );
		define( 'MTMCP_URL', plugin_dir_url( $dir . 'index.php' ) );
		define( 'MTMCP_REST_NS', 'markettempo-mcp/v1' );

		require_once MTMCP_DIR . 'includes/class-mtmcp-settings.php';
		require_once MTMCP_DIR . 'includes/class-mtmcp-db.php';
		require_once MTMCP_DIR . 'includes/class-mtmcp-util.php';
		require_once MTMCP_DIR . 'includes/class-mtmcp-code-guard.php';
		require_once MTMCP_DIR . 'includes/class-mtmcp-oauth.php';
		require_once MTMCP_DIR . 'includes/class-mtmcp-caps.php';
		require_once MTMCP_DIR . 'includes/class-mtmcp-tools.php';
		require_once MTMCP_DIR . 'includes/class-mtmcp-server.php';
		require_once MTMCP_DIR . 'includes/class-mtmcp-drafts.php';
		require_once MTMCP_DIR . 'includes/tools/class-mtmcp-tools-site.php';
		require_once MTMCP_DIR . 'includes/tools/class-mtmcp-tools-content.php';
		require_once MTMCP_DIR . 'includes/tools/class-mtmcp-tools-media.php';
		require_once MTMCP_DIR . 'includes/tools/class-mtmcp-tools-design.php';
		require_once MTMCP_DIR . 'includes/tools/class-mtmcp-tools-navigation.php';
		require_once MTMCP_DIR . 'includes/tools/class-mtmcp-tools-comments.php';
		if ( is_admin() ) {
			require_once MTMCP_DIR . 'includes/class-mtmcp-admin.php';
		}

		$init = static function () {
			MTMCP_DB::maybe_upgrade();
			MTMCP_OAuth::init();
			MTMCP_Server::init();
			MTMCP_Drafts::init();
			MTMCP_Tools::init();
			if ( is_admin() ) {
				MTMCP_Admin::init();
			}
		};
		if ( did_action( 'plugins_loaded' ) && ! doing_action( 'plugins_loaded' ) ) {
			$init();
		} else {
			add_action( 'plugins_loaded', $init );
		}
		return true;
	}
}
