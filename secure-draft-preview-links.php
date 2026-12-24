<?php
/**
 * Plugin Name:       Secure Draft Preview Links
 * Plugin URI:        https://wordpress.org/plugins/secure-draft-preview-links/
 * Description:       Share draft posts with anyone via a secure, time-limited preview link. Works with both the Block Editor and Classic Editor.
 * Version:           1.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            savedprompt
 * Author URI:        https://profiles.wordpress.org/savedprompt/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       secure-draft-preview-links
 * @package SecureDraftPreviewLinks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PPPE_VERSION',          '1.1.0' );
define( 'PPPE_PLUGIN_DIR',       plugin_dir_path( __FILE__ ) );
define( 'PPPE_PLUGIN_URL',       plugin_dir_url( __FILE__ ) );
define( 'PPPE_TOKEN_META',       '_pppe_token' );
define( 'PPPE_EXPIRY_TYPE_META', '_pppe_expiry_type' );
define( 'PPPE_EXPIRY_TS_META',   '_pppe_expiry_ts' );
define( 'PPPE_CREATED_META',     '_pppe_created' );

require_once PPPE_PLUGIN_DIR . 'includes/class-preview-token.php';
require_once PPPE_PLUGIN_DIR . 'includes/class-preview-handler.php';
require_once PPPE_PLUGIN_DIR . 'includes/class-preview-admin.php';
require_once PPPE_PLUGIN_DIR . 'includes/class-preview-links-page.php';

/**
 * Boot the plugin.
 */
function pppe_init(): void {
	PPPE_Preview_Token::register_meta();

	if ( is_admin() ) {
		PPPE_Preview_Admin::get_instance();
		PPPE_Preview_Links_Page::get_instance();
	} else {
		PPPE_Preview_Handler::get_instance();
	}
}
add_action( 'plugins_loaded', 'pppe_init' );

/**
 * Register REST API routes.
 */
function pppe_register_rest_routes(): void {
	register_rest_route(
		'pppe/v1',
		'/token/(?P<post_id>\d+)',
		array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pppe_rest_generate_token',
				'permission_callback' => 'pppe_rest_permission_check',
				'args'                => array(
					'post_id'      => array(
						'validate_callback' => static fn( $p ) => is_numeric( $p ) && (int) $p > 0,
					),
					'expiry_type'  => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'expiry_value' => array(
						'required'          => false,
						'sanitize_callback' => 'absint',
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'pppe_rest_remove_token',
				'permission_callback' => 'pppe_rest_permission_check',
			),
		)
	);
}
add_action( 'rest_api_init', 'pppe_register_rest_routes' );

/**
 * Permission callback for REST endpoints.
 *
 * @param WP_REST_Request $request Incoming request.
 * @return true|WP_Error
 */
function pppe_rest_permission_check( WP_REST_Request $request ): true|WP_Error {
	$post_id = (int) $request->get_param( 'post_id' );

	if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error(
			'pppe_forbidden',
			__( 'You do not have permission to manage preview links for this post.', 'secure-draft-preview-links' ),
			array( 'status' => 403 )
		);
	}

	$post = get_post( $post_id );
	if ( ! $post || in_array( $post->post_status, array( 'publish', 'private', 'trash' ), true ) ) {
		return new WP_Error(
			'pppe_invalid_status',
			__( 'Preview links can only be created for unpublished posts.', 'secure-draft-preview-links' ),
			array( 'status' => 400 )
		);
	}

	return true;
}

/**
 * REST callback: generate or regenerate a preview token.
 *
 * The raw token is intentionally omitted from the response — callers only
 * need the ready-to-use preview URL. Returning the token would allow any
 * script that can read the REST response to construct its own preview URLs
 * or store the token outside of WordPress.
 *
 * @param WP_REST_Request $request Incoming request.
 * @return WP_REST_Response
 */
function pppe_rest_generate_token( WP_REST_Request $request ): WP_REST_Response {
	$post_id      = (int) $request->get_param( 'post_id' );
	$expiry_type  = $request->get_param( 'expiry_type' );
	$expiry_value = (int) $request->get_param( 'expiry_value' );

	$token  = PPPE_Preview_Token::generate();
	$expiry = PPPE_Preview_Token::calculate_expiry( $expiry_type, $expiry_value );

	update_post_meta( $post_id, PPPE_TOKEN_META,       $token );
	update_post_meta( $post_id, PPPE_EXPIRY_TYPE_META, $expiry_type );
	update_post_meta( $post_id, PPPE_EXPIRY_TS_META,   $expiry );
	update_post_meta( $post_id, PPPE_CREATED_META,     time() );

	return rest_ensure_response(
		array(
			'preview_url'  => PPPE_Preview_Token::build_url( $post_id, $token ),
			'expiry'       => $expiry,
			'expiry_label' => PPPE_Preview_Token::expiry_label( $expiry ),
		)
	);
}

/**
 * REST callback: remove a preview token.
 *
 * @param WP_REST_Request $request Incoming request.
 * @return WP_REST_Response
 */
function pppe_rest_remove_token( WP_REST_Request $request ): WP_REST_Response {
	$post_id = (int) $request->get_param( 'post_id' );

	delete_post_meta( $post_id, PPPE_TOKEN_META );
	delete_post_meta( $post_id, PPPE_EXPIRY_TYPE_META );
	delete_post_meta( $post_id, PPPE_EXPIRY_TS_META );
	delete_post_meta( $post_id, PPPE_CREATED_META );

	return rest_ensure_response( array( 'removed' => true ) );
}

/**
 * Delete plugin data on uninstall.
 */
function pppe_uninstall(): void {
	delete_option( 'pppe_preview_post_ids' );
}
register_uninstall_hook( __FILE__, 'pppe_uninstall' );
