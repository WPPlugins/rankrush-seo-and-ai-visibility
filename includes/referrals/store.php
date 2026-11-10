<?php
/**
 * The AI visits table: one row per (UTC day, assistant, how we know, landing
 * page), counting visits. Never one row per visit, and nothing about the
 * visitor: no IP address, no cookie, no session, no query string.
 *
 * Bounded like the crawler table, lazily on a write (no cron):
 *   - rows older than RANKRUSH_REFERRAL_KEEP_DAYS are deleted on the first new
 *     row of each day;
 *   - after RANKRUSH_REFERRAL_DAY_ROWS new rows in one day, further new pages
 *     that day are counted under the path '*';
 *   - the path is reduced and capped by rankrush_request_path().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The schema version the AI visits table last changed in (see includes/core/schema.php).
const RANKRUSH_REFERRAL_DB_VERSION    = '0.6.0';
const RANKRUSH_REFERRAL_KEEP_DAYS     = 90;
const RANKRUSH_REFERRAL_DAY_ROWS      = 5000;
const RANKRUSH_REFERRAL_DAY_OPTION    = 'rankrush_referral_day';
const RANKRUSH_REFERRAL_OVERFLOW_PATH = '*';

function rankrush_referral_table() {
	global $wpdb;
	return $wpdb->prefix . 'rankrush_ai_referrals';
}

function rankrush_referrals_ready() {
	return rankrush_db_at_least( RANKRUSH_REFERRAL_DB_VERSION );
}

// Its own table, which WordPress has no API for: direct $wpdb calls, the table name through %i.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Create or upgrade the table. Safe to run twice; true only when the table exists. */
function rankrush_install_referrals() {
	global $wpdb;
	$table   = rankrush_referral_table();
	$charset = $wpdb->get_charset_collate();
	// The path is up to 400 characters, over MySQL's index limit on utf8mb4: the key uses path_hash = md5( path ).
	dbDelta(
		"CREATE TABLE {$table} (
  day date NOT NULL,
  source varchar(20) NOT NULL,
  via varchar(8) NOT NULL,
  path_hash char(32) NOT NULL,
  path varchar(400) NOT NULL,
  visits int(10) unsigned NOT NULL DEFAULT 0,
  last_at datetime NOT NULL,
  PRIMARY KEY  (day,source,via,path_hash)
) {$charset};"
	);
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * Count one visit.
 *
 * @param string $source rankrush_ai_referral() source.
 * @param string $via    referrer | utm.
 * @param string $path   rankrush_request_path() of the landing page.
 */
function rankrush_record_ai_referral( $source, $via, $path ) {
	global $wpdb;
	if ( ! rankrush_referrals_ready() ) {
		return;
	}
	$day = gmdate( 'Y-m-d' );
	if ( rankrush_log_full( RANKRUSH_REFERRAL_DAY_OPTION, RANKRUSH_REFERRAL_DAY_ROWS ) ) {
		$path = RANKRUSH_REFERRAL_OVERFLOW_PATH;
	}
	$now      = gmdate( 'Y-m-d H:i:s' );
	$affected = $wpdb->query(
		$wpdb->prepare(
			'INSERT INTO %i (day, source, via, path_hash, path, visits, last_at) VALUES (%s, %s, %s, %s, %s, 1, %s)
			ON DUPLICATE KEY UPDATE visits = visits + 1, last_at = %s',
			rankrush_referral_table(),
			$day,
			$source,
			$via,
			md5( $path ),
			$path,
			$now,
			$now
		)
	);
	// 1 = a new row, 2 = an existing row counted up.
	if ( 1 === $affected ) {
		rankrush_log_new_row( RANKRUSH_REFERRAL_DAY_OPTION, rankrush_referral_table(), 'day', RANKRUSH_REFERRAL_KEEP_DAYS );
	}
}

/**
 * Rows from $since (Y-m-d, UTC) on, in a stable order, one page at a time.
 *
 * @return array { rows: [...], more: bool }
 */
function rankrush_referral_rows( $since, $page, $per_page ) {
	global $wpdb;
	$found = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT day, source, via, path, visits, last_at FROM %i WHERE day >= %s ORDER BY day, source, via, path_hash LIMIT %d OFFSET %d',
			rankrush_referral_table(),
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
			'day'     => $row['day'],
			'source'  => $row['source'],
			'via'     => $row['via'],
			'path'    => $row['path'],
			'visits'  => (int) $row['visits'],
			'last_at' => $row['last_at'],
		);
	}
	return array(
		'rows' => $rows,
		'more' => $found['more'],
	);
}

/**
 * The admin screen's numbers from $since on: visits per assistant and the
 * pages they landed on. The same rows the app reads, added up.
 *
 * @return array { total, sources: [source => visits], pages: [{ path, visits, sources, last_at }],
 *                 latest: [{ day, source, via, path, visits, last_at }], most recent first }
 */
function rankrush_referral_summary( $since, $limit = 50 ) {
	global $wpdb;
	$table   = rankrush_referral_table();
	$sources = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT source, SUM(visits) AS visits FROM %i WHERE day >= %s GROUP BY source ORDER BY visits DESC', $table, $since ), ARRAY_A );
	$pages   = (array) $wpdb->get_results(
		$wpdb->prepare(
			'SELECT path, source, SUM(visits) AS visits, MAX(last_at) AS last_at FROM %i WHERE day >= %s GROUP BY path_hash, path, source ORDER BY visits DESC LIMIT %d',
			$table,
			$since,
			$limit * 5
		),
		ARRAY_A
	);
	$latest  = (array) $wpdb->get_results(
		$wpdb->prepare(
			'SELECT day, source, via, path, visits, last_at FROM %i WHERE day >= %s ORDER BY last_at DESC LIMIT %d',
			$table,
			$since,
			$limit
		),
		ARRAY_A
	);
	$out     = array(
		'total'   => 0,
		'sources' => array(),
		'pages'   => array(),
		'latest'  => array(),
	);
	foreach ( $latest as $row ) {
		$row['visits']   = (int) $row['visits'];
		$out['latest'][] = $row;
	}
	foreach ( $sources as $row ) {
		$out['sources'][ $row['source'] ] = (int) $row['visits'];
		$out['total']                    += (int) $row['visits'];
	}
	// Per page: the visits added up, and which assistants sent them, most first.
	$by_path = array();
	foreach ( $pages as $row ) {
		if ( ! isset( $by_path[ $row['path'] ] ) ) {
			$by_path[ $row['path'] ] = array(
				'path'    => $row['path'],
				'visits'  => 0,
				'sources' => array(),
				'last_at' => '',
			);
		}
		$by_path[ $row['path'] ]['visits']   += (int) $row['visits'];
		$by_path[ $row['path'] ]['sources'][] = $row['source'];
		// Y-m-d H:i:s compares as text.
		$by_path[ $row['path'] ]['last_at'] = max( $by_path[ $row['path'] ]['last_at'], (string) $row['last_at'] );
	}
	usort(
		$by_path,
		function ( $a, $b ) {
			return $b['visits'] - $a['visits'];
		}
	);
	foreach ( array_slice( $by_path, 0, $limit ) as $row ) {
		$row['sources']  = implode( ', ', $row['sources'] );
		$out['pages'][] = $row;
	}
	return $out;
}

// phpcs:enable
