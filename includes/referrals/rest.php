<?php
/**
 * REST for the RankRush app, namespace rankrush/v1. The app reads the counts
 * with the site's Application Password; the plugin never calls out (see
 * CLAUDE.md). The browser's counting route is in beacon.php.
 *
 *   GET /ai-referrals?since=YYYY-MM-DD&page=N   (edit_posts)
 *       → { since, through, rows: [{ day, source, via, path, visits, last_at }], next_page }
 *         days are UTC; via referrer | utm; since defaults to 30 days ago and is never older than the
 *         90 days kept; 5,000 rows a page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_REFERRAL_PAGE_ROWS = 5000;

function rankrush_rest_referral_rows( WP_REST_Request $request ) {
	if ( ! rankrush_referrals_ready() ) {
		return rankrush_rest_not_ready( 'rankrush_ai_referrals_not_ready' );
	}
	$since = rankrush_rest_since( $request, RANKRUSH_REFERRAL_KEEP_DAYS );
	$page  = rankrush_rest_page( $request );
	$found = rankrush_referral_rows( $since, $page, RANKRUSH_REFERRAL_PAGE_ROWS );
	return array(
		'since'     => $since,
		'through'   => gmdate( 'Y-m-d' ),
		'rows'      => $found['rows'],
		'next_page' => $found['more'] ? $page + 1 : null,
	);
}

rankrush_register_read_route( '/ai-referrals', 'rankrush_rest_referral_rows' );
rankrush_add_feature( 'ai_referrals', 'rankrush_referrals_ready' );
