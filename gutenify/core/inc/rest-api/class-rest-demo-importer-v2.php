<?php
namespace gutenify;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rest_Demo_Importer_V2 {
	/**
	 * Class Init.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'add_endpoint' ) );
	}

	/**
	 * Add API Endpoints.
	 *
	 * @return void
	 */
	public static function add_endpoint() {
		$constants                    = Helpers::plugin_constants();
		$plugin_main_slug             = $constants['plugin_main_slug'];
		$plugin_main_function_prefix  = $constants['plugin_main_function_prefix'];
		$plugin_main_base_url         = $constants['plugin_main_base_url'];
		$plugin_main_version          = $constants['plugin_main_version'];
		$plugin_main_post_type_prefix = $constants['plugin_main_post_type_prefix'];

		register_rest_route(
			$plugin_main_slug . '/demo-import/v1',
			'/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'import' ),
				'permission_callback' => array( __CLASS__, 'update_settings_permission' ),
			)
		);

		register_rest_route(
			$plugin_main_slug . '/demo-import/v1',
			'/demos',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_demos' ),
				'permission_callback' => array( __CLASS__, 'update_settings_permission' ),
			)
		);

		register_rest_route(
			$plugin_main_slug . '/demo-import/v1',
			'/demo-content',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_demo_content' ),
				'permission_callback' => array( __CLASS__, 'update_settings_permission' ),
			)
		);

		register_rest_route(
			$plugin_main_slug . '/demo-import/v1',
			'/activate-theme',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'activate_theme' ),
				'permission_callback' => array( __CLASS__, 'switch_theme_permission' ),
			)
		);

		register_rest_route(
			$plugin_main_slug . '/demo-import/v1',
			'/verify-theme-installation',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'verify_theme_installation' ),
				'permission_callback' => array( __CLASS__, 'update_settings_permission' ),
			)
		);
	}

	/**
	 * Get edit options permissions.
	 *
	 * @return bool
	 */
	public static function update_settings_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Permission for switching the active theme.
	 *
	 * Activating a theme is a `switch_themes` action, not a `manage_options` one.
	 *
	 * @return bool
	 */
	public static function switch_theme_permission() {
		return current_user_can( 'switch_themes' );
	}

	public static function import( \WP_REST_Request $req ) {
		$params = (array) $req->get_params();
		$type   = ! empty( $params['type'] ) ? $params['type'] : '';

		if ( empty( $type ) ) {
			wp_send_json(
				array(
					'message' => 'error',
					'reason'  => 'missing required param: type',
				),
				400
			);
		}

		// Sentinel — left as null if no branch matches the type, so we can
		// tell "unknown type" apart from "handler legitimately returned empty".
		$response_data = null;

		if ( in_array( $type, array( 'pages', 'posts', 'navigations', 'plugin_templates' ), true ) ) {
			$response      = self::import_posts( $req );
			$response_data = ! empty( $params['data'] ) ? $response : array( 'success' => true );
		} elseif ( in_array( $type, array( 'template_parts', 'templates' ), true ) ) {
			$response      = self::import_templates( $req );
			$response_data = ! empty( $params['data'] ) ? $response : array( 'success' => true );
		} elseif ( 'plugin_settings' === $type ) {
			$response_data = self::import_plugin_settings( $req );
		} elseif ( 'set_home' === $type || 'wp_settings' === $type ) {
			$response_data = self::import_set_home( $req );
		} elseif ( 'global_styles_settings' === $type ) {
			$response_data = self::import_global_styles_settings( $req );
		} elseif ( 'global_styles' === $type ) {
			$response_data = self::import_global_styles( $req );
		} elseif ( 'global_settings' === $type ) {
			$response_data = self::import_global_settings( $req );
		} elseif ( 'products' === $type ) {
			$response_data = self::import_products( $req );
		} elseif ( 'fix_links' === $type ) {
			$response_data = self::fix_links( $req );
		}

		if ( null === $response_data ) {
			wp_send_json(
				array(
					'message' => 'error',
					'reason'  => 'unknown import type: ' . $type,
				),
				400
			);
		}

		// A handler returning false / [] / 0 means "nothing to do for this
		// step on this site" (e.g. set_home had no matching imported page).
		// That is a successful no-op, not an error — normalize so the JS
		// importer can continue to the next step.
		if ( false === $response_data || 0 === $response_data || array() === $response_data ) {
			$response_data = array(
				'success' => true,
				'noop'    => true,
				'type'    => $type,
			);
		}

		wp_send_json( $response_data );
	}

	public static function import_posts( \WP_REST_Request $req ) {

		$constants                    = Helpers::plugin_constants();
		$plugin_main_slug             = $constants['plugin_main_slug'];
		$plugin_main_post_type_prefix = $constants['plugin_main_post_type_prefix'];

		$types['posts']            = 'post';
		$types['pages']            = 'page';
		$types['navigations']      = 'wp_navigation';
		$types['plugin_templates'] = $plugin_main_post_type_prefix . '_template';

		$params        = (array) $req->get_params();
		$created_posts = array();
		if ( ! empty( $params['data'] ) ) {
			$demo_posts = $params['data'];
			$all_slugs  = array();
			$id_by_slug = array();
			foreach ( $demo_posts as $demo_post ) {
				$demo_post = (array) $demo_post;
				if ( ! empty( $demo_post['post_name'] ) ) {
					$all_slugs[] = sanitize_title( $demo_post['post_name'] );
				}
			}
			foreach ( $demo_posts as $demo_post ) {
				$demo_post          = (array) $demo_post;
				$demo_post['theme'] = ! empty( $params['theme'] ) ? $params['theme'] : '';
				$slug               = ! empty( $demo_post['post_name'] ) ? sanitize_title( $demo_post['post_name'] ) : '';

				// Pages only: do not create a second Shop, Cart, Checkout or My account
				// page next to the ones WooCommerce already made (WordPress would
				// rename the new ones to shop-2, cart-2, ...), and do not create the
				// "-2" copies some demos carry of a page that is also in the data.
				if ( 'pages' === $params['type'] ) {
					$reuse = self::reusable_page_id( $slug, $all_slugs, $id_by_slug );
					if ( $reuse['id'] ) {
						if ( $reuse['update'] ) {
							self::update_existing_page( $reuse['id'], $demo_post );
						}
						$created_posts[ $demo_post['ID'] ] = $reuse['id'];
						if ( $slug ) {
							$id_by_slug[ $slug ] = $reuse['id'];
						}
						continue;
					}
				}

				$post_id                           = self::create_post( $demo_post, $types[ $params['type'] ] );
				$created_posts[ $demo_post['ID'] ] = ( ! is_wp_error( $post_id ) ) ? $post_id : false;
				if ( $slug && ! is_wp_error( $post_id ) ) {
					$id_by_slug[ $slug ] = $post_id;
				}
			}
		}
		return $created_posts;
	}

	/**
	 * Decides whether an imported page should reuse a page that already exists.
	 *
	 * - A demo page named like a WooCommerce system page (shop, cart, checkout,
	 *   my-account) reuses WooCommerce's own page and takes over its content.
	 * - A demo page named "<slug>-<number>" whose "<slug>" page is also in the
	 *   same demo data is a leftover copy: it maps to the page already imported.
	 * - A demo page named sample-page reuses WordPress's default Sample Page.
	 *
	 * @param string   $slug       Demo page slug.
	 * @param string[] $all_slugs  Every page slug in this demo's data.
	 * @param int[]    $id_by_slug New page IDs by slug, for pages created so far.
	 * @return array{id:int,update:bool}
	 */
	private static function reusable_page_id( $slug, $all_slugs, $id_by_slug ) {
		$none = array(
			'id'     => 0,
			'update' => false,
		);
		if ( '' === $slug ) {
			return $none;
		}

		if ( preg_match( '/^(.+)-\d+$/', $slug, $m ) && in_array( $m[1], $all_slugs, true ) && ! empty( $id_by_slug[ $m[1] ] ) ) {
			return array(
				'id'     => (int) $id_by_slug[ $m[1] ],
				'update' => false,
			);
		}

		// WordPress's own default "Sample Page": reuse it instead of adding sample-page-2,
		// and only replace its content while it is still the untouched default.
		if ( 'sample-page' === $slug ) {
			$default = get_page_by_path( 'sample-page' );
			if ( $default && 'publish' === $default->post_status ) {
				return array(
					'id'     => (int) $default->ID,
					'update' => $default->post_modified_gmt === $default->post_date_gmt,
				);
			}
		}

		if ( function_exists( 'wc_get_page_id' ) ) {
			$woo_pages = array(
				'shop'       => 'shop',
				'cart'       => 'cart',
				'checkout'   => 'checkout',
				'my-account' => 'myaccount',
			);
			if ( isset( $woo_pages[ $slug ] ) ) {
				$id = (int) wc_get_page_id( $woo_pages[ $slug ] );
				if ( $id > 0 && 'page' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ) {
					return array(
						'id'     => $id,
						'update' => true,
					);
				}
			}
		}

		return $none;
	}

	/**
	 * Replaces the title and content of an existing page with the demo's, queues
	 * the new content for image download, and leaves the page unflagged so a demo
	 * reset does not delete a WooCommerce system page.
	 *
	 * @param int   $page_id   Existing page ID.
	 * @param array $demo_post Demo page data.
	 * @return void
	 */
	private static function update_existing_page( $page_id, $demo_post ) {
		wp_update_post(
			array(
				'ID'           => $page_id,
				'post_title'   => wp_strip_all_tags( (string) $demo_post['post_title'] ),
				'post_content' => self::clean_demo_content( (string) $demo_post['post_content'] ),
				'post_status'  => 'publish',
			)
		);
		Image_Sideload_Queue::enqueue_post( $page_id );
		Image_Sideload_Queue::trigger_async();
	}

	/**
	 * Host of the demo server (for example demo.gutenify.com).
	 *
	 * @return string
	 */
	private static function demo_host() {
		return (string) wp_parse_url( self::demo_base_url(), PHP_URL_HOST );
	}

	/**
	 * Base URL of the demo server, no trailing slash.
	 *
	 * @return string
	 */
	private static function demo_base_url() {
		$constants = Helpers::plugin_constants();
		$base      = ! empty( $constants['demo_import_base_url'] ) ? $constants['demo_import_base_url'] : 'https://demo.' . $constants['plugin_main_site_domain'];
		return untrailingslashit( $base );
	}

	/**
	 * Final import step: turns links that still point at the demo site into links
	 * to the pages this site now has.
	 *
	 * Imported menus, pages and posts keep absolute URLs such as
	 * https://demo.gutenify.com/<demo>/<theme>/contact/. On a merchant's site those
	 * lead to the live demo, or to a 404. Each one is resolved against this site's
	 * own published pages by slug (with a few aliases such as "faq-page" for "faq"
	 * and "about" for "about-us"), and falls back to the home page so a menu item
	 * never ends on a 404. Media URLs (wp-content) are left alone: the image
	 * download queue handles those.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return array
	 */
	public static function fix_links( \WP_REST_Request $req ) {
		$params    = (array) $req->get_params();
		$constants = Helpers::plugin_constants();
		$demo      = sanitize_title( (string) ( ( isset( $params['theme'] ) ? $params['theme'] : '' ) ) );
		$theme     = wp_get_theme()->get_stylesheet();
		$host      = self::demo_host();
		$flag_key  = '_is_' . $constants['plugin_main_function_prefix'] . '_demo_imported';

		if ( '' === $host ) {
			return array(
				'success' => true,
				'noop'    => true,
			);
		}

		$ids = get_posts(
			array(
				'post_type'   => array( 'wp_navigation', 'page', 'post', 'wp_template', 'wp_template_part' ),
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_key'    => $flag_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		// Pages this import reused (WooCommerce's own) are not flagged, so add them.
		foreach ( array( 'pages', 'posts' ) as $key ) {
			if ( ! empty( $params['importedData'][ $key ] ) ) {
				foreach ( (array) $params['importedData'][ $key ] as $new_id ) {
					if ( absint( $new_id ) ) {
						$ids[] = absint( $new_id );
					}
				}
			}
		}
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );

		$slugs = array();
		foreach ( get_posts(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'numberposts' => -1,
			)
		) as $page ) {
			$slugs[ $page->post_name ] = get_permalink( $page );
		}

		$changed   = 0;
		$rewritten = 0;
		$absolute  = '#https?:(?:\\\\?/){2}' . preg_quote( $host, '#' ) . '((?:\\\\?/[^"\'\s<>)\\\\/]*)*)#i';
		$segments  = array_filter( array( $demo, $theme ), 'strlen' );
		$relative  = $segments
			? '#("url":"|href=")(?:\\\\?/)?((?:' . implode( '|', array_map( 'preg_quote', $segments, array_fill( 0, count( $segments ), '#' ) ) ) . ')(?:\\\\?/[^"]*)?)"#'
			: '';

		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post || '' === (string) $post->post_content ) {
				continue;
			}
			$content = $post->post_content;

			$new = preg_replace_callback(
				$absolute,
				function ( $m ) use ( $slugs, $demo, $theme, &$rewritten ) {
					$escaped = false !== strpos( $m[0], '\\/' );
					$path    = trim( str_replace( '\\/', '/', $m[1] ), '/' );
					$local   = self::localize_demo_path( $path, $slugs, $demo, $theme );
					if ( null === $local ) {
						return $m[0];
					}
					++$rewritten;
					return $escaped ? str_replace( '/', '\\/', $local ) : $local;
				},
				$content
			);
			$new = is_string( $new ) ? $new : $content;

			if ( $relative ) {
				$new2 = preg_replace_callback(
					$relative,
					function ( $m ) use ( $slugs, $demo, $theme, &$rewritten ) {
						$escaped = false !== strpos( $m[2], '\\/' );
						$path    = trim( str_replace( '\\/', '/', $m[2] ), '/' );
						$local   = self::localize_demo_path( $path, $slugs, $demo, $theme );
						if ( null === $local ) {
							return $m[0];
						}
						++$rewritten;
						return $m[1] . ( $escaped ? str_replace( '/', '\\/', $local ) : $local ) . '"';
					},
					$new
				);
				$new  = is_string( $new2 ) ? $new2 : $new;
			}

			if ( $new !== $content ) {
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $post_id,
							'post_content' => $new,
						)
					)
				);
				++$changed;
			}
		}

		return array(
			'success'         => true,
			'posts_checked'   => count( $ids ),
			'posts_changed'   => $changed,
			'links_rewritten' => $rewritten,
		);
	}

	/**
	 * Resolves a path on the demo site to a URL on this site.
	 *
	 * @param string   $path  Path after the demo host, no slashes at the ends. May
	 *                        include a query string or fragment, which is kept when
	 *                        a matching page is found.
	 * @param string[] $slugs Published page permalinks by slug.
	 * @param string   $demo  Demo slug (for example beautyzen-store).
	 * @param string   $theme Active theme slug.
	 * @return string|null Local URL, or null for paths that are not links to pages (files and system paths).
	 */
	private static function localize_demo_path( $path, $slugs, $demo, $theme ) {
		// A query string or fragment is not part of the page's slug.
		$suffix = '';
		if ( preg_match( '/[?#].*$/', $path, $matches ) ) {
			$suffix = $matches[0];
			$path   = substr( $path, 0, -strlen( $suffix ) );
		}

		$not_pages = array( 'wp-content', 'wp-json', 'wp-admin', 'wp-includes' );
		$segs      = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
		while ( $segs && ( $segs[0] === $demo || $segs[0] === $theme ) ) {
			array_shift( $segs );
		}
		if ( ! $segs ) {
			// Keep an anchor on the front page. A query such as ?page_id=12 refers
			// to the demo's own content, so it is dropped.
			return home_url( '/' ) . ( 0 === strpos( $suffix, '#' ) ? $suffix : '' );
		}
		// Files and WordPress system paths are not page links, wherever they sit on
		// the demo server: demos also use images from other demo sites, for example
		// "other-demo/wp-content/uploads/...". Rewriting one of those to a page URL
		// breaks the image before the queue can download it. Page slugs never
		// contain a dot, so a last segment ending in ".ext" is a file.
		if ( array_intersect( $segs, $not_pages ) || preg_match( '/\.[a-z0-9]{2,5}$/i', end( $segs ) ) ) {
			return null;
		}

		$cand = sanitize_title( $segs[0] );
		if ( isset( $slugs[ $cand ] ) ) {
			return self::with_suffix( $slugs[ $cand ], $suffix );
		}
		$bare = preg_replace( '/-page$/', '', $cand );
		if ( isset( $slugs[ $bare ] ) ) {
			return self::with_suffix( $slugs[ $bare ], $suffix );
		}
		foreach ( $slugs as $slug => $url ) {
			// about -> about-us, contact -> contact-us, and the reverse.
			if ( 0 === strpos( $slug, $cand . '-' ) || ( strlen( $slug ) >= 3 && 0 === strpos( $cand, $slug . '-' ) ) ) {
				return self::with_suffix( $url, $suffix );
			}
		}
		if ( in_array( $cand, array( 'shop', 'store', 'products', 'product', 'product-category', 'product-tag' ), true ) && function_exists( 'wc_get_page_permalink' ) ) {
			return self::with_suffix( wc_get_page_permalink( 'shop' ), $suffix );
		}
		if ( in_array( $cand, array( 'blog', 'journal', 'news', 'articles', 'posts', 'category', 'tag' ), true ) ) {
			$posts_page = (int) get_option( 'page_for_posts' );
			if ( $posts_page ) {
				return self::with_suffix( get_permalink( $posts_page ), $suffix );
			}
			if ( isset( $slugs['journal'] ) ) {
				return self::with_suffix( $slugs['journal'], $suffix );
			}
		}
		return home_url( '/' );
	}

	/**
	 * Adds a demo link's query string or fragment to a local URL.
	 *
	 * @param string $url    Local URL, which may already have a query (plain permalinks).
	 * @param string $suffix Empty, or starting with "?" or "#".
	 * @return string
	 */
	private static function with_suffix( $url, $suffix ) {
		if ( 0 === strpos( $suffix, '?' ) && false !== strpos( $url, '?' ) ) {
			$suffix = '&' . substr( $suffix, 1 );
		}
		return $url . $suffix;
	}

	/**
	 * Fetches JSON from a demo site's public WooCommerce Store API.
	 *
	 * @param string $url Endpoint URL.
	 * @return array|null Decoded list, or null when the request or the JSON failed.
	 */
	private static function fetch_store_api( $url ) {
		$response = wp_remote_get( $url, array( 'timeout' => 20 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Imports the demo's sample products, categories and tags.
	 *
	 * Demo data carries no products, so they are read from the demo site's public
	 * WooCommerce Store API. Products are created straight away; their images are
	 * downloaded afterwards by the background queue (see Image_Sideload_Queue), so
	 * this request stays fast. Variable products are imported as simple products at
	 * their listed price. Nothing is imported when WooCommerce is inactive, when the
	 * store already has products of its own, or when the sample products are already
	 * there, so running an import twice does not duplicate them.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return array
	 */
	private static function import_products( \WP_REST_Request $req ) {
		$noop = function ( $reason ) {
			return array(
				'success' => true,
				'noop'    => true,
				'reason'  => $reason,
			);
		};
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Product_Simple' ) ) {
			return $noop( 'WooCommerce is not active' );
		}

		$params    = (array) $req->get_params();
		$demo      = sanitize_title( (string) ( ( isset( $params['theme'] ) ? $params['theme'] : '' ) ) );
		$constants = Helpers::plugin_constants();
		$prefix    = $constants['plugin_main_function_prefix'];
		$flag_key  = '_is_' . $prefix . '_demo_imported';
		if ( '' === $demo ) {
			return $noop( 'no demo name' );
		}

		$statuses = array( 'publish', 'draft', 'pending', 'private' );
		$own      = get_posts(
			array(
				'post_type'   => 'product',
				'post_status' => $statuses,
				'numberposts' => 1,
				'fields'      => 'ids',
				'meta_query'  => array(
					array(
						'key'     => $flag_key,
						'compare' => 'NOT EXISTS',
					),
				), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
		if ( $own ) {
			return $noop( 'the store already has its own products' );
		}
		$already = get_posts(
			array(
				'post_type'   => 'product',
				'post_status' => $statuses,
				'numberposts' => 1,
				'fields'      => 'ids',
				'meta_key'    => $flag_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		if ( $already ) {
			return $noop( 'the sample products are already imported' );
		}

		$base     = self::demo_base_url() . '/' . $demo . '/wp-json/wc/store/v1';
		$products = array();
		for ( $page = 1; $page <= 5; $page++ ) {
			$batch = self::fetch_store_api( $base . '/products?per_page=100&page=' . $page );
			if ( ! $batch ) {
				break;
			}
			$products = array_merge( $products, $batch );
			if ( count( $batch ) < 100 ) {
				break;
			}
		}
		if ( ! $products ) {
			return $noop( 'the demo has no products' );
		}

		// The demo's featured products. Home sections such as "Feature
		// Products" query featured items, so without this flag they render empty.
		$featured_ids = array();
		$featured     = self::fetch_store_api( $base . '/products?featured=true&per_page=100' );
		foreach ( is_array( $featured ) ? $featured : array() as $featured_item ) {
			if ( isset( $featured_item['id'] ) ) {
				$featured_ids[ (int) $featured_item['id'] ] = true;
			}
		}

		// Categories first, parents before children.
		$term_by_demo_id = array();
		$cats            = self::fetch_store_api( $base . '/products/categories?per_page=100' );
		$cats            = is_array( $cats ) ? $cats : array();
		for ( $pass = 0; $pass < 4 && $cats; $pass++ ) {
			foreach ( $cats as $i => $cat ) {
				$parent_demo = (int) ( ( isset( $cat['parent'] ) ? $cat['parent'] : 0 ) );
				if ( $parent_demo && ! isset( $term_by_demo_id[ $parent_demo ] ) ) {
					continue;
				}
				$slug = sanitize_title( (string) ( ( isset( $cat['slug'] ) ? $cat['slug'] : '' ) ) );
				$term = $slug ? term_exists( $slug, 'product_cat' ) : null;
				if ( ! $term ) {
					$term = wp_insert_term(
						wp_strip_all_tags( html_entity_decode( (string) $cat['name'] ) ),
						'product_cat',
						array(
							'slug'   => $slug,
							'parent' => $parent_demo ? $term_by_demo_id[ $parent_demo ] : 0,
						)
					);
				}
				if ( ! is_wp_error( $term ) ) {
					$term_by_demo_id[ (int) $cat['id'] ] = (int) ( is_array( $term ) ? $term['term_id'] : $term );
				}
				unset( $cats[ $i ] );
			}
		}

		$created = 0;
		foreach ( $products as $item ) {
			$minor   = (int) ( ( isset( $item['prices']['currency_minor_unit'] ) ? $item['prices']['currency_minor_unit'] : 2 ) );
			$divisor = pow( 10, $minor );
			$regular = isset( $item['prices']['regular_price'] ) && '' !== $item['prices']['regular_price'] ? (float) $item['prices']['regular_price'] / $divisor : (float) ( ( isset( $item['prices']['price'] ) ? $item['prices']['price'] : 0 ) ) / $divisor;
			$sale    = ! empty( $item['on_sale'] ) && isset( $item['prices']['sale_price'] ) && '' !== $item['prices']['sale_price'] ? (float) $item['prices']['sale_price'] / $divisor : null;

			$product = new \WC_Product_Simple();
			$product->set_name( wp_strip_all_tags( html_entity_decode( (string) $item['name'] ) ) );
			$product->set_slug( sanitize_title( (string) ( ( isset( $item['slug'] ) ? $item['slug'] : '' ) ) ) );
			$product->set_status( 'publish' );
			$product->set_catalog_visibility( 'visible' );
			$product->set_description( wp_kses_post( (string) ( ( isset( $item['description'] ) ? $item['description'] : '' ) ) ) );
			$product->set_short_description( wp_kses_post( (string) ( ( isset( $item['short_description'] ) ? $item['short_description'] : '' ) ) ) );
			$product->set_regular_price( wc_format_decimal( $regular, $minor ) );
			if ( null !== $sale && $sale < $regular ) {
				$product->set_sale_price( wc_format_decimal( $sale, $minor ) );
			}
			$product->set_stock_status( ! empty( $item['is_in_stock'] ) ? 'instock' : 'outofstock' );
			if ( isset( $item['id'], $featured_ids[ (int) $item['id'] ] ) ) {
				$product->set_featured( true );
			}

			$cat_ids = array();
			foreach ( (array) ( ( isset( $item['categories'] ) ? $item['categories'] : array() ) ) as $cat ) {
				if ( isset( $term_by_demo_id[ (int) $cat['id'] ] ) ) {
					$cat_ids[] = $term_by_demo_id[ (int) $cat['id'] ];
				}
			}
			$product->set_category_ids( $cat_ids );

			$tag_ids = array();
			foreach ( (array) ( ( isset( $item['tags'] ) ? $item['tags'] : array() ) ) as $tag ) {
				$t = term_exists( sanitize_title( (string) $tag['slug'] ), 'product_tag' );
				if ( ! $t ) {
					$t = wp_insert_term( wp_strip_all_tags( html_entity_decode( (string) $tag['name'] ) ), 'product_tag', array( 'slug' => sanitize_title( (string) $tag['slug'] ) ) );
				}
				if ( ! is_wp_error( $t ) ) {
					$tag_ids[] = (int) ( is_array( $t ) ? $t['term_id'] : $t );
				}
			}
			$product->set_tag_ids( $tag_ids );

			try {
				$product_id = $product->save();
			} catch ( \Exception $e ) {
				continue;
			}
			if ( ! $product_id ) {
				continue;
			}
			++$created;
			update_post_meta( $product_id, $flag_key, true );

			$images = array();
			foreach ( (array) ( ( isset( $item['images'] ) ? $item['images'] : array() ) ) as $image ) {
				if ( ! empty( $image['src'] ) ) {
					$images[] = array(
						'src' => esc_url_raw( $image['src'] ),
						'alt' => sanitize_text_field( (string) ( ( isset( $image['alt'] ) ? $image['alt'] : '' ) ) ),
					);
				}
			}
			if ( $images ) {
				update_post_meta( $product_id, Image_Sideload_Queue::product_images_key(), $images );
				Image_Sideload_Queue::enqueue_post( $product_id );
			}
		}
		Image_Sideload_Queue::trigger_async();

		return array(
			'success'    => true,
			'products'   => $created,
			'categories' => count( $term_by_demo_id ),
		);
	}

	private static function import_set_home( \WP_REST_Request $req ) {
		$params = (array) $req->get_params();
		if ( ! empty( $params['data']['page_on_front'] ) && ! empty( $params['importedData']['pages'][ $params['data']['page_on_front'] ] ) ) {
			$page_id = $params['importedData']['pages'][ $params['data']['page_on_front'] ];
			update_option( 'page_on_front', $page_id );
			update_option( 'show_on_front', 'page' );
			return true;
		}
		return false;
	}

	private static function import_plugin_settings( \WP_REST_Request $req ) {

		$constants                    = Helpers::plugin_constants();
		$plugin_main_slug             = $constants['plugin_main_slug'];
		$plugin_main_function_prefix  = $constants['plugin_main_function_prefix'];
		$plugin_main_post_type_prefix = $constants['plugin_main_post_type_prefix'];

		$params = (array) $req->get_params();
		if ( ! empty( $params['data']['plugin_settings'] ) ) {
			$new_settings = (array) $params['data']['plugin_settings'];
			// Same rule as the settings route: the global code boxes are printed
			// raw on every page, so they need unfiltered_html.
			if ( ! current_user_can( 'unfiltered_html' ) ) {
				unset( $new_settings['global_header_code'], $new_settings['global_body_open_code'], $new_settings['global_footer_code'] );
			}
			gutenify_update_settings( $new_settings );
		}
		if ( ! empty( $params['data']['plugin_site_options'] ) ) {
			$options         = (array) $params['data']['plugin_site_options'];
			$current_options = get_option( $plugin_main_function_prefix . '_site_options', array() );
			$current_options = ! empty( $current_options ) ? $current_options : array();
			$merged_options  = array_merge( $current_options, $options );
			update_option( $plugin_main_function_prefix . '_site_options', $merged_options );
		}

		// Global CSS needs edit_css, as in the settings route.
		$can_edit_css = current_user_can( 'edit_css' );

		if ( $can_edit_css && ! empty( $params['data']['plugin_admin_global_style'] ) ) {
			update_option( $plugin_main_function_prefix . '_admin_global_style', wp_strip_all_tags( $params['data']['plugin_admin_global_style'] ) );
		}

		if ( $can_edit_css && ! empty( $params['data']['plugin_global_style'] ) ) {
			update_option( $plugin_main_function_prefix . '_global_style', wp_strip_all_tags( $params['data']['plugin_global_style'] ) );
		}
		return true;
	}

	public static function import_global_styles_settings( \WP_REST_Request $req ) {
		$post_id   = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$post_data = false;
		$params    = (array) $req->get_params();
		if ( ! empty( $params['data'] ) ) {
			$data = self::normalize_request_data( $params['data'] );

			// Move the demo's "theme" fontFamilies into "custom" so the
			// font references in the imported styles still resolve. We
			// can't keep them in the "theme" bucket because that gets
			// populated at runtime from the active theme's theme.json.
			if ( ! empty( $data['settings'] ) ) {
				$data['settings'] = self::merge_demo_theme_fonts_into_custom( $data['settings'] );
			}
			$settings = ! empty( $data['settings'] ) ? $data['settings'] : array();
			$styles   = ! empty( $data['styles'] ) ? $data['styles'] : array();
			gutenify_update_global_styles( $settings, $styles );
		}

		return true;
	}

	/**
	 * Normalizes the `data` field of an import request so handlers can treat
	 * it uniformly as a PHP array regardless of how the demo source
	 * serialized it.
	 *
	 * - If the demo ships the payload as a JSON-encoded string, we decode it.
	 * - If it ships as a plain object/array, we cast through array.
	 * - Returns an empty array on null/empty so callers can short-circuit
	 *   via `! empty(...)` safely.
	 */
	private static function normalize_request_data( $raw ) {
		if ( null === $raw || '' === $raw ) {
			return array();
		}
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
				return array();
			}
			return (array) $decoded;
		}
		return (array) $raw;
	}

	/**
	 * Converts the demo's `settings.typography.fontFamilies.theme` entries
	 * into `settings.typography.fontFamilies.custom` entries, deduping by
	 * slug against any custom fonts already in the payload.
	 *
	 * The `theme` bucket is owned by the active theme's theme.json at
	 * runtime, so anything we write there gets clobbered. Moving the demo's
	 * theme-registered fonts into `custom` preserves them as user-defined
	 * fonts, which makes the imported style references (e.g. `var(--wp--
	 * preset--font-family--inter)`) still resolve.
	 *
	 * Note: actual font FILES (woff2, etc.) are not transferred. A `theme`
	 * font's `src` is normally supplied by the *demo* site's own theme.json
	 * at export time, not carried in this payload — so once moved into
	 * `custom` (which WP_Font_Face requires to be self-sufficient) it often
	 * has no usable `src` at all. Passing that straight to
	 * WP_Theme_JSON/WP_Font_Face trips a core `_doing_it_wrong()` notice on
	 * every `wp_head` ("Font src must be a non-empty string or an array of
	 * strings") and can corrupt the stored global-styles JSON on save. Every
	 * fontFace we keep is filtered down to entries with a real `src` first;
	 * a family left with none keeps its name (harmless as a plain font
	 * fallback) but drops `fontFace` entirely rather than passing through a
	 * value core will reject at print time.
	 */
	private static function merge_demo_theme_fonts_into_custom( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}
		$theme_fonts = isset( $settings['typography']['fontFamilies']['theme'] )
			? $settings['typography']['fontFamilies']['theme']
			: array();

		$custom_fonts = isset( $settings['typography']['fontFamilies']['custom'] )
			? (array) $settings['typography']['fontFamilies']['custom']
			: array();

		if ( empty( $theme_fonts ) && empty( $custom_fonts ) ) {
			return $settings;
		}

		// Demo payloads can ship broken fontFace/src data in EITHER bucket —
		// not just fonts moved here from `theme` below. Seen in practice: a
		// demo's `custom` bucket already contained Oswald/Playfair Display
		// entries with no `src` at all (patterns-only fonts the demo relies
		// on, apparently never meant to carry local font files). Sanitize
		// every entry we keep, regardless of which bucket it started in.
		foreach ( $custom_fonts as $key => $font ) {
			$custom_fonts[ $key ] = self::drop_unusable_font_faces( (array) $font );
		}

		// Slugs already in custom take precedence — don't duplicate them.
		$seen_slugs = array();
		foreach ( $custom_fonts as $font ) {
			if ( ! empty( $font['slug'] ) ) {
				$seen_slugs[] = $font['slug'];
			}
		}

		foreach ( (array) $theme_fonts as $font ) {
			$font = self::drop_unusable_font_faces( (array) $font );
			$slug = ! empty( $font['slug'] ) ? $font['slug'] : '';
			if ( empty( $slug ) || in_array( $slug, $seen_slugs, true ) ) {
				continue;
			}
			$custom_fonts[] = $font;
			$seen_slugs[]   = $slug;
		}

		unset( $settings['typography']['fontFamilies']['theme'] );
		if ( ! empty( $custom_fonts ) ) {
			$settings['typography']['fontFamilies']['custom'] = array_values( $custom_fonts );
		}
		return $settings;
	}

	/**
	 * Strips any `fontFace` entry that has no usable `src` from a font
	 * family definition, and drops the `fontFace` key entirely if nothing
	 * survives. WP_Font_Face::validate_font_face_declarations() requires
	 * `src` to be a non-empty string or array of strings — anything else
	 * (missing, null, empty array/string) trips a core `_doing_it_wrong()`
	 * notice on every `wp_head`. A family with no `fontFace` at all is
	 * still valid (it just renders as a plain named font-family fallback).
	 *
	 * @param array $font A single font-family definition.
	 * @return array The same definition with unusable fontFace entries removed.
	 */
	private static function drop_unusable_font_faces( $font ) {
		if ( empty( $font['fontFace'] ) || ! is_array( $font['fontFace'] ) ) {
			return $font;
		}

		$usable = array();
		foreach ( $font['fontFace'] as $face ) {
			$face = (array) $face;
			$src  = isset( $face['src'] ) ? $face['src'] : null;

			if ( is_string( $src ) && '' !== $src ) {
				$usable[] = $face;
				continue;
			}
			if ( is_array( $src ) ) {
				$src = array_values( array_filter( $src, 'is_string' ) );
				$src = array_values( array_filter( $src, 'strlen' ) );
				if ( ! empty( $src ) ) {
					$face['src'] = $src;
					$usable[]    = $face;
				}
			}
		}

		if ( empty( $usable ) ) {
			unset( $font['fontFace'] );
		} else {
			$font['fontFace'] = $usable;
		}

		return $font;
	}

	public static function import_global_styles( \WP_REST_Request $req ) {
		$params = (array) $req->get_params();
		if ( empty( $params['data'] ) ) {
			return true;
		}

		$styles = self::normalize_request_data( $params['data'] );

		// If the demo ships `global_styles` as a wrapped `{settings, styles}`
		// envelope (same shape as global_styles_settings), unwrap so we only
		// keep the inner styles subtree here.
		if ( isset( $styles['styles'] ) && ! isset( $styles[0] ) ) {
			$styles = (array) $styles['styles'];
		}

		// Preserve the user's existing settings so we only update the
		// `styles` subtree of the user-global-styles post. Going through the
		// REST controller ensures WP_Theme_JSON_Resolver's static + object
		// caches are invalidated — direct wp_update_post() leaves them
		// stale and the site keeps rendering the old resolved theme.json.
		$existing_settings = self::get_user_global_styles_field( 'settings' );

		gutenify_update_global_styles( $existing_settings, $styles );
		return true;
	}

	/**
	 * Reads the named subtree (`settings` or `styles`) out of the current
	 * user_global_styles post's JSON content. Used so the per-subtree
	 * handlers (import_global_styles, import_global_settings) can hand the
	 * untouched complement back to the REST controller, keeping the unwritten
	 * subtree intact.
	 */
	private static function get_user_global_styles_field( $field ) {
		$post_id = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		if ( empty( $post_id ) ) {
			return array();
		}
		$post = get_post( $post_id, ARRAY_A );
		if ( empty( $post['post_content'] ) ) {
			return array();
		}
		$decoded = json_decode( $post['post_content'], true );
		if ( ! is_array( $decoded ) || empty( $decoded[ $field ] ) ) {
			return array();
		}
		return (array) $decoded[ $field ];
	}

	/**
	 * Replaces the `settings` subtree of the user global-styles post with the
	 * demo's settings payload. Mirrors import_global_styles() but for the
	 * `settings` key instead of `styles`. Top-level replace, NOT a deep merge —
	 * the demo's settings overwrite the user's existing settings wholesale.
	 *
	 * Demo `typography.fontFamilies.theme` entries are moved into `custom`
	 * via merge_demo_theme_fonts_into_custom() so they survive (the `theme`
	 * bucket is owned by the active theme at runtime).
	 */
	public static function import_global_settings( \WP_REST_Request $req ) {
		$params = (array) $req->get_params();
		if ( empty( $params['data'] ) ) {
			return true;
		}

		$settings = self::normalize_request_data( $params['data'] );

		// If the demo ships `global_settings` as a wrapped `{settings,
		// styles}` envelope, unwrap to just the settings subtree.
		if ( isset( $settings['settings'] ) && ! isset( $settings[0] ) ) {
			$settings = (array) $settings['settings'];
		}
		$settings = self::merge_demo_theme_fonts_into_custom( $settings );

		// Preserve the user's existing styles so we only update the
		// `settings` subtree. See note in import_global_styles() for why
		// we go through the REST controller path.
		$existing_styles = self::get_user_global_styles_field( 'styles' );

		gutenify_update_global_styles( $settings, $existing_styles );
		return true;
	}

	private static function replace_navigation( $navs, $content ) {
		if ( ! empty( $navs ) ) {
			$theme = wp_get_theme()->get_stylesheet();
			foreach ( $navs as $old_key => $id ) {
				// replace id.
				$pattern = '/<!--[ \t]+wp:navigation[ \t]+{.*"ref":' . absint( $old_key ) . ',/m';
				$content = preg_replace( $pattern, '<!-- wp:navigation {"ref":' . absint( $id ) . ',', $content );
			}
		}

		return $content;
	}

	/**
	 * Rewrites `"theme":"<old_theme>"` references in a template/template-part's
	 * content to the active theme's stylesheet slug.
	 *
	 * `$old_theme` comes straight from demo data and isn't guaranteed to be a
	 * clean theme slug — seen in practice: a WooCommerce-provided template
	 * part tagged `"theme":"woocommerce/woocommerce"` (a plugin basename, not
	 * a theme slug). The `/` in that value broke the regex delimiter here,
	 * `preg_replace()` returned null on the bad pattern, and the null then
	 * silently became that item's entire `post_content` — the imported
	 * template part existed but rendered as nothing. `preg_quote()` neutralizes
	 * any regex-special characters in `$old_theme`; if `$content` was already
	 * null before this runs, `strval()` is a safe no-op replace target rather
	 * than propagating the null further into `create_post()` -> `wp_kses_post()`.
	 */
	private static function replace_theme_name( $old_theme, $content ) {
		$theme   = wp_get_theme()->get_stylesheet();
		$pattern = '/"theme":"' . preg_quote( (string) $old_theme, '/' ) . '"/m';
		$content = preg_replace( $pattern, '"theme":"' . $theme . '"', (string) $content );

		return $content;
	}

	public static function import_templates( \WP_REST_Request $req ) {
		$params = (array) $req->get_params();
		$data   = array();
		if ( ! empty( $params['data'] ) ) {
			$posts = $params['data'];
			foreach ( $posts as $post ) {
				$post = (array) $post;
				// This step only creates templates and template parts.
				if ( empty( $post['type'] ) || ! in_array( $post['type'], array( 'wp_template', 'wp_template_part' ), true ) ) {
					continue;
				}
				$content = $post['content'];
				if ( ! empty( $params['importedData']['navigations'] ) ) {
					$content = self::replace_navigation( $params['importedData']['navigations'], $post['content'] );
				}

				$post_data = array();

				if ( ! empty( $post['theme'] ) ) {
					$content = self::replace_theme_name( $post['theme'], $content );
				}
				$post_data['theme']        = ! empty( $params['theme'] ) ? $params['theme'] : '';
				$post_data['post_title']   = $post['title'];
				$post_data['post_content'] = $content;
				$post_data['area']         = $post['area'];
				$post_data['post_name']    = $post['slug'];
				$post_id                   = self::create_post( $post_data, $post['type'] );
				$data[ $post['wp_id'] ]    = ( ! is_wp_error( $post_id ) ) ? $post_id : false;
			}
		}
		if ( empty( $data ) ) {
			wp_send_json( array(), 404 );
		}
		wp_send_json( $data );
	}

	/**
	 * Sanitise demo content before it is saved.
	 *
	 * wp_kses_post() removes <style> tags and keeps their text, which prints
	 * block CSS (for example the Quick View popup width rule) as visible text on
	 * every product card. WordPress itself skips this filter for users who have
	 * the unfiltered_html capability, which includes administrators on a
	 * normal site, so do the same here. Everyone else keeps the sanitising.
	 *
	 * @param string $content Demo post content.
	 * @return string
	 */
	private static function clean_demo_content( $content ) {
		return current_user_can( 'unfiltered_html' ) ? $content : wp_kses_post( $content );
	}

	private static function create_post( $data, $type = 'post' ) {
		$constants                    = Helpers::plugin_constants();
		$plugin_main_slug             = $constants['plugin_main_slug'];
		$plugin_main_function_prefix  = $constants['plugin_main_function_prefix'];
		$plugin_main_post_type_prefix = $constants['plugin_main_post_type_prefix'];

		$theme   = wp_get_theme()->get_stylesheet();
		$data    = (array) $data;
		$content = $data['post_content'];
		if ( in_array( $type, array( 'wp_navigation' ) ) ) {
			$old_theme = ! empty( $data['theme'] ) ? $data['theme'] : '';
			$content   = str_replace( '/' . $old_theme . '/', '/', $data['post_content'] );
		}

		// Create post object.
		$my_post = array(
			'post_title'   => wp_strip_all_tags( $data['post_title'] ),
			'post_content' => self::clean_demo_content( $content ),
			'post_status'  => 'publish',
			'post_type'    => $type,
		);

		if ( ! empty( $data['post_name'] ) ) {
			$my_post['post_name'] = $data['post_name'];
		}

		if ( in_array( $type, array( 'wp_template_part', 'wp_template' ) ) ) {
			$my_post['tax_input'] = array(
				'wp_theme' => $theme,
			);
			if ( ! empty( $data['area'] ) ) {
				$my_post['tax_input']['wp_template_part_area'] = _filter_block_template_part_area( $data['area'] );
			}
		}

		// Insert the post into the database.
		$post_id = wp_insert_post( $my_post );
		if ( ! is_wp_error( $post_id ) ) {
			if ( in_array( $type, array( 'post', 'page', $plugin_main_post_type_prefix . '_template' ), true ) ) {
				if ( ! empty( $data['_meta_data'] ) ) {
					foreach ( $data['_meta_data'] as $meta_key => $meta ) {
						$meta_key = sanitize_key( $meta_key );
						$meta     = is_array( $meta ) ? array_map( 'sanitize_text_field', $meta ) : sanitize_text_field( $meta );
						update_post_meta( $post_id, $meta_key, $meta );
					}
				}
			}

			update_post_meta( $post_id, '_is_' . $plugin_main_function_prefix . '_demo_imported', true );
			update_post_meta( $post_id, '_' . $plugin_main_function_prefix . '_demo_imported_data', $data );

			// A sample post's featured image arrives as its own key, not in the
			// content or _meta_data. Remember it before the post is queued below,
			// so the background pass downloads it and sets the thumbnail.
			if ( 'post' === $type ) {
				self::remember_featured_image( $post_id, $data );
			}

			// Demo content still references the remote demo site's own media
			// (uploads on its own domain, offloaded to S3/CDN, or a theme's
			// own bundled assets). Queue this post for the background
			// sideload pass (see Image_Sideload_Queue) instead of blocking
			// this request on downloading them now — nav content never has
			// images worth queuing.
			//
			// The trigger fires here, inline, rather than from import()'s
			// caller: import_templates() ends in wp_send_json(), which
			// terminates the request immediately, so any code after its
			// call site in import() never runs. Firing once per created
			// post is cheap (a near-zero-timeout non-blocking request) and
			// safe to repeat — the queue worker's own lock skips a run if
			// one is already in flight.
			if ( 'wp_navigation' !== $type ) {
				Image_Sideload_Queue::enqueue_post( $post_id );
				Image_Sideload_Queue::trigger_async();
			}
			// if ( ! empty( $data['area'] ) ) {
			// $result = wp_set_post_terms( $post_id, 'wp_template_part_area', _filter_block_template_part_area( $data['area'] ) );
			// error_log( print_r( $result, true ) );
		}

		// $result = wp_set_post_terms( $post_id, 'wp_theme', $theme );
		// error_log( print_r( $result, true ) );
		// }
		// }
		return $post_id;
	}

	/**
	 * Stores a demo post's featured image so Image_Sideload_Queue can download it.
	 * Does nothing when the demo data has no usable image: posts without a
	 * featured image, and demo servers that do not send the key.
	 *
	 * @param int   $post_id Imported post ID.
	 * @param array $data    Demo post data; `featured_image` is an array or object
	 *                       with `src` and `alt`.
	 * @return void
	 */
	private static function remember_featured_image( $post_id, $data ) {
		if ( empty( $data['featured_image'] ) ) {
			return;
		}

		$image = (array) $data['featured_image'];
		$src   = isset( $image['src'] ) && is_string( $image['src'] ) ? trim( $image['src'] ) : '';
		if ( ! preg_match( '#^https?://#i', $src ) ) {
			return;
		}

		$src = esc_url_raw( $src, array( 'http', 'https' ) );
		if ( ! wp_parse_url( $src, PHP_URL_HOST ) ) {
			return;
		}

		$alt = isset( $image['alt'] ) && is_string( $image['alt'] ) ? sanitize_text_field( $image['alt'] ) : '';

		update_post_meta(
			$post_id,
			Image_Sideload_Queue::featured_image_key(),
			wp_slash(
				array(
					'src' => $src,
					'alt' => $alt,
				)
			)
		);
	}

	/**
	 * Get all demos.
	 *
	 * Cached for a day, same as this class's sibling `get_demo_categories()`
	 * in class-rest.php — without this, every visit to the demo-importer
	 * page hit the remote API fresh. The cache stores the raw (pre theme-
	 * filter) list + pagination headers, keyed by the request URL (which
	 * already varies by the theme_category filter); the requires_active_theme
	 * filter below is applied AFTER the cache read, not before, so a change
	 * of active theme is reflected immediately rather than waiting out the
	 * cache lifetime.
	 *
	 * @param \WP_REST_Request|null $request Optional; supports `force=true` to bypass the cache.
	 * @return \WP_REST_Response
	 */
	public static function get_demos( $request = null ) {
		$constants                   = Helpers::plugin_constants();
		$plugin_main_slug            = $constants['plugin_main_slug'];
		$plugin_main_function_prefix = $constants['plugin_main_function_prefix'];
		$plugin_main_site_domain     = $constants['plugin_main_site_domain'];
		$demo_import_base_url        = ! empty( $constants['demo_import_base_url'] ) ? $constants['demo_import_base_url'] : 'https://demo.' . $plugin_main_site_domain;

		$filters = array(
			'posts_per_page' => -1,
		);
		if ( ! empty( $constants['demo_importer']['api_filters']['theme_category'] ) ) {
			$filters['theme_category'] = $constants['demo_importer']['api_filters']['theme_category'];
		}
		$url = add_query_arg( $filters, $demo_import_base_url . '/wp-json/liger/v1/demos' );

		$options   = $request instanceof \WP_REST_Request ? (array) $request->get_params() : array();
		$cache_key = 'gutenify_demos_' . md5( $url );
		$cached    = ( empty( $options['force'] ) || 'false' === $options['force'] ) ? get_transient( $cache_key ) : false;

		if ( is_array( $cached ) && isset( $cached['json'], $cached['total_pages'], $cached['total_posts'] ) ) {
			$json        = $cached['json'];
			$total_pages = $cached['total_pages'];
			$total_posts = $cached['total_posts'];
		} else {
			$json_data = wp_remote_get(
				$url,
				array(
					'timeout' => 10,
					'headers' => array(
						// Hyphen, not underscore: the host drops underscore-named headers before PHP.
						// WordPress normalizes it to liger_hkey for the demo site's permission check.
						'liger-hkey' => 'sskdfjks3qw4sdfjs',
					),
				)
			);

			// wp_remote_get() returns a WP_Error (not a response array) on a
			// connection failure/timeout — reading `$json_data['body']` on that
			// is a fatal "Cannot use object of type WP_Error as array", which
			// the try/catch below never actually caught (that's a PHP Error,
			// not an Exception). Guard here instead of relying on the catch.
			if ( is_wp_error( $json_data ) ) {
				$response = new \WP_REST_Response( array() );
				$response->header( 'X-Total-Pages', 0 );
				$response->header( 'X-Total-Posts', 0 );
				return $response;
			}

			// Don't parse or cache an error reply: caching a 401/5xx body would
			// keep the demo list broken for a full day after the server recovers.
			if ( 200 !== (int) wp_remote_retrieve_response_code( $json_data ) ) {
				$response = new \WP_REST_Response( array() );
				$response->header( 'X-Total-Pages', 0 );
				$response->header( 'X-Total-Posts', 0 );
				return $response;
			}

			$total_pages = ! empty( $json_data['headers']['x-total-pages'] ) ? absint( $json_data['headers']['x-total-pages'] ) : 0;
			$total_posts = ! empty( $json_data['headers']['x-total-posts'] ) ? absint( $json_data['headers']['x-total-posts'] ) : 0;

			try {
				$json = json_decode( $json_data['body'] );
				$json = ! empty( $json ) ? $json : array();
			} catch ( Exception $ex ) {
				$json = array();
			}

			set_transient(
				$cache_key,
				array(
					'json'        => $json,
					'total_pages' => $total_pages,
					'total_posts' => $total_posts,
				),
				DAY_IN_SECONDS
			);
		}

		// Demos flagged requires_active_theme only list when their tagged
		// theme (template_theme) matches this site's actual active theme.
		// Demos without the flag are unaffected.
		if ( ! empty( $json ) ) {
			$active_theme_slug = get_stylesheet();
			$json              = array_values(
				array_filter(
					(array) $json,
					function ( $demo ) use ( $active_theme_slug ) {
						if ( empty( $demo->requires_active_theme ) ) {
							return true;
						}
						foreach ( (array) $demo->template_theme as $term ) {
							if ( ! empty( $term->slug ) && $term->slug === $active_theme_slug ) {
								return true;
							}
						}
						return false;
					}
				)
			);
		}

		// wp_send_json( $json );
		// Create the response object
		$response = new \WP_REST_Response( $json );

		// Add a custom header
		$response->header( 'X-Total-Pages', $total_pages );
		$response->header( 'X-Total-Posts', $total_posts );

		return $response;
	}

	public static function get_demo_content( $request ) {
		$constants                   = Helpers::plugin_constants();
		$plugin_main_slug            = $constants['plugin_main_slug'];
		$plugin_main_function_prefix = $constants['plugin_main_function_prefix'];
		$plugin_main_site_domain     = $constants['plugin_main_site_domain'];
		$demo_import_base_url        = ! empty( $constants['demo_import_base_url'] ) ? $constants['demo_import_base_url'] : 'https://demo.' . $plugin_main_site_domain;

		$params = (array) $request->get_params();
		$name   = ! empty( $params['name'] ) ? $params['name'] : '';
		$json   = array();
		if ( ! empty( $name ) ) {
			$json_data = wp_remote_get(
				$demo_import_base_url . '/' . sanitize_title( $name ) . '/wp-json/liger/v1/demo-content',
				array(
					'timeout' => 10,
					'headers' => array(
						// Hyphen, not underscore: the host drops underscore-named headers before PHP.
						// WordPress normalizes it to liger_hkey for the demo site's permission check.
						'liger-hkey' => 'sskdfjks3qw4sdfjs',
					),
				)
			);
			// Same WP_Error guard as get_demos() above — wp_remote_get()
			// returning a WP_Error on failure means `$json_data['body']`
			// would otherwise fatal instead of falling through to an empty
			// result.
			if ( is_wp_error( $json_data ) ) {
				return new \WP_Error(
					'demo_content_unreachable',
					__( 'Could not reach the starter templates server. Please try again later.', 'gutenify' ),
					array( 'status' => 502 )
				);
			}

			// A non-200 reply (e.g. 401 rest_forbidden) still has a JSON body.
			// Passing it through made the importer treat the error object as
			// real demo content and report a successful, empty import.
			$remote_status = (int) wp_remote_retrieve_response_code( $json_data );
			if ( 200 !== $remote_status ) {
				return new \WP_Error(
					'demo_content_unavailable',
					sprintf(
						/* translators: %d: HTTP status code returned by the starter templates server. */
						__( 'The starter templates server could not provide this starter template (HTTP %d).', 'gutenify' ),
						$remote_status
					),
					array( 'status' => 502 )
				);
			}

			$json = json_decode( wp_remote_retrieve_body( $json_data ) );
			$json = ! empty( $json ) ? $json : array();
		}
		wp_send_json( $json );
	}

	public static function activate_theme( \WP_REST_Request $req ) {
		$params = (array) $req->get_params();
		$result = false;
		if ( ! empty( $params['slug'] ) ) {
			$theme = sanitize_text_field( trim( $params['slug'] ) );
			// Never switch to a theme that isn't installed: switch_theme() would
			// silently leave the site on a broken/missing stylesheet.
			$theme_object = wp_get_theme( $theme );
			if ( ! $theme_object->exists() ) {
				return new \WP_Error(
					'theme_not_found',
					__( 'The requested theme is not installed.', 'gutenify' ),
					array( 'status' => 404 )
				);
			}
			// On multisite a site may only use themes the network allows for it.
			if ( is_multisite() && ! $theme_object->is_allowed() ) {
				return new \WP_Error(
					'theme_not_allowed',
					__( 'The requested theme is not enabled for this site.', 'gutenify' ),
					array( 'status' => 403 )
				);
			}
			switch_theme( $theme );
			$result = true;
		}
		wp_send_json( $result );
	}

	public static function verify_theme_installation( \WP_REST_Request $req ) {
		$params = (array) $req->get_params();
		$result = array();
		if ( ! empty( $params['slug'] ) ) {
			$all_themes      = wp_get_themes();
			$theme           = trim( $params['slug'] );
			$themes          = array_keys( $all_themes );
			$in_theme_active = get_stylesheet() === $theme;
			$result          = in_array( $theme, $themes, true );
			wp_send_json(
				array(
					'installed_theme' => $result,
					'theme_activated' => $in_theme_active,
				)
			);
		}
	}
}

Rest_Demo_Importer_V2::init();
