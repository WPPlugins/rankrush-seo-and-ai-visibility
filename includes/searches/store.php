<?php
/**
 * The site searches table: one row per (UTC day, scope, search text,
 * language), counting searches and keeping the latest result count. Never one
 * row per search, and nothing about who searched: no IP address, no cookie,
 * no session, no user.
 *
 * Bounded like the crawler and agent tables, lazily on a write (no cron):
 *   - rows older than RANKRUSH_SEARCH_KEEP_DAYS are deleted on the first new
 *     row of each day;
 *   - after RANKRUSH_SEARCH_DAY_ROWS new rows in one day, further new searches
 *     that day are counted under the query '*';
 *   - the text is cleaned and capped by rankrush_clean_text().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The schema version the site searches table last changed in (see includes/core/schema.php).
const RANKRUSH_SEARCH_DB_VERSION     = '0.6.0';
const RANKRUSH_SEARCH_KEEP_DAYS      = 90;
const RANKRUSH_SEARCH_DAY_ROWS       = 5000;
const RANKRUSH_SEARCH_DAY_OPTION     = 'rankrush_search_day';
const RANKRUSH_SEARCH_OVERFLOW_QUERY = '*';

function rankrush_search_table() {
	global $wpdb;
	return $wpdb->prefix . 'rankrush_site_searches';
}

function rankrush_searches_ready() {
	return rankrush_db_at_least( RANKRUSH_SEARCH_DB_VERSION );
}

// Its own table, which WordPress has no API for: direct $wpdb calls, the table name through %i.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Create or upgrade the table. Safe to run twice; true only when the table exists. */
function rankrush_install_searches() {
	global $wpdb;
	$table   = rankrush_search_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
  day date NOT NULL,
  scope varchar(10) NOT NULL,
  query_hash char(32) NOT NULL,
  query varchar(200) NOT NULL,
  language varchar(12) NOT NULL DEFAULT '',
  results smallint(5) unsigned NOT NULL DEFAULT 0,
  searches int(10) unsigned NOT NULL DEFAULT 0,
  last_at datetime NOT NULL,
  PRIMARY KEY  (day,scope,query_hash)
) {$charset};"
	);
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * Count one search.
 *
 * @param string $scope    rankrush_search_scope().
 * @param string $query    rankrush_clean_text() text, never ''.
 * @param int    $results  How many results the search found (the latest count is kept).
 * @param string $language rankrush_header_language() of the visitor's browser, or ''.
 */
function rankrush_record_site_search( $scope, $query, $results, $language = '' ) {
	global $wpdb;
	if ( ! rankrush_searches_ready() ) {
		return;
	}
	$day = gmdate( 'Y-m-d' );
	if ( rankrush_log_full( RANKRUSH_SEARCH_DAY_OPTION, RANKRUSH_SEARCH_DAY_ROWS ) ) {
		$query    = RANKRUSH_SEARCH_OVERFLOW_QUERY;
		$language = '';
	}
	$results  = max( 0, min( 65535, (int) $results ) );
	$now      = gmdate( 'Y-m-d H:i:s' );
	$affected = $wpdb->query(
		$wpdb->prepare(
			'INSERT INTO %i (day, scope, query_hash, query, language, results, searches, last_at) VALUES (%s, %s, %s, %s, %s, %d, 1, %s)
			ON DUPLICATE KEY UPDATE searches = searches + 1, results = %d, last_at = %s',
			rankrush_search_table(),
			$day,
			$scope,
			// The same words in another language are their own row.
			md5( $query . '|' . $language ),
			$query,
			$language,
			$results,
			$now,
			$results,
			$now
		)
	);
	// 1 = a new row, 2 = an existing row counted up.
	if ( 1 === $affected ) {
		rankrush_log_new_row( RANKRUSH_SEARCH_DAY_OPTION, rankrush_search_table(), 'day', RANKRUSH_SEARCH_KEEP_DAYS );
	}
}

/**
 * Rows from $since (Y-m-d, UTC) on, in a stable order, one page at a time.
 *
 * @return array { rows: [...], more: bool }
 */
