<?php
/**
 * The crawler hits table: one row per (day, bot, path, status class,
 * verified), counting hits. Never one row per request, and nothing about the
 * request beyond those five: no IP address, no query string, no visitor.
 *
 * Bounded three ways, all lazily on a write (no cron):
 *   - rows older than RANKRUSH_CRAWLER_KEEP_DAYS are deleted on the first new
 *     row of each day;
 *   - after RANKRUSH_CRAWLER_DAY_ROWS new rows in one day, further new paths
 *     that day are counted under the path '*' (a bot probing thousands of
 *     missing pages cannot grow the table without limit);
 *   - the path is capped at 400 characters (rankrush_crawler_path()).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The schema version the crawler table last changed in (see includes/core/schema.php).
const RANKRUSH_CRAWLER_DB_VERSION   = '0.4.0';
const RANKRUSH_CRAWLER_KEEP_DAYS    = 90;
const RANKRUSH_CRAWLER_DAY_ROWS     = 5000;
const RANKRUSH_CRAWLER_DAY_OPTION   = 'rankrush_crawler_day';
const RANKRUSH_CRAWLER_OVERFLOW_PATH = '*';

function rankrush_crawler_table() {
	global $wpdb;
	return $wpdb->prefix . 'rankrush_crawler_hits';
}

function rankrush_crawlers_ready() {
	return rankrush_db_at_least( RANKRUSH_CRAWLER_DB_VERSION );
}

// Its own table, which WordPress has no API for: direct $wpdb calls, the table name through %i.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Create or upgrade the table. Safe to run twice; true only when the table exists. */
function rankrush_install_crawlers() {
	global $wpdb;
	$table   = rankrush_crawler_table();
	$charset = $wpdb->get_charset_collate();
	// The path is up to 400 characters, over MySQL's index limit on utf8mb4: the key uses path_hash = md5( path ).
	dbDelta(
		"CREATE TABLE {$table} (
  day date NOT NULL,
  bot varchar(40) NOT NULL,
  path_hash char(32) NOT NULL,
  status tinyint(3) unsigned NOT NULL DEFAULT 2,
  verified tinyint(3) unsigned NOT NULL DEFAULT 2,
  path varchar(400) NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  last_at datetime NOT NULL,
  PRIMARY KEY  (day,bot,path_hash,status,verified)
) {$charset};"
	);
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * Count one hit.
 *
 * @param string $day      Y-m-d, UTC.
 * @param string $bot      Registry token.
 * @param string $path     rankrush_crawler_path() of the request.
 * @param int    $status   rankrush_crawler_status_class() of the response.
 * @param int    $verified RANKRUSH_CRAWLER_VERIFIED / _NOT_VERIFIED / _UNKNOWN.
 */
function rankrush_record_crawler_hit( $day, $bot, $path, $status, $verified ) {
	global $wpdb;
	$today = get_option( RANKRUSH_CRAWLER_DAY_OPTION );
	$today = is_array( $today ) && isset( $today['day'], $today['rows'] ) && $today['day'] === $day ? $today : null;
	if ( $today && $today['rows'] >= RANKRUSH_CRAWLER_DAY_ROWS ) {
		$path = RANKRUSH_CRAWLER_OVERFLOW_PATH;
	}
	$now      = gmdate( 'Y-m-d H:i:s' );
	$affected = $wpdb->query(
		$wpdb->prepare(
			'INSERT INTO %i (day, bot, path_hash, status, verified, path, hits, last_at) VALUES (%s, %s, %s, %d, %d, %s, 1, %s)
			ON DUPLICATE KEY UPDATE hits = hits + 1, last_at = %s',
			rankrush_crawler_table(),
			$day,
			$bot,
			md5( $path ),
			$status,
			$verified,
			$path,
			$now,
			$now
		)
	);
	// 1 = a new row, 2 = an existing row counted up.
	if ( 1 !== $affected ) {
		return;
	}
	if ( ! $today ) {
		// The first new row of the day: start the day's count and drop what is past keeping.
		$today = array(
			'day'  => $day,
			'rows' => 0,
		);
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', rankrush_crawler_table(), gmdate( 'Y-m-d', strtotime( $day . ' -' . RANKRUSH_CRAWLER_KEEP_DAYS . ' days' ) ) ) );
	}
	++$today['rows'];
	update_option( RANKRUSH_CRAWLER_DAY_OPTION, $today, false );
}

/**
 * Rows from $since (Y-m-d, UTC) on, in a stable order, one page at a time.
 *
 * @return array { rows: [...], more: bool }
 */
function rankrush_crawler_rows( $since, $page, $per_page ) {
	global $wpdb;
	$found = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT day, bot, path, status, verified, hits FROM %i WHERE day >= %s ORDER BY day, bot, path_hash, status, verified LIMIT %d OFFSET %d',
			rankrush_crawler_table(),
			$since,
			$per_page + 1,
			( $page - 1 ) * $per_page
		),
		ARRAY_A
	);
	$found = is_array( $found ) ? $found : array();
	$more  = count( $found ) > $per_page;
	$rows  = array();
	foreach ( array_slice( $found, 0, $per_page ) as $row ) {
		$rows[] = array(
			'day'      => $row['day'],
			'bot'      => $row['bot'],
			'path'     => $row['path'],
			'status'   => (int) $row['status'] . 'xx',
			'verified' => RANKRUSH_CRAWLER_UNKNOWN === (int) $row['verified'] ? null : RANKRUSH_CRAWLER_VERIFIED === (int) $row['verified'],
			'hits'     => (int) $row['hits'],
		);
	}
	return array(
		'rows' => $rows,
		'more' => $more,
	);
}

