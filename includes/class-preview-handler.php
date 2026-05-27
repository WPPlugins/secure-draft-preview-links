<?php
/**
 * Frontend preview request handler.
 *
 * @package SecureDraftPreviewLinks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class PPPE_Preview_Handler
 *
 * Hooks into the WordPress query pipeline to serve draft posts publicly
 * when a valid, non-expired token is present in the request.
 */
class PPPE_Preview_Handler {

	/**
	 * Singleton instance.
	 *
	 * @var PPPE_Preview_Handler|null
	 */
	private static ?PPPE_Preview_Handler $instance = null;

	/**
	 * Get or create the singleton instance.
	 *
	 * @return PPPE_Preview_Handler
	 */
	public static function get_instance(): PPPE_Preview_Handler {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — registers hooks.
	 */
	private function __construct() {
		add_filter( 'query_vars',    array( $this, 'add_query_var' ) );
		add_action( 'pre_get_posts', array( $this, 'intercept_preview_request' ) );
	}

	/**
	 * Register the _pppe query variable so WordPress passes it through.
	 *
	 * @param string[] $vars Existing query vars.
	 * @return string[]
	 */
	public function add_query_var( array $vars ): array {
		$vars[] = '_pppe';
		return $vars;
	}

	/**
	 * Intercept the main query when a preview token is present.
	 *
	 * Mirrors the approach used by WordPress core's own preview system:
	 * hook early into pre_get_posts, validate, then filter posts_results
	 * to temporarily publish the post for this request only.
	 *
	 * @param WP_Query $query Current query object.
	 */
	public function intercept_preview_request( WP_Query $query ): void {
		if (
			! $query->is_main_query() ||
			! $query->is_preview() ||
			! $query->is_singular() ||
			! $query->get( '_pppe' )
		) {
			return;
		}

		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'X-Robots-Tag: noindex' );
			header( 'Referrer-Policy: no-referrer' );
		}

		add_filter( 'wp_robots',      'wp_robots_no_robots' );
		add_filter( 'posts_results',  array( $this, 'maybe_publish_post' ), 10, 2 );
	}

	/**
	 * Validate the token and temporarily set the post status to publish.
	 *
	 * @param WP_Post[] $posts Posts returned by the query.
	 * @param WP_Query  $query Current query object.
	 * @return WP_Post[]
	 */
	public function maybe_publish_post( array $posts, WP_Query $query ): array {
		// Run once only.
		remove_filter( 'posts_results', array( $this, 'maybe_publish_post' ), 10 );

		if ( empty( $posts ) ) {
			return $posts;
		}

		$post    = $posts[0];
		$post_id = (int) $post->ID;
		$token   = sanitize_text_field( wp_unslash( $query->get( '_pppe' ) ) );

		// If the post is already published, redirect to its canonical URL.
		if ( in_array( get_post_status( $post_id ), array( 'publish', 'private' ), true ) ) {
			wp_safe_redirect( get_permalink( $post_id ), 301 );
			exit;
		}

		if ( ! PPPE_Preview_Token::validate( $post_id, $token ) ) {
			wp_die(
				esc_html__( 'This preview link is invalid.', 'secure-draft-preview-links' ),
				esc_html__( 'Invalid Preview Link', 'secure-draft-preview-links' ),
				array( 'response' => 403 )
			);
		}

		if ( PPPE_Preview_Token::is_expired( $post_id ) ) {
			wp_die(
				esc_html__( 'This preview link has expired.', 'secure-draft-preview-links' ),
				esc_html__( 'Preview Link Expired', 'secure-draft-preview-links' ),
				array( 'response' => 410 )
			);
		}

		// Temporarily publish the post for this request only.
		$post->post_status = 'publish';

		// Disable comments and pings during preview.
		add_filter( 'comments_open', '__return_false' );
		add_filter( 'pings_open',    '__return_false' );

		// Fix pagination links for multi-page posts.
		add_filter( 'wp_link_pages_link', array( $this, 'fix_paginated_link' ), 10, 2 );

		return array( $post );
	}

	/**
	 * Rewrite paginated post links to include the preview token.
	 *
	 * @param string $link        The page number HTML output.
	 * @param int    $page_number Page number.
	 * @return string
	 */
	public function fix_paginated_link( string $link, int $page_number ): string {
		$post = get_post();
		if ( ! $post ) {
			return $link;
		}

		$token       = PPPE_Preview_Token::get( $post->ID );
		$preview_url = add_query_arg( 'page', $page_number, PPPE_Preview_Token::build_url( $post->ID, $token ) );

		return preg_replace( '~href=(["|\'])(.+?)\1~', 'href=$1' . $preview_url . '$1', $link );
	}
}
