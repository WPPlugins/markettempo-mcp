<?php
/**
 * Shared helpers.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Small, dependency-free helpers.
 */
class MTMCP_Util {

	/**
	 * Random URL-safe token.
	 *
	 * @param int    $bytes  Entropy bytes.
	 * @param string $prefix Prefix.
	 * @return string
	 */
	public static function random_token( $bytes = 32, $prefix = '' ) {
		return $prefix . self::b64url( random_bytes( $bytes ) );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bin Binary.
	 * @return string
	 */
	public static function b64url( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Hash for storing secrets.
	 *
	 * @param string $secret Secret.
	 * @return string
	 */
	public static function hash( $secret ) {
		return hash_hmac( 'sha256', (string) $secret, wp_salt( 'auth' ) );
	}

	/** UTC MySQL datetime. */
	public static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + (int) $offset );
	}

	/**
	 * The OAuth issuer: the site's home URL without a trailing slash.
	 *
	 * @return string
	 */
	public static function issuer() {
		return untrailingslashit( home_url() );
	}

	/**
	 * The MCP endpoint URL, which is also the OAuth protected resource identifier.
	 *
	 * @return string
	 */
	public static function mcp_url() {
		return rest_url( MTMCP_REST_NS . '/mcp' );
	}

	/**
	 * Protected resource metadata URL (REST copy that works without root .well-known routing).
	 *
	 * @return string
	 */
	public static function resource_metadata_url() {
		return rest_url( MTMCP_REST_NS . '/oauth/protected-resource' );
	}

	/**
	 * Authorization endpoint (served through wp-login.php so it works on every server setup).
	 *
	 * @return string
	 */
	public static function authorize_url() {
		return site_url( 'wp-login.php?action=mtmcp_authorize', 'login' );
	}

	/**
	 * Normalize a resource URL for comparison.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function normalize_resource( $url ) {
		return untrailingslashit( strtolower( (string) $url ) );
	}

	/**
	 * Whether a requested resource identifies this server.
	 *
	 * @param string $target Resource from the client. Empty means unspecified.
	 * @return bool
	 */
	public static function resource_matches( $target ) {
		if ( '' === (string) $target ) {
			return true;
		}
		$want  = self::normalize_resource( $target );
		$valid = array(
			self::normalize_resource( self::mcp_url() ),
			self::normalize_resource( self::issuer() ),
		);
		return in_array( $want, $valid, true );
	}

	/**
	 * Client IP for rate limiting (REMOTE_ADDR only; proxies can be configured with a filter).
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		return (string) apply_filters( 'mtmcp_client_ip', $ip );
	}

	/**
	 * Simple fixed-window rate limit.
	 *
	 * @param string $bucket Bucket name.
	 * @param int    $limit  Max hits per window.
	 * @param int    $window Seconds.
	 * @return bool True when allowed.
	 */
	public static function rate_limit( $bucket, $limit, $window = 60 ) {
		$key   = 'mtmcp_rl_' . md5( $bucket . '|' . self::client_ip() );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, $window );
		return true;
	}

	/**
	 * Read the Authorization header across server setups that strip it.
	 *
	 * @param WP_REST_Request|null $request Request.
	 * @return string
	 */
	public static function authorization_header( $request = null ) {
		$h = $request ? (string) $request->get_header( 'authorization' ) : '';
		if ( '' === $h ) {
			foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $k ) {
				if ( ! empty( $_SERVER[ $k ] ) ) {
					$h = sanitize_text_field( wp_unslash( $_SERVER[ $k ] ) );
					break;
				}
			}
		}
		if ( '' === $h && function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $k => $v ) {
				if ( 'authorization' === strtolower( $k ) ) {
					$h = (string) $v;
				}
			}
		}
		return trim( $h );
	}

	/**
	 * Truncate long strings inside a structure for logging.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Max string length.
	 * @return mixed
	 */
	public static function redact_for_log( $value, $max = 160 ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				if ( is_string( $k ) && preg_match( '/data|base64|password|secret|token/i', $k ) ) {
					$out[ $k ] = '[omitted]';
					continue;
				}
				$out[ $k ] = self::redact_for_log( $v, $max );
			}
			return $out;
		}
		if ( is_string( $value ) && strlen( $value ) > $max ) {
			return substr( $value, 0, $max ) . '… (' . strlen( $value ) . ' chars)';
		}
		return $value;
	}

	/**
	 * Whether a URL is a safe OAuth redirect target.
	 *
	 * HTTPS anywhere, or HTTP only on loopback (native apps, RFC 8252).
	 *
	 * @param string $uri URI.
	 * @return bool
	 */
	public static function valid_redirect_uri( $uri ) {
		if ( ! is_string( $uri ) || strlen( $uri ) > 2000 || false !== strpos( $uri, '#' ) ) {
			return false;
		}
		$p = wp_parse_url( $uri );
		if ( empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return false;
		}
		$scheme = strtolower( $p['scheme'] );
		if ( 'https' === $scheme ) {
			return true;
		}
		if ( 'http' === $scheme && self::is_loopback_host( $p['host'] ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Loopback host check.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_loopback_host( $host ) {
		$host = strtolower( trim( (string) $host, '[]' ) );
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
	}

	/**
	 * Match a requested redirect URI against a registered one. Loopback ports may vary (RFC 8252 7.3).
	 *
	 * @param string $requested  Requested.
	 * @param string $registered Registered.
	 * @return bool
	 */
	public static function redirect_matches( $requested, $registered ) {
		if ( hash_equals( (string) $registered, (string) $requested ) ) {
			return true;
		}
		$a = wp_parse_url( $requested );
		$b = wp_parse_url( $registered );
		if ( ! $a || ! $b || empty( $a['host'] ) || empty( $b['host'] ) ) {
			return false;
		}
		if ( 'http' === ( $a['scheme'] ?? '' ) && self::is_loopback_host( $a['host'] ) && self::is_loopback_host( $b['host'] ) ) {
			unset( $a['port'], $b['port'] );
			return $a == $b; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
		}
		return false;
	}

	/**
	 * Known AI app redirect hosts, for display on the consent screen.
	 *
	 * @param string $host Host.
	 * @return string Friendly app name or empty.
	 */
	public static function known_app( $host ) {
		$host  = strtolower( (string) $host );
		$known = array(
			'claude.ai'           => 'Claude',
			'claude.com'          => 'Claude',
			'chatgpt.com'         => 'ChatGPT',
			'chat.openai.com'     => 'ChatGPT',
			'platform.openai.com' => 'OpenAI',
			'mcp.markettempo.ai'  => 'MarketTempo MCP connector',
		);
		foreach ( $known as $suffix => $name ) {
			if ( $host === $suffix || substr( $host, -strlen( '.' . $suffix ) ) === '.' . $suffix ) {
				return $name;
			}
		}
		return '';
	}
}
