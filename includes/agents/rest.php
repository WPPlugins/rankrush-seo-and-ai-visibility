<?php
/**
 * REST for the RankRush app, namespace rankrush/v1. The app reads the agent
 * calls and switches the endpoint with the site's Application Password; the
 * plugin never calls out (see CLAUDE.md).
 *
 *   GET  /agents/calls?since=YYYY-MM-DD&page=N   (edit_posts)
 *        → { endpoint, enabled, since, through, rows: [{ day, tool, client, query, filters, country, language, language_from, results, calls, last_at }], next_page }
 *          days are UTC; since defaults to 30 days ago and is never older than the 90 days kept; 5,000 rows a page.
 *   POST /agents/settings { enabled: bool }       (manage_options)
 *        → { enabled, endpoint }
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_AGENT_PAGE_ROWS = 5000;

function rankrush_rest_agent_calls( WP_REST_Request $request ) {
	if ( ! rankrush_agents_ready() ) {
		return rankrush_rest_not_ready( 'rankrush_agents_not_ready' );
	}
	$since = rankrush_rest_since( $request, RANKRUSH_AGENT_KEEP_DAYS );
	$page  = rankrush_rest_page( $request );
	$found = rankrush_agent_rows( $since, $page, RANKRUSH_AGENT_PAGE_ROWS );
	return array(
		'endpoint'  => rankrush_agent_endpoint_url(),
		'enabled'   => rankrush_agents_enabled(),
		'since'     => $since,
		'through'   => gmdate( 'Y-m-d' ),
		'rows'      => $found['rows'],
		'next_page' => $found['more'] ? $page + 1 : null,
	);
}

function rankrush_rest_agent_settings( WP_REST_Request $request ) {
	$params = (array) $request->get_json_params();
	if ( ! array_key_exists( 'enabled', $params ) || ! is_bool( $params['enabled'] ) ) {
		return new WP_Error( 'rankrush_bad_settings', __( 'Send { "enabled": true } or { "enabled": false }.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	update_option( 'rankrush_agents_enabled', $params['enabled'] ? '1' : '0', false );
	return array(
		'enabled'  => rankrush_agents_enabled(),
		'endpoint' => rankrush_agent_endpoint_url(),
	);
}

rankrush_register_read_route( '/agents/calls', 'rankrush_rest_agent_calls' );

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'rankrush/v1',
			'/agents/settings',
			array(
				'methods'             => 'POST',
				'callback'            => 'rankrush_rest_agent_settings',
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);
	}
);

rankrush_add_feature( 'agents', 'rankrush_agents_ready' );
