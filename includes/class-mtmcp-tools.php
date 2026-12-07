<?php
/**
 * Tool registry, permission model and activity log.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registry of MCP tools.
 *
 * Access levels:
 * - read:  available in every mode.
 * - draft: needs the "write" scope and Drafts-only or Full edit mode. In Drafts-only mode the
 *          tool itself keeps changes to drafts.
 * - full:  needs the "write" scope and Full edit mode.
 */
class MTMCP_Tools {

	/**
	 * Registered tools.
	 *
	 * @var array
	 */
	private static $tools = array();

	/**
	 * Current call context.
	 *
	 * @var array
	 */
	private static $context = array();

	/** Load built-in tools and let extensions add theirs. */
	public static function init() {
		add_action(
			'init',
			static function () {
				MTMCP_Tools_Site::register();
				MTMCP_Tools_Content::register();
				MTMCP_Tools_Media::register();
				MTMCP_Tools_Navigation::register();
				MTMCP_Tools_Design::register();
				MTMCP_Tools_Comments::register();
				/**
				 * Register additional tools (used by MarketTempo MCP Pro and third parties).
				 *
				 * Call MTMCP_Tools::register( array $tool ) from this hook.
				 */
				do_action( 'mtmcp_register_tools' );
			},
			20
		);
	}

