<?php
/**
 * GET /wp-json/rankrush/v1/status: what RankRush needs to know about the site.
 *
 * The RankRush app reads it when the site connects (and on "Check again" in
 * Connections) to show which plugin version runs here, and to find the pages
 * behind the home page and the shop: a static front page or the shop is a
 * normal page RankRush can revise.
 *
 * Needs a logged-in user who can edit posts (the app calls it with the site's
 * Application Password); anonymous visitors get a 401.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function rankrush_status() {
	$shop = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
	return array(
		'version'       => RANKRUSH_VERSION,
		'wordpress'     => get_bloginfo( 'version' ),
		'seo_plugin'    => rankrush_seo_plugin(),
		'home'          => home_url( '/' ),
		'show_on_front' => get_option( 'show_on_front' ),
		'front_page_id' => (int) get_option( 'page_on_front' ),
		'posts_page_id' => (int) get_option( 'page_for_posts' ),
		'shop_page_id'  => $shop > 0 ? $shop : 0,
		// The public MCP endpoint for AI agents (0.5.0), or null when it is switched off.
		'agent_endpoint' => rankrush_agents_enabled() ? rankrush_agent_endpoint_url() : null,
		// What this version can do, so the app offers only what the site will accept. Each module adds its own key.
		'features'      => array_values( array_unique( (array) apply_filters( 'rankrush_features', array() ) ) ),
		// The categories, tags and product categories RankRush revises, and where REST writes them.
		'taxonomies'    => array_map(
			function ( $taxonomy ) {
				$object = get_taxonomy( $taxonomy );
				return array(
					'taxonomy'  => $taxonomy,
					'rest_base' => ( $object && ! empty( $object->rest_base ) && is_string( $object->rest_base ) ) ? $object->rest_base : $taxonomy,
				);
			},
			rankrush_taxonomies()
		),
	);
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'rankrush/v1',
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => 'rankrush_status',
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);
	}
);
