<?php
/**
 * Register custom post types for Templates and Template Kits
 *
 * @package Gutenify
 */

namespace gutenify;

// Prevent direct access to the file to ensure it's being loaded within the WordPress environment.
defined( 'ABSPATH' ) || exit;

/**
 * Register_Templates_Post_Type class
 *
 * This class registers two custom post types: Template and Template Kit,
 * along with their respective taxonomies and capabilities.
 */
class Register_Templates_Post_Type {

	/**
	 * Constructor for Register_Templates_Post_Type
	 *
	 * Initializes the class.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'add_custom_post_type' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'restrict_rest_read' ), 10, 3 );
	}

	/**
	 * Keep saved templates, template kits and template categories out of the
	 * public REST API.
	 *
	 * These post types are not public, but they use the core REST controllers,
	 * which show published items to anyone. Saved templates are always
	 * published, so require a user who can edit posts to read them. The editor
	 * and the popup output do not need anonymous access.
	 *
	 * The request is matched in two ways, and either one is enough to lock it:
	 *  - by the post type or taxonomy the matched REST controller serves, which
	 *    does not depend on how the URL is written, and
	 *  - by the route, compared case insensitively because WordPress matches
	 *    REST routes without regard to case (/wp/v2/GUTENIFY_TEMPLATE works).
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function restrict_rest_read( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! $this->is_protected_request( $handler, $request ) ) {
			return $response;
		}
		if ( current_user_can( 'edit_posts' ) ) {
			return $response;
		}
		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to do that.' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Names of the post types and taxonomies kept out of the public REST API.
	 *
	 * @return string[]
	 */
	private static function protected_objects() {
		$post_type_prefix = 'gutenify';
		return array(
			$post_type_prefix . '_template',
			$post_type_prefix . '_kit',
			$post_type_prefix . '_template_category',
		);
	}

	/**
	 * Whether a REST request reads one of the protected types, whatever the
	 * letter case of the URL.
	 *
	 * @param array            $handler Route handler.
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private function is_protected_request( $handler, $request ) {
		$objects = self::protected_objects();

		// 1. The post type or taxonomy behind the matched controller.
		$served = $this->get_handler_object( $handler );
		if ( '' !== $served && in_array( $served, $objects, true ) ) {
			return true;
		}

		// 2. The route, case insensitive (core matches routes with the /i flag).
		$quoted = array();
		foreach ( $objects as $object ) {
			$quoted[] = preg_quote( $object, '#' );
		}
		$route   = rawurldecode( (string) $request->get_route() );
		$pattern = '#^/wp/v2/(' . implode( '|', $quoted ) . ')(/|$)#i';
		return 1 === preg_match( $pattern, $route );
	}

	/**
	 * Name of the post type or taxonomy served by the controller of a matched
	 * REST route handler, or an empty string when it is not a core posts,
	 * revisions or terms controller.
	 *
	 * The controllers keep the name in a protected property, so it is read
	 * from inside the controller's own scope.
	 *
	 * @param mixed $handler Route handler.
	 * @return string
	 */
	private function get_handler_object( $handler ) {
		if ( ! is_array( $handler ) || empty( $handler['callback'] ) || ! is_array( $handler['callback'] ) ) {
			return '';
		}
		$controller = reset( $handler['callback'] );
		if ( ! is_object( $controller ) ) {
			return '';
		}
		if ( ! ( $controller instanceof \WP_REST_Posts_Controller )
			&& ! ( $controller instanceof \WP_REST_Terms_Controller )
			&& ! ( $controller instanceof \WP_REST_Revisions_Controller )
			&& ! ( $controller instanceof \WP_REST_Autosaves_Controller )
		) {
			return '';
		}
		$reader = function () {
			foreach ( array( 'post_type', 'parent_post_type', 'taxonomy' ) as $property ) {
				if ( isset( $this->$property ) && is_string( $this->$property ) ) {
					return $this->$property;
				}
			}
			return '';
		};
		$reader = \Closure::bind( $reader, $controller, get_class( $controller ) );
		return (string) $reader();
	}

