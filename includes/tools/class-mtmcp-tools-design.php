<?php
/**
 * Design tools for block themes: templates, template parts, global styles and patterns.
 *
 * Writes go through WordPress core's own REST controllers (internally, without HTTP),
 * so theme customizations behave exactly as if made in the Site Editor.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Design tools.
 */
class MTMCP_Tools_Design {

	/** Register tools. */
	public static function register() {
		MTMCP_Tools::register(
			array(
				'name'         => 'list_templates',
				'title'        => 'List templates',
				'group'        => 'design',
				'access'       => 'read',
				'description'  => 'List the block theme\'s templates (page layouts) or template parts (header, footer and so on). Only for block themes.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'type' => array(
							'type'        => 'string',
							'enum'        => array( 'template', 'template_part' ),
							'description' => 'Default template.',
						),
					),
				),
				'callback'     => array( __CLASS__, 'list_templates' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'get_template',
				'title'        => 'Read a template',
				'group'        => 'design',
				'access'       => 'read',
				'description'  => 'Read a template or template part\'s block markup by its id from list_templates (e.g. "theme-slug//page" or "theme-slug//header").',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array( 'type' => 'string' ),
						'type' => array(
							'type' => 'string',
							'enum' => array( 'template', 'template_part' ),
						),
					),
					'required'   => array( 'id' ),
				),
				'callback'     => array( __CLASS__, 'get_template' ),
			)
		);


		MTMCP_Tools::register(
			array(
				'name'         => 'get_global_styles',
				'title'        => 'Read site styles',
				'group'        => 'design',
				'access'       => 'read',
				'description'  => 'Read the site\'s design system: color palette, fonts, font sizes, spacing, layout widths, and the site\'s custom CSS and style overrides.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => new stdClass(),
				),
				'callback'     => array( __CLASS__, 'get_styles' ),
			)
		);


		MTMCP_Tools::register(
			array(
				'name'         => 'list_patterns',
				'title'        => 'List block patterns',
				'group'        => 'design',
				'access'       => 'read',
				'description'  => 'List the reusable block patterns (theme patterns and synced patterns) available for building pages consistently with the site design. Use get_pattern for the markup.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'search' => array( 'type' => 'string' ),
					),
				),
				'callback'     => array( __CLASS__, 'list_patterns' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'get_pattern',
				'title'        => 'Read a block pattern',
				'group'        => 'design',
				'access'       => 'read',
				'description'  => 'Get the block markup for a pattern name from list_patterns (synced patterns use "wp_block/ID").',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'name' => array( 'type' => 'string' ),
					),
					'required'   => array( 'name' ),
				),
				'callback'     => array( __CLASS__, 'get_pattern' ),
			)
		);
	}

	/**
	 * Run a core REST request internally as the current user.
	 *
	 * @param string $method Method.
	 * @param string $route  Route.
	 * @param array  $params Params.
	 * @return array|WP_Error
	 */
	public static function rest( $method, $route, $params = array() ) {
		$req = new WP_REST_Request( $method, $route );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		$res  = rest_do_request( $req );
		$srv  = rest_get_server();
		$data = $srv->response_to_data( $res, false );
		if ( $res->is_error() ) {
			$msg = is_array( $data ) && isset( $data['message'] ) ? $data['message'] : 'Request failed.';
			return new WP_Error( 'failed', $msg );
		}
		return $data;
	}

	/** Block-theme guard. */
	private static function require_block_theme() {
		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			return new WP_Error( 'not_supported', 'The active theme is a classic theme, so templates and global styles are not editable this way. Edit content, menus and settings instead.' );
		}
		return true;
	}

	/**
	 * list_templates.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function list_templates( $a ) {
		$ok = self::require_block_theme();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to view templates.' );
		}
		$type  = ( $a['type'] ?? 'template' ) === 'template_part' ? 'wp_template_part' : 'wp_template';
		$items = array();
		foreach ( get_block_templates( array(), $type ) as $t ) {
			$row = array(
				'id'          => $t->id,
				'slug'        => $t->slug,
				'title'       => is_string( $t->title ) ? $t->title : '',
				'description' => $t->description,
				'customized'  => 'custom' === $t->source,
				'wp_id'       => (int) $t->wp_id,
			);
			if ( 'wp_template_part' === $type ) {
				$row['area'] = $t->area;
			}
			$items[] = $row;
		}
		return array(
			'type'  => 'wp_template_part' === $type ? 'template_part' : 'template',
			'items' => $items,
		);
	}

	/**
	 * get_template.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function get_template( $a ) {
		$ok = self::require_block_theme();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to view templates.' );
		}
		$type = self::guess_type( $a );
		$t    = get_block_template( (string) $a['id'], $type );
		if ( ! $t ) {
			return new WP_Error( 'not_found', 'Template not found. Use list_templates for ids.' );
		}
		return array(
			'id'         => $t->id,
			'type'       => 'wp_template_part' === $type ? 'template_part' : 'template',
			'title'      => is_string( $t->title ) ? $t->title : '',
			'customized' => 'custom' === $t->source,
			'wp_id'      => (int) $t->wp_id,
			'content'    => $t->content,
		);
	}

	/**
	 * Work out whether an id is a template or a part.
	 *
	 * @param array $a Args.
	 * @return string
	 */
	private static function guess_type( $a ) {
		if ( isset( $a['type'] ) ) {
			return 'template_part' === $a['type'] ? 'wp_template_part' : 'wp_template';
		}
		$id = (string) ( $a['id'] ?? '' );
		return get_block_template( $id, 'wp_template' ) ? 'wp_template' : 'wp_template_part';
	}


	/**
	 * Current user global styles post ID.
	 *
	 * @return int
	 */
	private static function styles_id() {
		return class_exists( 'WP_Theme_JSON_Resolver' ) ? (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id() : 0;
	}

	/**
	 * get_global_styles.
	 *
	 * @return array|WP_Error
	 */
	public static function get_styles() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to view site styles.' );
		}
		$out = array(
			'is_block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			'palette'        => wp_get_global_settings( array( 'color', 'palette' ) ),
			'font_families'  => wp_get_global_settings( array( 'typography', 'fontFamilies' ) ),
			'font_sizes'     => wp_get_global_settings( array( 'typography', 'fontSizes' ) ),
			'spacing_sizes'  => wp_get_global_settings( array( 'spacing', 'spacingSizes' ) ),
			'layout'         => wp_get_global_settings( array( 'layout' ) ),
			'styles'         => wp_get_global_styles(),
		);
		$id  = self::styles_id();
		if ( $id ) {
			$user                    = json_decode( (string) get_post_field( 'post_content', $id ), true );
			$out['user_overrides']   = is_array( $user ) ? array_diff_key(
				$user,
				array(
					'isGlobalStylesUserThemeJSON' => 1,
					'version'                     => 1,
				)
			) : array();
			$out['custom_css']       = (string) ( $user['styles']['css'] ?? '' );
			$out['global_styles_id'] = $id;
		}
		if ( function_exists( 'wp_get_custom_css' ) ) {
			$legacy = wp_get_custom_css();
			if ( '' !== $legacy ) {
				$out['customizer_css'] = $legacy;
			}
		}
		return $out;
	}



	/**
	 * list_patterns.
	 *
	 * @param array $a Args.
	 * @return array
	 */
	public static function list_patterns( $a ) {
		$search = strtolower( (string) ( $a['search'] ?? '' ) );
		$items  = array();
		foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $p ) {
			if ( ! empty( $p['inserter'] ) || ! isset( $p['inserter'] ) ) {
				$hay = strtolower( $p['name'] . ' ' . ( $p['title'] ?? '' ) . ' ' . implode( ' ', (array) ( $p['categories'] ?? array() ) ) );
				if ( '' !== $search && false === strpos( $hay, $search ) ) {
					continue;
				}
				$items[] = array(
					'name'       => $p['name'],
					'title'      => $p['title'] ?? '',
					'categories' => array_values( (array) ( $p['categories'] ?? array() ) ),
				);
			}
		}
		foreach ( get_posts(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => 'publish',
				'posts_per_page' => 100,
			)
		) as $b ) {
			if ( '' !== $search && false === stripos( $b->post_title, $search ) ) {
				continue;
			}
			$items[] = array(
				'name'   => 'wp_block/' . $b->ID,
				'title'  => $b->post_title,
				'synced' => true,
				'usage'  => sprintf( '<!-- wp:block {"ref":%d} /-->', $b->ID ),
			);
		}
		return array(
			'patterns' => array_slice( $items, 0, 200 ),
			'total'    => count( $items ),
		);
	}

	/**
	 * get_pattern.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function get_pattern( $a ) {
		$name = (string) $a['name'];
		if ( 0 === strpos( $name, 'wp_block/' ) ) {
			$post = get_post( (int) substr( $name, 9 ) );
			if ( ! $post || 'wp_block' !== $post->post_type || ! current_user_can( 'read_post', $post->ID ) ) {
				return new WP_Error( 'not_found', 'Pattern not found.' );
			}
			return array(
				'name'    => $name,
				'title'   => $post->post_title,
				'content' => $post->post_content,
				'usage'   => sprintf( 'Insert as <!-- wp:block {"ref":%d} /--> to keep it synced, or copy the content.', $post->ID ),
			);
		}
		$p = WP_Block_Patterns_Registry::get_instance()->get_registered( $name );
		if ( ! $p ) {
			return new WP_Error( 'not_found', 'Pattern not found. Use list_patterns for names.' );
		}
		return array(
			'name'    => $name,
			'title'   => $p['title'] ?? '',
			'content' => $p['content'] ?? '',
		);
	}
}
