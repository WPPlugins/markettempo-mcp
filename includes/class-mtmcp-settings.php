<?php
/**
 * Plugin settings.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to the plugin's single settings option.
 */
class MTMCP_Settings {

	const OPTION = 'mtmcp_settings';

	/** AI can read only. */
	const MODE_READ = 'read';
	/** AI can create and edit drafts; humans publish. */
	const MODE_DRAFTS = 'drafts';
	/** AI can publish and change live content. */
	const MODE_FULL = 'full';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'        => true,
			'mode'           => self::MODE_DRAFTS,
			'min_capability' => 'edit_posts',
			'groups'         => array_fill_keys( array_keys( self::groups() ), true ),
			'log_days'       => 90,
		);
	}

	/**
	 * Tool groups the owner can switch on or off. Extensions add theirs with the mtmcp_tool_groups filter.
	 *
	 * @return array slug => label
	 */
	public static function groups() {
		$groups = array(
			'content'    => __( 'Pages, posts and categories', 'markettempo-mcp' ),
			'media'      => __( 'Media library', 'markettempo-mcp' ),
			'navigation' => __( 'Read menus and navigation', 'markettempo-mcp' ),
			'design'     => __( 'Read templates, styles and patterns (block themes)', 'markettempo-mcp' ),
			'comments'   => __( 'Comments', 'markettempo-mcp' ),
		);
		return (array) apply_filters( 'mtmcp_tool_groups', $groups );
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved         = get_option( self::OPTION, array() );
		$saved         = is_array( $saved ) ? $saved : array();
		$all           = array_merge( self::defaults(), $saved );
		$all['groups'] = array_merge( self::defaults()['groups'], is_array( $saved['groups'] ?? null ) ? $saved['groups'] : array() );
		return $all;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Current safety mode.
	 *
	 * @return string
	 */
	public static function mode() {
		$mode = self::get( 'mode' );
		return in_array( $mode, array( self::MODE_READ, self::MODE_DRAFTS, self::MODE_FULL ), true ) ? $mode : self::MODE_DRAFTS;
	}

	/**
	 * Human label for a mode.
	 *
	 * @param string $mode Mode.
	 * @return string
	 */
	public static function mode_label( $mode ) {
		$labels = array(
			self::MODE_READ   => __( 'Read only', 'markettempo-mcp' ),
			self::MODE_DRAFTS => __( 'Drafts only', 'markettempo-mcp' ),
			self::MODE_FULL   => __( 'Full edit', 'markettempo-mcp' ),
		);
		return $labels[ $mode ] ?? $mode;
	}

	/**
	 * Sanitize settings from the admin form.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();

		$out['enabled'] = ! empty( $input['enabled'] );
		$mode           = sanitize_key( $input['mode'] ?? '' );
		$out['mode']    = in_array( $mode, array( self::MODE_READ, self::MODE_DRAFTS, self::MODE_FULL ), true ) ? $mode : self::MODE_DRAFTS;

		$caps                  = array_keys( self::capability_choices() );
		$cap                   = sanitize_key( $input['min_capability'] ?? '' );
		$out['min_capability'] = in_array( $cap, $caps, true ) ? $cap : 'edit_posts';

		foreach ( array_keys( $out['groups'] ) as $group ) {
			$out['groups'][ $group ] = ! empty( $input['groups'][ $group ] );
		}

		$days            = absint( $input['log_days'] ?? 90 );
		$out['log_days'] = min( 365, max( 7, $days ) );

		return $out;
	}

	/**
	 * Who may connect an AI app.
	 *
	 * @return array capability => label
	 */
	public static function capability_choices() {
		return array(
			'manage_options'    => __( 'Administrators only', 'markettempo-mcp' ),
			'edit_others_posts' => __( 'Editors and administrators', 'markettempo-mcp' ),
			'edit_posts'        => __( 'Anyone who can write posts (contributors and above)', 'markettempo-mcp' ),
		);
	}
}
