<?php
/**
 * The agent calls table: one row per (UTC day, tool, client, question,
 * filters, country, language), counting calls. Never one row per request, and nothing about the
 * caller beyond the assistant's name: no IP address, no session, no visitor.
 *
 * Bounded the same way as the crawler table, lazily on a write (no cron):
 *   - rows older than RANKRUSH_AGENT_KEEP_DAYS are deleted on the first new
 *     row of each day;
 *   - after RANKRUSH_AGENT_DAY_ROWS new rows in one day, further new questions
 *     that day are counted under the query '*';
 *   - the question is cleaned and capped by rankrush_agent_clean_query().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The schema version the agent calls table last changed in (see includes/core/schema.php).
const RANKRUSH_AGENT_DB_VERSION     = '0.5.0';
const RANKRUSH_AGENT_KEEP_DAYS      = 90;
const RANKRUSH_AGENT_DAY_ROWS       = 5000;
const RANKRUSH_AGENT_DAY_OPTION     = 'rankrush_agent_day';
const RANKRUSH_AGENT_OVERFLOW_QUERY = '*';

function rankrush_agent_table() {
	global $wpdb;
	return $wpdb->prefix . 'rankrush_agent_calls';
}

function rankrush_agents_ready() {
	return rankrush_db_at_least( RANKRUSH_AGENT_DB_VERSION );
}

// Its own table, which WordPress has no API for: direct $wpdb calls, the table name through %i.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Create or upgrade the table. Safe to run twice; true only when the table exists. */
function rankrush_install_agents() {
	global $wpdb;
	$table   = rankrush_agent_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
  day date NOT NULL,
  tool varchar(40) NOT NULL,
  client varchar(20) NOT NULL,
  query_hash char(32) NOT NULL,
  query varchar(200) NOT NULL,
  filters varchar(400) NOT NULL,
  country char(2) NOT NULL DEFAULT '',
  language varchar(12) NOT NULL DEFAULT '',
  language_from varchar(8) NOT NULL DEFAULT '',
  results smallint(5) unsigned NOT NULL DEFAULT 0,
  calls int(10) unsigned NOT NULL DEFAULT 0,
  last_at datetime NOT NULL,
  PRIMARY KEY  (day,tool,client,query_hash)
) {$charset};"
	);
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * Count one call.
 *
 * @param string $tool    Tool name.
 * @param string $client  rankrush_agent_client() token.
 * @param string $query   rankrush_agent_clean_query() text ('' for tools without a question).
 * @param string $filters rankrush_agent_filters() JSON.
 * @param int    $results  How many results the call returned (the latest call's count is kept).
 * @param string $country  rankrush_agent_country() ('' when the agent sent none).
 * @param string $language rankrush_agent_language() or rankrush_agent_header_language() ('' when unknown).
 * @param string $language_from 'agent' (a tool argument), 'header' (Accept-Language) or ''.
 */
function rankrush_record_agent_call( $tool, $client, $query, $filters, $results, $country = '', $language = '', $language_from = '' ) {
	global $wpdb;
	if ( ! rankrush_agents_ready() ) {
		return;
	}
	$day   = gmdate( 'Y-m-d' );
	$today = get_option( RANKRUSH_AGENT_DAY_OPTION );
	$today = is_array( $today ) && isset( $today['day'], $today['rows'] ) && $today['day'] === $day ? $today : null;
	if ( $today && $today['rows'] >= RANKRUSH_AGENT_DAY_ROWS ) {
		$query    = RANKRUSH_AGENT_OVERFLOW_QUERY;
		$filters  = '{}';
		$country  = '';
		$language = '';
	}
	$results  = max( 0, min( 65535, (int) $results ) );
	$now      = gmdate( 'Y-m-d H:i:s' );
	$affected = $wpdb->query(
		$wpdb->prepare(
			'INSERT INTO %i (day, tool, client, query_hash, query, filters, country, language, language_from, results, calls, last_at) VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %d, 1, %s)
			ON DUPLICATE KEY UPDATE calls = calls + 1, results = %d, last_at = %s',
			rankrush_agent_table(),
			$day,
			$tool,
			$client,
			// The same question from another country or in another language is its own row.
			md5( $query . '|' . $filters . '|' . $country . '|' . $language ),
			$query,
			$filters,
			$country,
			$language,
			$language_from,
			$results,
			$now,
			$results,
			$now
		)
	);
	// 1 = a new row, 2 = an existing row counted up.
	if ( 1 !== $affected ) {
		return;
	}
	if ( ! $today ) {
		$today = array(
			'day'  => $day,
			'rows' => 0,
		);
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', rankrush_agent_table(), gmdate( 'Y-m-d', strtotime( $day . ' -' . RANKRUSH_AGENT_KEEP_DAYS . ' days' ) ) ) );
	}
	++$today['rows'];
	update_option( RANKRUSH_AGENT_DAY_OPTION, $today, false );
}

/**
 * Rows from $since (Y-m-d, UTC) on, in a stable order, one page at a time.
 *
 * @return array { rows: [...], more: bool }
 */
function rankrush_agent_rows( $since, $page, $per_page ) {
	global $wpdb;
	$found = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT day, tool, client, query, filters, country, language, language_from, results, calls, last_at FROM %i WHERE day >= %s ORDER BY day, tool, client, query_hash LIMIT %d OFFSET %d',
			rankrush_agent_table(),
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
		$filters = json_decode( (string) $row['filters'], true );
		$rows[]  = array(
			'day'     => $row['day'],
			'tool'    => $row['tool'],
			'client'  => $row['client'],
			'query'   => $row['query'],
			'filters' => is_array( $filters ) ? (object) $filters : new stdClass(),
			'country'       => '' === $row['country'] ? null : $row['country'],
			'language'      => '' === $row['language'] ? null : $row['language'],
			'language_from' => '' === $row['language_from'] ? null : $row['language_from'],
			'results' => (int) $row['results'],
			'calls'   => (int) $row['calls'],
			'last_at' => $row['last_at'],
		);
	}
	return array(
		'rows' => $rows,
		'more' => $more,
	);
}
/**
 * The admin screen's numbers from $since on: calls per assistant and the most
 * asked questions. The same rows the app reads, added up; nothing scored.
 *
 * @return array { total, clients: [client => calls], top: [{ tool, query, country, language, calls, results }] }
 */
function rankrush_agent_summary( $since, $limit = 50 ) {
	global $wpdb;
	$table   = rankrush_agent_table();
	$clients = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT client, SUM(calls) AS calls FROM %i WHERE day >= %s GROUP BY client ORDER BY calls DESC', $table, $since ), ARRAY_A );
	$top     = (array) $wpdb->get_results(
		$wpdb->prepare(
			'SELECT tool, query, country, language, SUM(calls) AS calls, MAX(results) AS results FROM %i WHERE day >= %s AND query <> %s GROUP BY tool, query, country, language ORDER BY calls DESC LIMIT %d',
			$table,
			$since,
			'',
			$limit
		),
		ARRAY_A
	);
	$out     = array(
		'total'   => 0,
		'clients' => array(),
		'top'     => array(),
	);
	foreach ( $clients as $row ) {
		$out['clients'][ $row['client'] ] = (int) $row['calls'];
		$out['total']                    += (int) $row['calls'];
	}
	foreach ( $top as $row ) {
		$out['top'][] = array(
			'tool'    => $row['tool'],
			'query'    => $row['query'],
			'country'  => $row['country'],
			'language' => $row['language'],
			'calls'    => (int) $row['calls'],
			'results'  => (int) $row['results'],
		);
	}
	return $out;
}
// phpcs:enable
