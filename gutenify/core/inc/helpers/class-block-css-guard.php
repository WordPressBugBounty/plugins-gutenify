<?php
/**
 * Block CSS guard
 *
 * Every block gets a "customCss" attribute and a legacy "{slug}Styles"
 * attribute (see Class_Extend_Attributes). Both are printed as page wide CSS
 * on the frontend. WordPress core only lets users with the `edit_css`
 * capability add custom CSS, so when a user without it saves a post this
 * class:
 *  - keeps any value that was already in the saved post unchanged,
 *  - scopes new "customCss" to its own block with CSS nesting,
 *  - drops new legacy "{slug}Styles" values (the editor no longer writes them),
 *  - removes @import and remote url() requests from what it keeps.
 *
 * WordPress runs kses on a post before this guard sees it, and kses rewrites
 * every & > < " ' inside block attributes into an HTML entity. CSS has no
 * entities, so clean() turns them back first. The block custom CSS printer
 * (non-blocks/extend/block-custom-css) does the same for values that were
 * stored in that form.
 *
 * @package Gutenify
 */

namespace gutenify;

defined( 'ABSPATH' ) || exit;

/**
 * Block_Css_Guard class.
 */
class Block_Css_Guard {

	/**
	 * Name of the legacy per block styles attribute.
	 */
	const LEGACY_ATTR = 'gutenifyStyles';

	/**
	 * Values that were already stored in the post being saved.
	 *
	 * @var array
	 */
	private static $known = array();

