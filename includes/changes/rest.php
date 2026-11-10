<?php
/**
 * REST for the RankRush app, namespace rankrush/v1. The app reads the change
 * log with the site's Application Password; the plugin never calls out (see
 * CLAUDE.md).
 *
 *   GET /changes?after=<id>&since=YYYY-MM-DD   (edit_posts)
 *       → { through, next_after, rows: [{ id, at, object, object_type, object_id, path, actor, user_id,
 *           user_name, field, old, new, detail }] }
 *         Append-only, oldest first: pull with after = the last id seen, until next_after is null.
 *         1,000 rows a page; kept 365 days.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_CHANGE_PAGE_ROWS = 1000;

function rankrush_rest_change_rows( WP_REST_Request $request ) {
	if ( ! rankrush_changes_ready() ) {
		return rankrush_rest_not_ready( 'rankrush_changes_not_ready' );
	}
	$after = max( 0, (int) $request->get_param( 'after' ) );
	$since = (string) $request->get_param( 'since' );
	$found = rankrush_change_rows( $after, '' === $since ? '' : $since . ' 00:00:00', RANKRUSH_CHANGE_PAGE_ROWS );
	$last  = $found['rows'] ? end( $found['rows'] ) : null;
	return array(
		'through'    => gmdate( 'Y-m-d H:i:s' ),
		'rows'       => $found['rows'],
		'next_after' => $found['more'] && $last ? $last['id'] : null,
	);
}

rankrush_register_read_route(
	'/changes',
	'rankrush_rest_change_rows',
	array(
		'after' => array(
			'type'    => 'integer',
			'minimum' => 0,
		),
		'since' => array(
			'type'    => 'string',
			'pattern' => '^\d{4}-\d{2}-\d{2}$',
		),
	)
);
rankrush_add_feature( 'changes', 'rankrush_changes_ready' );