	/**
	 * Register a tool.
	 *
	 * @param array $tool {
	 *     @type string   $name         Unique snake_case name.
	 *     @type string   $title        Human title.
	 *     @type string   $description  What it does, written for the AI.
	 *     @type string   $group        Settings group: content, media, navigation, design, settings, comments.
	 *     @type string   $access       read | draft | full.
	 *     @type array    $input_schema JSON Schema for arguments (type object).
	 *     @type callable $callback     Receives the arguments array; returns array or WP_Error.
	 * }
	 */
	public static function register( array $tool ) {
		$tool = wp_parse_args(
			$tool,
			array(
				'title'        => '',
				'description'  => '',
				'group'        => 'content',
				'access'       => 'read',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => new stdClass(),
				),
				'destructive'  => false,
				'idempotent'   => false,
				'open_world'   => false,
			)
		);
		if ( empty( $tool['name'] ) || ! is_callable( $tool['callback'] ?? null ) ) {
			return;
		}
		self::$tools[ $tool['name'] ] = $tool;
	}

	/**
	 * All registered tools.
	 *
	 * @return array
	 */
	public static function all() {
		return self::$tools;
	}

	/**
	 * Set the context for the current MCP request.
	 *
	 * @param array $context user_id, client_id, client_name, scopes.
	 */
	public static function set_context( array $context ) {
		self::$context = $context;
	}

	/**
	 * Current context.
	 *
	 * @return array
	 */
	public static function context() {
		return self::$context;
	}

	/**
	 * Whether the connection may make changes in drafts-only mode or above.
	 *
	 * @return bool
	 */
	public static function can_write() {
		return in_array( 'write', (array) ( self::$context['scopes'] ?? array() ), true ) && MTMCP_Settings::MODE_READ !== MTMCP_Settings::mode();
	}

	/** Whether the site is in drafts-only mode. */
	public static function drafts_only() {
		return MTMCP_Settings::MODE_DRAFTS === MTMCP_Settings::mode();
	}

	/**
	 * Why a tool is unavailable, or empty string when available.
	 *
	 * @param array $tool Tool.
	 * @return string
	 */
	public static function unavailable_reason( array $tool ) {
		$groups = MTMCP_Settings::get( 'groups' );
		if ( isset( $groups[ $tool['group'] ] ) && ! $groups[ $tool['group'] ] ) {
			return __( 'The site owner turned off this group of tools.', 'markettempo-mcp' );
		}
		if ( 'read' === $tool['access'] ) {
			return '';
		}
		$mode = MTMCP_Settings::mode();
		if ( MTMCP_Settings::MODE_READ === $mode ) {
			return __( 'This site is in Read only mode. The site owner can allow changes under Settings → AI Site Editor.', 'markettempo-mcp' );
		}
		if ( ! in_array( 'write', (array) ( self::$context['scopes'] ?? array() ), true ) ) {
			return __( 'This connection was approved for reading only. Disconnect and reconnect, and tick "Allow this app to make changes".', 'markettempo-mcp' );
		}
		if ( 'full' === $tool['access'] && MTMCP_Settings::MODE_FULL !== $mode ) {
			return __( 'This site is in Drafts only mode, so this change needs a person. Create or edit a draft instead, or ask the site owner to switch to Full edit.', 'markettempo-mcp' );
		}
		return '';
	}

	/**
	 * Tools visible to the current connection, in MCP format.
	 *
	 * @return array
	 */
	public static function list_for_mcp() {
		$out    = array();
		$scopes = (array) ( self::$context['scopes'] ?? array() );
		foreach ( self::$tools as $tool ) {
			// AI apps cache this list for the life of the connection, so it depends only on what the
			// connection was approved for. The safety mode and tool groups can change at any time and
			// are enforced on every call instead.
			if ( 'read' !== $tool['access'] && ! in_array( 'write', $scopes, true ) ) {
				continue;
			}
			$schema = $tool['input_schema'];
			if ( empty( $schema['properties'] ) ) {
				$schema['properties'] = new stdClass();
			}
			$out[] = array(
				'name'        => $tool['name'],
				'title'       => $tool['title'],
				'description' => $tool['description'],
				'inputSchema' => $schema,
				'annotations' => array(
					'title'           => $tool['title'],
					'readOnlyHint'    => 'read' === $tool['access'],
					'destructiveHint' => (bool) $tool['destructive'],
					'idempotentHint'  => 'read' === $tool['access'] || (bool) $tool['idempotent'],
					'openWorldHint'   => (bool) $tool['open_world'],
				),
			);
		}
		return $out;
	}

	/**
	 * Run a tool.
	 *
	 * @param string $name Tool name.
	 * @param array  $args Arguments.
	 * @return array|WP_Error
	 */
	public static function call( $name, $args ) {
		if ( ! isset( self::$tools[ $name ] ) ) {
			return new WP_Error( 'unknown_tool', sprintf( 'Unknown tool: %s', $name ) );
		}
		$tool   = self::$tools[ $name ];
		$reason = self::unavailable_reason( $tool );
		if ( '' !== $reason ) {
			return new WP_Error( 'not_allowed', $reason );
		}
		$args  = is_array( $args ) ? $args : array();
		$valid = self::validate( $args, $tool['input_schema'] );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		try {
			$result = call_user_func( $tool['callback'], $args );
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'tool_failed', 'The tool failed: ' . $e->getMessage() );
		}
		if ( 'read' !== $tool['access'] ) {
			self::log( $tool, $args, $result );
		}
		return $result;
	}

	/**
	 * Minimal JSON Schema validation: required keys and primitive types.
	 *
	 * @param array $args   Arguments.
	 * @param array $schema Schema.
	 * @return true|WP_Error
	 */
	private static function validate( array $args, array $schema ) {
		foreach ( (array) ( $schema['required'] ?? array() ) as $req ) {
			if ( ! array_key_exists( $req, $args ) || null === $args[ $req ] || '' === $args[ $req ] ) {
				return new WP_Error( 'invalid_arguments', sprintf( 'Missing required argument: %s', $req ) );
			}
		}
		$props = (array) ( $schema['properties'] ?? array() );
		foreach ( $args as $key => $value ) {
			if ( ! isset( $props[ $key ]['type'] ) || null === $value ) {
				continue;
			}
			$types = (array) $props[ $key ]['type'];
			$ok    = false;
			foreach ( $types as $type ) {
				switch ( $type ) {
					case 'string':
						$ok = $ok || is_string( $value );
						break;
					case 'integer':
						$ok = $ok || is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) );
						break;
					case 'number':
						$ok = $ok || is_numeric( $value );
						break;
					case 'boolean':
						$ok = $ok || is_bool( $value );
						break;
					case 'array':
						$ok = $ok || ( is_array( $value ) && array_values( $value ) === $value );
						break;
					case 'object':
						$ok = $ok || is_array( $value );
						break;
					default:
						$ok = true;
				}
			}
			if ( ! $ok ) {
				return new WP_Error( 'invalid_arguments', sprintf( 'Argument %1$s must be of type %2$s.', $key, implode( '|', $types ) ) );
			}
			if ( isset( $props[ $key ]['enum'] ) && ! in_array( $value, $props[ $key ]['enum'], true ) ) {
				return new WP_Error( 'invalid_arguments', sprintf( 'Argument %1$s must be one of: %2$s.', $key, implode( ', ', $props[ $key ]['enum'] ) ) );
			}
		}
		return true;
	}

	/**
	 * Record a change in the activity log.
	 *
	 * @param array          $tool   Tool.
	 * @param array          $args   Arguments.
	 * @param array|WP_Error $result Result.
	 */
	private static function log( array $tool, array $args, $result ) {
		global $wpdb;
		$ok      = ! is_wp_error( $result );
		$summary = $ok ? (string) ( $result['summary'] ?? $tool['title'] ) : $result->get_error_message();
		$details = array(
			'args' => MTMCP_Util::redact_for_log( $args ),
		);
		if ( $ok && isset( $result['before'] ) ) {
			$details['before'] = $result['before'];
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			MTMCP_DB::table( 'log' ),
			array(
				'created_at'  => MTMCP_Util::now(),
				'user_id'     => (int) ( self::$context['user_id'] ?? get_current_user_id() ),
				'client_id'   => (string) ( self::$context['client_id'] ?? '' ),
				'client_name' => (string) ( self::$context['client_name'] ?? '' ),
				'tool'        => $tool['name'],
				'access'      => $tool['access'],
				'status'      => $ok ? 'ok' : 'error',
				'object_type' => $ok ? (string) ( $result['object_type'] ?? '' ) : '',
				'object_id'   => $ok ? (int) ( $result['id'] ?? 0 ) : 0,
				'summary'     => mb_substr( $summary, 0, 500 ),
				'details'     => wp_json_encode( $details ),
			)
		);
	}

	/**
	 * Recent activity, newest first.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function recent_activity( $limit = 50 ) {
		global $wpdb;
		$table = MTMCP_DB::table( 'log' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}
}
