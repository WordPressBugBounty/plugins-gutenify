<?php
namespace gutenify;

defined( 'ABSPATH' ) || exit;

class Map{
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		add_filter( 'gutenify_render_block_gutenify/map', array( __CLASS__, 'render_block' ), 10, 4 );
	}

	public static function register_block() {
		register_block_type( __DIR__ );
	}

	/**
	 * Add the map to the saved wrapper.
	 *
	 * The editor stores only the wrapper, since WordPress removes an <iframe>
	 * saved by a user without the `unfiltered_html` capability. Posts saved by
	 * older versions still contain their <iframe> and are left as they are.
	 *
	 * @param string    $block_content Saved block markup.
	 * @param array     $block         Parsed block.
	 * @param \WP_Block $instance      Block instance, with default attributes.
	 * @param string    $block_id      Unique class added to the wrapper.
	 * @return string
	 */
	public static function render_block( $block_content, $block, $instance, $block_id ) {
		if ( false !== stripos( $block_content, '<iframe' ) ) {
			return $block_content;
		}

		$attributes = $instance->attributes;

		// WordPress stores "&" as "&amp;" in attributes saved by filtered users.
		$location = html_entity_decode( (string) ( $attributes['location'] ?? '' ), ENT_QUOTES, 'UTF-8' );
		$language = (string) ( $attributes['language'] ?? '' );
		$zoom     = absint( $attributes['zoom'] ?? 0 );
		$height   = absint( $attributes['height'] ?? 0 );

		$src = sprintf(
			'https://www.google.com/maps?q=%1$s&output=embed&hl=%2$s&z=%3$d',
			rawurlencode( $location ),
			rawurlencode( $language ? $language : 'en' ),
			$zoom ? $zoom : 10
		);

		$iframe = sprintf(
			'<iframe title="Google Map" frameborder="0" src="%1$s" style="width:100%%;min-height:%2$dpx"></iframe>',
			esc_url( $src ),
			$height ? $height : 400
		);

		return preg_replace_callback(
			'~^(\s*<div\b[^>]*>)\s*(</div>\s*)$~',
			static function ( $matches ) use ( $iframe ) {
				return $matches[1] . $iframe . $matches[2];
			},
			$block_content
		);
	}
}

Map::init();
