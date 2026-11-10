<?php
/**
 * REST, namespace rankrush/v1. The RankRush app reads the counts and pushes
 * the bot list with the site's Application Password; the plugin never calls
 * out (see CLAUDE.md).
 *
 *   GET  /crawlers?since=YYYY-MM-DD&page=N   (edit_posts)
 *        → { registry_version, through, rows: [{ day, bot, path, status, verified, hits }], next_page }
 *          days are UTC; status "2xx".."5xx"; verified true | false | null (no ranges, or behind a proxy);
 *          since defaults to 30 days ago and is never older than the 90 days kept; 5,000 rows a page.
 *   POST /crawlers/registry { version, bots: [{ token, ua: [..], ranges?: [cidr..] }] }   (edit_others_posts)
 *        → { version, bots, ranges }   replaces the whole list
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_CRAWLER_PAGE_ROWS = 5000;

function rankrush_rest_crawler_rows( WP_REST_Request $request ) {
	if ( ! rankrush_crawlers_ready() ) {
		return rankrush_rest_not_ready( 'rankrush_crawlers_not_ready' );
	}
	$since = rankrush_rest_since( $request, RANKRUSH_CRAWLER_KEEP_DAYS );
	$page  = rankrush_rest_page( $request );
	$found = rankrush_crawler_rows( $since, $page, RANKRUSH_CRAWLER_PAGE_ROWS );
	$bots  = rankrush_crawler_bots();
	return array(
		'registry_version' => $bots['version'],
		'since'            => $since,
		'through'          => gmdate( 'Y-m-d' ),
		'rows'             => $found['rows'],
		'next_page'        => $found['more'] ? $page + 1 : null,
	);
}

function rankrush_rest_crawler_registry( WP_REST_Request $request ) {
	return rankrush_save_crawler_registry( (array) $request->get_json_params() );
}

rankrush_register_read_route( '/crawlers', 'rankrush_rest_crawler_rows' );

function rankrush_register_crawler_routes() {
	register_rest_route(
		'rankrush/v1',
		'/crawlers/registry',
		array(
			'methods'             => 'POST',
			'callback'            => 'rankrush_rest_crawler_registry',
			'permission_callback' => function () {
				return current_user_can( 'edit_others_posts' );
			},
		)
	);
}
add_action( 'rest_api_init', 'rankrush_register_crawler_routes' );

rankrush_add_feature( 'crawlers', 'rankrush_crawlers_ready' );
