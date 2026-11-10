<?php
/**
 * Every permanent (301) redirect on the site, in one table.
 *
 * Three things add redirects, and all of them go through
 * rankrush_insert_redirect(), so the same rules hold for every one (no loops,
 * never the home page, the newest redirect from an address wins):
 *
 *   merge   competing pages redirected to the page RankRush keeps. Each
 *           source page goes back to draft (its content stays, nothing is
 *           deleted); Undo republishes it and removes the redirect.
 *   slug    a published post, or a category / tag / product category, moved
 *           to a new address: the old address follows it.
 *   manual  added by hand under Tools › RankRush Redirects, or by the app.
 *
 * A redirect answers only when WordPress has nothing live at that address (a
 * 404, or a page that is no longer published), so it never covers a live page.
 *
 * REST, namespace rankrush/v1. The RankRush app calls it with the site's
 * Application Password, the editor box with the login cookie and a nonce:
 *
 *   GET    /redirects?target=<id>&type=post|term&taxonomy=<tax>  the redirects to that page or term
 *   POST   /redirects { target, type?, taxonomy?, sources[] }    merge: redirect those pages to it
 *   DELETE /redirects { target, type?, taxonomy? }               undo every merge to it
 *   GET    /redirects/all?search=&page=                          every redirect, 50 a page
 *   POST   /redirects/manual { source, target }                  one redirect by hand
 *   DELETE /redirects/<id>                                       remove one redirect
 *
 * The table is created and upgraded by includes/core/schema.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The schema version the redirects table last changed in (see includes/core/schema.php).
const RANKRUSH_REDIRECTS_DB_VERSION = '0.3.0';
// 0.1.4 kept redirects in this option (path => { to, from, at, by }); 0.3.0 moves them into the table.
const RANKRUSH_REDIRECTS_OPTION = 'rankrush_redirects';
const RANKRUSH_REDIRECT_HOPS    = 5;

function rankrush_redirects_table() {
	global $wpdb;
	return $wpdb->prefix . 'rankrush_redirects';
}

/** A URL's path as the lookup key: lower case, decoded, no leading or trailing slash, '' for the home page. */
function rankrush_redirect_key( $url ) {
	$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
	return strtolower( trim( rawurldecode( $path ), '/' ) );
}

/** The full URL of a path key on this site (keys keep the install's sub folder, so it is added to the host, not to home_url()). */
function rankrush_key_url( $key ) {
	return rankrush_path_url( user_trailingslashit( '/' . $key ) );
}

// ---- the table ------------------------------------------------------------
//
// The redirects live in their own table, which WordPress has no API for, so
// every read and write below is a direct $wpdb call. The table name is passed
// with the %i identifier placeholder. The one lookup on the front end
// (rankrush_redirect_by_source) is cached; every write bumps the cache's
// last-changed stamp.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

const RANKRUSH_REDIRECTS_CACHE = 'rankrush_redirects';

/** Every write to the table calls this, so cached lookups are never stale. */
function rankrush_redirects_changed() {
	// wp_cache_set_last_changed() needs WordPress 6.3; this is what it does.
	wp_cache_set( 'last_changed', microtime(), RANKRUSH_REDIRECTS_CACHE );
}

/** The cache's last-changed stamp. wp_cache_get_last_changed() needs WordPress 6.3; this is what it does. */
function rankrush_redirects_last_changed() {
	$last = wp_cache_get( 'last_changed', RANKRUSH_REDIRECTS_CACHE );
	if ( ! $last ) {
		$last = microtime();
		wp_cache_set( 'last_changed', $last, RANKRUSH_REDIRECTS_CACHE );
	}
	return $last;
}

/**
 * Create or upgrade the table, then move 0.1.4's option into it.
 *
 * `source` can be 400 characters, longer than MySQL allows in a unique index
 * on utf8mb4 (767 or 3072 bytes, depending on the server), so uniqueness sits
 * on `source_hash` = md5( source ) and every lookup goes through it.
 */
function rankrush_install_redirects() {
	global $wpdb;
	$table   = rankrush_redirects_table();
	$charset = $wpdb->get_charset_collate();
	// dbDelta's format: one column per line, two spaces after PRIMARY KEY, KEY not INDEX.
	dbDelta(
		"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(400) NOT NULL,
  source_hash char(32) NOT NULL,
  target_type varchar(10) NOT NULL DEFAULT 'post',
  target_id bigint(20) unsigned NOT NULL DEFAULT 0,
  target_taxonomy varchar(64) NOT NULL DEFAULT '',
  target_url text NULL,
  code smallint(5) unsigned NOT NULL DEFAULT 301,
  reason varchar(20) NOT NULL DEFAULT 'manual',
  source_object bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  last_hit datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY source_hash (source_hash),
  KEY target (target_type,target_id)
) {$charset};"
	);
	if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
		return false;
	}
	rankrush_migrate_redirect_option();
	return true;
}

function rankrush_redirects_ready() {
	return rankrush_db_at_least( RANKRUSH_REDIRECTS_DB_VERSION );
}

rankrush_add_feature( 'redirects', '__return_true' );

/**
 * 0.1.4's option → rows (reason merge). Safe to run twice: an address that
 * already has a row keeps it, and the option is deleted only at the end.
 * Raw inserts: this runs on plugins_loaded, before permalinks can be built,
 * so the insert rules (which resolve targets) cannot run yet. These rows
 * passed the same checks when 0.1.4 added them.
 */
