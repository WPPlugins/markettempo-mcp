<?php
/**
 * Site-level tools: overview and the activity log.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Site tools.
 */
class MTMCP_Tools_Site {

	/** Register tools. */
	public static function register() {
		MTMCP_Tools::register(
			array(
				'name'         => 'get_site_info',
				'title'        => 'Site overview',
				'group'        => 'content',
				'access'       => 'read',
				'description'  => 'Overview of the site: name, tagline, URLs, theme, front page, content types, safety mode and what you are allowed to do. Call this first.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => new stdClass(),
				),
				'callback'     => array( __CLASS__, 'info' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'list_recent_changes',
				'title'        => 'Recent AI changes',
				'group'        => 'content',
				'access'       => 'read',
				'description'  => 'The activity log of changes AI apps made on this site, newest first. Administrators see all entries; other users see their own, and only for content they can read.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'limit' => array(
							'type'        => 'integer',
							'description' => '1-100, default 20.',
						),
					),
				),
				'callback'     => array( __CLASS__, 'changes' ),
			)
		);

	}

	/**
	 * get_site_info.
	 *
	 * @return array
	 */
	public static function info() {
		$user  = wp_get_current_user();
		$theme = wp_get_theme();
		$types = array();
		foreach ( MTMCP_Tools_Content::post_types() as $name => $label ) {
			$counts         = wp_count_posts( $name );
			$types[ $name ] = array(
				'label'     => $label,
				'published' => (int) ( $counts->publish ?? 0 ),
				'drafts'    => (int) ( $counts->draft ?? 0 ),
			);
		}
		$front = (int) get_option( 'page_on_front' );
		$posts = (int) get_option( 'page_for_posts' );
		$mode  = MTMCP_Settings::mode();
		$tools = array();
		foreach ( MTMCP_Tools::all() as $tool ) {
			if ( '' === MTMCP_Tools::unavailable_reason( $tool ) ) {
				$tools[] = $tool['name'];
			}
		}

		$out = array(
			'name'            => get_bloginfo( 'name' ),
			'tagline'         => get_bloginfo( 'description' ),
			'url'             => home_url( '/' ),
			'admin_url'       => admin_url(),
			'language'        => get_bloginfo( 'language' ),
			'timezone'        => wp_timezone_string(),
			'wordpress'       => get_bloginfo( 'version' ),
			'theme'           => array(
				'name'           => $theme->get( 'Name' ),
				'slug'           => get_stylesheet(),
				'is_block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			),
			'front_page'      => 'page' === get_option( 'show_on_front' ) && $front ? array(
				'id'    => $front,
				'title' => get_the_title( $front ),
			) : 'latest posts',
			'posts_page'      => $posts ? array(
				'id'    => $posts,
				'title' => get_the_title( $posts ),
				'url'   => get_permalink( $posts ),
			) : null,
			'content_types'   => $types,
			'safety_mode'     => array(
				'mode'        => $mode,
				'label'       => MTMCP_Settings::mode_label( $mode ),
				'can_write'   => MTMCP_Tools::can_write(),
				'description' => MTMCP_Settings::MODE_FULL === $mode ? 'Can publish and change live content.' : ( MTMCP_Settings::MODE_DRAFTS === $mode ? 'Can create and edit drafts; a person publishes. Use create_draft_copy for published items.' : 'Read only.' ),
			),
			'you'             => array(
				'name'  => $user->display_name,
				'roles' => array_values( $user->roles ),
			),
			'available_tools' => $tools,
		);
		return $out;
	}

	/**
	 * list_recent_changes.
	 *
	 * @param array $a Args.
	 * @return array
	 */
	public static function changes( $a ) {
		$limit = min( 100, max( 1, (int) ( $a['limit'] ?? 20 ) ) );
		$items = array();
		$me       = get_current_user_id();
		// Read extra rows so filtering still fills the page.
		foreach ( MTMCP_Tools::recent_activity( $limit * 5 ) as $row ) {
			if ( count( $items ) >= $limit ) {
				break;
			}
			// Each person sees only their own entries.
			if ( (int) $row->user_id !== $me ) {
				continue;
			}
			// Never reveal changes to content the connected user cannot read (for example, someone else's private draft).
			if ( (int) $row->object_id > 0 && post_type_exists( (string) $row->object_type ) && ! current_user_can( 'read_post', (int) $row->object_id ) ) {
				continue;
			}
			$user    = get_userdata( (int) $row->user_id );
			$items[] = array(
				'when'      => mysql_to_rfc3339( $row->created_at ),
				'app'       => $row->client_name,
				'user'      => $user ? $user->display_name : '',
				'tool'      => $row->tool,
				'status'    => $row->status,
				'summary'   => $row->summary,
				'object_id' => (int) $row->object_id,
			);
		}
		return array( 'changes' => $items );
	}

}
