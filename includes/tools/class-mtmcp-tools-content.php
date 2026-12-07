<?php
/**
 * Content tools: posts, pages, custom post types, terms and revisions.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Content tools.
 */
class MTMCP_Tools_Content {

	/** Statuses an AI may leave content in when the site is in Drafts only mode. */
	const DRAFT_STATUSES = array( 'draft', 'pending', 'auto-draft' );

	/**
	 * Post types the tools work with: public, REST-enabled types plus synced patterns.
	 *
	 * @return array name => label
	 */
	public static function post_types() {
		$out = array();
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $pt ) {
			if ( 'attachment' === $pt->name ) {
				continue;
			}
			if ( $pt->public || 'wp_block' === $pt->name ) {
				$out[ $pt->name ] = $pt->labels->singular_name;
			}
		}
		return $out;
	}

	/**
	 * Load a post the current user may edit, of a supported type.
	 *
	 * @param mixed $id   Post ID.
	 * @param bool  $edit Require edit permission.
	 * @return WP_Post|WP_Error
	 */
	public static function get_post( $id, $edit = false ) {
		$post = get_post( absint( $id ) );
		if ( ! $post || ! isset( self::post_types()[ $post->post_type ] ) ) {
			return new WP_Error( 'not_found', sprintf( 'No page or post with ID %d.', absint( $id ) ) );
		}
		if ( $edit && ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to edit this item.' );
		}
		if ( ! $edit && ! current_user_can( 'read_post', $post->ID ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to read this item.' );
		}
		return $post;
	}

	/**
	 * Links for a post.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	public static function links( WP_Post $post ) {
		$links = array(
			'edit_url' => get_edit_post_link( $post->ID, 'raw' ),
		);
		if ( 'publish' === $post->post_status ) {
			$links['view_url'] = get_permalink( $post );
		} else {
			$links['preview_url'] = get_preview_post_link( $post );
		}
		return array_filter( $links );
	}

	/**
	 * Summary of a post.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	public static function summary( WP_Post $post ) {
		return array_merge(
			array(
				'id'       => $post->ID,
				'type'     => $post->post_type,
				'title'    => get_the_title( $post ),
				'status'   => $post->post_status,
				'slug'     => $post->post_name,
				'modified' => mysql_to_rfc3339( $post->post_modified_gmt ),
			),
			self::links( $post )
		);
	}

	/** Register tools. */
	public static function register() {
		$types = array_keys( self::post_types() );

		MTMCP_Tools::register(
			array(
				'name'         => 'search_content',
				'title'        => 'Search content',
				'group'        => 'content',
				'access'       => 'read',
				'description'  => 'Find pages, posts and other content by keyword, type or status. Returns IDs, titles, status and links. Use get_content to read one.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'search'    => array(
							'type'        => 'string',
							'description' => 'Keywords to search in titles and content. Leave empty to list recent items.',
						),
						'post_type' => array(
							'type'        => 'string',
							'description' => 'Content type, e.g. page or post. Default: any.',
						),
						'status'    => array(
							'type'        => 'string',
							'enum'        => array( 'any', 'publish', 'draft', 'pending', 'future', 'private' ),
							'description' => 'Default: any (excluding trash).',
						),
						'slug'      => array(
							'type'        => 'string',
							'description' => 'Exact slug to look up.',
						),
						'per_page'  => array(
							'type'        => 'integer',
							'description' => '1-50, default 20.',
						),
						'page'      => array(
							'type'        => 'integer',
							'description' => 'Page number for more results.',
						),
					),
				),
				'callback'     => array( __CLASS__, 'search' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'get_content',
				'title'        => 'Read a page or post',
				'group'        => 'content',
				'access'       => 'read',
				'description'  => 'Read one page, post or other item by ID, including its raw block markup, excerpt, slug, status, template, featured image, categories and tags.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'The item ID.',
						),
					),
					'required'   => array( 'id' ),
				),
				'callback'     => array( __CLASS__, 'get' ),
			)
		);

		$fields = array(
			'title'          => array(
				'type'        => 'string',
				'description' => 'Title.',
			),
			'content'        => array(
				'type'        => 'string',
				'description' => 'Full body as WordPress block markup. Replaces the existing body.',
			),
			'excerpt'        => array(
				'type'        => 'string',
				'description' => 'Short summary.',
			),
			'slug'           => array(
				'type'        => 'string',
				'description' => 'URL slug.',
			),
			'status'         => array(
				'type'        => 'string',
				'enum'        => array( 'draft', 'pending', 'publish', 'future', 'private' ),
				'description' => 'draft (default), pending (ready for review), publish, future (with date) or private. Drafts only mode allows draft and pending.',
			),
			'date'           => array(
				'type'        => 'string',
				'description' => 'Publish date in the site timezone, e.g. 2026-12-01 09:00:00. Used with status future.',
			),
			'parent'         => array(
				'type'        => 'integer',
				'description' => 'Parent page ID (pages only).',
			),
			'menu_order'     => array(
				'type'        => 'integer',
				'description' => 'Order among sibling pages.',
			),
			'template'       => array(
				'type'        => 'string',
				'description' => 'Page template slug (see list_templates). Empty string for the default.',
			),
			'featured_media' => array(
				'type'        => 'integer',
				'description' => 'Media ID for the featured image. 0 removes it.',
			),
			'categories'     => array(
				'type'        => 'array',
				'items'       => array( 'type' => array( 'integer', 'string' ) ),
				'description' => 'Category IDs or names (posts). Replaces existing categories.',
			),
			'tags'           => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => 'Tag names (posts). Replaces existing tags.',
			),
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'create_content',
				'title'        => 'Create a page or post',
				'group'        => 'content',
				'access'       => 'draft',
				'description'  => 'Create a new page, post or other item. Saved as a draft unless a status is given. Returns the ID and a preview link.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'post_type' => array(
								'type'        => 'string',
								'enum'        => $types,
								'description' => 'Content type. Default: page.',
							),
						),
						$fields
					),
					'required'   => array( 'title' ),
				),
				'callback'     => array( __CLASS__, 'create' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'update_content',
				'title'        => 'Update a page or post',
				'group'        => 'content',
				'access'       => 'draft',
				'description'  => 'Change fields on an existing item. Only the fields you pass change. Saves a revision first. In Drafts only mode this works on drafts; for published items use create_draft_copy.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'id' => array(
								'type'        => 'integer',
								'description' => 'The item ID.',
							),
						),
						$fields
					),
					'required'   => array( 'id' ),
				),
				'callback'     => array( __CLASS__, 'update' ),
				'idempotent'   => true,
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'replace_in_content',
				'title'        => 'Edit text in a page or post',
				'group'        => 'content',
				'access'       => 'draft',
				'description'  => 'Find exact text in an item\'s block markup and replace it, without resending the whole body. The find text must match exactly once unless replace_all is true.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'          => array(
							'type'        => 'integer',
							'description' => 'The item ID.',
						),
						'find'        => array(
							'type'        => 'string',
							'description' => 'Exact text or markup to find (case-sensitive).',
						),
						'replace'     => array(
							'type'        => 'string',
							'description' => 'Replacement text or markup. Empty string deletes it.',
						),
						'replace_all' => array(
							'type'        => 'boolean',
							'description' => 'Replace every match. Default false.',
						),
						'field'       => array(
							'type'        => 'string',
							'enum'        => array( 'content', 'title', 'excerpt' ),
							'description' => 'Field to edit. Default content.',
						),
					),
					'required'   => array( 'id', 'find' ),
				),
				'callback'     => array( __CLASS__, 'replace' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'create_draft_copy',
				'title'        => 'Draft changes to a published item',
				'group'        => 'content',
				'access'       => 'draft',
				'description'  => 'Copy a published page or post into a new draft you can edit safely. A person reviews the preview and clicks "Apply to original" in WordPress to replace the live version. Returns the draft\'s ID.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'ID of the published item.',
						),
					),
					'required'   => array( 'id' ),
				),
				'callback'     => array( __CLASS__, 'draft_copy' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'publish_content',
				'title'        => 'Publish or schedule',
				'group'        => 'content',
				'access'       => 'full',
				'description'  => 'Publish a draft now, or schedule it with a date. For an AI draft copy of a published page, this applies the copy to the original instead.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array(
							'type'        => 'integer',
							'description' => 'The item ID.',
						),
						'date' => array(
							'type'        => 'string',
							'description' => 'Optional future date in the site timezone to schedule, e.g. 2026-12-01 09:00:00.',
						),
					),
					'required'   => array( 'id' ),
				),
				'callback'     => array( __CLASS__, 'publish' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'trash_content',
				'title'        => 'Move to trash',
				'group'        => 'content',
				'access'       => 'full',
				'description'  => 'Move an item to the trash. It can be restored from the trash in WordPress for 30 days. Never permanently deletes.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'The item ID.',
						),
					),
					'required'   => array( 'id' ),
				),
				'callback'     => array( __CLASS__, 'trash' ),
				'destructive'  => true,
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'list_revisions',
				'title'        => 'List revisions',
				'group'        => 'content',
				'access'       => 'read',
				'description'  => 'List saved revisions of a page, post or template so you can see or undo earlier versions.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'    => array(
							'type'        => 'integer',
							'description' => 'The item ID.',
						),
						'limit' => array(
							'type'        => 'integer',
							'description' => 'Default 10.',
						),
					),
					'required'   => array( 'id' ),
				),
				'callback'     => array( __CLASS__, 'revisions' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'restore_revision',
				'title'        => 'Undo to a revision',
				'group'        => 'content',
				'access'       => 'draft',
				'description'  => 'Restore an item to an earlier revision (from list_revisions). The current version is kept as a revision too. In Drafts only mode this only works on drafts.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'revision_id' => array(
							'type'        => 'integer',
							'description' => 'Revision ID.',
						),
					),
					'required'   => array( 'revision_id' ),
				),
				'callback'     => array( __CLASS__, 'restore' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'list_terms',
				'title'        => 'List categories and tags',
				'group'        => 'content',
				'access'       => 'read',
				'description'  => 'List categories, tags or other taxonomy terms.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'taxonomy' => array(
							'type'        => 'string',
							'description' => 'category (default), post_tag, or another taxonomy name.',
						),
						'search'   => array( 'type' => 'string' ),
					),
				),
				'callback'     => array( __CLASS__, 'terms' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'create_term',
				'title'        => 'Create a category or tag',
				'group'        => 'content',
				'access'       => 'full',
				'description'  => 'Create a category, tag or other term.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'taxonomy'    => array( 'type' => 'string' ),
						'name'        => array( 'type' => 'string' ),
						'slug'        => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
						'parent'      => array( 'type' => 'integer' ),
					),
					'required'   => array( 'taxonomy', 'name' ),
				),
				'callback'     => array( __CLASS__, 'create_term' ),
			)
		);
	}

	/* ------------------------------------------------------------------ */

	/**
	 * search_content.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function search( $a ) {
		$types = self::post_types();
		$type  = isset( $a['post_type'] ) && '' !== $a['post_type'] ? sanitize_key( $a['post_type'] ) : 'any';
		if ( 'any' !== $type && ! isset( $types[ $type ] ) ) {
			return new WP_Error( 'invalid_arguments', 'Unknown post_type. Options: ' . implode( ', ', array_keys( $types ) ) );
		}
		$status   = $a['status'] ?? 'any';
		$per_page = min( 50, max( 1, (int) ( $a['per_page'] ?? 20 ) ) );
		$query    = array(
			'post_type'        => 'any' === $type ? array_keys( $types ) : $type,
			'post_status'      => 'any' === $status ? array( 'publish', 'draft', 'pending', 'future', 'private' ) : $status,
			'posts_per_page'   => $per_page,
			'paged'            => max( 1, (int) ( $a['page'] ?? 1 ) ),
			'orderby'          => empty( $a['search'] ) ? 'modified' : 'relevance',
			'order'            => 'DESC',
			'suppress_filters' => false,
			'perm'             => 'readable',
		);
		if ( ! empty( $a['search'] ) ) {
			$query['s'] = sanitize_text_field( $a['search'] );
		}
		if ( ! empty( $a['slug'] ) ) {
			$query['name'] = sanitize_title( $a['slug'] );
		}
		$q     = new WP_Query( $query );
		$items = array();
		foreach ( $q->posts as $post ) {
			if ( current_user_can( 'read_post', $post->ID ) ) {
				$items[] = self::summary( $post );
			}
		}
		return array(
			'items'       => $items,
			'total'       => (int) $q->found_posts,
			'total_pages' => (int) $q->max_num_pages,
		);
	}

	/**
	 * get_content.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function get( $a ) {
		$post = self::get_post( $a['id'] ?? 0 );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$out = self::summary( $post );
		$out = array_merge(
			$out,
			array(
				'content'        => $post->post_content,
				'excerpt'        => $post->post_excerpt,
				'parent'         => (int) $post->post_parent,
				'menu_order'     => (int) $post->menu_order,
				'template'       => (string) get_page_template_slug( $post ),
				'featured_media' => (int) get_post_thumbnail_id( $post ),
				'date'           => $post->post_date,
				'author'         => get_the_author_meta( 'display_name', $post->post_author ),
			)
		);
		if ( is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			$out['categories'] = wp_list_pluck( get_the_category( $post->ID ), 'name', 'term_id' );
		}
		if ( is_object_in_taxonomy( $post->post_type, 'post_tag' ) ) {
			$tags        = get_the_tags( $post->ID );
			$out['tags'] = is_array( $tags ) ? wp_list_pluck( $tags, 'name' ) : array();
		}
		$source = (int) get_post_meta( $post->ID, '_mtmcp_draft_of', true );
		if ( $source ) {
			$out['draft_copy_of'] = $source;
		}
		$copy = MTMCP_Drafts::find_copy( $post->ID );
		if ( $copy ) {
			$out['open_draft_copy'] = $copy;
		}
		return $out;
	}

	/**
	 * Resolve category IDs or names into IDs, creating none.
	 *
	 * @param array $cats IDs or names.
	 * @return array|WP_Error
	 */
	private static function category_ids( $cats ) {
		$ids = array();
		foreach ( (array) $cats as $c ) {
			if ( is_numeric( $c ) ) {
				$term = get_term( (int) $c, 'category' );
			} else {
				$term = get_term_by( 'name', (string) $c, 'category' );
				$term = $term ? $term : get_term_by( 'slug', sanitize_title( (string) $c ), 'category' );
			}
			if ( ! $term || is_wp_error( $term ) ) {
				return new WP_Error( 'invalid_arguments', sprintf( 'Category not found: %s. Create it with create_term or use list_terms.', $c ) );
			}
			$ids[] = (int) $term->term_id;
		}
		return $ids;
	}

	/**
	 * Build wp_insert_post data from arguments.
	 *
	 * @param array    $a    Args.
	 * @param string   $type Post type.
	 * @param int|null $id   Existing ID.
	 * @return array|WP_Error
	 */
	private static function postarr( $a, $type, $id = null ) {
		$data   = array( 'post_type' => $type );
		$stored = $id ? get_post( $id ) : null;
		if ( $id ) {
			$data['ID'] = $id;
		}
		$map = array(
			'title'      => 'post_title',
			'content'    => 'post_content',
			'excerpt'    => 'post_excerpt',
			'slug'       => 'post_name',
			'parent'     => 'post_parent',
			'menu_order' => 'menu_order',
		);
		foreach ( $map as $arg => $field ) {
			if ( array_key_exists( $arg, $a ) && null !== $a[ $arg ] ) {
				$data[ $field ] = in_array( $arg, array( 'parent', 'menu_order' ), true ) ? (int) $a[ $arg ] : $a[ $arg ];
			}
		}
		// Connected apps never add or change scripts, styles or event handlers, whatever the
		// user's role. Code blocks already on the page are left exactly as they are; a save
		// that would remove them is refused (see MTMCP_Code_Guard).
		foreach ( array( 'post_content', 'post_excerpt' ) as $html_field ) {
			if ( isset( $data[ $html_field ] ) ) {
				$raw                 = (string) $data[ $html_field ];
				$data[ $html_field ] = MTMCP_Code_Guard::filter( $raw, $stored ? (string) $stored->$html_field : '' );
				$check               = MTMCP_Code_Guard::check( $data[ $html_field ], $raw, $stored ? $stored->post_title : '' );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
			}
		}
		// A save that leaves the content alone still re-saves it: it must not lose code either.
		if ( $stored && ! isset( $data['post_content'] ) ) {
			$check = MTMCP_Code_Guard::check( (string) $stored->post_content, '', $stored->post_title );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}
		if ( isset( $data['post_title'] ) ) {
			$data['post_title'] = wp_strip_all_tags( (string) $data['post_title'] );
		}
		if ( isset( $data['post_name'] ) ) {
			$data['post_name'] = sanitize_title( $data['post_name'] );
		}
		if ( isset( $a['status'] ) ) {
			$status = (string) $a['status'];
			if ( MTMCP_Tools::drafts_only() && ! in_array( $status, array( 'draft', 'pending' ), true ) ) {
				return new WP_Error( 'not_allowed', 'This site is in Drafts only mode: use status draft or pending. A person will publish it.' );
			}
			$pto = get_post_type_object( $type );
			if ( in_array( $status, array( 'publish', 'future', 'private' ), true ) && ! current_user_can( $pto->cap->publish_posts ) ) {
				return new WP_Error( 'forbidden', 'You do not have permission to publish this type of content.' );
			}
			$data['post_status'] = $status;
		}
		if ( ! empty( $a['date'] ) ) {
			$ts = strtotime( (string) $a['date'] );
			if ( ! $ts ) {
				return new WP_Error( 'invalid_arguments', 'date must look like 2026-12-01 09:00:00.' );
			}
			$data['post_date']     = gmdate( 'Y-m-d H:i:s', $ts );
			$data['post_date_gmt'] = get_gmt_from_date( $data['post_date'] );
			$data['edit_date']     = true;
		}
		if ( isset( $a['categories'] ) && is_object_in_taxonomy( $type, 'category' ) ) {
			$cats = self::category_ids( $a['categories'] );
			if ( is_wp_error( $cats ) ) {
				return $cats;
			}
			$data['post_category'] = $cats;
		}
		if ( isset( $a['tags'] ) && is_object_in_taxonomy( $type, 'post_tag' ) ) {
			$data['tags_input'] = array_map( 'sanitize_text_field', (array) $a['tags'] );
		}
		return $data;
	}

	/**
	 * Apply template and featured image after save.
	 *
	 * @param int   $id Post ID.
	 * @param array $a  Args.
	 * @return true|WP_Error
	 */
	private static function apply_extras( $id, $a ) {
		if ( array_key_exists( 'template', $a ) && null !== $a['template'] ) {
			$tpl = sanitize_text_field( (string) $a['template'] );
			if ( '' === $tpl || 'default' === $tpl ) {
				delete_post_meta( $id, '_wp_page_template' );
			} else {
				update_post_meta( $id, '_wp_page_template', $tpl );
			}
		}
		if ( array_key_exists( 'featured_media', $a ) && null !== $a['featured_media'] ) {
			$mid = (int) $a['featured_media'];
			if ( 0 === $mid ) {
				delete_post_thumbnail( $id );
			} elseif ( 'attachment' === get_post_type( $mid ) && wp_attachment_is_image( $mid ) ) {
				set_post_thumbnail( $id, $mid );
			} else {
				return new WP_Error( 'invalid_arguments', 'featured_media must be an image ID from list_media.' );
			}
		}
		return true;
	}

	/**
	 * create_content.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function create( $a ) {
		$type = sanitize_key( $a['post_type'] ?? 'page' );
		if ( ! isset( self::post_types()[ $type ] ) ) {
			return new WP_Error( 'invalid_arguments', 'Unknown post_type.' );
		}
		$pto = get_post_type_object( $type );
		if ( ! current_user_can( $pto->cap->create_posts ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to create this type of content.' );
		}
		$a['status'] = $a['status'] ?? 'draft';
		$data        = self::postarr( $a, $type );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data['post_author'] = get_current_user_id();
		$id                  = wp_insert_post( wp_slash( $data ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$extra              = self::apply_extras( $id, $a );
		$post               = get_post( $id );
		$out                = self::summary( $post );
		$out['summary']     = sprintf( 'Created %s "%s" (%s)', $type, get_the_title( $post ), $post->post_status );
		$out['object_type'] = 'post';
		if ( is_wp_error( $extra ) ) {
			$out['warning'] = $extra->get_error_message();
		}
		return $out;
	}

	/**
	 * Check Drafts only rules for editing an existing post.
	 *
	 * @param WP_Post $post Post.
	 * @return true|WP_Error
	 */
	private static function check_draft_rules( WP_Post $post ) {
		if ( MTMCP_Tools::drafts_only() && ! in_array( $post->post_status, self::DRAFT_STATUSES, true ) ) {
			return new WP_Error( 'not_allowed', sprintf( 'This item is %s and the site is in Drafts only mode. Call create_draft_copy with id %d and edit the copy instead.', $post->post_status, $post->ID ) );
		}
		return true;
	}

	/**
	 * update_content.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function update( $a ) {
		$post = self::get_post( $a['id'] ?? 0, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$rule = self::check_draft_rules( $post );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$data = self::postarr( $a, $post->post_type, $post->ID );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( 'publish' === $post->post_status && ! isset( $data['post_status'] ) && ! current_user_can( 'publish_post', $post->ID ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to change published content.' );
		}
		$before = array(
			'title'  => $post->post_title,
			'status' => $post->post_status,
		);
		wp_save_post_revision( $post->ID );
		$res = wp_update_post( wp_slash( $data ), true );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$extra              = self::apply_extras( $post->ID, $a );
		$post               = get_post( $post->ID );
		$out                = self::summary( $post );
		$changed            = array_values( array_intersect( array_keys( $a ), array( 'title', 'content', 'excerpt', 'slug', 'status', 'date', 'parent', 'menu_order', 'template', 'featured_media', 'categories', 'tags' ) ) );
		$out['changed']     = $changed;
		$out['summary']     = sprintf( 'Updated "%s" (%s)', get_the_title( $post ), implode( ', ', $changed ) );
		$out['object_type'] = 'post';
		$out['before']      = $before;
		if ( is_wp_error( $extra ) ) {
			$out['warning'] = $extra->get_error_message();
		}
		return $out;
	}

	/**
	 * replace_in_content.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function replace( $a ) {
		$post = self::get_post( $a['id'] ?? 0, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$rule = self::check_draft_rules( $post );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$field = $a['field'] ?? 'content';
		$col   = array(
			'content' => 'post_content',
			'title'   => 'post_title',
			'excerpt' => 'post_excerpt',
		)[ $field ] ?? 'post_content';
		$find  = (string) $a['find'];
		$repl  = (string) ( $a['replace'] ?? '' );
		$text  = (string) $post->$col;
		$count = substr_count( $text, $find );
		if ( 0 === $count ) {
			return new WP_Error( 'not_found', 'The find text was not found. Read the item with get_content and copy the exact markup, including spaces and HTML entities.' );
		}
		if ( $count > 1 && empty( $a['replace_all'] ) ) {
			return new WP_Error( 'ambiguous', sprintf( 'The find text appears %d times. Include more surrounding text so it is unique, or set replace_all to true.', $count ) );
		}
		if ( 'publish' === $post->post_status && ! current_user_can( 'publish_post', $post->ID ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to change published content.' );
		}
		$raw = str_replace( $find, $repl, $text );
		if ( 'post_title' === $col ) {
			$new   = wp_strip_all_tags( $raw );
			$check = MTMCP_Code_Guard::check( (string) $post->post_content, '', $post->post_title );
		} else {
			$new   = MTMCP_Code_Guard::filter( $raw, $text );
			$check = MTMCP_Code_Guard::check( $new, $raw, $post->post_title );
			if ( ! is_wp_error( $check ) && 'post_excerpt' === $col ) {
				$check = MTMCP_Code_Guard::check( (string) $post->post_content, '', $post->post_title );
			}
		}
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		wp_save_post_revision( $post->ID );
		$res = wp_update_post(
			wp_slash(
				array(
					'ID' => $post->ID,
					$col => $new,
				)
			),
			true
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$post                = get_post( $post->ID );
		$out                 = self::summary( $post );
		$out['replacements'] = $count;
		$out['summary']      = sprintf( 'Edited %s of "%s" (%d replacement%s)', $field, get_the_title( $post ), $count, 1 === $count ? '' : 's' );
		$out['object_type']  = 'post';
		return $out;
	}

	/**
	 * create_draft_copy.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function draft_copy( $a ) {
		$post = self::get_post( $a['id'] ?? 0, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$existing = MTMCP_Drafts::find_copy( $post->ID );
		if ( $existing ) {
			$copy               = get_post( $existing );
			$out                = self::summary( $copy );
			$out['note']        = 'An AI draft copy of this item already exists; edit it instead of creating another.';
			$out['summary']     = sprintf( 'Reused draft copy of "%s"', get_the_title( $post ) );
			$out['object_type'] = 'post';
			return $out;
		}
		$check = MTMCP_Code_Guard::check( (string) $post->post_content, '', $post->post_title );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$copy_id = MTMCP_Drafts::create_copy( $post );
		if ( is_wp_error( $copy_id ) ) {
			return $copy_id;
		}
		$copy               = get_post( $copy_id );
		$out                = self::summary( $copy );
		$out['original_id'] = $post->ID;
		$out['note']        = 'Edit this draft with update_content or replace_in_content using its id. Share the preview_url; a person applies it to the original from the WordPress editor.';
		$out['summary']     = sprintf( 'Created draft copy of "%s"', get_the_title( $post ) );
		$out['object_type'] = 'post';
		return $out;
	}

	/**
	 * publish_content.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function publish( $a ) {
		$post = self::get_post( $a['id'] ?? 0, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! current_user_can( 'publish_post', $post->ID ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to publish this item.' );
		}
		$source = (int) get_post_meta( $post->ID, '_mtmcp_draft_of', true );
		if ( $source ) {
			$res = MTMCP_Drafts::apply_copy( $post->ID );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$orig               = get_post( $source );
			$out                = self::summary( $orig );
			$out['summary']     = sprintf( 'Applied draft copy to "%s"', get_the_title( $orig ) );
			$out['object_type'] = 'post';
			return $out;
		}
		$check = MTMCP_Code_Guard::check( (string) $post->post_content, '', $post->post_title );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$data = array(
			'ID'          => $post->ID,
			'post_status' => 'publish',
		);
		if ( ! empty( $a['date'] ) ) {
			$ts = strtotime( (string) $a['date'] );
			if ( ! $ts ) {
				return new WP_Error( 'invalid_arguments', 'date must look like 2026-12-01 09:00:00.' );
			}
			$data['post_date']     = gmdate( 'Y-m-d H:i:s', $ts );
			$data['post_date_gmt'] = get_gmt_from_date( $data['post_date'] );
			$data['edit_date']     = true;
			$data['post_status']   = $ts > current_time( 'timestamp' ) ? 'future' : 'publish'; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		}
		$res = wp_update_post( $data, true );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$post               = get_post( $post->ID );
		$out                = self::summary( $post );
		$out['summary']     = sprintf( '%s "%s"', 'future' === $post->post_status ? 'Scheduled' : 'Published', get_the_title( $post ) );
		$out['object_type'] = 'post';
		$out['before']      = array( 'status' => 'draft' );
		return $out;
	}

	/**
	 * trash_content.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function trash( $a ) {
		$post = self::get_post( $a['id'] ?? 0, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! current_user_can( 'delete_post', $post->ID ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to delete this item.' );
		}
		if ( (int) get_option( 'page_on_front' ) === $post->ID || (int) get_option( 'page_for_posts' ) === $post->ID ) {
			return new WP_Error( 'not_allowed', 'This page is the site\'s front page or posts page. Change that in update_site_settings first.' );
		}
		$check = MTMCP_Code_Guard::check( (string) $post->post_content, '', $post->post_title );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = wp_trash_post( $post->ID );
		if ( ! $res ) {
			return new WP_Error( 'failed', 'Could not move the item to the trash.' );
		}
		return array(
			'id'          => $post->ID,
			'title'       => get_the_title( $post ),
			'status'      => 'trash',
			'restore_url' => admin_url( 'edit.php?post_status=trash&post_type=' . $post->post_type ),
			'summary'     => sprintf( 'Moved "%s" to the trash', get_the_title( $post ) ),
			'object_type' => 'post',
		);
	}

	/**
	 * list_revisions.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function revisions( $a ) {
		$post = get_post( absint( $a['id'] ?? 0 ) );
		if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'not_found', 'Item not found or not editable.' );
		}
		$limit = min( 50, max( 1, (int) ( $a['limit'] ?? 10 ) ) );
		$items = array();
		foreach ( wp_get_post_revisions( $post->ID, array( 'posts_per_page' => $limit ) ) as $rev ) {
			$items[] = array(
				'revision_id' => $rev->ID,
				'date'        => mysql_to_rfc3339( $rev->post_modified_gmt ),
				'author'      => get_the_author_meta( 'display_name', $rev->post_author ),
				'title'       => $rev->post_title,
				'chars'       => strlen( $rev->post_content ),
			);
		}
		return array(
			'id'        => $post->ID,
			'title'     => get_the_title( $post ),
			'revisions' => $items,
		);
	}

	/**
	 * restore_revision.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function restore( $a ) {
		$rev_id = absint( $a['revision_id'] ?? 0 );
		$rev    = wp_get_post_revision( $rev_id );
		if ( ! $rev ) {
			return new WP_Error( 'not_found', 'Revision not found.' );
		}
		$post = get_post( $rev->post_parent );
		if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to edit this item.' );
		}
		if ( in_array( $post->post_type, array( 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation' ), true ) ) {
			return new WP_Error( 'not_allowed', 'Connected apps work on content only. Restore templates, styles and menus in Appearance > Editor > Revisions.' );
		}
		$rule = self::check_draft_rules( $post );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$check = MTMCP_Code_Guard::check( (string) $rev->post_content, '', $post->post_title );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		wp_save_post_revision( $post->ID );
		$res = wp_restore_post_revision( $rev->ID );
		if ( ! $res ) {
			return new WP_Error( 'failed', 'Could not restore the revision.' );
		}
		$post = get_post( $post->ID );
		$out  = array(
			'id'          => $post->ID,
			'title'       => get_the_title( $post ),
			'restored_to' => mysql_to_rfc3339( $rev->post_modified_gmt ),
			'summary'     => sprintf( 'Restored "%s" to the revision from %s', get_the_title( $post ), $rev->post_modified ),
			'object_type' => 'post',
		);
		if ( isset( self::post_types()[ $post->post_type ] ) ) {
			$out = array_merge( $out, self::links( $post ) );
		}
		return $out;
	}

	/**
	 * list_terms.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function terms( $a ) {
		$tax = sanitize_key( $a['taxonomy'] ?? 'category' );
		$tx  = get_taxonomy( $tax );
		if ( ! $tx || ! $tx->show_in_rest ) {
			return new WP_Error( 'invalid_arguments', 'Unknown taxonomy.' );
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $tax,
				'hide_empty' => false,
				'number'     => 200,
				'search'     => sanitize_text_field( $a['search'] ?? '' ),
			)
		);
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		$items = array();
		foreach ( $terms as $t ) {
			$items[] = array(
				'id'     => $t->term_id,
				'name'   => $t->name,
				'slug'   => $t->slug,
				'parent' => $t->parent,
				'count'  => $t->count,
				'url'    => get_term_link( $t ),
			);
		}
		return array(
			'taxonomy' => $tax,
			'terms'    => $items,
		);
	}

	/**
	 * create_term.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function create_term( $a ) {
		$tax = sanitize_key( $a['taxonomy'] );
		$tx  = get_taxonomy( $tax );
		if ( ! $tx || ! $tx->show_in_rest ) {
			return new WP_Error( 'invalid_arguments', 'Unknown taxonomy.' );
		}
		if ( ! current_user_can( $tx->cap->manage_terms ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to create terms.' );
		}
		$res = wp_insert_term(
			sanitize_text_field( $a['name'] ),
			$tax,
			array(
				'slug'        => sanitize_title( $a['slug'] ?? '' ),
				'description' => sanitize_textarea_field( $a['description'] ?? '' ),
				'parent'      => (int) ( $a['parent'] ?? 0 ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$t = get_term( $res['term_id'], $tax );
		return array(
			'id'          => $t->term_id,
			'name'        => $t->name,
			'slug'        => $t->slug,
			'taxonomy'    => $tax,
			'summary'     => sprintf( 'Created %s "%s"', $tx->labels->singular_name, $t->name ),
			'object_type' => 'term',
		);
	}
}
