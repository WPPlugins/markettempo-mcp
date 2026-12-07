<?php
/**
 * OAuth 2.1 authorization server for MCP clients.
 *
 * Implements what remote MCP clients such as Claude and ChatGPT expect:
 * protected resource metadata (RFC 9728), authorization server metadata (RFC 8414),
 * dynamic client registration (RFC 7591), client ID metadata documents,
 * authorization code + PKCE S256, refresh token rotation and revocation (RFC 7009).
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * OAuth server.
 */
class MTMCP_OAuth {

	const SCOPES = array( 'read', 'write' );

	/** Wire up hooks. */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'serve_well_known' ), 1 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'login_form_mtmcp_authorize', array( __CLASS__, 'authorize' ) );
		add_action( 'delete_user', array( __CLASS__, 'revoke_user' ) );
		add_action( 'after_password_reset', array( __CLASS__, 'revoke_user_from_object' ) );
		add_action( 'set_user_role', array( __CLASS__, 'revoke_user' ) );
		// HTTP Basic on our token endpoint carries OAuth client credentials, not application passwords.
		add_filter( 'application_password_is_api_request', array( __CLASS__, 'skip_app_passwords' ) );
	}

	/**
	 * Keep core's application-password check away from OAuth client authentication.
	 *
	 * @param bool $is_api Whether core treats the request as an API request.
	 * @return bool
	 */
	public static function skip_app_passwords( $is_api ) {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( false !== strpos( $uri, MTMCP_REST_NS . '/oauth/' ) || false !== strpos( rawurldecode( $uri ), MTMCP_REST_NS . '/oauth/' ) ) {
			return false;
		}
		return $is_api;
	}

	/* ------------------------------------------------------------------ */
	/* Metadata                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * RFC 8414 authorization server metadata.
	 *
	 * @return array
	 */
	public static function server_metadata() {
		return array(
			'issuer'                                     => MTMCP_Util::issuer(),
			'authorization_endpoint'                     => MTMCP_Util::authorize_url(),
			'token_endpoint'                             => rest_url( MTMCP_REST_NS . '/oauth/token' ),
			'registration_endpoint'                      => rest_url( MTMCP_REST_NS . '/oauth/register' ),
			'revocation_endpoint'                        => rest_url( MTMCP_REST_NS . '/oauth/revoke' ),
			'response_types_supported'                   => array( 'code' ),
			'response_modes_supported'                   => array( 'query' ),
			'grant_types_supported'                      => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'           => array( 'S256' ),
			'token_endpoint_auth_methods_supported'      => array( 'none', 'client_secret_post', 'client_secret_basic' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none', 'client_secret_post', 'client_secret_basic' ),
			'scopes_supported'                           => self::SCOPES,
			'client_id_metadata_document_supported'      => true,
			'authorization_response_iss_parameter_supported' => true,
			'service_documentation'                      => 'https://www.markettempo.ai/wordpress-mcp/',
		);
	}

	/**
	 * RFC 9728 protected resource metadata.
	 *
	 * @return array
	 */
	public static function resource_metadata() {
		return array(
			'resource'                 => MTMCP_Util::mcp_url(),
			'authorization_servers'    => array( MTMCP_Util::issuer() ),
			'scopes_supported'         => self::SCOPES,
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => get_bloginfo( 'name' ),
			'resource_documentation'   => 'https://www.markettempo.ai/wordpress-mcp/',
		);
	}

	/**
	 * Serve /.well-known documents at the domain root (and path-specific variants).
	 */
	public static function serve_well_known() {
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		if ( false === strpos( $path, '/.well-known/' ) ) {
			return;
		}
		$path      = untrailingslashit( $path );
		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$mcp_path  = untrailingslashit( (string) wp_parse_url( MTMCP_Util::mcp_url(), PHP_URL_PATH ) );

		$resource_paths = array( '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource' . $mcp_path );
		$server_paths   = array(
			'/.well-known/oauth-authorization-server',
			'/.well-known/oauth-authorization-server' . $home_path,
			'/.well-known/openid-configuration',
			'/.well-known/openid-configuration' . $home_path,
			$home_path . '/.well-known/oauth-authorization-server',
			$home_path . '/.well-known/openid-configuration',
		);
		if ( '' !== $home_path ) {
			$resource_paths[] = $home_path . '/.well-known/oauth-protected-resource';
		}

		if ( in_array( $path, $resource_paths, true ) ) {
			self::send_json( self::resource_metadata(), 200, true );
		}
		if ( in_array( $path, $server_paths, true ) ) {
			self::send_json( self::server_metadata(), 200, true );
		}
	}

	/**
	 * Emit JSON and stop.
	 *
	 * @param array $data      Data.
	 * @param int   $status    HTTP status.
	 * @param bool  $cacheable Allow caching.
	 */
	private static function send_json( $data, $status = 200, $cacheable = false ) {
		status_header( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'X-Content-Type-Options: nosniff' );
		header( $cacheable ? 'Cache-Control: public, max-age=3600' : 'Cache-Control: no-store' );
		echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* REST routes                                                         */
	/* ------------------------------------------------------------------ */

	/** Register OAuth REST routes. */
	public static function register_routes() {
		$public = '__return_true';

		register_rest_route(
			MTMCP_REST_NS,
			'/oauth/protected-resource',
			array(
				'methods'             => 'GET',
				'callback'            => static function () {
					return self::json_response( self::resource_metadata(), 200, true );
				},
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			MTMCP_REST_NS,
			'/oauth/authorization-server',
			array(
				'methods'             => 'GET',
				'callback'            => static function () {
					return self::json_response( self::server_metadata(), 200, true );
				},
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			MTMCP_REST_NS,
			'/oauth/register',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'register_client' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			MTMCP_REST_NS,
			'/oauth/token',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'token' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			MTMCP_REST_NS,
			'/oauth/revoke',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'revoke' ),
				'permission_callback' => $public,
			)
		);
	}

	/**
	 * JSON REST response with OAuth-friendly headers.
	 *
	 * @param array $data      Body.
	 * @param int   $status    Status.
	 * @param bool  $cacheable Cache.
	 * @return WP_REST_Response
	 */
	private static function json_response( $data, $status = 200, $cacheable = false ) {
		$r = new WP_REST_Response( $data, $status );
		$r->header( 'Cache-Control', $cacheable ? 'public, max-age=3600' : 'no-store' );
		$r->header( 'Pragma', $cacheable ? 'public' : 'no-cache' );
		$r->header( 'Access-Control-Allow-Origin', '*' );
		return $r;
	}

	/**
	 * OAuth error response.
	 *
	 * @param string $error  Error code.
	 * @param string $desc   Description.
	 * @param int    $status Status.
	 * @return WP_REST_Response
	 */
	private static function error( $error, $desc, $status = 400 ) {
		$r = self::json_response(
			array(
				'error'             => $error,
				'error_description' => $desc,
			),
			$status
		);
		if ( 401 === $status ) {
			$r->header( 'WWW-Authenticate', 'Basic realm="' . esc_attr( get_bloginfo( 'name' ) ) . '"' );
		}
		return $r;
	}

	/* ------------------------------------------------------------------ */
	/* Clients                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * RFC 7591 dynamic client registration.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function register_client( WP_REST_Request $request ) {
		global $wpdb;
		if ( ! MTMCP_Settings::get( 'enabled' ) ) {
			return self::error( 'access_denied', 'The AI connector is turned off on this site.', 403 );
		}
		if ( ! MTMCP_Util::rate_limit( 'register', 20, HOUR_IN_SECONDS ) ) {
			return self::error( 'slow_down', 'Too many registrations. Try again later.', 429 );
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = $request->get_body_params();
		}
		$uris = $body['redirect_uris'] ?? null;
		if ( ! is_array( $uris ) || empty( $uris ) || count( $uris ) > 10 ) {
			return self::error( 'invalid_redirect_uri', 'redirect_uris must be a list of 1 to 10 URLs.' );
		}
		foreach ( $uris as $uri ) {
			if ( ! MTMCP_Util::valid_redirect_uri( $uri ) ) {
				return self::error( 'invalid_redirect_uri', 'Redirect URIs must use HTTPS (or HTTP on localhost) and have no fragment.' );
			}
		}
		$grants = isset( $body['grant_types'] ) ? (array) $body['grant_types'] : array( 'authorization_code', 'refresh_token' );
		if ( array_diff( $grants, array( 'authorization_code', 'refresh_token' ) ) ) {
			return self::error( 'invalid_client_metadata', 'Only authorization_code and refresh_token grants are supported.' );
		}
		$responses = isset( $body['response_types'] ) ? (array) $body['response_types'] : array( 'code' );
		if ( array_diff( $responses, array( 'code' ) ) ) {
			return self::error( 'invalid_client_metadata', 'Only the code response type is supported.' );
		}
		$method = isset( $body['token_endpoint_auth_method'] ) ? (string) $body['token_endpoint_auth_method'] : 'client_secret_basic';
		if ( ! in_array( $method, array( 'none', 'client_secret_post', 'client_secret_basic' ), true ) ) {
			return self::error( 'invalid_client_metadata', 'Unsupported token_endpoint_auth_method.' );
		}

		$client_id = MTMCP_Util::random_token( 18, 'mtmcp_c_' );
		$secret    = 'none' === $method ? '' : MTMCP_Util::random_token( 32, 'mtmcp_s_' );
		$name      = sanitize_text_field( (string) ( $body['client_name'] ?? '' ) );
		$name      = '' !== $name ? mb_substr( $name, 0, 190 ) : __( 'AI app', 'markettempo-mcp' );

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			MTMCP_DB::table( 'clients' ),
			array(
				'client_id'     => $client_id,
				'secret_hash'   => '' === $secret ? '' : MTMCP_Util::hash( $secret ),
				'client_name'   => $name,
				'client_uri'    => esc_url_raw( (string) ( $body['client_uri'] ?? '' ) ),
				'logo_uri'      => esc_url_raw( (string) ( $body['logo_uri'] ?? '' ) ),
				'redirect_uris' => wp_json_encode( array_values( $uris ) ),
				'auth_method'   => $method,
				'source'        => 'dcr',
				'created_at'    => MTMCP_Util::now(),
			)
		);

		$out = array(
			'client_id'                  => $client_id,
			'client_id_issued_at'        => time(),
			'client_name'                => $name,
			'redirect_uris'              => array_values( $uris ),
			'grant_types'                => array_values( $grants ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => $method,
			'scope'                      => implode( ' ', self::SCOPES ),
		);
		if ( '' !== $secret ) {
			$out['client_secret']            = $secret;
			$out['client_secret_expires_at'] = 0;
		}
		return self::json_response( $out, 201 );
	}

	/**
	 * Look up a client by ID; fetch client ID metadata documents for URL client IDs.
	 *
	 * @param string $client_id Client ID.
	 * @return object|null Row with decoded redirect_uris array.
	 */
	public static function get_client( $client_id ) {
		global $wpdb;
		$client_id = (string) $client_id;
		if ( '' === $client_id || strlen( $client_id ) > 255 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . MTMCP_DB::table( 'clients' ) . ' WHERE client_id = %s', $client_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery

		$is_cimd = 0 === strpos( $client_id, 'https://' );
		if ( $is_cimd && ( ! $row || strtotime( $row->created_at . ' UTC' ) < time() - DAY_IN_SECONDS ) ) {
			$fresh = self::fetch_client_metadata_document( $client_id );
			if ( $fresh ) {
				$data = array(
					'client_id'     => $client_id,
					'secret_hash'   => '',
					'client_name'   => $fresh['client_name'],
					'client_uri'    => $fresh['client_uri'],
					'logo_uri'      => $fresh['logo_uri'],
					'redirect_uris' => wp_json_encode( $fresh['redirect_uris'] ),
					'auth_method'   => 'none',
					'source'        => 'cimd',
					'created_at'    => MTMCP_Util::now(),
				);
				if ( $row ) {
					$wpdb->update( MTMCP_DB::table( 'clients' ), $data, array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				} else {
					$wpdb->insert( MTMCP_DB::table( 'clients' ), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . MTMCP_DB::table( 'clients' ) . ' WHERE client_id = %s', $client_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
			} elseif ( ! $row ) {
				return null;
			}
		}
		if ( ! $row ) {
			return null;
		}
		$row->redirect_uris = json_decode( (string) $row->redirect_uris, true );
		$row->redirect_uris = is_array( $row->redirect_uris ) ? $row->redirect_uris : array();
		return $row;
	}

	/**
	 * Fetch and validate a client ID metadata document.
	 *
	 * @param string $url Client ID URL.
	 * @return array|null
	 */
	private static function fetch_client_metadata_document( $url ) {
		$p = wp_parse_url( $url );
		if ( empty( $p['host'] ) || empty( $p['path'] ) || '/' === $p['path'] || isset( $p['fragment'] ) || isset( $p['user'] ) ) {
			return null;
		}
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 16384,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$doc = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $doc ) || ( $doc['client_id'] ?? '' ) !== $url ) {
			return null;
		}
		$uris = $doc['redirect_uris'] ?? array();
		if ( ! is_array( $uris ) || empty( $uris ) || count( $uris ) > 20 ) {
			return null;
		}
		foreach ( $uris as $u ) {
			if ( ! MTMCP_Util::valid_redirect_uri( $u ) ) {
				return null;
			}
		}
		$method = $doc['token_endpoint_auth_method'] ?? 'none';
		if ( 'none' !== $method ) {
			return null; // Only public clients via metadata documents.
		}
		return array(
			'client_name'   => mb_substr( sanitize_text_field( (string) ( $doc['client_name'] ?? $p['host'] ) ), 0, 190 ),
			'client_uri'    => esc_url_raw( (string) ( $doc['client_uri'] ?? '' ) ),
			'logo_uri'      => esc_url_raw( (string) ( $doc['logo_uri'] ?? '' ) ),
			'redirect_uris' => array_values( $uris ),
		);
	}

	/**
	 * Authenticate the client at the token/revocation endpoint.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return object|WP_REST_Response Client row or error response.
	 */
	private static function authenticate_client( WP_REST_Request $request ) {
		$id     = (string) $request->get_param( 'client_id' );
		$secret = (string) $request->get_param( 'client_secret' );
		$auth   = MTMCP_Util::authorization_header( $request );
		if ( 0 === stripos( $auth, 'basic ' ) ) {
			$decoded = base64_decode( substr( $auth, 6 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( $decoded && false !== strpos( $decoded, ':' ) ) {
				list( $bid, $bsecret ) = explode( ':', $decoded, 2 );
				$id                    = rawurldecode( $bid );
				$secret                = rawurldecode( $bsecret );
			}
		}
		$client = self::get_client( $id );
		if ( ! $client ) {
			return self::error( 'invalid_client', 'Unknown client.', 401 );
		}
		if ( 'none' !== $client->auth_method ) {
			if ( '' === $secret || ! hash_equals( (string) $client->secret_hash, MTMCP_Util::hash( $secret ) ) ) {
				return self::error( 'invalid_client', 'Client authentication failed.', 401 );
			}
		}
		return $client;
	}

	/* ------------------------------------------------------------------ */
	/* Authorization endpoint                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Authorization endpoint, rendered inside wp-login.php.
	 */
	public static function authorize() {
		nocache_headers();
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );

		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
		// phpcs:disable WordPress.Security.NonceVerification -- GET parameters are an OAuth request; approval POST is nonce-checked below.
		$src    = $is_post ? $_POST : $_GET;
		$params = array();
		foreach ( array( 'response_type', 'client_id', 'redirect_uri', 'state', 'scope', 'code_challenge', 'code_challenge_method', 'resource' ) as $k ) {
			$params[ $k ] = isset( $src[ $k ] ) ? (string) wp_unslash( $src[ $k ] ) : '';
		}
		// phpcs:enable

		if ( ! MTMCP_Settings::get( 'enabled' ) ) {
			self::render_error( __( 'The AI connector is turned off on this site. An administrator can turn it on under Settings → AI Site Editor.', 'markettempo-mcp' ) );
		}

		$client = self::get_client( $params['client_id'] );
		if ( ! $client ) {
			self::render_error( __( 'This AI app is not registered with this site. Remove the connector in your AI app and add it again.', 'markettempo-mcp' ) );
		}
		$redirect = '';
		if ( '' === $params['redirect_uri'] && 1 === count( $client->redirect_uris ) ) {
			$redirect = $client->redirect_uris[0];
		} else {
			foreach ( $client->redirect_uris as $registered ) {
				if ( MTMCP_Util::redirect_matches( $params['redirect_uri'], $registered ) ) {
					$redirect = $params['redirect_uri'];
					break;
				}
			}
		}
		if ( '' === $redirect ) {
			self::render_error( __( 'The return address for this AI app does not match its registration, so the request was stopped.', 'markettempo-mcp' ) );
		}

		// From here, errors go back to the client.
		if ( 'code' !== $params['response_type'] ) {
			self::redirect_error( $redirect, $params['state'], 'unsupported_response_type', 'Only response_type=code is supported.' );
		}
		if ( 'S256' !== $params['code_challenge_method'] || ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $params['code_challenge'] ) ) {
			self::redirect_error( $redirect, $params['state'], 'invalid_request', 'PKCE with code_challenge_method=S256 is required.' );
		}
		if ( strlen( $params['state'] ) > 1024 ) {
			self::redirect_error( $redirect, '', 'invalid_request', 'state is too long.' );
		}
		if ( ! MTMCP_Util::resource_matches( $params['resource'] ) ) {
			self::redirect_error( $redirect, $params['state'], 'invalid_target', 'The requested resource is not this site\'s MCP server.' );
		}

		if ( ! is_user_logged_in() ) {
			$back = add_query_arg( array_map( 'rawurlencode', array_filter( $params, 'strlen' ) ), MTMCP_Util::authorize_url() );
			wp_safe_redirect( wp_login_url( $back ) );
			exit;
		}

		$user = wp_get_current_user();
		$cap  = MTMCP_Settings::get( 'min_capability' );
		if ( ! user_can( $user, $cap ) ) {
			self::render_error( __( 'Your account does not have permission to connect AI apps to this site. Ask an administrator.', 'markettempo-mcp' ) );
		}

		$requested = self::parse_scope( $params['scope'] );

		if ( $is_post ) {
			check_admin_referer( 'mtmcp_authorize_' . $client->client_id );
			if ( empty( $_POST['mtmcp_approve'] ) ) {
				self::redirect_error( $redirect, $params['state'], 'access_denied', 'The site user denied the request.' );
			}
			$scope = in_array( 'write', $requested, true ) && ! empty( $_POST['mtmcp_allow_write'] ) ? 'read write' : 'read';
			$code  = self::issue_code( $client, (int) $user->ID, $redirect, $params['code_challenge'], $scope, $params['resource'] );
			$url   = add_query_arg(
				array(
					'code'  => rawurlencode( $code ),
					'state' => '' === $params['state'] ? false : rawurlencode( $params['state'] ),
					'iss'   => rawurlencode( MTMCP_Util::issuer() ),
				),
				$redirect
			);
			self::external_redirect( $url );
		}

		self::render_consent( $client, $user, $redirect, $params, $requested );
	}

	/**
	 * Parse a requested scope string.
	 *
	 * @param string $scope Scope.
	 * @return array
	 */
	private static function parse_scope( $scope ) {
		$parts = array_filter( preg_split( '/\s+/', trim( (string) $scope ) ) );
		$parts = array_values( array_intersect( $parts, self::SCOPES ) );
		return empty( $parts ) ? self::SCOPES : $parts;
	}

	/**
	 * Redirect to the client's (validated) redirect URI. wp_safe_redirect would block it, so use wp_redirect deliberately.
	 *
	 * @param string $url URL.
	 */
	private static function external_redirect( $url ) {
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- redirect URI was matched against the client's registration.
		exit;
	}

	/**
	 * Send an OAuth error to the client.
	 *
	 * @param string $redirect Redirect URI.
	 * @param string $state    State.
	 * @param string $error    Error.
	 * @param string $desc     Description.
	 */
	private static function redirect_error( $redirect, $state, $error, $desc ) {
		$args = array(
			'error'             => rawurlencode( $error ),
			'error_description' => rawurlencode( $desc ),
			'iss'               => rawurlencode( MTMCP_Util::issuer() ),
		);
		if ( '' !== $state ) {
			$args['state'] = rawurlencode( $state );
		}
		self::external_redirect( add_query_arg( $args, $redirect ) );
	}

	/**
	 * Render an error page that does not redirect.
	 *
	 * @param string $message Message.
	 */
	private static function render_error( $message ) {
		wp_enqueue_style( 'mtmcp-consent', MTMCP_URL . 'assets/css/consent.css', array(), MTMCP_VERSION );
		login_header( __( 'Connect an AI app', 'markettempo-mcp' ) );
		echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
		echo '<p class="mtmcp-back"><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( '← Back to the site', 'markettempo-mcp' ) . '</a></p>';
		login_footer();
		exit;
	}

	/**
	 * Consent screen.
	 *
	 * @param object  $client    Client.
	 * @param WP_User $user      User.
	 * @param string  $redirect  Redirect URI.
	 * @param array   $params    Request params.
	 * @param array   $requested Requested scopes.
	 */
	private static function render_consent( $client, $user, $redirect, $params, $requested ) {
		$host  = (string) wp_parse_url( $redirect, PHP_URL_HOST );
		$known = MTMCP_Util::known_app( $host );
		$mode  = MTMCP_Settings::mode();
		$name  = $client->client_name ? $client->client_name : $host;

		wp_enqueue_style( 'mtmcp-consent', MTMCP_URL . 'assets/css/consent.css', array(), MTMCP_VERSION );
		login_header( __( 'Connect an AI app', 'markettempo-mcp' ) );
		?>
		<form class="mtmcp-consent" method="post" action="<?php echo esc_url( MTMCP_Util::authorize_url() ); ?>">
			<h1>
				<?php
				/* translators: %s: AI app name. */
				echo esc_html( sprintf( __( '%s wants to connect to this site', 'markettempo-mcp' ), $name ) );
				if ( $known ) {
					echo '<span class="mtmcp-badge">' . esc_html( $known ) . '</span>';
				}
				?>
			</h1>
			<p class="mtmcp-host">
				<?php
				/* translators: %s: domain. */
				echo esc_html( sprintf( __( 'Sends you back to: %s', 'markettempo-mcp' ), $host ) );
				?>
			</p>
			<?php if ( ! $known ) : ?>
				<p class="mtmcp-warn"><?php esc_html_e( 'This is not a recognized AI app. Only continue if you started this connection yourself.', 'markettempo-mcp' ); ?></p>
			<?php endif; ?>
			<p>
				<?php
				/* translators: 1: user display name, 2: site name. */
				echo esc_html( sprintf( __( 'It will act as %1$s on %2$s and can:', 'markettempo-mcp' ), $user->display_name, get_bloginfo( 'name' ) ) );
				?>
			</p>
			<ul>
				<li><?php esc_html_e( 'Read your pages, posts, media, menus and design settings', 'markettempo-mcp' ); ?></li>
				<?php if ( MTMCP_Settings::MODE_READ !== $mode ) : ?>
					<li>
						<?php
						echo esc_html(
							MTMCP_Settings::MODE_FULL === $mode
								? __( 'Create, edit and publish pages, posts and media, and moderate comments (if you allow changes below)', 'markettempo-mcp' )
								: __( 'Create and edit drafts that a person publishes (if you allow changes below)', 'markettempo-mcp' )
						);
						?>
					</li>
				<?php endif; ?>
				<li><?php esc_html_e( 'It gets Editor-level content access at most, even if you are an administrator: it cannot change settings, design, plugins, themes or users, and cannot save scripts', 'markettempo-mcp' ); ?></li>
				<?php
				/**
				 * Extra lines for the consent screen, so add-ons that change what a
				 * connected app can do must say so here. Print <li> elements.
				 */
				do_action( 'mtmcp_consent_notes' );
				?>
			</ul>
			<p><small>
				<?php
				/* translators: %s: safety mode label. */
				echo esc_html( sprintf( __( 'Site safety mode: %s. Every change is saved as a revision and recorded in the activity log. You can disconnect any time under Settings → AI Site Editor.', 'markettempo-mcp' ), MTMCP_Settings::mode_label( $mode ) ) );
				?>
			</small></p>
			<?php if ( in_array( 'write', $requested, true ) && MTMCP_Settings::MODE_READ !== $mode ) : ?>
				<p><label><input type="checkbox" name="mtmcp_allow_write" value="1" checked> <span><?php esc_html_e( 'Allow this app to make changes', 'markettempo-mcp' ); ?></span></label></p>
			<?php endif; ?>
			<?php
			wp_nonce_field( 'mtmcp_authorize_' . $client->client_id );
			foreach ( $params as $k => $v ) {
				echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
			}
			?>
			<div class="mtmcp-actions">
				<button type="submit" name="mtmcp_deny" value="1" class="button button-large"><?php esc_html_e( 'Cancel', 'markettempo-mcp' ); ?></button>
				<button type="submit" name="mtmcp_approve" value="1" class="button button-primary button-large"><?php esc_html_e( 'Allow', 'markettempo-mcp' ); ?></button>
			</div>
		</form>
		<?php
		login_footer();
		exit;
	}

	/**
	 * Create an authorization code.
	 *
	 * @param object $client    Client.
	 * @param int    $user_id   User.
	 * @param string $redirect  Redirect URI.
	 * @param string $challenge PKCE challenge.
	 * @param string $scope     Granted scope.
	 * @param string $target  Resource.
	 * @return string
	 */
	private static function issue_code( $client, $user_id, $redirect, $challenge, $scope, $target ) {
		global $wpdb;
		$code = MTMCP_Util::random_token( 32, 'mtmcp_code_' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			MTMCP_DB::table( 'codes' ),
			array(
				'code_hash'      => MTMCP_Util::hash( $code ),
				'client_id'      => $client->client_id,
				'user_id'        => $user_id,
				'redirect_uri'   => $redirect,
				'code_challenge' => $challenge,
				'scope'          => $scope,
				'resource'       => $target,
				'expires_at'     => MTMCP_Util::now( 600 ),
				'used'           => 0,
			)
		);
		return $code;
	}

	/* ------------------------------------------------------------------ */
	/* Token endpoint                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Token endpoint.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function token( WP_REST_Request $request ) {
		if ( ! MTMCP_Util::rate_limit( 'token', 60, 60 ) ) {
			return self::error( 'slow_down', 'Too many token requests.', 429 );
		}
		if ( ! MTMCP_Settings::get( 'enabled' ) ) {
			return self::error( 'access_denied', 'The AI connector is turned off on this site.', 403 );
		}
		$client = self::authenticate_client( $request );
		if ( $client instanceof WP_REST_Response ) {
			return $client;
		}
		$grant = (string) $request->get_param( 'grant_type' );
		if ( 'authorization_code' === $grant ) {
			return self::grant_code( $request, $client );
		}
		if ( 'refresh_token' === $grant ) {
			return self::grant_refresh( $request, $client );
		}
		return self::error( 'unsupported_grant_type', 'Use authorization_code or refresh_token.' );
	}

	/**
	 * Exchange an authorization code.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param object          $client  Client.
	 * @return WP_REST_Response
	 */
	private static function grant_code( WP_REST_Request $request, $client ) {
		global $wpdb;
		$code     = (string) $request->get_param( 'code' );
		$verifier = (string) $request->get_param( 'code_verifier' );
		$hash     = MTMCP_Util::hash( $code );
		$table    = MTMCP_DB::table( 'codes' );
		$row      = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE code_hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery

		if ( ! $row || $row->client_id !== $client->client_id ) {
			return self::error( 'invalid_grant', 'Invalid authorization code.' );
		}
		if ( (int) $row->used ) {
			// Replay: revoke everything issued from this code.
			self::revoke_family( $hash );
			return self::error( 'invalid_grant', 'Authorization code was already used.' );
		}
		// Mark used first (atomic) so concurrent requests cannot both succeed.
		$updated = $wpdb->update(
			$table,
			array( 'used' => 1 ),
			array(
				'id'   => $row->id,
				'used' => 0,
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $updated ) {
			return self::error( 'invalid_grant', 'Authorization code was already used.' );
		}
		if ( strtotime( $row->expires_at . ' UTC' ) < time() ) {
			return self::error( 'invalid_grant', 'Authorization code expired.' );
		}
		$redirect = (string) $request->get_param( 'redirect_uri' );
		if ( '' !== $redirect && ! MTMCP_Util::redirect_matches( $redirect, $row->redirect_uri ) ) {
			return self::error( 'invalid_grant', 'redirect_uri does not match.' );
		}
		if ( ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $verifier ) ) {
			return self::error( 'invalid_grant', 'Invalid code_verifier.' );
		}
		$challenge = MTMCP_Util::b64url( hash( 'sha256', $verifier, true ) );
		if ( ! hash_equals( (string) $row->code_challenge, $challenge ) ) {
			return self::error( 'invalid_grant', 'PKCE verification failed.' );
		}
		$target = (string) $request->get_param( 'resource' );
		if ( '' !== $target && ! MTMCP_Util::resource_matches( $target ) ) {
			return self::error( 'invalid_target', 'Unknown resource.' );
		}
		$user = get_userdata( (int) $row->user_id );
		if ( ! $user || ! user_can( $user, MTMCP_Settings::get( 'min_capability' ) ) ) {
			return self::error( 'invalid_grant', 'The user can no longer connect AI apps.' );
		}
		return self::issue_tokens( $client, (int) $row->user_id, $row->scope, $row->resource ? $row->resource : $target, $hash );
	}

	/**
	 * Refresh token grant with rotation and reuse detection.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param object          $client  Client.
	 * @return WP_REST_Response
	 */
	private static function grant_refresh( WP_REST_Request $request, $client ) {
		global $wpdb;
		$token = (string) $request->get_param( 'refresh_token' );
		$table = MTMCP_DB::table( 'tokens' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token_hash = %s AND token_type = 'refresh'", MTMCP_Util::hash( $token ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( ! $row || $row->client_id !== $client->client_id ) {
			return self::error( 'invalid_grant', 'Invalid refresh token.' );
		}
		if ( (int) $row->revoked ) {
			self::revoke_family( $row->family ); // Reuse of a rotated token: assume theft.
			return self::error( 'invalid_grant', 'Refresh token was revoked.' );
		}
		if ( strtotime( $row->expires_at . ' UTC' ) < time() ) {
			return self::error( 'invalid_grant', 'Refresh token expired.' );
		}
		$updated = $wpdb->update(
			$table,
			array( 'revoked' => 1 ),
			array(
				'id'      => $row->id,
				'revoked' => 0,
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $updated ) {
			self::revoke_family( $row->family );
			return self::error( 'invalid_grant', 'Refresh token was revoked.' );
		}
		$user = get_userdata( (int) $row->user_id );
		if ( ! $user || ! user_can( $user, MTMCP_Settings::get( 'min_capability' ) ) ) {
			self::revoke_family( $row->family );
			return self::error( 'invalid_grant', 'The user can no longer connect AI apps.' );
		}
		$scope = $row->scope;
		$asked = (string) $request->get_param( 'scope' );
		if ( '' !== $asked ) {
			$scope = implode( ' ', array_intersect( self::parse_scope( $asked ), explode( ' ', $row->scope ) ) );
			$scope = '' === $scope ? 'read' : $scope;
		}
		return self::issue_tokens( $client, (int) $row->user_id, $scope, $row->resource, $row->family );
	}

	/**
	 * Issue an access + refresh token pair.
	 *
	 * @param object $client   Client.
	 * @param int    $user_id  User.
	 * @param string $scope    Scope.
	 * @param string $target Resource.
	 * @param string $family   Grant family.
	 * @return WP_REST_Response
	 */
	private static function issue_tokens( $client, $user_id, $scope, $target, $family ) {
		global $wpdb;
		$access_ttl  = (int) apply_filters( 'mtmcp_access_token_ttl', HOUR_IN_SECONDS );
		$refresh_ttl = (int) apply_filters( 'mtmcp_refresh_token_ttl', 60 * DAY_IN_SECONDS );
		$access      = MTMCP_Util::random_token( 32, 'mtmcp_at_' );
		$refresh     = MTMCP_Util::random_token( 32, 'mtmcp_rt_' );
		$target      = '' !== (string) $target ? $target : MTMCP_Util::mcp_url();
		$now         = MTMCP_Util::now();
		$table       = MTMCP_DB::table( 'tokens' );
		foreach ( array(
			array( $access, 'access', $access_ttl ),
			array( $refresh, 'refresh', $refresh_ttl ),
		) as $t ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'token_hash' => MTMCP_Util::hash( $t[0] ),
					'token_type' => $t[1],
					'family'     => $family,
					'client_id'  => $client->client_id,
					'user_id'    => $user_id,
					'scope'      => $scope,
					'resource'   => $target,
					'created_at' => $now,
					'expires_at' => MTMCP_Util::now( $t[2] ),
				)
			);
		}
		$wpdb->update( MTMCP_DB::table( 'clients' ), array( 'last_used_at' => $now ), array( 'client_id' => $client->client_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::json_response(
			array(
				'access_token'  => $access,
				'token_type'    => 'Bearer',
				'expires_in'    => $access_ttl,
				'refresh_token' => $refresh,
				'scope'         => $scope,
			)
		);
	}

	/**
	 * RFC 7009 revocation.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function revoke( WP_REST_Request $request ) {
		global $wpdb;
		$client = self::authenticate_client( $request );
		if ( $client instanceof WP_REST_Response ) {
			return $client;
		}
		$token = (string) $request->get_param( 'token' );
		$table = MTMCP_DB::table( 'tokens' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token_hash = %s", MTMCP_Util::hash( $token ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( $row && $row->client_id === $client->client_id ) {
			self::revoke_family( $row->family );
		}
		return self::json_response( array(), 200 );
	}

	/* ------------------------------------------------------------------ */
	/* Bearer validation and revocation helpers                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Validate a bearer access token.
	 *
	 * @param string $token Token.
	 * @return object|WP_Error Token row (with ->client_name) or error.
	 */
	public static function validate_access_token( $token ) {
		global $wpdb;
		if ( '' === $token || 0 !== strpos( $token, 'mtmcp_at_' ) ) {
			return new WP_Error( 'invalid_token', 'Missing or malformed access token.' );
		}
		$t   = MTMCP_DB::table( 'tokens' );
		$c   = MTMCP_DB::table( 'clients' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT t.*, c.client_name FROM {$t} t LEFT JOIN {$c} c ON c.client_id = t.client_id WHERE t.token_hash = %s AND t.token_type = 'access'", MTMCP_Util::hash( $token ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( ! $row || (int) $row->revoked ) {
			return new WP_Error( 'invalid_token', 'The access token is invalid or was revoked.' );
		}
		if ( strtotime( $row->expires_at . ' UTC' ) < time() ) {
			return new WP_Error( 'invalid_token', 'The access token expired.' );
		}
		if ( ! MTMCP_Util::resource_matches( $row->resource ) ) {
			return new WP_Error( 'invalid_token', 'The access token was issued for a different resource.' );
		}
		$user = get_userdata( (int) $row->user_id );
		if ( ! $user || ! user_can( $user, MTMCP_Settings::get( 'min_capability' ) ) ) {
			return new WP_Error( 'invalid_token', 'The connected user can no longer use AI apps on this site.' );
		}
		if ( empty( $row->last_used_at ) || strtotime( $row->last_used_at . ' UTC' ) < time() - 60 ) {
			$wpdb->update( $t, array( 'last_used_at' => MTMCP_Util::now() ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $row;
	}

	/**
	 * Revoke all tokens in a grant family.
	 *
	 * @param string $family Family.
	 */
	public static function revoke_family( $family ) {
		global $wpdb;
		$wpdb->update( MTMCP_DB::table( 'tokens' ), array( 'revoked' => 1 ), array( 'family' => $family ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Revoke all of a user's connections.
	 *
	 * @param int $user_id User.
	 */
	public static function revoke_user( $user_id ) {
		global $wpdb;
		$wpdb->update( MTMCP_DB::table( 'tokens' ), array( 'revoked' => 1 ), array( 'user_id' => (int) $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Hook adapter for after_password_reset.
	 *
	 * @param WP_User $user User.
	 */
	public static function revoke_user_from_object( $user ) {
		if ( $user instanceof WP_User ) {
			self::revoke_user( $user->ID );
		}
	}

	/**
	 * Active connections (grant families with a live refresh token).
	 *
	 * @param int $user_id Optional user filter.
	 * @return array
	 */
	public static function connections( $user_id = 0 ) {
		global $wpdb;
		$t     = MTMCP_DB::table( 'tokens' );
		$c     = MTMCP_DB::table( 'clients' );
		$where = $wpdb->prepare( "t.token_type = 'refresh' AND t.revoked = 0 AND t.expires_at > %s", MTMCP_Util::now() );
		if ( $user_id ) {
			$where .= $wpdb->prepare( ' AND t.user_id = %d', $user_id );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results( "SELECT t.family, t.client_id, t.user_id, t.scope, t.created_at, c.client_name, c.redirect_uris, (SELECT MAX(a.last_used_at) FROM {$t} a WHERE a.family = t.family) AS last_used_at FROM {$t} t LEFT JOIN {$c} c ON c.client_id = t.client_id WHERE {$where} ORDER BY t.created_at DESC" );
	}
}
