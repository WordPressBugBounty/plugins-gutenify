<?php
namespace gutenify;

defined( 'ABSPATH' ) || exit;

class Icon_v2 {
	/**
	 * SVG attribute names with capitals, among those allowed below.
	 */
	const CAMEL_CASE = array(
		'viewBox', 'preserveAspectRatio', 'pathLength', 'gradientUnits', 'gradientTransform', 'spreadMethod',
		'clipPathUnits', 'maskUnits', 'maskContentUnits', 'patternUnits', 'patternContentUnits', 'patternTransform',
		'markerWidth', 'markerHeight', 'markerUnits', 'refX', 'refY',
	);

	/**
	 * Shown when no icon is chosen. Same markup as DEFAULT_ICON in icon-source.js.
	 */
	const DEFAULT_ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 576 512"><path d="M316.9 18C311.6 7 300.4 0 288.1 0s-23.4 7-28.8 18L195 150.3 51.4 171.5c-12 1.8-22 10.2-25.7 21.7s-.7 24.2 7.9 32.7L137.8 329 113.2 474.7c-2 12 3 24.2 12.9 31.3s23 8 33.8 2.3l128.3-68.5 128.3 68.5c10.8 5.7 23.9 4.9 33.8-2.3s14.9-19.3 12.9-31.3L438.5 329 542.7 225.9c8.6-8.5 11.7-21.2 7.9-32.7s-13.7-19.9-25.7-21.7L381.2 150.3 316.9 18z"></path></svg>';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		add_filter( 'gutenify_render_block_gutenify/icon-v2', array( __CLASS__, 'render_block' ), 10, 4 );
	}

	public static function register_block() {
		register_block_type( __DIR__ );
	}

	public static function render_block( $block_content, $block, $instance, $block_id ) {

		$root_selector = '.' . $block_id . ' .gutenify-icon-v2-wrapper';
		$css           = $root_selector . '{';

		// Icon color.
		if ( ! empty( $block['attrs']['color'] ) ) {
			$css .= 'color: ' . esc_attr( $block['attrs']['color'] ) . ';';
		}
		if ( ! empty( $block['attrs']['color'] ) ) {
			$css .= 'fill: ' . esc_attr( $block['attrs']['color'] ) . ';';
		} else {
			$css .= 'fill: currentColor;';
		}

		// Icon size.
		$icon_size = ! empty( $block['attrs']['iconSize'] ) ? esc_attr( $block['attrs']['iconSize'] ) : '40px';  // Default to 24px if empty.
		$css      .= 'display: inline-block;';
		// $css      .= 'height: ' . $icon_size . ';';

		// Background color or gradient
		if ( ! empty( $block['attrs']['backgroundGradient'] ) ) {
			$css .= 'background: ' . esc_attr( $block['attrs']['backgroundGradient'] ) . ';';
		} elseif ( ! empty( $block['attrs']['backgroundColor'] ) ) {
			$css .= 'background: ' . esc_attr( $block['attrs']['backgroundColor'] ) . ';';
		}
		// Border styles
		// if (!empty($block['attrs']['borderColor'])) {
		// $css .= 'border-color: ' . esc_attr($block['attrs']['borderColor']) . ';';
		// }
		$border_color = ! empty( $block['attrs']['borderColor'] ) ? $block['attrs']['borderColor'] : ( ! empty( $block['attrs']['color'] ) ? $block['attrs']['color'] : null );
		if ( $border_color ) {
			$css .= 'border-color: ' . esc_attr( $border_color ) . ';';
		}
		if ( ! empty( $block['attrs']['borderWidth'] ) ) {
			$css .= 'border-style: solid;';
			if ( ! is_array( $block['attrs']['borderWidth'] ) ) {
				$css .= 'border-width: ' . esc_attr( $block['attrs']['borderWidth'] ) . ';';
			} else {
				$css .= \gutenify\Style_Helpers::box_control( $block['attrs']['borderWidth'], 'border-', '-width' );
			}
		}

		if ( ! empty( $block['attrs']['borderRadius'] ) ) {
			$css .= \gutenify\Style_Helpers::border_radius_control( $block['attrs']['borderRadius'] );
		}

		// Padding.
		if ( ! empty( $block['attrs']['iconPadding'] ) ) {
			if ( is_array( $block['attrs']['iconPadding'] ) ) {
				foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
					if ( isset( $block['attrs']['iconPadding'][ $side ] ) ) {
						$padding = is_numeric( $block['attrs']['iconPadding'][ $side ] ) ?
								$block['attrs']['iconPadding'][ $side ] . 'px' :
								$block['attrs']['iconPadding'][ $side ];
						$css    .= "padding-{$side}: " . esc_attr( $padding ) . ';';
					}
				}
			} else {
				$padding = is_numeric( $block['attrs']['iconPadding'] ) ?
							$block['attrs']['iconPadding'] . 'px' :
							$block['attrs']['iconPadding'];
				$css    .= 'padding: ' . esc_attr( $padding ) . ';';
			}
		}
		$css .= '}';

		// Hover styles
		$css .= $root_selector . ':hover {';
		if ( ! empty( $block['attrs']['hoverColor'] ) ) {
			$css .= 'fill: ' . esc_attr( $block['attrs']['hoverColor'] ) . ';';
		}
		if ( ! empty( $block['attrs']['hoverBackgroundColor'] ) ) {
			$css .= 'background-color: ' . esc_attr( $block['attrs']['hoverBackgroundColor'] ) . ';';
		}
		if ( ! empty( $block['attrs']['hoverBackgroundGradient'] ) ) {
			$css .= 'background: ' . esc_attr( $block['attrs']['hoverBackgroundGradient'] ) . ';';
		}
		if ( ! empty( $block['attrs']['hoverBorderColor'] ) ) {
			$css .= 'border-color: ' . esc_attr( $block['attrs']['hoverBorderColor'] ) . ';';
		}
		$css .= '}';

		// SVG styles
		$css .= $root_selector . ' svg {';
		if ( ! empty( $block['attrs']['iconSize'] ) ) {
			$css .= 'width: ' . esc_attr( $block['attrs']['iconSize'] ) . ';';
			$css .= 'height: ' . esc_attr( $block['attrs']['iconSize'] ) . ';';
		}
		$css .= '}';

		$css .= $root_selector . ' svg:hover {';
		if ( ! empty( $block['attrs']['hoverColor'] ) ) {
			$css .= 'fill: ' . esc_attr( $block['attrs']['hoverColor'] ) . ';';
		}
		$css .= '}';

		// Inline style addition
		$handle = 'gutenify_' . str_replace( '/', '_', $block['blockName'] ) . '_' . $block_id;
		wp_add_inline_style( $handle, $css );

		return self::add_icon( $block_content, $block['attrs'] ?? array() );
	}

	/**
	 * Draw the icon into the saved wrapper.
	 *
	 * The editor does not store the <svg>, since WordPress removes it when a user
	 * without the `unfiltered_html` capability saves. Posts saved by older
	 * versions still contain it and are left as they are.
	 *
	 * @param string $block_content Saved block markup.
	 * @param array  $attributes    Attributes from the block comment.
	 * @return string
	 */
	public static function add_icon( $block_content, $attributes ) {
		return preg_replace_callback(
			// The link or <div> directly inside the icon wrapper, and its contents.
			'~(<div\b[^>]*\bgutenify-icon-v2-wrapper\b[^>]*>\s*<(div|a)\b[^>]*>)(.*?)(</\2>)~s',
			static function ( $matches ) use ( $attributes ) {
				if ( false !== stripos( $matches[3], '<svg' ) ) {
					return $matches[0];
				}

				return $matches[1] . self::get_icon_svg( $attributes ) . $matches[4];
			},
			$block_content,
			1
		);
	}

	/**
	 * The chosen icon as safe SVG markup, or the default icon.
	 *
	 * `iconCode` is a percent-encoded copy of the SVG that survives content
	 * filtering, so it can come from any author and must always be sanitized.
	 *
	 * @param array $attributes Attributes from the block comment.
	 * @return string
	 */
	public static function get_icon_svg( $attributes ) {
		$svg = $attributes['iconName'] ?? '';

		if ( ! is_string( $svg ) || false === stripos( $svg, '<svg' ) ) {
			$code = $attributes['iconCode'] ?? '';
			$svg  = is_string( $code ) ? rawurldecode( $code ) : '';
		}

		$svg = self::sanitize_svg( $svg );

		return $svg ? $svg : self::DEFAULT_ICON;
	}

	/**
	 * Reduce SVG markup to drawing elements and attributes.
	 *
	 * Scripts, event handlers, style sheets (the <style> element), links, images, animation, embedded
	 * HTML and references outside the SVG itself are all removed.
	 *
	 * The markup is never edited with regular expressions after wp_kses(). Attributes are read and
	 * changed through WP_HTML_Tag_Processor, which tokenizes the markup the way a browser does, so
	 * an attribute value can never be turned into a new attribute or move text into a tag.
	 *
	 * @param string $svg Untrusted markup.
	 * @return string Safe markup, or an empty string if no <svg> remains.
	 */
	public static function sanitize_svg( $svg ) {
		if ( ! is_string( $svg ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return '';
		}

		$start = stripos( $svg, '<svg' );
		$end   = strripos( $svg, '</svg>' );

		if ( false === $start || false === $end || $end < $start ) {
			return '';
		}

		// One <svg> element: drop anything around it.
		$svg = substr( $svg, $start, $end + 6 - $start );

		// Remove these with their contents, so no code is left behind as text. This runs before
		// wp_kses(), which filters the result again.
		$svg = preg_replace( '~<(script|style|foreignObject)\b[^>]*>.*?</\1\s*>~is', '', $svg );

		$allowed = self::allowed_svg_tags();

		// Let style attributes keep SVG paint properties while filtering.
		add_filter( 'safe_style_css', array( __CLASS__, 'allow_svg_styles' ) );
		$svg = wp_kses( (string) $svg, $allowed, array( 'http', 'https' ) );
		$svg = self::filter_svg_attributes( $svg, $allowed );
		// Filter once more, so the final markup always passes the allowlist.
		$svg = wp_kses( (string) $svg, $allowed, array( 'http', 'https' ) );
		remove_filter( 'safe_style_css', array( __CLASS__, 'allow_svg_styles' ) );

		// Check every attribute again on the final markup and restore SVG's own casing.
		$svg = self::filter_svg_attributes( $svg, $allowed, true );

		if ( '' === $svg || 0 !== stripos( ltrim( $svg ), '<svg' ) ) {
			return '';
		}

		return trim( $svg );
	}

	/**
	 * Check each attribute of each tag with the HTML API.
	 *
	 * Removes attributes that are not on the allowlist for their tag, event handlers, references
	 * outside the SVG, values that could load a URL, and unsafe class and id values. Returns an empty
	 * string if a tag outside the allowlist is found, so nothing unexpected is printed.
	 *
	 * @param string $svg        Markup already filtered by wp_kses().
	 * @param array  $allowed    Allowlist in the wp_kses() format.
	 * @param bool   $camel_case Whether to restore SVG's camelCase attribute names.
	 * @return string
	 */
	private static function filter_svg_attributes( $svg, $allowed, $camel_case = false ) {
		$processor = new \WP_HTML_Tag_Processor( (string) $svg );
		$camel     = array();
		foreach ( self::CAMEL_CASE as $name ) {
			$camel[ strtolower( $name ) ] = $name;
		}

		while ( $processor->next_tag() ) {
			$tag = strtolower( $processor->get_tag() );

			if ( ! isset( $allowed[ $tag ] ) ) {
				return '';
			}

			$names = $processor->get_attribute_names_with_prefix( '' );
			foreach ( (array) $names as $name ) {
				$name  = strtolower( $name );
				$value = $processor->get_attribute( $name );
				$value = is_string( $value ) ? $value : '';

				if ( empty( $allowed[ $tag ][ $name ] ) || 0 === strpos( $name, 'on' ) ) {
					$processor->remove_attribute( $name );
					continue;
				}

				if ( 'href' === $name || 'xlink:href' === $name ) {
					// Only references to elements inside the same document are kept.
					if ( ! preg_match( '/^#[A-Za-z_][A-Za-z0-9_.:-]*$/', $value ) ) {
						$processor->remove_attribute( $name );
					}
					continue;
				}

				// A backslash could spell "url(" with a CSS escape.
				if ( false !== strpos( $value, '\\' ) || preg_match( '~url\s*\(\s*(?![\'"]?#)~i', $value ) ) {
					$processor->remove_attribute( $name );
					continue;
				}

				if ( 'class' === $name ) {
					$classes = preg_split( '/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY );
					$classes = array_filter(
						(array) $classes,
						static function ( $class_name ) {
							return (bool) preg_match( '/^[A-Za-z0-9_-]+$/', $class_name );
						}
					);
					if ( empty( $classes ) ) {
						$processor->remove_attribute( $name );
					} elseif ( implode( ' ', $classes ) !== $value ) {
						$processor->set_attribute( $name, implode( ' ', $classes ) );
					}
					continue;
				}

				if ( 'id' === $name && ! preg_match( '/^[A-Za-z_][A-Za-z0-9_.:-]*$/', $value ) ) {
					$processor->remove_attribute( $name );
					continue;
				}

				// wp_kses() lowercases attribute names; put SVG's own casing back.
				if ( $camel_case && isset( $camel[ $name ] ) ) {
					$processor->remove_attribute( $name );
					$processor->set_attribute( $camel[ $name ], $value );
				}
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * CSS properties an icon's style attributes may use, on top of the defaults.
	 *
	 * @param string[] $properties Properties WordPress already allows.
	 * @return string[]
	 */
	public static function allow_svg_styles( $properties ) {
		return array_merge(
			$properties,
			array(
				'fill', 'fill-opacity', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap',
				'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset',
				'stroke-opacity', 'stop-color', 'stop-opacity', 'opacity', 'visibility', 'display',
			)
		);
	}

	/**
	 * Elements and attributes allowed in an icon, in the form wp_kses() expects
	 * (lowercase names).
	 *
	 * @return array
	 */
	private static function allowed_svg_tags() {
		$common = array_fill_keys(
			array(
				'id', 'class', 'style', 'role', 'focusable', 'aria-hidden', 'aria-label', 'aria-labelledby',
				'x', 'y', 'width', 'height', 'transform', 'color', 'opacity', 'display', 'visibility',
				'fill', 'fill-opacity', 'fill-rule', 'clip-rule', 'clip-path', 'mask',
				'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit',
				'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'vector-effect',
				'shape-rendering', 'paint-order',
			),
			true
		);

		$elements = array(
			'svg'            => array( 'xmlns', 'xmlns:xlink', 'viewbox', 'preserveaspectratio', 'version' ),
			'g'              => array(),
			'defs'           => array(),
			'title'          => array(),
			'desc'           => array(),
			'path'           => array( 'd', 'pathlength' ),
			'circle'         => array( 'cx', 'cy', 'r' ),
			'ellipse'        => array( 'cx', 'cy', 'rx', 'ry' ),
			'rect'           => array( 'rx', 'ry' ),
			'line'           => array( 'x1', 'y1', 'x2', 'y2' ),
			'polyline'       => array( 'points' ),
			'polygon'        => array( 'points' ),
			'symbol'         => array( 'viewbox', 'preserveaspectratio' ),
			'use'            => array( 'href', 'xlink:href' ),
			'lineargradient' => array( 'x1', 'y1', 'x2', 'y2', 'gradientunits', 'gradienttransform', 'spreadmethod', 'href', 'xlink:href' ),
			'radialgradient' => array( 'cx', 'cy', 'r', 'fx', 'fy', 'fr', 'gradientunits', 'gradienttransform', 'spreadmethod', 'href', 'xlink:href' ),
			'stop'           => array( 'offset', 'stop-color', 'stop-opacity' ),
			'clippath'       => array( 'clippathunits' ),
			'mask'           => array( 'maskunits', 'maskcontentunits' ),
			'pattern'        => array( 'viewbox', 'patternunits', 'patterncontentunits', 'patterntransform' ),
			'marker'         => array( 'viewbox', 'markerwidth', 'markerheight', 'markerunits', 'refx', 'refy', 'orient' ),
			'text'           => array( 'dx', 'dy', 'text-anchor', 'dominant-baseline', 'font-size', 'font-family', 'font-weight' ),
			'tspan'          => array( 'dx', 'dy', 'text-anchor', 'dominant-baseline', 'font-size', 'font-family', 'font-weight' ),
		);

		$allowed = array();
		foreach ( $elements as $element => $attributes ) {
			$allowed[ $element ] = $common + array_fill_keys( $attributes, true );
		}

		return $allowed;
	}
}

Icon_v2::init();
