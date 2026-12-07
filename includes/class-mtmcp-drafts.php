<?php
/**
 * AI draft copies of published content, and the human "Apply to original" step.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Draft copies.
 */
class MTMCP_Drafts {

	const META = '_mtmcp_draft_of';

	/** Hooks. */
	public static function init() {
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_mtmcp_apply_copy', array( __CLASS__, 'handle_apply' ) );
		add_action( 'admin_notices', array( __CLASS__, 'edit_screen_notice' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_notice' ) );
		add_filter( 'display_post_states', array( __CLASS__, 'post_state' ), 10, 2 );
	}

	/**
	 * Find an open AI draft copy of a post.
	 *
	 * @param int $post_id Original.
	 * @return int Copy ID or 0.
	 */
	public static function find_copy( $post_id ) {
		$ids = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => array( 'draft', 'pending' ),
				'meta_key'       => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
				'meta_value'     => (int) $post_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Create a draft copy.
	 *
	 * @param WP_Post $post Original.
	 * @return int|WP_Error
	 */
	public static function create_copy( WP_Post $post ) {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'      => $post->post_type,
					'post_status'    => 'draft',
					'post_title'     => $post->post_title,
					'post_content'   => $post->post_content,
					'post_excerpt'   => $post->post_excerpt,
					'post_parent'    => $post->post_parent,
					'menu_order'     => $post->menu_order,
					'post_author'    => get_current_user_id(),
					'comment_status' => $post->comment_status,
					'ping_status'    => $post->ping_status,
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, self::META, $post->ID );
		$tpl = get_page_template_slug( $post );
		if ( $tpl ) {
			update_post_meta( $id, '_wp_page_template', $tpl );
		}
		$thumb = get_post_thumbnail_id( $post );
		if ( $thumb ) {
			set_post_thumbnail( $id, $thumb );
		}
		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			$terms = wp_get_object_terms( $post->ID, $tax, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) && $terms ) {
				wp_set_object_terms( $id, $terms, $tax );
			}
		}
		return (int) $id;
	}

