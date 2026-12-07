<?php
/**
 * Navigation tools: block theme navigation menus and classic menus.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Navigation tools.
 */
class MTMCP_Tools_Navigation {

	/** Register tools. */
	public static function register() {
		MTMCP_Tools::register(
			array(
				'name'         => 'get_menus',
				'title'        => 'Read menus',
				'group'        => 'navigation',
				'access'       => 'read',
				'description'  => 'List the site\'s navigation menus. Block themes use navigation menus (block markup, edit with update_navigation); classic themes use menus with items (edit with add_menu_item, update_menu_item, delete_menu_item).',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'include_content' => array(
							'type'        => 'boolean',
							'description' => 'Include block markup / items. Default true.',
						),
					),
				),
				'callback'     => array( __CLASS__, 'get_menus' ),
			)
		);





	}

	/**
	 * get_menus.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function get_menus( $a ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to view menus.' );
		}
		$with = ! isset( $a['include_content'] ) || (bool) $a['include_content'];
		$out  = array(
			'block_navigation' => array(),
			'classic_menus'    => array(),
		);
		foreach ( get_posts(
			array(
				'post_type'      => 'wp_navigation',
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => 50,
			)
		) as $nav ) {
			$row = array(
				'id'    => $nav->ID,
				'title' => $nav->post_title,
			);
			if ( $with ) {
				$row['content'] = $nav->post_content;
			}
			$out['block_navigation'][] = $row;
		}
		$locations = get_nav_menu_locations();
		foreach ( wp_get_nav_menus() as $menu ) {
			$row = array(
				'id'        => $menu->term_id,
				'name'      => $menu->name,
				'locations' => array_keys( array_filter( $locations, static fn( $id ) => (int) $id === (int) $menu->term_id ) ),
			);
			if ( $with ) {
				$row['items'] = array();
				foreach ( (array) wp_get_nav_menu_items( $menu->term_id ) as $it ) {
					$row['items'][] = array(
						'item_id'   => $it->ID,
						'title'     => $it->title,
						'url'       => $it->url,
						'parent'    => (int) $it->menu_item_parent,
						'position'  => (int) $it->menu_order,
						'object_id' => (int) $it->object_id,
						'type'      => $it->type,
					);
				}
			}
			$out['classic_menus'][] = $row;
		}
		return $out;
	}






}
