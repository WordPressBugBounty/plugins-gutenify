<?php
namespace gutenify;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Background image sideloading for the full demo-site importer.
 *
 * Rest_Demo_Importer_V2::create_post() inserts imported posts/pages/
 * templates immediately with their content as-is (still pointing at the
 * demo source's remote images), then queues the post here instead of
 * sideloading inline. This class does the actual downloading afterward, off
 * the request that's blocking the import wizard's UI, via a WP-Cron-style
 * non-blocking loopback request (the same mechanism core's spawn_cron()
 * uses) so it starts immediately rather than waiting on WP-Cron's next
 * site-visit trigger.
 *
 * Single-template/kit import (Gutenify_Rest::get_template_data()) is
 * intentionally NOT routed through this queue: that endpoint only returns
 * content for the browser to insert into the currently-open, not-yet-saved
 * editor session — there is no post row yet to queue or patch, so it stays
 * synchronous (see Helpers::sideload_remote_images() called inline there).
 */
class Image_Sideload_Queue {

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
		$constants        = Helpers::plugin_constants();
		$plugin_main_slug = $constants['plugin_main_slug'];

		register_rest_route(
			$plugin_main_slug . '/demo-import/v1',
			'/process-image-queue',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'process_queue' ),
				'permission_callback' => array( __CLASS__, 'verify_token' ),
			)
		);
	}

	/**
	 * Marks a just-imported post as having remote images pending sideload,
	 * to be picked up by the next queue run.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function enqueue_post( $post_id ) {
		update_post_meta( $post_id, self::meta_key(), '1' );
	}

	/**
	 * Fires a non-blocking loopback request to kick off (or continue) queue
	 * processing in a separate PHP process, so the caller doesn't wait on it.
	 * Mirrors core's spawn_cron(): a near-zero timeout plus `blocking =>
	 * false` means wp_remote_post() returns almost immediately here while
	 * the request it opened keeps running server-side.
	 *
	 * @return void
	 */
	public static function trigger_async() {
		$constants        = Helpers::plugin_constants();
		$plugin_main_slug = $constants['plugin_main_slug'];

		$url = add_query_arg(
			'token',
			self::get_secret_token(),
			rest_url( $plugin_main_slug . '/demo-import/v1/process-image-queue' )
		);

		wp_remote_post(
			$url,
			array(
				// Matches core's own spawn_cron() convention exactly:
				// `blocking => false` alone doesn't guarantee this call
				// returns fast in every environment (measured on this local
				// Studio dev server: raising this to a few seconds just
				// made the CALLER wait nearly that long too, instead of
				// returning sooner — apparently the transport polls up to
				// `timeout` rather than exiting the moment the request is
				// sent). A small timeout is the safer default across
				// hosting environments; it can fail to get the request out
				// occasionally, which is why this is self-healing — see the
				// call site in create_post(), which retriggers once per
				// imported post, and process_queue(), which only clears a
				// post's pending flag on full success so a missed trigger
				// just gets retried on the next one.
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
	}

	/**
	 * Worker: sideloads images for one batch of queued posts, then re-fires
	 * itself (async) if the batch was full, so a large demo import continues
	 * across multiple short-lived requests instead of one long-running one.
	 *
	 * @return \WP_REST_Response
	 */
	public static function process_queue() {
		$lock_key = self::lock_key();

		// Another run is already in flight — let it continue; it will pick
		// up anything queued after it started on its own next batch.
		if ( get_transient( $lock_key ) ) {
			return new \WP_REST_Response( array( 'success' => true, 'skipped' => 'locked' ), 200 );
		}

		set_transient( $lock_key, 1, 2 * MINUTE_IN_SECONDS );

		$constants                   = Helpers::plugin_constants();
		$plugin_main_site_domain     = $constants['plugin_main_site_domain'];
		$batch_size                  = 10;

		$post_ids = get_posts(
			array(
				'post_type'      => self::queued_post_types(),
				'post_status'    => 'any',
				'posts_per_page' => $batch_size,
				'fields'         => 'ids',
				'meta_key'       => self::meta_key(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'no_found_rows'  => true,
			)
		);

		$processed   = 0;
		$needs_retry = false;
		$max_retries = 5;
		$started     = microtime( true );

		foreach ( $post_ids as $post_id ) {
			// A product with several photos can take many seconds. Stop starting new
			// posts after a minute (the next run picks up the rest), and keep the lock
			// alive while working, so a slow batch never outlives it and lets a second
			// worker download the same images again.
			if ( microtime( true ) - $started > 60 ) {
				$needs_retry = true;
				break;
			}
			set_transient( $lock_key, 1, 2 * MINUTE_IN_SECONDS );

			$post = get_post( $post_id );

			if ( $post ) {
				// Sample products carry their photos in post meta (see
				// Rest_Demo_Importer_V2::import_products()), not in their content.
				$product_images_left = array();
				$product_images      = get_post_meta( $post_id, self::product_images_key(), true );
				if ( ! empty( $product_images ) && is_array( $product_images ) ) {
					$product_images_left = self::sideload_product_images( $post_id, $product_images );
					if ( $product_images_left ) {
						update_post_meta( $post_id, self::product_images_key(), $product_images_left );
					} else {
						delete_post_meta( $post_id, self::product_images_key() );
					}
				}

				// A sample post's featured image is also carried in post meta (see
				// Rest_Demo_Importer_V2::remember_featured_image()).
				$featured_image_left = false;
				$featured_image      = get_post_meta( $post_id, self::featured_image_key(), true );
				if ( ! empty( $featured_image['src'] ) ) {
					if ( self::sideload_featured_image( $post_id, $featured_image ) ) {
						delete_post_meta( $post_id, self::featured_image_key() );
					} else {
						$featured_image_left = true;
					}
				}

				$new_content = Helpers::sideload_remote_images( $post->post_content, $plugin_main_site_domain );

				// Downloading takes a while, and other import steps (such as fix_links)
				// may have edited this post meanwhile. Writing back the copy read at the
				// start would silently undo their changes, so re-read it and apply the
				// downloads to the current content. The images are already downloaded
				// (and remembered for this request), so this second pass is quick.
				// get_post() would return the copy cached when this post was first read in
				// this request, so clear that cache to see what is really stored now.
				clean_post_cache( $post_id );
				$current = get_post( $post_id );
				if ( $current && $current->post_content !== $post->post_content ) {
					$post        = $current;
					$new_content = Helpers::sideload_remote_images( $current->post_content, $plugin_main_site_domain );
				}

				if ( $new_content !== $post->post_content ) {
					// This worker runs without a logged-in user, so WordPress
					// would run its content filter and strip <style> tags
					// (their text then shows on the page). The content is the
					// demo's own markup that was already saved, so skip the
					// filter for this one write and put it back straight after.
					kses_remove_filters();
					wp_update_post(
						array(
							'ID'           => $post_id,
							'post_content' => $new_content,
						)
					);
					kses_init();
				}

				// media_sideload_image() can fail for reasons that are
				// transient (a network blip, the demo source briefly down)
				// rather than permanent — only clear the pending flag once
				// nothing is left to retry, so a failed attempt gets picked
				// up again by the next trigger instead of the image being
				// silently abandoned as remote forever.
				if ( $product_images_left || $featured_image_left || Helpers::has_remote_images( $new_content, $plugin_main_site_domain ) ) {
					$attempts = (int) get_post_meta( $post_id, self::attempts_key(), true ) + 1;

					if ( $attempts >= $max_retries ) {
						// Given up — leave whatever images remain remote
						// rather than retrying forever on a permanently
						// unreachable URL.
						delete_post_meta( $post_id, self::meta_key() );
						delete_post_meta( $post_id, self::attempts_key() );
						delete_post_meta( $post_id, self::featured_image_key() );
					} else {
						update_post_meta( $post_id, self::attempts_key(), $attempts );
						$needs_retry = true;
					}
				} else {
					delete_post_meta( $post_id, self::meta_key() );
					delete_post_meta( $post_id, self::attempts_key() );
				}
			} else {
				delete_post_meta( $post_id, self::meta_key() );
				delete_post_meta( $post_id, self::attempts_key() );
			}

			++$processed;
		}

		delete_transient( $lock_key );

		// Either there may be more queued than this batch could hold, or
		// something in this batch still needs a retry — either way, another
		// pass is warranted.
		if ( count( $post_ids ) === $batch_size || $needs_retry ) {
			self::trigger_async();
		}

		return new \WP_REST_Response( array( 'success' => true, 'processed' => $processed ), 200 );
	}

	/**
	 * Verifies the shared-secret token on an incoming queue-processing
	 * request. This endpoint is only ever called by this site's own
	 * server-side loopback trigger, never a browser, so it's gated by a
	 * per-site HMAC token derived from a WordPress auth salt rather than
	 * `current_user_can()` — a loopback request carries no reliable user
	 * session to check.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool
	 */
	public static function verify_token( \WP_REST_Request $request ) {
		$token = $request->get_param( 'token' );

		return is_string( $token ) && hash_equals( self::get_secret_token(), $token );
	}

	/**
	 * Per-site secret used to authorize the loopback request without
	 * depending on cookies/user session.
	 *
	 * @return string
	 */
	private static function get_secret_token() {
		return hash_hmac( 'sha256', 'gutenify_image_sideload_queue', wp_salt( 'auth' ) );
	}

	/**
	 * Post meta key holding a sample product's photos still to download, as a list of
	 * array( 'src' => url, 'alt' => text ).
	 *
	 * @return string
	 */
	public static function product_images_key() {
		$constants = Helpers::plugin_constants();

		return '_' . $constants['plugin_main_function_prefix'] . '_pending_product_images';
	}

	/**
	 * Downloads a product's photos into the Media Library: the first becomes the
	 * featured image, the rest the product gallery.
	 *
	 * @param int   $product_id Product ID.
	 * @param array $images     List of array( 'src' => url, 'alt' => text ).
	 * @return array The images that could not be downloaded this time.
	 */
	private static function sideload_product_images( $product_id, $images ) {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$left    = array();
		$gallery = array_filter( array_map( 'absint', explode( ',', (string) get_post_meta( $product_id, '_product_image_gallery', true ) ) ) );
		foreach ( $images as $image ) {
			$attachment_id = media_sideload_image( $image['src'], $product_id, ! empty( $image['alt'] ) ? $image['alt'] : null, 'id' );
			if ( is_wp_error( $attachment_id ) ) {
				$left[] = $image;
				continue;
			}
			if ( ! has_post_thumbnail( $product_id ) ) {
				set_post_thumbnail( $product_id, $attachment_id );
			} else {
				$gallery[] = (int) $attachment_id;
			}
		}
		update_post_meta( $product_id, '_product_image_gallery', implode( ',', array_unique( $gallery ) ) );

		return $left;
	}

	/**
	 * Post meta key holding a sample post's featured image still to download, as
	 * array( 'src' => url, 'alt' => text ).
	 *
	 * @return string
	 */
	public static function featured_image_key() {
		$constants = Helpers::plugin_constants();

		return '_' . $constants['plugin_main_function_prefix'] . '_pending_featured_image';
	}

	/**
	 * Downloads a post's featured image into the Media Library and sets it as the
	 * thumbnail. A post that already has a thumbnail is left alone.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $image   array( 'src' => url, 'alt' => text ).
	 * @return bool False when the download failed and should be tried again.
	 */
	private static function sideload_featured_image( $post_id, $image ) {
		if ( has_post_thumbnail( $post_id ) ) {
			return true;
		}

		$src = $image['src'];
		$alt = isset( $image['alt'] ) ? $image['alt'] : '';

		// Posts that share an image reuse one attachment. Posts are usually handled
		// by separate runs, so look in the Media Library rather than in memory.
		$attachment_id = self::attachment_by_source( $src );

		if ( ! $attachment_id ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';

			// Demo content also uses .avif, which media_sideload_image() rejects
			// unless allowed (see Helpers::sideload_remote_images()).
			$allow_avif = static function ( $extensions ) {
				$extensions[] = 'avif';
				return array_values( array_unique( $extensions ) );
			};
			add_filter( 'image_sideload_extensions', $allow_avif );
			$attachment_id = media_sideload_image( $src, $post_id, '' !== $alt ? $alt : null, 'id' );
			remove_filter( 'image_sideload_extensions', $allow_avif );

			if ( is_wp_error( $attachment_id ) ) {
				return false;
			}
		}

		if ( '' !== $alt && '' === (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $alt ) );
		}

		set_post_thumbnail( $post_id, $attachment_id );

		return true;
	}

	/**
	 * An image already downloaded from this URL. Core records the URL on every
	 * attachment media_sideload_image() creates.
	 *
	 * @param string $src Remote image URL.
	 * @return int Attachment ID, or 0 when there is none.
	 */
	private static function attachment_by_source( $src ) {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_source_url', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $src, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'no_found_rows'  => true,
			)
		);

		return $ids && wp_attachment_is_image( $ids[0] ) ? (int) $ids[0] : 0;
	}

	/**
	 * Post types the worker looks for flagged posts in.
	 *
	 * Not `'any'`: WordPress leaves out every post type registered with
	 * `exclude_from_search`, which includes `wp_template` and
	 * `wp_template_part`. Those are flagged on import like any other post
	 * (see Rest_Demo_Importer_V2::create_post()), so with `'any'` they were
	 * never selected and kept hot-linking the demo server's images forever.
	 *
	 * @return string[]
	 */
	private static function queued_post_types() {
		return array_values(
			array_unique(
				array_merge(
					get_post_types( array( 'exclude_from_search' => false ) ),
					array( 'wp_template', 'wp_template_part', 'wp_block' )
				)
			)
		);
	}

	/**
	 * Post meta key flagging a post as having pending remote images.
	 *
	 * @return string
	 */
	private static function meta_key() {
		$constants = Helpers::plugin_constants();

		return '_' . $constants['plugin_main_function_prefix'] . '_pending_image_sideload';
	}

	/**
	 * Post meta key counting failed sideload attempts, so a permanently
	 * unreachable image doesn't get retried forever.
	 *
	 * @return string
	 */
	private static function attempts_key() {
		$constants = Helpers::plugin_constants();

		return '_' . $constants['plugin_main_function_prefix'] . '_image_sideload_attempts';
	}

	/**
	 * Transient key used to prevent overlapping queue runs.
	 *
	 * @return string
	 */
	private static function lock_key() {
		$constants = Helpers::plugin_constants();

		return $constants['plugin_main_function_prefix'] . '_image_sideload_lock';
	}
}

Image_Sideload_Queue::init();