function rankrush_migrate_redirect_option() {
	$map = get_option( RANKRUSH_REDIRECTS_OPTION, false );
	if ( false === $map ) {
		return;
	}
	foreach ( (array) $map as $path => $r ) {
		$key = strtolower( trim( rawurldecode( (string) $path ), '/' ) );
		if ( '' === $key || ! is_array( $r ) || empty( $r['to'] ) || rankrush_redirect_by_source( $key ) ) {
			continue;
		}
		rankrush_write_redirect_row(
			array(
				'source'        => $key,
				'target_type'   => 'post',
				'target_id'     => (int) $r['to'],
				'reason'        => 'merge',
				'source_object' => isset( $r['from'] ) ? (int) $r['from'] : 0,
				'created_by'    => isset( $r['by'] ) ? (int) $r['by'] : 0,
				'created_at'    => ! empty( $r['at'] ) ? (string) $r['at'] : gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}
	delete_option( RANKRUSH_REDIRECTS_OPTION );
}

/** Insert one row as given, replacing the row with the same source. Use rankrush_insert_redirect() for the rules. */
function rankrush_write_redirect_row( $data ) {
	global $wpdb;
	$data = wp_parse_args(
		$data,
		array(
			'target_type'     => 'post',
			'target_id'       => 0,
			'target_taxonomy' => '',
			'target_url'      => null,
			'code'            => 301,
			'reason'          => 'manual',
			'source_object'   => 0,
			'created_by'      => get_current_user_id(),
			'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			'hits'            => 0,
		)
	);
	$data['source_hash'] = md5( $data['source'] );
	$wpdb->delete( rankrush_redirects_table(), array( 'source_hash' => $data['source_hash'] ) );
	$inserted = $wpdb->insert( rankrush_redirects_table(), $data );
	rankrush_redirects_changed();
	if ( false === $inserted ) {
		return new WP_Error( 'rankrush_db', __( 'The redirect could not be saved.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 500 ) );
	}
	return (int) $wpdb->insert_id;
}

function rankrush_redirect_by_source( $key ) {
	global $wpdb;
	$cache_key = md5( $key ) . ':' . rankrush_redirects_last_changed();
	$found     = false;
	$row       = wp_cache_get( $cache_key, RANKRUSH_REDIRECTS_CACHE, false, $found );
	if ( $found ) {
		return $row ? $row : null;
	}
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE source_hash = %s', rankrush_redirects_table(), md5( $key ) ) );
	wp_cache_set( $cache_key, $row ? $row : 0, RANKRUSH_REDIRECTS_CACHE );
	return $row;
}

function rankrush_redirect_by_id( $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', rankrush_redirects_table(), $id ) );
}

function rankrush_delete_redirect( $id ) {
	global $wpdb;
	$deleted = (bool) $wpdb->delete( rankrush_redirects_table(), array( 'id' => (int) $id ) );
	rankrush_redirects_changed();
	return $deleted;
}

/** An address is live again (something moved to it): no redirect may answer for it any more. */
function rankrush_delete_redirect_source( $key ) {
	global $wpdb;
	if ( '' === $key || ! rankrush_redirects_ready() ) {
		return;
	}
	$wpdb->delete( rankrush_redirects_table(), array( 'source_hash' => md5( $key ) ) );
	rankrush_redirects_changed();
}

/**
 * The redirects to one post or term, as rows.
 *
 * @param int    $target_id Post id or term id (term ids are unique across taxonomies).
 * @param string $type      post | term.
 * @param string $reason    Only this reason, or '' for all.
 */
function rankrush_redirect_rows_to( $target_id, $type = 'post', $reason = '' ) {
	global $wpdb;
	if ( ! rankrush_redirects_ready() ) {
		return array();
	}
	$table = rankrush_redirects_table();
	if ( '' !== $reason ) {
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE target_type = %s AND target_id = %d AND reason = %s ORDER BY id ASC', $table, $type, $target_id, $reason ) );
	}
	return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE target_type = %s AND target_id = %d ORDER BY id ASC', $table, $type, $target_id ) );
}

/** The redirects to one post or term, as the API returns them. */
function rankrush_redirects_to( $target_id, $type = 'post', $reason = '' ) {
	return array_map( 'rankrush_redirect_item', rankrush_redirect_rows_to( $target_id, $type, $reason ) );
}

/** A page of every redirect, newest first, optionally only those whose address or target URL contains $search. */
function rankrush_query_redirects( $search = '', $page = 1, $per_page = 50 ) {
	global $wpdb;
	if ( ! rankrush_redirects_ready() ) {
		return array( array(), 0 );
	}
	$table  = rankrush_redirects_table();
	$offset = ( max( 1, (int) $page ) - 1 ) * $per_page;
	$search = trim( (string) $search );
	if ( '' === $search ) {
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $table, $per_page, $offset ) );
		return array( (array) $rows, $total );
	}
	// An address typed with its domain or slashes matches its path key.
	$needle = preg_match( '#^https?://#i', $search ) ? rankrush_redirect_key( $search ) : strtolower( trim( $search, '/' ) );
	$like   = '%' . $wpdb->esc_like( $needle ) . '%';
	$total  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source LIKE %s OR target_url LIKE %s', $table, $like, $like ) );
	$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE source LIKE %s OR target_url LIKE %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, $like, $like, $per_page, $offset ) );
	return array( (array) $rows, $total );
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

