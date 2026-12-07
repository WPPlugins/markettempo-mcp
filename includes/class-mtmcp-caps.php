<?php
/**
 * Capability ceiling for connected AI apps.
 *
 * While an MCP request is handled, the connected user can use content
 * capabilities only: at most what WordPress's Editor role can do (posts, pages,
 * media, comments, categories and tags) plus the editing capabilities of public
 * content types. Everything else is off for the length of the request, whatever
 * the user's role: settings, site design, plugins, themes, users, core updates,
 * import/export and unfiltered HTML. An administrator who connects an AI app
 * therefore gives it Editor-level content access, never administration, and
 * everything it saves goes through WordPress's HTML filtering (kses).
 *
 * The ceiling is fixed. This plugin offers no filter or setting that raises it.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Limits connected apps to content capabilities during MCP requests.
 */
class MTMCP_Caps {

	/**
	 * Administrative capabilities, always off for connected apps (also excluded
	 * from the content ceiling if a site has given them to a content type).
	 *
	 * @var string[]
	 */
	const DENIED = array(
		// Settings and site structure.
		'manage_options',
		'manage_privacy_options',
		'customize',
		'edit_theme_options',
		'edit_dashboard',
		'import',
		'export',
		'view_site_health_checks',
		'export_others_personal_data',
		'erase_others_personal_data',
		// Code and markup.
		'unfiltered_html',
		'unfiltered_upload',
		'edit_files',
		'edit_plugins',
		'edit_themes',
		// Plugins and themes.
		'install_plugins',
		'activate_plugins',
		'update_plugins',
		'delete_plugins',
		'upload_plugins',
		'resume_plugins',
		'install_themes',
		'switch_themes',
		'update_themes',
		'delete_themes',
		'upload_themes',
		'resume_themes',
		// Core.
		'update_core',
		'update_languages',
		'install_languages',
		// Users.
		'list_users',
		'create_users',
		'add_users',
		'edit_users',
		'delete_users',
		'promote_users',
		'remove_users',
		// Multisite.
		'manage_network',
		'manage_sites',
		'manage_network_users',
		'manage_network_plugins',
		'manage_network_themes',
		'manage_network_options',
		'setup_network',
		'upgrade_network',
		'create_sites',
		'delete_sites',
		'delete_site',
	);

	/**
	 * Denied capabilities for this request.
	 *
	 * @var string[]
	 */
	private static $denied = array();

	/**
	 * Whether the limits are active for this request.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * Default capabilities of WordPress's Editor role: the most a connected app can use.
	 *
	 * @var string[]
	 */
	const CONTENT = array(
		'read',
		'exist',
		'upload_files',
		'moderate_comments',
		'manage_categories',
		'manage_links',
		'edit_posts',
		'edit_others_posts',
		'edit_published_posts',
		'edit_private_posts',
		'publish_posts',
		'delete_posts',
		'delete_others_posts',
		'delete_published_posts',
		'delete_private_posts',
		'read_private_posts',
		'edit_pages',
		'edit_others_pages',
		'edit_published_pages',
		'edit_private_pages',
		'publish_pages',
		'delete_pages',
		'delete_others_pages',
		'delete_published_pages',
		'delete_private_pages',
		'read_private_pages',
	);

	/**
	 * Capabilities allowed for this request (lookup table).
	 *
	 * @var array<string,bool>
	 */
	private static $allowed = array();

	/**
	 * Start limiting capabilities. Call before wp_set_current_user() so
	 * WordPress turns on its HTML filters for the connected user.
	 */
	public static function start() {
		$allowed = self::CONTENT;
		// Editing capabilities of public content types (for example WooCommerce products).
		if ( function_exists( 'get_post_types' ) ) {
			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
				if ( isset( $type->cap ) ) {
					foreach ( (array) $type->cap as $primitive ) {
						$allowed[] = (string) $primitive;
					}
				}
			}
		}
		if ( function_exists( 'get_taxonomies' ) ) {
			foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
				if ( isset( $tax->cap ) ) {
					foreach ( (array) $tax->cap as $primitive ) {
						$allowed[] = (string) $primitive;
					}
				}
			}
		}
		$allowed       = array_diff( $allowed, self::DENIED );
		self::$allowed = array_fill_keys( $allowed, true );
		self::$denied  = self::DENIED;
		self::$active  = true;
		add_filter( 'user_has_cap', array( __CLASS__, 'filter' ), PHP_INT_MAX, 1 );
		add_filter( 'map_meta_cap', array( __CLASS__, 'map' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Whether limits are on.
	 *
	 * @return bool
	 */
	public static function active() {
		return self::$active;
	}

	/**
	 * Whether a primitive capability is within the content ceiling.
	 *
	 * @param string $cap Capability.
	 * @return bool
	 */
	public static function allowed( $cap ) {
		return isset( self::$allowed[ (string) $cap ] );
	}

	/**
	 * Turn off every capability outside the content ceiling (role names included).
	 *
	 * @param array $allcaps Capabilities.
	 * @return array
	 */
	public static function filter( $allcaps ) {
		if ( ! is_array( $allcaps ) ) {
			return $allcaps;
		}
		foreach ( $allcaps as $cap => $granted ) {
			if ( $granted && ! isset( self::$allowed[ $cap ] ) ) {
				$allcaps[ $cap ] = false;
			}
		}
		return $allcaps;
	}

	/**
	 * A check that needs any capability outside the ceiling is refused. This also
	 * covers super admins, who skip user_has_cap.
	 *
	 * @param string[] $caps Required primitive caps.
	 * @param string   $cap  Requested cap.
	 * @return string[]
	 */
	public static function map( $caps, $cap ) {
		if ( in_array( $cap, self::$denied, true ) ) {
			return array( 'do_not_allow' );
		}
		foreach ( (array) $caps as $primitive ) {
			if ( 'do_not_allow' !== $primitive && ! isset( self::$allowed[ $primitive ] ) ) {
				return array( 'do_not_allow' );
			}
		}
		return $caps;
	}
}
