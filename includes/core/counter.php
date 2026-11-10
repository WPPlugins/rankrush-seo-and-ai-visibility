<?php
/**
 * The bookkeeping every daily log shares: crawler hits, agent calls, site
 * searches, AI visits and the change log. A module keeps its own literal
 * INSERT (its columns differ); everything around it lives here, once.
 *
 *   rankrush_log_today()       today's new-row count for a log, or null on the first write of a day
 *   rankrush_log_full()        true once a log reached its new rows for today
 *   rankrush_log_new_row()     after a new row: start the day (and drop what is past keeping), count it
 *   rankrush_rows_page()       one page of rows read with LIMIT per_page + 1, and whether more follow (pure)
 *
 * A log is described by its table, the column its age is read from, how many
 * days it keeps and how many new rows it takes a day. The day's count lives
 * in a non-autoloaded option, so nothing here grows autoload.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Today's new-row count, or null when nothing was written yet today (UTC).
 *
 * @param string $option The log's day option.
 * @return array|null { day, rows }
 */
function rankrush_log_today( $option ) {
	$today = get_option( $option );
	return is_array( $today ) && isset( $today['day'], $today['rows'] ) && gmdate( 'Y-m-d' ) === $today['day'] ? $today : null;
}

/** True once the log took $max new rows today. */
function rankrush_log_full( $option, $max ) {
	$today = rankrush_log_today( $option );
	return $today && (int) $today['rows'] >= (int) $max;
}

/**
 * Count a new row. On the first new row of a day, delete the rows older than $keep_days first: the cleanup piggybacks
 * on a write, there is no cron.
 *
 * @param string $option    The log's day option.
 * @param string $table     The log's table.
 * @param string $column    The date or datetime column its age is read from.
 * @param int    $keep_days How long rows are kept.
 */
function rankrush_log_new_row( $option, $table, $column, $keep_days ) {
	global $wpdb;
	$today = rankrush_log_today( $option );
	if ( ! $today ) {
		$today = array(
			'day'  => gmdate( 'Y-m-d' ),
			'rows' => 0,
		);
		// A log's own table, which WordPress has no API for; table and column through %i. A Y-m-d cutoff compares
		// correctly with a date and with a datetime column.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE %i < %s', $table, $column, rankrush_days_ago( $keep_days ) ) );
	}
	++$today['rows'];
	update_option( $option, $today, false );
}

/**
 * One page of rows read with LIMIT $per_page + 1: the first $per_page, and whether another page follows.
 *
 * @param array|null $found    What the query returned.
 * @param int        $per_page Rows a page.
 * @return array { rows, more }
 */
function rankrush_rows_page( $found, $per_page ) {
	$found = is_array( $found ) ? $found : array();
	return array(
		'rows' => array_slice( $found, 0, $per_page ),
		'more' => count( $found ) > $per_page,
	);
}