	/**
	 * Hook the guard.
	 */
	public static function init() {
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'filter_post_data' ), 20, 2 );
	}

	/**
	 * Clean block CSS attributes when the current user cannot edit CSS.
	 *
	 * @param array $data    Slashed post data about to be saved.
	 * @param array $postarr Slashed raw post data.
	 * @return array
	 */
	public static function filter_post_data( $data, $postarr ) {
		if ( current_user_can( 'edit_css' ) || empty( $data['post_content'] ) ) {
			return $data;
		}
		$content = wp_unslash( $data['post_content'] );
		if ( false === strpos( $content, '"customCss"' ) && false === strpos( $content, '"' . self::LEGACY_ATTR . '"' ) ) {
			return $data;
		}

		self::$known = array();
		if ( ! empty( $postarr['ID'] ) ) {
			$old = get_post_field( 'post_content', (int) $postarr['ID'], 'raw' );
			if ( is_string( $old ) && '' !== $old ) {
				self::collect( parse_blocks( $old ) );
			}
		}

		$blocks                = self::clean_blocks( parse_blocks( $content ) );
		$data['post_content'] = wp_slash( serialize_blocks( $blocks ) );
		self::$known           = array();

		return $data;
	}

	/**
	 * Remember the CSS values already stored in the post.
	 *
	 * @param array $blocks Parsed blocks.
	 */
	private static function collect( $blocks ) {
		foreach ( $blocks as $block ) {
			foreach ( array( 'customCss', self::LEGACY_ATTR ) as $key ) {
				if ( isset( $block['attrs'][ $key ] ) && is_string( $block['attrs'][ $key ] ) ) {
					self::$known[ $key . '|' . $block['attrs'][ $key ] ] = true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				self::collect( $block['innerBlocks'] );
			}
		}
	}

	/**
	 * Clean the CSS attributes of parsed blocks, recursively.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array
	 */
	private static function clean_blocks( $blocks ) {
		foreach ( $blocks as $i => $block ) {
			if ( isset( $block['attrs']['customCss'] ) ) {
				$css = $block['attrs']['customCss'];
				if ( ! is_string( $css ) ) {
					unset( $blocks[ $i ]['attrs']['customCss'] );
				} elseif ( ! isset( self::$known[ 'customCss|' . $css ] ) ) {
					$css = self::scope( self::clean( $css ) );
					if ( '' === $css ) {
						unset( $blocks[ $i ]['attrs']['customCss'] );
					} else {
						$blocks[ $i ]['attrs']['customCss'] = $css;
					}
				}
			}
			if ( isset( $block['attrs'][ self::LEGACY_ATTR ] ) ) {
				$css = $block['attrs'][ self::LEGACY_ATTR ];
				if ( ! is_string( $css ) || ! isset( self::$known[ self::LEGACY_ATTR . '|' . $css ] ) ) {
					unset( $blocks[ $i ]['attrs'][ self::LEGACY_ATTR ] );
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $i ]['innerBlocks'] = self::clean_blocks( $block['innerBlocks'] );
			}
		}
		return $blocks;
	}

	/**
	 * Remove things that load remote resources or break out of the style element.
	 *
	 * Returns an empty string when the braces are not balanced.
	 *
	 * The order matters: entities and CSS escapes are resolved first, so the
	 * checks below see the same text a browser will see.
	 *
	 * @param string $css CSS from a block attribute.
	 * @return string
	 */
	public static function clean( $css ) {
		$css = (string) $css;
		// kses turned & > < " ' into entities, CSS has none.
		$css = wp_specialchars_decode( $css, ENT_QUOTES );
		// Resolve backslash escapes ("\72 l(" is "rl(", "\201C" is a quote glyph).
		$css = self::unescape( $css );
		// Comments can hide function names. Removing one can join the text
		// around it into a new comment opener, so repeat until nothing is left.
		do {
			$before = $css;
			$css    = preg_replace( '#/\*.*?(\*/|$)#s', '', $css );
		} while ( $css !== $before );
		$css = str_replace( '<', '', $css );

		// Run the filters until the text stops changing, because removing one
		// thing can join the text around it into something the filters catch.
		for ( $pass = 0; $pass < 5; $pass++ ) {
			$before = $css;
			$css    = preg_replace( '/@import\b[^;{}]*;?/i', '', $css );
			$css    = preg_replace( '/\b(?:-webkit-)?image-set\s*\(|\bexpression\s*\(|\bsrc\s*\(/i', 'invalid(', $css );
			$css    = preg_replace_callback(
				'/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/i',
				array( __CLASS__, 'filter_url' ),
				$css
			);
			// A url( left after the pass above is malformed, so drop it.
			$css = preg_replace( '/url\s*\(/i', 'invalid(', $css );
			$css = str_replace( '__CSSGUARD_URL__(', 'url(', $css );
			if ( $css === $before ) {
				break;
			}
		}
		if ( $css !== $before ) {
			return '';
		}

		if ( ! self::balanced( $css ) ) {
			return '';
		}
		return trim( $css );
	}

	/**
	 * Resolve CSS backslash escapes into the characters they stand for.
	 *
	 * "\201C" becomes the quote glyph, "\72 " becomes "r", "\:" becomes ":".
	 * Escapes for a backslash, a control character, a newline or a code point
	 * that is not valid are dropped, and so is a backslash before a newline.
	 * No backslash is left in the result, so nothing can be hidden from the
	 * filters that run after this.
	 *
	 * @param string $css CSS.
	 * @return string
	 */
	private static function unescape( $css ) {
		if ( false === strpos( $css, '\\' ) ) {
			return $css;
		}
		return preg_replace_callback(
			'/\\\\(?:([0-9a-fA-F]{1,6})(?:\r\n|[ \t\r\n\f])?|(\r\n|[\r\n\f])|([^0-9a-fA-F\r\n\f])|$)/',
			array( __CLASS__, 'unescape_match' ),
			$css
		);
	}

	/**
	 * Replace one backslash escape. See unescape().
	 *
	 * @param array $m Regex match.
	 * @return string
	 */
	private static function unescape_match( $m ) {
		if ( isset( $m[1] ) && '' !== $m[1] ) {
			$cp = hexdec( $m[1] );
			if ( $cp < 0x20 || 0x7F === $cp || 0x5C === $cp || ( $cp >= 0xD800 && $cp <= 0xDFFF ) || $cp > 0x10FFFF ) {
				return '';
			}
			return self::code_point_to_utf8( $cp );
		}
		if ( isset( $m[3] ) && '' !== $m[3] ) {
			// An escaped character stands for itself. A backslash cannot be kept.
			return '\\' === $m[3] ? '' : $m[3];
		}
		return '';
	}

	/**
	 * UTF-8 encode a code point.
	 *
	 * @param int $cp Code point.
	 * @return string
	 */
	private static function code_point_to_utf8( $cp ) {
		if ( $cp < 0x80 ) {
			return chr( $cp );
		}
		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		if ( $cp < 0x10000 ) {
			return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		return chr( 0xF0 | ( $cp >> 18 ) ) . chr( 0x80 | ( ( $cp >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}

	/**
	 * Keep data: images, relative paths and same site URLs; drop the rest.
	 *
	 * @param array $m Regex match.
	 * @return string
	 */
	private static function filter_url( $m ) {
		$url = trim( $m[2] );
		if ( 0 === stripos( $url, 'data:image/' ) ) {
			return '__CSSGUARD_URL__("' . str_replace( '"', '', $url ) . '")';
		}
		if ( '' !== $url && '//' !== substr( $url, 0, 2 ) && ! preg_match( '/^[a-z][a-z0-9+.-]*:/i', $url ) ) {
			return '__CSSGUARD_URL__("' . str_replace( '"', '', $url ) . '")';
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $host && $home && strtolower( $host ) === strtolower( $home ) && preg_match( '#^https?://#i', $url ) ) {
			return '__CSSGUARD_URL__("' . str_replace( '"', '', $url ) . '")';
		}
		return 'none';
	}

	/**
	 * Check that braces open and close in order.
	 *
	 * @param string $css CSS.
	 * @return bool
	 */
	private static function balanced( $css ) {
		$depth = 0;
		$len   = strlen( $css );
		for ( $i = 0; $i < $len; $i++ ) {
			if ( '{' === $css[ $i ] ) {
				++$depth;
			} elseif ( '}' === $css[ $i ] ) {
				--$depth;
				if ( $depth < 0 ) {
					return false;
				}
			}
		}
		return 0 === $depth;
	}

	/**
	 * Wrap CSS in "$selector{ ... }" so every rule only applies inside the block.
	 *
	 * "$selector" is replaced with the block class on render and with the block
	 * id in the editor. Inside the wrapper it becomes "&". Already wrapped CSS
	 * is returned as it is, so saving twice does not wrap twice.
	 *
	 * @param string $css Cleaned CSS.
	 * @return string
	 */
	public static function scope( $css ) {
		if ( '' === $css ) {
			return '';
		}
		if ( preg_match( '/^\$selector\s*\{(.*)\}$/s', $css, $m ) && false === strpos( $m[1], '$selector' ) && self::balanced( $m[1] ) ) {
			return $css;
		}
		return "\$selector{\n" . str_replace( '$selector', '&', $css ) . "\n}";
	}
}

Block_Css_Guard::init();