/**
 * The dashboard's numbers from $since (Y-m-d, UTC) on: the same rows the app
 * reads, added up. Nothing here is decided or scored.
 *
 * @return array { total, pages, verified, not_verified, days: [day => hits], bots: [...] }
 */
function rankrush_crawler_summary( $since ) {
	global $wpdb;
	$table = rankrush_crawler_table();
	$bots  = (array) $wpdb->get_results(
		$wpdb->prepare(
			'SELECT bot, SUM(hits) AS hits, COUNT(DISTINCT path_hash) AS pages,
				SUM(CASE WHEN verified = %d THEN hits ELSE 0 END) AS verified,
				SUM(CASE WHEN verified = %d THEN hits ELSE 0 END) AS not_verified,
				MAX(last_at) AS last_at
			FROM %i WHERE day >= %s GROUP BY bot ORDER BY hits DESC',
			RANKRUSH_CRAWLER_VERIFIED,
			RANKRUSH_CRAWLER_NOT_VERIFIED,
			$table,
			$since
		),
		ARRAY_A
	);
	$days  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT day, SUM(hits) AS hits FROM %i WHERE day >= %s GROUP BY day', $table, $since ), ARRAY_A );
	$out   = array(
		'total'        => 0,
		'pages'        => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT path_hash) FROM %i WHERE day >= %s', $table, $since ) ),
		'verified'     => 0,
		'not_verified' => 0,
		'days'         => array(),
		'bots'         => array(),
	);
	foreach ( $bots as $row ) {
		$out['bots'][]         = array(
			'bot'          => $row['bot'],
			'hits'         => (int) $row['hits'],
			'pages'        => (int) $row['pages'],
			'verified'     => (int) $row['verified'],
			'not_verified' => (int) $row['not_verified'],
			'unknown'      => (int) $row['hits'] - (int) $row['verified'] - (int) $row['not_verified'],
			'last_at'      => $row['last_at'],
		);
		$out['total']         += (int) $row['hits'];
		$out['verified']      += (int) $row['verified'];
		$out['not_verified']  += (int) $row['not_verified'];
	}
	foreach ( $days as $row ) {
		$out['days'][ $row['day'] ] = (int) $row['hits'];
	}
	return $out;
}

/**
 * One page of the pages crawlers read from $since on, most-read first,
 * optionally only paths containing $search.
 *
 * @return array { rows: [{ path, hits, bots, errors, last_at }], total }
 */
function rankrush_crawler_pages( $since, $search, $page, $per_page ) {
	global $wpdb;
	$table = rankrush_crawler_table();
	// Paths are stored lower case. No search = '%', which every path matches, so the SQL stays one fixed string.
	$like  = '' !== $search ? '%' . $wpdb->esc_like( strtolower( $search ) ) . '%' : '%';
	$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT path_hash) FROM %i WHERE day >= %s AND path LIKE %s', $table, $since, $like ) );
	$pages = (array) $wpdb->get_results(
		$wpdb->prepare(
			'SELECT path_hash, path, SUM(hits) AS hits, SUM(CASE WHEN status >= 4 THEN hits ELSE 0 END) AS errors, MAX(last_at) AS last_at
			FROM %i WHERE day >= %s AND path LIKE %s GROUP BY path_hash, path ORDER BY hits DESC, path LIMIT %d OFFSET %d',
			$table,
			$since,
			$like,
			$per_page,
			( $page - 1 ) * $per_page
		),
		ARRAY_A
	);
	// Which crawlers read each of those pages: a second query, not GROUP_CONCAT, which SQLite (WordPress Playground) lacks.
	$page_bots = array();
	if ( $pages ) {
		$hashes = wp_list_pluck( $pages, 'path_hash' );
		$found  = (array) $wpdb->get_results(
			// One %s per hash in the IN list, filled by ...$hashes; the sniff cannot count a spread replacement.
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$wpdb->prepare(
				'SELECT path_hash, bot, SUM(hits) AS hits FROM %i WHERE day >= %s AND path_hash IN (' . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . ') GROUP BY path_hash, bot ORDER BY hits DESC',
				$table,
				$since,
				...$hashes
			),
			ARRAY_A
		);
		foreach ( $found as $row ) {
			$page_bots[ $row['path_hash'] ][] = $row['bot'];
		}
	}
	$rows = array();
	foreach ( $pages as $row ) {
		$rows[] = array(
			'path'    => $row['path'],
			'hits'    => (int) $row['hits'],
			'bots'    => isset( $page_bots[ $row['path_hash'] ] ) ? implode( ', ', $page_bots[ $row['path_hash'] ] ) : '',
			'errors'  => (int) $row['errors'],
			'last_at' => $row['last_at'],
		);
	}
	return array(
		'rows'  => $rows,
		'total' => $total,
	);
}

// phpcs:enable
