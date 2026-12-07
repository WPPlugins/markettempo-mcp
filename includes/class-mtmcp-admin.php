<?php
/**
 * Admin screen: Settings → AI Site Editor.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class MTMCP_Admin {

	const SLUG = 'markettempo-mcp';

	/** Hooks. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'admin_post_mtmcp_revoke', array( __CLASS__, 'handle_revoke' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MTMCP_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'activation_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Load the settings screen stylesheet on that screen only.
	 *
	 * @param string $hook Admin page hook suffix.
	 */
	public static function enqueue( $hook ) {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'mtmcp-admin', MTMCP_URL . 'assets/css/admin.css', array(), MTMCP_VERSION );
	}

	/** Menu entry. */
	public static function menu() {
		add_options_page(
			__( 'AI Site Editor', 'markettempo-mcp' ),
			__( 'AI Site Editor', 'markettempo-mcp' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/** Settings API. */
	public static function register_setting() {
		register_setting(
			'mtmcp',
			MTMCP_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'MTMCP_Settings', 'sanitize' ),
				'default'           => MTMCP_Settings::defaults(),
			)
		);
	}

	/**
	 * Plugins screen link.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Connect AI', 'markettempo-mcp' ) . '</a>' );
		return $links;
	}

	/**
	 * Page URL.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	private static function url( $tab = '' ) {
		$url = admin_url( 'options-general.php?page=' . self::SLUG );
		return $tab ? add_query_arg( 'tab', $tab, $url ) : $url;
	}

	/** One-time nudge after activation. */
	public static function activation_notice() {
		if ( ! current_user_can( 'manage_options' ) || get_option( 'mtmcp_notice_dismissed' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && 'settings_page_' . self::SLUG === $screen->id ) {
			update_option( 'mtmcp_notice_dismissed', 1 );
			return;
		}
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		update_option( 'mtmcp_notice_dismissed', 1 );
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'MarketTempo MCP is active. Copy your connector URL into Claude or ChatGPT to start editing your site with AI.', 'markettempo-mcp' ) . ' <a class="button button-primary" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Connect an AI app', 'markettempo-mcp' ) . '</a></p></div>';
	}

	/** Revoke a connection. */
	public static function handle_revoke() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'markettempo-mcp' ) );
		}
		check_admin_referer( 'mtmcp_revoke' );
		$family = isset( $_POST['family'] ) ? sanitize_text_field( wp_unslash( $_POST['family'] ) ) : '';
		if ( 'all' === $family ) {
			global $wpdb;
			$wpdb->query( 'UPDATE ' . MTMCP_DB::table( 'tokens' ) . ' SET revoked = 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		} elseif ( '' !== $family ) {
			MTMCP_OAuth::revoke_family( $family );
		}
		wp_safe_redirect( add_query_arg( 'revoked', 1, self::url( 'apps' ) ) );
		exit;
	}

	/**
	 * Check that discovery and the Authorization header work, via loopback requests.
	 *
	 * @return array label => array( ok, detail )
	 */
	private static function diagnostics() {
		$checks = array();
		$https  = 0 === strpos( MTMCP_Util::mcp_url(), 'https://' );
		$local  = in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
		$checks[ __( 'Site uses HTTPS', 'markettempo-mcp' ) ] = array( $https || $local, $https ? '' : __( 'Claude and ChatGPT require HTTPS. Turn on SSL for this site.', 'markettempo-mcp' ) );

		$p      = wp_parse_url( home_url() );
		$origin = $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$args   = array(
			'timeout'   => 8,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
		);

		$res = wp_remote_get( $origin . '/.well-known/oauth-authorization-server', $args );
		$doc = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		$ok  = is_array( $doc ) && ( $doc['issuer'] ?? '' ) === MTMCP_Util::issuer();
		$checks[ __( 'Sign-in discovery (/.well-known)', 'markettempo-mcp' ) ] = array( $ok, $ok ? '' : __( 'Your server did not pass /.well-known/oauth-authorization-server to WordPress. Ask your host to route /.well-known/oauth-* requests to index.php.', 'markettempo-mcp' ) );

		$res  = wp_remote_post(
			MTMCP_Util::mcp_url(),
			array_merge(
				$args,
				array(
					'headers' => array(
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer mtmcp_at_diagnostic',
					),
					'body'    => '{"jsonrpc":"2.0","id":1,"method":"ping"}',
				)
			)
		);
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		$body = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_body( $res );
		$www  = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_header( $res, 'www-authenticate' );
		$ok   = 401 === $code && false !== strpos( $www, 'resource_metadata' );
		$checks[ __( 'MCP endpoint reachable', 'markettempo-mcp' ) ] = array( $ok, $ok ? '' : sprintf( /* translators: %d: HTTP status */ __( 'Expected a 401 sign-in challenge, got HTTP %d. A security plugin or firewall may be blocking /wp-json/.', 'markettempo-mcp' ), $code ) );

		$stripped = $ok && false !== strpos( $body, 'Sign in to connect' );
		$checks[ __( 'Authorization header reaches WordPress', 'markettempo-mcp' ) ] = array( $ok && ! $stripped, $stripped ? __( 'Your server removes the Authorization header. On Apache add to .htaccess: SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1', 'markettempo-mcp' ) : '' );

		return $checks;
	}

	/** Render the page. */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'connect';
		$tabs = array(
			'connect'  => __( 'Connect', 'markettempo-mcp' ),
			'settings' => __( 'Safety & settings', 'markettempo-mcp' ),
			'apps'     => __( 'Connected apps', 'markettempo-mcp' ),
			'activity' => __( 'Activity log', 'markettempo-mcp' ),
		);
		/**
		 * Extra admin tabs (slug => label). Render them on the mtmcp_admin_tab_{slug} action.
		 */
		$tabs = (array) apply_filters( 'mtmcp_admin_tabs', $tabs );
		?>
		<div class="wrap mtmcp-wrap">
			<h1><?php esc_html_e( 'AI Site Editor', 'markettempo-mcp' ); ?> <span class="mtmcp-by"><?php esc_html_e( 'by MarketTempo', 'markettempo-mcp' ); ?></span></h1>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $k ) ); ?>" class="nav-tab <?php echo $tab === $k ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			switch ( $tab ) {
				case 'settings':
					self::render_settings();
					break;
				case 'apps':
					self::render_apps();
					break;
				case 'activity':
					self::render_activity();
					break;
				case 'connect':
					self::render_connect();
					break;
				default:
					if ( isset( $tabs[ $tab ] ) ) {
						do_action( 'mtmcp_admin_tab_' . $tab );
					} else {
						self::render_connect();
					}
			}
			?>
		</div>
		<?php
	}

	/** Connect tab. */
	private static function render_connect() {
		$mode = MTMCP_Settings::mode();
		?>
		<?php if ( ! MTMCP_Settings::get( 'enabled' ) ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'The connector is turned off. Turn it on under Safety & settings.', 'markettempo-mcp' ); ?></p></div>
		<?php endif; ?>
		<div class="mtmcp-card">
			<h2><?php esc_html_e( 'Your connector URL', 'markettempo-mcp' ); ?></h2>
			<p><?php esc_html_e( 'Paste this URL into your AI app. It will send you back here to sign in and approve the connection.', 'markettempo-mcp' ); ?></p>
			<div class="mtmcp-url">
				<input type="text" readonly id="mtmcp-url" value="<?php echo esc_attr( MTMCP_Util::mcp_url() ); ?>" onclick="this.select()">
				<button type="button" class="button button-primary" onclick="navigator.clipboard.writeText(document.getElementById('mtmcp-url').value);this.textContent='<?php echo esc_js( __( 'Copied', 'markettempo-mcp' ) ); ?>'"><?php esc_html_e( 'Copy', 'markettempo-mcp' ); ?></button>
			</div>
			<p>
				<?php
				/* translators: %s: mode label */
				echo esc_html( sprintf( __( 'Safety mode: %s.', 'markettempo-mcp' ), MTMCP_Settings::mode_label( $mode ) ) );
				?>
				<a href="<?php echo esc_url( self::url( 'settings' ) ); ?>"><?php esc_html_e( 'Change', 'markettempo-mcp' ); ?></a>
			</p>
		</div>
		<div class="mtmcp-card">
			<h2><?php esc_html_e( 'Or use the MarketTempo MCP connector', 'markettempo-mcp' ); ?></h2>
			<p><?php esc_html_e( 'Prefer one address for every site? Add this connector in your AI app instead, then enter your site address when asked. You still sign in and approve here, and the same safety mode, revisions and activity log apply.', 'markettempo-mcp' ); ?></p>
			<div class="mtmcp-url">
				<input type="text" readonly id="mtmcp-hosted-url" value="https://mcp.markettempo.ai/mcp" onclick="this.select()">
				<button type="button" class="button" onclick="navigator.clipboard.writeText(document.getElementById('mtmcp-hosted-url').value);this.textContent='<?php echo esc_js( __( 'Copied', 'markettempo-mcp' ) ); ?>'"><?php esc_html_e( 'Copy', 'markettempo-mcp' ); ?></button>
			</div>
			<p>
				<?php
				/* translators: %s: this site's address */
				echo esc_html( sprintf( __( 'Your site address: %s', 'markettempo-mcp' ), wp_parse_url( home_url(), PHP_URL_HOST ) . (string) wp_parse_url( home_url(), PHP_URL_PATH ) ) );
				?>
			</p>
			<p><small>
				<?php esc_html_e( 'This optional hosted service is run by MarketTempo. Requests pass through it between your AI app and this site; it does not store your content. The plugin itself never contacts it.', 'markettempo-mcp' ); ?>
				<a href="https://www.markettempo.ai/legal/markettempo-mcp-privacy/" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy notice', 'markettempo-mcp' ); ?></a>
			</small></p>
		</div>
		<div class="mtmcp-card">
			<div class="mtmcp-steps">
				<div>
					<h2><?php esc_html_e( 'Claude', 'markettempo-mcp' ); ?></h2>
					<ol>
						<li><?php esc_html_e( 'In Claude, open Customize → Connectors (claude.ai/customize/connectors).', 'markettempo-mcp' ); ?></li>
						<li><?php esc_html_e( 'Click "Add custom connector", name it after your site and paste either URL above. Leave the OAuth client ID and secret empty.', 'markettempo-mcp' ); ?></li>
						<li><?php esc_html_e( 'Click Add, then Connect. Sign in to WordPress here and click Allow.', 'markettempo-mcp' ); ?></li>
						<li><?php esc_html_e( 'In a chat, open the + menu → Connectors, make sure the connector is on, and ask, for example: "Draft an About page for my site."', 'markettempo-mcp' ); ?></li>
					</ol>
					<p><small><?php esc_html_e( 'Claude Team or Enterprise: an Owner adds the URL once under Organization settings → Connectors (Add → Custom → Web); then each person clicks Connect under Customize → Connectors. Claude Free plans can add one custom connector.', 'markettempo-mcp' ); ?></small></p>
				</div>
				<div>
					<h2><?php esc_html_e( 'ChatGPT', 'markettempo-mcp' ); ?></h2>
					<ol>
						<li><?php esc_html_e( 'In ChatGPT, open Settings → Apps → Advanced settings and turn on Developer mode (availability depends on your ChatGPT plan).', 'markettempo-mcp' ); ?></li>
						<li><?php esc_html_e( 'Click "Create app", name it after your site, paste the URL and choose OAuth.', 'markettempo-mcp' ); ?></li>
						<li><?php esc_html_e( 'Sign in to WordPress when asked and click Allow.', 'markettempo-mcp' ); ?></li>
						<li><?php esc_html_e( 'Start a chat, pick your app from the + menu, and ask for a change.', 'markettempo-mcp' ); ?></li>
					</ol>
				</div>
			</div>
			<p><small><?php esc_html_e( 'Other MCP clients that support remote servers with OAuth (for example Claude Code, Cursor or VS Code) work with the same URL.', 'markettempo-mcp' ); ?></small></p>
		</div>
		<?php if ( ! defined( 'MTMCPP_VERSION' ) ) : ?>
			<div class="mtmcp-card">
				<h2><?php esc_html_e( 'Do more with Pro', 'markettempo-mcp' ); ?></h2>
				<p><?php esc_html_e( 'MarketTempo MCP Pro adds SEO and AEO tools (titles, descriptions, social cards, schema and an AI visibility audit), site-wide find and replace with one-click undo, custom fields and WooCommerce products.', 'markettempo-mcp' ); ?></p>
				<p><a class="button" href="https://www.markettempo.ai/digital-products/markettempo-mcp-pro/" target="_blank" rel="noopener"><?php esc_html_e( 'Learn about Pro', 'markettempo-mcp' ); ?></a></p>
			</div>
		<?php endif; ?>
		<div class="mtmcp-card">
			<h2><?php esc_html_e( 'Connection check', 'markettempo-mcp' ); ?></h2>
			<?php foreach ( self::diagnostics() as $label => $r ) : ?>
				<div class="mtmcp-check">
					<span class="<?php echo $r[0] ? 'mtmcp-ok' : 'mtmcp-bad'; ?>"><?php echo $r[0] ? '✓' : '✗'; ?></span>
					<span><strong><?php echo esc_html( $label ); ?></strong><?php echo $r[1] ? '<br>' . esc_html( $r[1] ) : ''; ?></span>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/** Settings tab. */
	private static function render_settings() {
		$s      = MTMCP_Settings::all();
		$name   = MTMCP_Settings::OPTION;
		$groups = MTMCP_Settings::groups();
		?>
		<form method="post" action="options.php" class="mtmcp-card">
			<?php settings_fields( 'mtmcp' ); ?>
			<h2><?php esc_html_e( 'Connector', 'markettempo-mcp' ); ?></h2>
			<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( $s['enabled'] ); ?>> <?php esc_html_e( 'Allow AI apps to connect to this site', 'markettempo-mcp' ); ?></label>

			<h2 class="mtmcp-section"><?php esc_html_e( 'Safety mode', 'markettempo-mcp' ); ?></h2>
			<div class="mtmcp-mode">
				<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[mode]" value="read" <?php checked( $s['mode'], 'read' ); ?>><strong><?php esc_html_e( 'Read only', 'markettempo-mcp' ); ?></strong><small><?php esc_html_e( 'AI can read your content and design to answer questions and suggest changes. It cannot change anything.', 'markettempo-mcp' ); ?></small></label>
				<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[mode]" value="drafts" <?php checked( $s['mode'], 'drafts' ); ?>><strong><?php esc_html_e( 'Drafts only (recommended)', 'markettempo-mcp' ); ?></strong><small><?php esc_html_e( 'AI can create and edit drafts and upload images. For published pages it makes a draft copy; a person reviews it and clicks "Apply to original". No publishing, deleting, menu, design or settings changes.', 'markettempo-mcp' ); ?></small></label>
				<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[mode]" value="full" <?php checked( $s['mode'], 'full' ); ?>><strong><?php esc_html_e( 'Full edit', 'markettempo-mcp' ); ?></strong><small><?php esc_html_e( 'AI can also publish, schedule and trash content when you ask. Changes are saved as revisions and logged.', 'markettempo-mcp' ); ?></small></label>
			</div>

			<h2 class="mtmcp-section"><?php esc_html_e( 'Who can connect', 'markettempo-mcp' ); ?></h2>
			<select name="<?php echo esc_attr( $name ); ?>[min_capability]">
				<?php foreach ( MTMCP_Settings::capability_choices() as $cap => $label ) : ?>
					<option value="<?php echo esc_attr( $cap ); ?>" <?php selected( $s['min_capability'], $cap ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<p class="description"><?php esc_html_e( 'The AI always acts as the person who connected it, with that person\'s WordPress permissions.', 'markettempo-mcp' ); ?></p>

			<h2 class="mtmcp-section"><?php esc_html_e( 'What AI can work on', 'markettempo-mcp' ); ?></h2>
			<?php foreach ( $groups as $g => $label ) : ?>
				<label class="mtmcp-group"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[groups][<?php echo esc_attr( $g ); ?>]" value="1" <?php checked( ! empty( $s['groups'][ $g ] ) ); ?>> <?php echo esc_html( $label ); ?></label>
			<?php endforeach; ?>

			<h2 class="mtmcp-section"><?php esc_html_e( 'Activity log', 'markettempo-mcp' ); ?></h2>
			<label><?php esc_html_e( 'Keep entries for', 'markettempo-mcp' ); ?> <input type="number" min="7" max="365" name="<?php echo esc_attr( $name ); ?>[log_days]" value="<?php echo esc_attr( $s['log_days'] ); ?>" class="small-text"> <?php esc_html_e( 'days', 'markettempo-mcp' ); ?></label>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/** Connected apps tab. */
	private static function render_apps() {
		$rows = MTMCP_OAuth::connections();
		?>
		<?php if ( ! empty( $_GET['revoked'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Disconnected.', 'markettempo-mcp' ); ?></p></div>
		<?php endif; ?>
		<div class="mtmcp-card">
			<h2><?php esc_html_e( 'Connected apps', 'markettempo-mcp' ); ?></h2>
			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'No AI apps are connected yet.', 'markettempo-mcp' ); ?> <a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Connect one', 'markettempo-mcp' ); ?></a></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'App', 'markettempo-mcp' ); ?></th><th><?php esc_html_e( 'Acts as', 'markettempo-mcp' ); ?></th><th><?php esc_html_e( 'Access', 'markettempo-mcp' ); ?></th><th><?php esc_html_e( 'Connected', 'markettempo-mcp' ); ?></th><th><?php esc_html_e( 'Last used', 'markettempo-mcp' ); ?></th><th></th></tr></thead>
					<tbody>
					<?php
					foreach ( $rows as $r ) :
						$user  = get_userdata( (int) $r->user_id );
						$uris  = json_decode( (string) $r->redirect_uris, true );
						$host  = is_array( $uris ) && $uris ? (string) wp_parse_url( $uris[0], PHP_URL_HOST ) : '';
						$known = MTMCP_Util::known_app( $host );
						?>
						<tr>
							<td><strong><?php echo esc_html( $r->client_name ? $r->client_name : $host ); ?></strong><br><small><?php echo esc_html( $known ? $known . ' · ' . $host : $host ); ?></small></td>
							<td><?php echo esc_html( $user ? $user->display_name : '—' ); ?></td>
							<td><?php echo esc_html( false !== strpos( $r->scope, 'write' ) ? __( 'Read & change', 'markettempo-mcp' ) : __( 'Read', 'markettempo-mcp' ) ); ?></td>
							<td><?php echo esc_html( get_date_from_gmt( $r->created_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td>
							<td><?php echo esc_html( $r->last_used_at ? human_time_diff( strtotime( $r->last_used_at . ' UTC' ) ) . ' ' . __( 'ago', 'markettempo-mcp' ) : '—' ); ?></td>
							<td>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<?php wp_nonce_field( 'mtmcp_revoke' ); ?>
									<input type="hidden" name="action" value="mtmcp_revoke">
									<input type="hidden" name="family" value="<?php echo esc_attr( $r->family ); ?>">
									<button class="button"><?php esc_html_e( 'Disconnect', 'markettempo-mcp' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mtmcp-revoke-all" onsubmit="return confirm('<?php echo esc_js( __( 'Disconnect every AI app from this site?', 'markettempo-mcp' ) ); ?>');">
					<?php wp_nonce_field( 'mtmcp_revoke' ); ?>
					<input type="hidden" name="action" value="mtmcp_revoke">
					<input type="hidden" name="family" value="all">
					<button class="button button-link-delete"><?php esc_html_e( 'Disconnect all', 'markettempo-mcp' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Activity tab. */
	private static function render_activity() {
		$rows = MTMCP_Tools::recent_activity( 200 );
		?>
		<div class="mtmcp-card mtmcp-card-wide">
			<h2><?php esc_html_e( 'Changes made by AI apps', 'markettempo-mcp' ); ?></h2>
			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'No changes yet.', 'markettempo-mcp' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'When', 'markettempo-mcp' ); ?></th><th><?php esc_html_e( 'App', 'markettempo-mcp' ); ?></th><th><?php esc_html_e( 'User', 'markettempo-mcp' ); ?></th><th><?php esc_html_e( 'Change', 'markettempo-mcp' ); ?></th><th><?php esc_html_e( 'Result', 'markettempo-mcp' ); ?></th><th></th></tr></thead>
					<tbody>
					<?php
					foreach ( $rows as $r ) :
						$user = get_userdata( (int) $r->user_id );
						$link = '';
						if ( 'post' === $r->object_type && $r->object_id && get_post( $r->object_id ) ) {
							$link = get_edit_post_link( (int) $r->object_id );
						}
						$details = json_decode( (string) $r->details, true );
						?>
						<tr>
							<td><?php echo esc_html( get_date_from_gmt( $r->created_at, 'M j, Y g:i a' ) ); ?></td>
							<td><?php echo esc_html( $r->client_name ); ?></td>
							<td><?php echo esc_html( $user ? $user->display_name : '' ); ?></td>
							<td><?php echo esc_html( $r->summary ); ?><br><small><code><?php echo esc_html( $r->tool ); ?></code></small>
								<?php if ( ! empty( $details['before'] ) ) : ?>
									<details><summary><small><?php esc_html_e( 'Previous values', 'markettempo-mcp' ); ?></small></summary><pre class="mtmcp-before"><?php echo esc_html( wp_json_encode( $details['before'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); ?></pre></details>
								<?php endif; ?>
							</td>
							<td><?php echo 'ok' === $r->status ? '<span class="mtmcp-ok">✓</span>' : '<span class="mtmcp-bad">' . esc_html__( 'Failed', 'markettempo-mcp' ) . '</span>'; ?></td>
							<td><?php echo $link ? '<a href="' . esc_url( $link ) . '">' . esc_html__( 'Open', 'markettempo-mcp' ) . '</a>' : ''; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