	/**
	 * Apply a copy onto its original, then trash the copy.
	 *
	 * @param int $copy_id Copy.
	 * @return int|WP_Error Original ID.
	 */
	public static function apply_copy( $copy_id ) {
		$copy   = get_post( $copy_id );
		$source = $copy ? (int) get_post_meta( $copy->ID, self::META, true ) : 0;
		$orig   = $source ? get_post( $source ) : null;
		if ( ! $copy || ! $orig ) {
			return new WP_Error( 'not_found', 'Draft copy or original not found.' );
		}
		if ( ! current_user_can( 'edit_post', $orig->ID ) || ! current_user_can( 'publish_post', $orig->ID ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to change the original.' );
		}
		$check = MTMCP_Code_Guard::check( (string) $copy->post_content, '', $orig->post_title );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		wp_save_post_revision( $orig->ID );
		$res = wp_update_post(
			wp_slash(
				array(
					'ID'           => $orig->ID,
					'post_title'   => $copy->post_title,
					'post_content' => $copy->post_content,
					'post_excerpt' => $copy->post_excerpt,
				)
			),
			true
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$tpl = get_page_template_slug( $copy );
		if ( $tpl ) {
			update_post_meta( $orig->ID, '_wp_page_template', $tpl );
		} else {
			delete_post_meta( $orig->ID, '_wp_page_template' );
		}
		$thumb = get_post_thumbnail_id( $copy );
		if ( $thumb ) {
			set_post_thumbnail( $orig->ID, $thumb );
		} else {
			delete_post_thumbnail( $orig->ID );
		}
		foreach ( get_object_taxonomies( $orig->post_type ) as $tax ) {
			$terms = wp_get_object_terms( $copy->ID, $tax, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) ) {
				wp_set_object_terms( $orig->ID, $terms, $tax );
			}
		}
		delete_post_meta( $copy->ID, self::META );
		wp_trash_post( $copy->ID );
		return $orig->ID;
	}

	/**
	 * Apply URL for the admin.
	 *
	 * @param int $copy_id Copy.
	 * @return string
	 */
	private static function apply_url( $copy_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=mtmcp_apply_copy&post=' . (int) $copy_id ), 'mtmcp_apply_' . (int) $copy_id );
	}

	/**
	 * Row action.
	 *
	 * @param array   $actions Actions.
	 * @param WP_Post $post    Post.
	 * @return array
	 */
	public static function row_actions( $actions, $post ) {
		$source = (int) get_post_meta( $post->ID, self::META, true );
		if ( $source && current_user_can( 'publish_post', $source ) ) {
			$actions['mtmcp_apply'] = '<a href="' . esc_url( self::apply_url( $post->ID ) ) . '" onclick="return confirm(\'' . esc_js( __( 'Replace the live version with this draft? The current live version is kept as a revision.', 'markettempo-mcp' ) ) . '\');">' . esc_html__( 'Apply to original', 'markettempo-mcp' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * "AI draft" label in post lists.
	 *
	 * @param array   $states States.
	 * @param WP_Post $post   Post.
	 * @return array
	 */
	public static function post_state( $states, $post ) {
		if ( get_post_meta( $post->ID, self::META, true ) ) {
			$states['mtmcp'] = __( 'AI draft of a published page', 'markettempo-mcp' );
		}
		return $states;
	}

	/** Handle the apply action. */
	public static function handle_apply() {
		$copy_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		check_admin_referer( 'mtmcp_apply_' . $copy_id );
		$res = self::apply_copy( $copy_id );
		if ( is_wp_error( $res ) ) {
			wp_die( esc_html( $res->get_error_message() ) );
		}
		wp_safe_redirect( add_query_arg( 'mtmcp_applied', 1, get_edit_post_link( $res, 'raw' ) ) );
		exit;
	}

	/** Notice on classic edit screens. */
	public static function edit_screen_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['mtmcp_applied'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The AI draft was applied. The previous version is saved in Revisions.', 'markettempo-mcp' ) . '</p></div>';
		}
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		// phpcs:enable
		$source = $post_id ? (int) get_post_meta( $post_id, self::META, true ) : 0;
		if ( $source && ! use_block_editor_for_post( $post_id ) ) {
			printf(
				'<div class="notice notice-info"><p>%s <a class="button button-primary" href="%s">%s</a></p></div>',
				esc_html( sprintf( /* translators: %s: title */ __( 'This is an AI draft of the published "%s".', 'markettempo-mcp' ), get_the_title( $source ) ) ),
				esc_url( self::apply_url( $post_id ) ),
				esc_html__( 'Apply to original', 'markettempo-mcp' )
			);
		}
	}

	/** Notice in the block editor. */
	public static function editor_notice() {
		$post_id = get_the_ID();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$applied = ! empty( $_GET['mtmcp_applied'] );
		$source  = $post_id ? (int) get_post_meta( $post_id, self::META, true ) : 0;
		if ( ! $source && ! $applied ) {
			return;
		}
		wp_register_script( 'mtmcp-editor-notice', '', array( 'wp-data', 'wp-notices', 'wp-dom-ready' ), MTMCP_VERSION, true );
		wp_enqueue_script( 'mtmcp-editor-notice' );
		if ( $applied ) {
			$js = sprintf(
				'wp.domReady(function(){wp.data.dispatch("core/notices").createSuccessNotice(%s,{isDismissible:true});});',
				wp_json_encode( __( 'The AI draft was applied. The previous version is saved in Revisions.', 'markettempo-mcp' ) )
			);
		} else {
			$js = sprintf(
				'wp.domReady(function(){wp.data.dispatch("core/notices").createInfoNotice(%s,{isDismissible:false,actions:[{label:%s,url:%s}]});});',
				wp_json_encode( sprintf( /* translators: %s: title */ __( 'This is an AI draft of the published "%s". Save your edits first, then apply it.', 'markettempo-mcp' ), get_the_title( $source ) ) ),
				wp_json_encode( __( 'Apply to original', 'markettempo-mcp' ) ),
				wp_json_encode( html_entity_decode( self::apply_url( $post_id ) ) )
			);
		}
		wp_add_inline_script( 'mtmcp-editor-notice', $js );
	}
}
