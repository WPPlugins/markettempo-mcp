<?php
/**
 * Keeps code that people added to a page from being silently removed by AI edits.
 *
 * Connected apps never get unfiltered_html, so WordPress filters everything they save
 * (kses). Because WordPress filters the whole post on every save, even a title change
 * or a publish would remove scripts, styles or embeds that a person added to the page
 * in the WordPress editor (for example JSON-LD structured data).
 *
 * This class never lets a connected app add or change code. It only:
 *
 * - filters what the AI sends while leaving untouched any code block that is already
 *   stored on the page, byte for byte, so the result can be compared fairly; and
 * - refuses a save when WordPress would remove code that is on the page or in what is
 *   being saved, so the page is never broken. The person can make that change in the
 *   WordPress editor instead.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Code guard for content saves.
 */
class MTMCP_Code_Guard {

	/**
	 * Elements kept whole when they are already on the page.
	 */
	const PAIRED = array( 'script', 'style', 'iframe', 'noscript', 'object', 'svg', 'form', 'select', 'textarea', 'button', 'video', 'audio', 'canvas', 'template' );

	/**
	 * Void elements kept when they are already on the page.
	 */
	const VOID = array( 'embed', 'input', 'link', 'meta', 'source', 'track', 'param' );

	/**
	 * Placeholder prefix (an HTML comment, which kses keeps).
	 */
	const MARK = '<!-- mtmcp-keep-';

	/**
	 * Whether WordPress will filter the next post save.
	 *
	 * @return bool
	 */
	public static function filtering() {
		return false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
	}

	/**
	 * Code elements in markup, as complete strings in document order.
	 *
	 * @param string $html Markup.
	 * @return string[]
	 */
	public static function chunks( $html ) {
		$html = (string) $html;
		if ( false === strpos( $html, '<' ) ) {
			return array();
		}
		$paired = implode( '|', self::PAIRED );
		$void   = implode( '|', self::VOID );
		$re     = '#<(' . $paired . ')\b[^>]*>.*?</\1\s*>|<(?:' . $void . ')\b[^>]*>#is';
		if ( ! preg_match_all( $re, $html, $m ) ) {
			return array();
		}
		return $m[0];
	}

	/**
	 * Filter markup an AI app sends like WordPress does, but leave whole code elements
	 * that are already stored on the page exactly as they are.
	 *
	 * Code the AI adds or changes is still removed by the filter. Whether the saved
	 * result keeps the protected elements depends on WordPress's own save filtering;
	 * check() reports a save that would lose them.
	 *
	 * @param string $html Markup to save.
	 * @param string $old  Markup stored on the page now ('' for new content).
	 * @return string
	 */
	public static function filter( $html, $old = '' ) {
		$html  = (string) $html;
		$keep  = array();
		$known = array_flip( self::chunks( $old ) );
		if ( $known ) {
			$i    = 0;
			$html = preg_replace_callback(
				'#<(' . implode( '|', self::PAIRED ) . ')\b[^>]*>.*?</\1\s*>|<(?:' . implode( '|', self::VOID ) . ')\b[^>]*>#is',
				static function ( $m ) use ( &$keep, &$i, $known ) {
					if ( ! isset( $known[ $m[0] ] ) ) {
						return $m[0];
					}
					$token          = self::MARK . $i . ' -->';
					$keep[ $token ] = $m[0];
					++$i;
					return $token;
				},
				$html
			);
		}
		$html = wp_kses_post( $html );
		return $keep ? strtr( $html, $keep ) : $html;
	}

	/**
	 * Count elements by tag name.
	 *
	 * @param string $html Markup.
	 * @return array<string,int>
	 */
	public static function tag_counts( $html ) {
		$counts = array();
		if ( preg_match_all( '/<([a-zA-Z][a-zA-Z0-9-]*)[\s>\/]/', (string) $html, $m ) ) {
			foreach ( $m[1] as $tag ) {
				$tag            = strtolower( $tag );
				$counts[ $tag ] = ( $counts[ $tag ] ?? 0 ) + 1;
			}
		}
		return $counts;
	}

	/**
	 * Code elements in $intended that would be missing after the save.
	 *
	 * @param string $intended Markup the tool means to store (code it keeps, after filter()).
	 * @param string $raw      What the AI asked for, before filtering ('' when the tool only
	 *                         re-saves stored content).
	 * @return string[] Tag names, e.g. array( 'script' ).
	 */
	public static function lost( $intended, $raw = '' ) {
		$want  = implode( '', self::chunks( '' !== (string) $raw ? $raw : $intended ) );
		if ( '' === $want ) {
			return array();
		}
		$after = self::filtering() ? wp_kses_post( (string) $intended ) : (string) $intended;
		$a     = self::tag_counts( $want );
		$b     = self::tag_counts( implode( '', self::chunks( $after ) ) );
		$lost  = array();
		foreach ( $a as $tag => $n ) {
			if ( ( $b[ $tag ] ?? 0 ) < $n ) {
				$lost[] = $tag;
			}
		}
		return $lost;
	}

	/**
	 * Refuse a save that would remove code.
	 *
	 * @param string $intended Markup the tool means to store.
	 * @param string $raw      What the AI asked for, before filtering ('' for re-saves).
	 * @param string $title    Item title for the message.
	 * @return true|WP_Error
	 */
	public static function check( $intended, $raw = '', $title = '' ) {
		$lost = self::lost( $intended, $raw );
		if ( ! $lost ) {
			return true;
		}
		$tags = implode(
			', ',
			array_map(
				static function ( $t ) {
					return '<' . $t . '>';
				},
				$lost
			)
		);
		$what = '' !== (string) $title ? sprintf( '"%s"', $title ) : 'This item';
		$raw  = (string) $raw;
		if ( '' !== $raw && self::chunks( $raw ) && array_diff( self::chunks( $raw ), self::chunks( (string) $intended ) ) ) {
			return new WP_Error(
				'code_not_kept',
				sprintf( 'Not saved: AI apps cannot add or change %s in page content. Nothing was changed. Leave existing code blocks exactly as they are, add FAQ structured data with set_faq_schema (MarketTempo MCP Pro), or make this change in the WordPress editor.', $tags )
			);
		}
		return new WP_Error(
			'code_not_kept',
			sprintf( 'Not saved: %s contains %s (for example structured data or an embed) that WordPress removes when an AI app saves it, so this change would break the page. Nothing was changed. Make this change in the WordPress editor, or use MarketTempo MCP Pro in Full edit mode with an administrator account.', $what, $tags )
		);
	}
}
