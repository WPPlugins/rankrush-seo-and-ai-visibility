<?php
/**
 * The change log table: one row per change to one field of one post or term,
 * oldest first by id. Append-only: a row is never edited, so the RankRush app
 * pulls it by id (GET /changes?after=<id>).
 *
 * What a row holds: when, which object, who (RankRush or a person, and that
 * person's WordPress account: the site's own staff, never a visitor), which
 * field, the old and new value cut to 300 characters (a body change keeps
 * only the word difference), and a short detail.
 *
 * Bounded lazily on a write (no cron):
 *   - rows older than RANKRUSH_CHANGE_KEEP_DAYS are deleted on the first row
 *     of each day;
 *   - after RANKRUSH_CHANGE_DAY_ROWS rows in one day (a bulk import), further
 *     changes that day are not logged.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The schema version the change table last changed in (see includes/core/schema.php).
const RANKRUSH_CHANGE_DB_VERSION = '0.7.0';
const RANKRUSH_CHANGE_KEEP_DAYS  = 365;
const RANKRUSH_CHANGE_DAY_ROWS   = 10000;
const RANKRUSH_CHANGE_DAY_OPTION = 'rankrush_change_day';

function rankrush_change_table() {
	global $wpdb;
	return $wpdb->prefix . 'rankrush_changes';
}

function rankrush_changes_ready() {
	return rankrush_db_at_least( RANKRUSH_CHANGE_DB_VERSION );
}

// Its own table, which WordPress has no API for: direct $wpdb calls, the table name through %i.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/** Create or upgrade the table. Safe to run twice; true only when the table exists. */
function rankrush_install_changes() {
	global $wpdb;
	$table   = rankrush_change_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  at datetime NOT NULL,
  object varchar(4) NOT NULL,
  object_type varchar(32) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  actor varchar(10) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  field varchar(40) NOT NULL,
  old_value varchar(300) NOT NULL DEFAULT '',
  new_value varchar(300) NOT NULL DEFAULT '',
  detail varchar(200) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY object (object,object_id,id),
  KEY at (at)
) {$charset};"
	);
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * Log one change.
 *
 * @param string $object      post | term.
 * @param string $object_type The post type or taxonomy.
 * @param int    $object_id   The post or term id.
 * @param string $field       title, slug, content, excerpt, status, name, description, seo_title, meta_description,
 *                            focus_keyword, keywords, created, revision_sent, revision_published, redirect.
 * @param string $old         rankrush_change_value() of the old value ('' when none).
 * @param string $new         rankrush_change_value() of the new value ('' when none).
 * @param string $detail      A short note ("+120 words", "Yoast SEO", "from /old-address").
 */
function rankrush_record_change( $object, $object_type, $object_id, $field, $old, $new, $detail = '' ) {
	global $wpdb;
	if ( ! rankrush_changes_ready() || ! apply_filters( 'rankrush_log_changes', true ) ) {
		return;
	}
	if ( rankrush_log_full( RANKRUSH_CHANGE_DAY_OPTION, RANKRUSH_CHANGE_DAY_ROWS ) ) {
		return;
	}
	$who = rankrush_change_who();
	if ( '' !== $who['via'] ) {
		$detail = '' === $detail ? $who['via'] : $detail . ', ' . $who['via'];
	}
	$wpdb->insert(
		rankrush_change_table(),
		array(
			'at'          => gmdate( 'Y-m-d H:i:s' ),
			'object'      => $object,
			'object_type' => substr( (string) $object_type, 0, 32 ),
			'object_id'   => (int) $object_id,
			'actor'       => $who['actor'],
			'user_id'     => $who['user_id'],
			'field'       => substr( (string) $field, 0, 40 ),
			'old_value'   => (string) $old,
			'new_value'   => (string) $new,
			'detail'      => function_exists( 'mb_substr' ) ? mb_substr( (string) $detail, 0, 200, 'UTF-8' ) : substr( (string) $detail, 0, 200 ),
		),
		array( '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
	);
	rankrush_log_new_row( RANKRUSH_CHANGE_DAY_OPTION, rankrush_change_table(), 'at', RANKRUSH_CHANGE_KEEP_DAYS );
}

/**
 * Rows after $after_id (and, when given, at or after $since), oldest first.
 *
 * @return array { rows: [...], more: bool }
 */
function rankrush_change_rows( $after_id, $since, $per_page ) {
	global $wpdb;
	$since = '' === $since ? '1970-01-01 00:00:00' : $since;
	$found = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT * FROM %i WHERE id > %d AND at >= %s ORDER BY id LIMIT %d',
			rankrush_change_table(),
			(int) $after_id,
			$since,
			$per_page + 1
		),
		ARRAY_A
	);
	$found = rankrush_rows_page( $found, $per_page );
	return array(
		'rows' => array_map( 'rankrush_change_item', $found['rows'] ),
		'more' => $found['more'],
	);
}

/** The newest changes to one post or term, for its edit screen. */
function rankrush_object_changes( $object, $object_id, $limit = 50 ) {
	global $wpdb;
	if ( ! rankrush_changes_ready() ) {
		return array();
	}
	$found = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT * FROM %i WHERE object = %s AND object_id = %d ORDER BY id DESC LIMIT %d',
			rankrush_change_table(),
			$object,
			(int) $object_id,
			$limit
		),
		ARRAY_A
	);
	return is_array( $found ) ? array_map( 'rankrush_change_item', $found ) : array();
}

/** One row as the REST route and the screens use it. */
function rankrush_change_item( $row ) {
	$user = (int) $row['user_id'] ? get_userdata( (int) $row['user_id'] ) : false;
	$path = '';
	if ( 'post' === $row['object'] ) {
		$link = get_permalink( (int) $row['object_id'] );
	} else {
		$link = get_term_link( (int) $row['object_id'], $row['object_type'] );
	}
	if ( is_string( $link ) && '' !== $link ) {
		$path = (string) wp_parse_url( $link, PHP_URL_PATH );
	}
	return array(
		'id'          => (int) $row['id'],
		'at'          => $row['at'],
		'object'      => $row['object'],
		'object_type' => $row['object_type'],
		'object_id'   => (int) $row['object_id'],
		'path'        => '' === $path ? null : $path,
		'actor'       => $row['actor'],
		'user_id'     => (int) $row['user_id'],
		'user_name'   => $user ? $user->display_name : null,
		'field'       => $row['field'],
		'old'         => $row['old_value'],
		'new'         => $row['new_value'],
		'detail'      => $row['detail'],
	);
}

// phpcs:enable