	/**
	 * Register the custom post types: Template and Template Kit
	 */
	public function add_custom_post_type() {
		$post_type_prefix = 'gutenify';
		register_post_type(
			$post_type_prefix . '_template',
			array(
				'labels'              => array(
					'name'               => _x( 'Templates', 'Post Type General Name' ),
					'singular_name'      => _x( 'Template', 'Post Type Singular Name' ),
					'menu_name'          => __( 'Templates' ),
					'parent_item_colon'  => __( 'Parent Template' ),
					'all_items'          => __( 'Templates' ),
					'view_item'          => __( 'View Template' ),
					'add_new_item'       => __( 'Add New Template' ),
					'add_new'            => __( 'Add New' ),
					'edit_item'          => __( 'Edit Template' ),
					'update_item'        => __( 'Update Template' ),
					'search_items'       => __( 'Search Template' ),
					'not_found'          => __( 'Not Found' ),
					'not_found_in_trash' => __( 'Not found in Trash' ),
				),
				'public'              => false, // true?
				'publicly_queryable'  => false, // true?
				'has_archive'         => false,
				'show_ui'             => true,
				'exclude_from_search' => true,
				'show_in_nav_menus'   => false,
				'rewrite'             => false,
                // phpcs:ignore
                'menu_icon'           => 'dashicons-welcome-view-site',
				'menu_position'       => 91,
				'hierarchical'        => false,
				'show_in_menu'        => true,
				'show_in_admin_bar'   => true,
				'show_in_rest'        => true,
				'taxonomies'          => array(
					$post_type_prefix . '_template_category',
				),
				'capability_type'     => 'post',
				// Templates can appear on every page (popups), so only users who may
				// edit other people's posts (Editors and up) can create or change them.
				'capabilities'        => array(
					'edit_posts'             => 'edit_others_posts',
					'edit_published_posts'   => 'edit_others_posts',
					'publish_posts'          => 'edit_others_posts',
					'delete_posts'           => 'edit_others_posts',
					'delete_published_posts' => 'edit_others_posts',
				),
				'map_meta_cap'        => true,
				'supports'            => array(
					'title',
					'editor',
					'thumbnail',
					'custom-fields',
				),
			)
		);

		register_taxonomy(
			$post_type_prefix . '_template_category',
			$post_type_prefix . '_template',
			array(
				'label'              => esc_html__( 'Categories' ),
				'labels'             => array(
					'menu_name' => esc_html__( 'Categories' ),
				),
				'rewrite'            => false,
				'hierarchical'       => true,
				'publicly_queryable' => false,
				'show_in_nav_menus'  => false,
				'show_in_rest'       => true,
				'show_admin_column'  => true,
			)
		);

		// Register the "Template Kit" custom post type.
		$filter_name = 'gutenify_kit_post_type_args';
		$args        = apply_filters(
			$filter_name,
			array(
				'labels'              => array(
					'name'               => _x( 'Templates Kit', 'Post Type General Name' ),
					'singular_name'      => _x( 'Template  Kit', 'Post Type Singular Name' ),
					'menu_name'          => __( 'Gutenify' ),
					'parent_item_colon'  => __( 'Parent Template Kit' ),
					'all_items'          => __( 'Template Kits' ),
					'view_item'          => __( 'View Template  Kit' ),
					'add_new_item'       => __( 'Add New Template  Kit' ),
					'add_new'            => __( 'Add New' ),
					'edit_item'          => __( 'Edit Template  Kit' ),
					'update_item'        => __( 'Update Template  Kit' ),
					'search_items'       => __( 'Search Template  Kit' ),
					'not_found'          => __( 'Not Found' ),
					'not_found_in_trash' => __( 'Not found in Trash' ),
				),
				'public'              => false, // true?
				'publicly_queryable'  => false, // true?
				'has_archive'         => false,
				'show_ui'             => true,
				'exclude_from_search' => true,
				'show_in_nav_menus'   => false,
				'rewrite'             => false,
				'hierarchical'        => false,
				'show_in_menu'        => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => true,
				'capability_type'     => 'post',
				// Same as Templates: only Editors and up can create or change kits.
				'capabilities'        => array(
					'edit_posts'             => 'edit_others_posts',
					'edit_published_posts'   => 'edit_others_posts',
					'publish_posts'          => 'edit_others_posts',
					'delete_posts'           => 'edit_others_posts',
					'delete_published_posts' => 'edit_others_posts',
				),
				'map_meta_cap'        => true,
				'supports'            => array(
					'title',
					'editor',
					'thumbnail',
				),
			)
		);
		register_post_type( $post_type_prefix . '_kit', $args );
	}
}

// Initialize the Register_Templates_Post_Type class.
new Register_Templates_Post_Type();
