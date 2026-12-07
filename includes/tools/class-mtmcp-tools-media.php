<?php
/**
 * Media library tools.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Media tools.
 */
class MTMCP_Tools_Media {

	/** Allowed upload types. */
	const MIMES = array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'gif'          => 'image/gif',
		'webp'         => 'image/webp',
		'avif'         => 'image/avif',
		'pdf'          => 'application/pdf',
	);

	/** Max upload size in bytes. */
	const MAX_BYTES = 15728640;

	/** Register tools. */
	public static function register() {
		MTMCP_Tools::register(
			array(
				'name'         => 'list_media',
				'title'        => 'Browse media',
				'group'        => 'media',
				'access'       => 'read',
				'description'  => 'Search the media library. Returns IDs, URLs, alt text and sizes for images and files.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'search'   => array( 'type' => 'string' ),
						'type'     => array(
							'type' => 'string',
							'enum' => array( 'image', 'application', 'video', 'audio', 'any' ),
						),
						'per_page' => array( 'type' => 'integer' ),
						'page'     => array( 'type' => 'integer' ),
					),
				),
				'callback'     => array( __CLASS__, 'search' ),
			)
		);

		$meta = array(
			'title'       => array( 'type' => 'string' ),
			'alt'         => array(
				'type'        => 'string',
				'description' => 'Alt text describing the image for screen readers and search.',
			),
			'caption'     => array( 'type' => 'string' ),
			'description' => array( 'type' => 'string' ),
			'attach_to'   => array(
				'type'        => 'integer',
				'description' => 'Optional page or post ID to attach the file to.',
			),
			'filename'    => array(
				'type'        => 'string',
				'description' => 'File name with extension, e.g. team-photo.jpg.',
			),
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'upload_media_from_url',
				'title'        => 'Add an image from a URL',
				'group'        => 'media',
				'access'       => 'draft',
				'open_world'   => true,
				'description'  => 'Download an image or PDF from a public URL into the media library (JPG, PNG, GIF, WebP, AVIF, PDF; up to 15 MB). Only use images you have the right to use. Returns the media ID and URL.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'url' => array(
								'type'        => 'string',
								'description' => 'Public http(s) URL of the file.',
							),
						),
						$meta
					),
					'required'   => array( 'url' ),
				),
				'callback'     => array( __CLASS__, 'from_url' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'upload_media_base64',
				'title'        => 'Upload a file',
				'group'        => 'media',
				'access'       => 'draft',
				'description'  => 'Upload a file you have as base64 data (JPG, PNG, GIF, WebP, AVIF, PDF; up to 10 MB). Returns the media ID and URL.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'data' => array(
								'type'        => 'string',
								'description' => 'Base64-encoded file contents (a data: URL prefix is allowed).',
							),
						),
						$meta
					),
					'required'   => array( 'data', 'filename' ),
				),
				'callback'     => array( __CLASS__, 'from_base64' ),
			)
		);

		MTMCP_Tools::register(
			array(
				'name'         => 'update_media',
				'title'        => 'Edit media details',
				'group'        => 'media',
				'access'       => 'draft',
				'description'  => 'Change a media item\'s title, alt text, caption or description.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'          => array( 'type' => 'integer' ),
						'title'       => array( 'type' => 'string' ),
						'alt'         => array( 'type' => 'string' ),
						'caption'     => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
					),
					'required'   => array( 'id' ),
				),
				'callback'     => array( __CLASS__, 'update' ),
				'idempotent'   => true,
			)
		);
	}

	/**
	 * Format an attachment.
	 *
	 * @param int $id Attachment.
	 * @return array
	 */
	public static function format( $id ) {
		$meta = wp_get_attachment_metadata( $id );
		$out  = array(
			'id'        => (int) $id,
			'title'     => get_the_title( $id ),
			'url'       => wp_get_attachment_url( $id ),
			'mime_type' => get_post_mime_type( $id ),
			'alt'       => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'caption'   => wp_get_attachment_caption( $id ),
		);
		if ( ! empty( $meta['width'] ) ) {
			$out['width']  = (int) $meta['width'];
			$out['height'] = (int) $meta['height'];
			$large         = wp_get_attachment_image_src( $id, 'large' );
			if ( $large ) {
				$out['large_url'] = $large[0];
			}
		}
		return $out;
	}

	/**
	 * list_media.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function search( $a ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to use the media library.' );
		}
		$type  = $a['type'] ?? 'any';
		$query = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => min( 50, max( 1, (int) ( $a['per_page'] ?? 20 ) ) ),
			'paged'          => max( 1, (int) ( $a['page'] ?? 1 ) ),
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		if ( 'any' !== $type ) {
			$query['post_mime_type'] = $type;
		}
		if ( ! empty( $a['search'] ) ) {
			$query['s'] = sanitize_text_field( $a['search'] );
		}
		$q     = new WP_Query( $query );
		$items = array();
		foreach ( $q->posts as $p ) {
			$items[] = self::format( $p->ID );
		}
		return array(
			'items' => $items,
			'total' => (int) $q->found_posts,
		);
	}

	/**
	 * Common checks before upload.
	 *
	 * @param array $a Args.
	 * @return true|WP_Error
	 */
	private static function can_upload( $a ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to upload files.' );
		}
		if ( ! empty( $a['attach_to'] ) && ! current_user_can( 'edit_post', (int) $a['attach_to'] ) ) {
			return new WP_Error( 'forbidden', 'You cannot attach files to that item.' );
		}
		return true;
	}

	/**
	 * Move a temp file into the library.
	 *
	 * @param string $tmp      Temp path.
	 * @param string $filename File name.
	 * @param array  $a        Args.
	 * @param string $source   Where it came from, for the log.
	 * @return array|WP_Error
	 */
	private static function sideload( $tmp, $filename, $a, $source ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$size = (int) @filesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $size <= 0 || $size > self::MAX_BYTES ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'invalid_file', 'The file is empty or larger than 15 MB.' );
		}
		$filename = sanitize_file_name( $filename );
		$check    = wp_check_filetype_and_ext( $tmp, $filename, self::MIMES );
		if ( empty( $check['type'] ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'invalid_file', 'Only JPG, PNG, GIF, WebP, AVIF and PDF files are allowed, and the file contents must match the extension.' );
		}
		if ( ! empty( $check['proper_filename'] ) ) {
			$filename = $check['proper_filename'];
		}
		$file      = array(
			'name'     => $filename,
			'tmp_name' => $tmp,
		);
		$post_data = array();
		if ( ! empty( $a['title'] ) ) {
			$post_data['post_title'] = sanitize_text_field( $a['title'] );
		}
		if ( isset( $a['caption'] ) ) {
			$post_data['post_excerpt'] = sanitize_textarea_field( $a['caption'] );
		}
		if ( isset( $a['description'] ) ) {
			$post_data['post_content'] = sanitize_textarea_field( $a['description'] );
		}
		$id = media_handle_sideload( $file, (int) ( $a['attach_to'] ?? 0 ), null, $post_data );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}
		if ( isset( $a['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $a['alt'] ) );
		}
		$out                = self::format( $id );
		$out['summary']     = sprintf( 'Uploaded %s from %s', $out['title'], $source );
		$out['object_type'] = 'attachment';
		if ( ! isset( $a['alt'] ) && 0 === strpos( (string) $out['mime_type'], 'image/' ) ) {
			$out['tip'] = 'Add alt text with update_media.';
		}
		return $out;
	}

	/**
	 * upload_media_from_url.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function from_url( $a ) {
		$ok = self::can_upload( $a );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$url = esc_url_raw( (string) $a['url'], array( 'http', 'https' ) );
		if ( ! $url || ! wp_http_validate_url( $url ) ) {
			return new WP_Error( 'invalid_arguments', 'url must be a public http(s) URL.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = download_url( $url, 30 );
		if ( is_wp_error( $tmp ) ) {
			return new WP_Error( 'download_failed', 'Could not download the file: ' . $tmp->get_error_message() );
		}
		$name = ! empty( $a['filename'] ) ? $a['filename'] : wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( '' === $name || false === strpos( $name, '.' ) ) {
			$name = 'image.jpg';
		}
		return self::sideload( $tmp, $name, $a, (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/**
	 * upload_media_base64.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function from_base64( $a ) {
		$ok = self::can_upload( $a );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$data = (string) $a['data'];
		if ( 0 === strpos( $data, 'data:' ) ) {
			$data = (string) substr( $data, (int) strpos( $data, ',' ) + 1 );
		}
		if ( strlen( $data ) > 14 * 1024 * 1024 ) {
			return new WP_Error( 'invalid_file', 'The file is larger than 10 MB.' );
		}
		$bin = base64_decode( preg_replace( '/\s+/', '', $data ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $bin || '' === $bin ) {
			return new WP_Error( 'invalid_file', 'data is not valid base64.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'mtmcp' );
		if ( ! $tmp || false === file_put_contents( $tmp, $bin ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'failed', 'Could not write a temporary file.' );
		}
		return self::sideload( $tmp, (string) $a['filename'], $a, 'an upload' );
	}

	/**
	 * update_media.
	 *
	 * @param array $a Args.
	 * @return array|WP_Error
	 */
	public static function update( $a ) {
		$id = absint( $a['id'] );
		if ( 'attachment' !== get_post_type( $id ) ) {
			return new WP_Error( 'not_found', 'Media item not found.' );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission to edit this media item.' );
		}
		$data = array( 'ID' => $id );
		if ( isset( $a['title'] ) ) {
			$data['post_title'] = sanitize_text_field( $a['title'] );
		}
		if ( isset( $a['caption'] ) ) {
			$data['post_excerpt'] = sanitize_textarea_field( $a['caption'] );
		}
		if ( isset( $a['description'] ) ) {
			$data['post_content'] = sanitize_textarea_field( $a['description'] );
		}
		$before = array( 'alt' => get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		if ( count( $data ) > 1 ) {
			$res = wp_update_post( wp_slash( $data ), true );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		}
		if ( isset( $a['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $a['alt'] ) );
		}
		$out                = self::format( $id );
		$out['summary']     = sprintf( 'Updated media "%s"', $out['title'] );
		$out['object_type'] = 'attachment';
		$out['before']      = $before;
		return $out;
	}
}