function rankrush_search_rows( $since, $page, $per_page ) {
	global $wpdb;
	$found = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT day, scope, query, language, results, searches, last_at FROM %i WHERE day >= %s ORDER BY day, scope, query_hash LIMIT %d OFFSET %d',
			rankrush_search_table(),
			$since,
			$per_page + 1,
			( $page - 1 ) * $per_page
		),
		ARRAY_A
	);
	$found = rankrush_rows_page( $found, $per_page );
	$rows  = array();
	foreach ( $found['rows'] as $row ) {
		$rows[] = array(
			'day'      => $row['day'],
			'scope'    => $row['scope'],
			'query'    => $row['query'],
			'language' => '' === $row['language'] ? null : $row['language'],
			'results'  => (int) $row['results'],
			'searches' => (int) $row['searches'],
			'last_at'  => $row['last_at'],
		);
	}
	return array(
		'rows' => $rows,
		'more' => $found['more'],
	);
}

/**
 * The admin screen's numbers from $since on: the same rows the app reads,
 * added up. Nothing scored.
 *
 * @return array { total, none_found, top: [{ scope, query, searches, results, last_at }], empty: [same, results = 0],
 *                 latest: [same, most recent first] }
 */
function rankrush_search_summary( $since, $limit = 50 ) {
	global $wpdb;
	$table = rankrush_search_table();
	$total = (array) $wpdb->get_row(
		$wpdb->prepare(
			'SELECT SUM(searches) AS total, SUM(CASE WHEN results = 0 THEN searches ELSE 0 END) AS none_found FROM %i WHERE day >= %s',
			$table,
			$since
		),
		ARRAY_A
	);
	$top   = (array) $wpdb->get_results(
		$wpdb->prepare(
			'SELECT scope, query, SUM(searches) AS searches, MAX(results) AS results, MAX(last_at) AS last_at FROM %i WHERE day >= %s AND query <> %s GROUP BY scope, query ORDER BY searches DESC LIMIT %d',
			$table,
			$since,
			RANKRUSH_SEARCH_OVERFLOW_QUERY,
			$limit
		),
		ARRAY_A
	);
	$empty = (array) $wpdb->get_results(
		$wpdb->prepare(
			'SELECT scope, query, SUM(searches) AS searches, MAX(results) AS results, MAX(last_at) AS last_at FROM %i WHERE day >= %s AND query <> %s GROUP BY scope, query HAVING MAX(results) = 0 ORDER BY searches DESC LIMIT %d',
			$table,
			$since,
			RANKRUSH_SEARCH_OVERFLOW_QUERY,
			$limit
		),
		ARRAY_A
	);
	$latest = (array) $wpdb->get_results(
		$wpdb->prepare(
			'SELECT scope, query, SUM(searches) AS searches, MAX(results) AS results, MAX(last_at) AS last_at FROM %i WHERE day >= %s AND query <> %s GROUP BY scope, query ORDER BY last_at DESC LIMIT %d',
			$table,
			$since,
			RANKRUSH_SEARCH_OVERFLOW_QUERY,
			$limit
		),
		ARRAY_A
	);
	return array(
		'total'      => isset( $total['total'] ) ? (int) $total['total'] : 0,
		'none_found' => isset( $total['none_found'] ) ? (int) $total['none_found'] : 0,
		'top'        => rankrush_search_summary_rows( $top ),
		'empty'      => rankrush_search_summary_rows( $empty ),
		'latest'     => rankrush_search_summary_rows( $latest ),
	);
}

/** Summary rows with their numbers as integers. */
function rankrush_search_summary_rows( $rows ) {
	$out = array();
	foreach ( $rows as $row ) {
		$out[] = array(
			'scope'    => $row['scope'],
			'query'    => $row['query'],
			'searches' => (int) $row['searches'],
			'results'  => (int) $row['results'],
			'last_at'  => $row['last_at'],
		);
	}
	return $out;
}

// phpcs:enable
