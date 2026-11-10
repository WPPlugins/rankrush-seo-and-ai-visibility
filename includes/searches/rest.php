<?php
/**
 * REST for the RankRush app, namespace rankrush/v1. The app reads the counts
 * with the site's Application Password; the plugin never calls out (see
 * CLAUDE.md).
 *
 *   GET /searches?since=YYYY-MM-DD&page=N   (edit_posts)
 *       → { since, through, rows: [{ day, scope, query, language, results, searches, last_at }], next_page }
 *         days are UTC; scope site | product; since defaults to 30 days ago and is never older than the
 *         90 days kept; 5,000 rows a page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_SEARCH_PAGE_ROWS = 5000;

function rankrush_rest_search_rows( WP_REST_Request $request ) {
	if ( ! rankrush_searches_ready() ) {
		return rankrush_rest_not_ready( 'rankrush_searches_not_ready' );
	}
	$since = rankrush_rest_since( $request, RANKRUSH_SEARCH_KEEP_DAYS );
	$page  = rankrush_rest_page( $request );
	$found = rankrush_search_rows( $since, $page, RANKRUSH_SEARCH_PAGE_ROWS );
	return array(
		'since'     => $since,
		'through'   => gmdate( 'Y-m-d' ),
		'rows'      => $found['rows'],
		'next_page' => $found['more'] ? $page + 1 : null,
	);
}

rankrush_register_read_route( '/searches', 'rankrush_rest_search_rows' );
rankrush_add_feature( 'searches', 'rankrush_searches_ready' );
