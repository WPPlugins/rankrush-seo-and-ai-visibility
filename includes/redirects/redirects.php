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
	$home = wp_parse_url( home_url() );
	$port = isset( $home['port'] ) ? ':' . $home['port'] : '';
	return $home['scheme'] . '://' . $home['host'] . $port . user_trailingslashit( '/' . $key );
}

/** True when the URL is on this site's host (www. or not). */
function rankrush_is_this_site( $url ) {
	$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
	$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	return '' !== $host && preg_replace( '/^www\./', '', strtolower( $host ) ) === preg_replace( '/^www\./', '', strtolower( $home ) );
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

add_filter(
	'rankrush_features',
	function ( $features ) {
		$features[] = 'redirects';
		return $features;
	}
);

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

// ---- targets ----------------------------------------------------------------

/** A row's target as { type, id, taxonomy, url }. */
function rankrush_row_target( $row ) {
	return array(
		'type'     => (string) $row->target_type,
		'id'       => (int) $row->target_id,
		'taxonomy' => (string) $row->target_taxonomy,
		'url'      => (string) $row->target_url,
	);
}

/** The path key a post has, or had while it was published: drafts and the trash keep their old address in mind. */
function rankrush_post_key( $post ) {
	$post = get_post( $post );
	if ( ! $post ) {
		return '';
	}
	if ( 'publish' === $post->post_status ) {
		return rankrush_redirect_key( get_permalink( $post ) );
	}
	// get_permalink() of a draft is ?p=<id>; the 'sample' filter makes it build the pretty address (as get_sample_permalink() does).
	$sample              = clone $post;
	$sample->post_status = 'publish';
	$sample->filter      = 'sample';
	if ( 'trash' === $post->post_status ) {
		$desired = (string) get_post_meta( $post->ID, '_wp_desired_post_slug', true );
		if ( '' !== $desired ) {
			$sample->post_name = $desired;
		}
	}
	return '' === $sample->post_name ? '' : rankrush_redirect_key( get_permalink( $sample ) );
}

/** Where a target is live now: its URL, or '' when it is not (an unpublished post, a deleted term). */
function rankrush_target_live_url( $target ) {
	if ( 'post' === $target['type'] ) {
		$post = get_post( (int) $target['id'] );
		return ( $post && 'publish' === $post->post_status ) ? (string) get_permalink( $post ) : '';
	}
	if ( 'term' === $target['type'] ) {
		$term = get_term( (int) $target['id'], (string) $target['taxonomy'] );
		if ( ! $term instanceof WP_Term ) {
			return '';
		}
		$link = get_term_link( $term );
		return is_wp_error( $link ) ? '' : (string) $link;
	}
	return rankrush_is_this_site( $target['url'] ) ? (string) $target['url'] : '';
}

/** The address a target has or had, as a path key, even when it is not live: how a chain is followed. */
function rankrush_target_key( $target ) {
	if ( 'post' === $target['type'] ) {
		return rankrush_post_key( (int) $target['id'] );
	}
	$live = rankrush_target_live_url( $target );
	return '' === $live ? '' : rankrush_redirect_key( $live );
}

/**
 * Where a redirect to $target lands: the target's URL while it is live, else
 * wherever the redirect from the target's own address lands, at most
 * RANKRUSH_REDIRECT_HOPS hops. A chain is followed here, not collapsed when
 * it is written, so Undo on one link of it puts the rest back as it was.
 *
 * @param array    $target { type, id, taxonomy, url }.
 * @param string[] $seen   Path keys already on the way (the source first).
 * @return array { url: '' when nothing live is reached, loop: true when the chain comes back to $seen }
 */
function rankrush_follow( $target, $seen ) {
	for ( $hop = 0; $hop <= RANKRUSH_REDIRECT_HOPS; $hop++ ) {
		$own = rankrush_target_key( $target );
		if ( '' !== $own && in_array( $own, $seen, true ) ) {
			return array(
				'url'  => '',
				'loop' => true,
			);
		}
		$live = rankrush_target_live_url( $target );
		// A plain URL is not known to be live when its address is itself redirected (a -> /b/, b -> /c/): follow it.
		$row = '' === $own ? null : rankrush_redirect_by_source( $own );
		if ( 'url' === $target['type'] && $row ) {
			$live = '';
		}
		if ( '' !== $live ) {
			return array(
				'url'  => $live,
				'loop' => false,
			);
		}
		if ( ! $row ) {
			break;
		}
		$seen[] = $own;
		$target = rankrush_row_target( $row );
	}
	return array(
		'url'  => '',
		'loop' => false,
	);
}

/**
 * Add one redirect. Every redirect on the site is written through here.
 *
 * Refuses the home page as a source and a target that leads back to the
 * source; a row with the same source is replaced (the newest redirect from an
 * address wins). A target that is itself redirected away is left as it is:
 * the chain is followed when someone visits.
 *
 * @param string $source        Path key (rankrush_redirect_key()).
 * @param array  $target        { type: post|term|url, id, taxonomy, url }.
 * @param string $reason        merge | slug | manual.
 * @param int    $source_object For merge: the post set to draft, so Undo can republish it.
 * @return int|WP_Error The row id.
 */
function rankrush_insert_redirect( $source, $target, $reason, $source_object = 0 ) {
	if ( ! rankrush_redirects_ready() ) {
		return new WP_Error( 'rankrush_db', __( 'The RankRush redirects table is not ready yet. Reload the page and try again.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 503 ) );
	}
	$source = strtolower( trim( (string) $source, '/' ) );
	if ( '' === $source || rankrush_redirect_key( home_url( '/' ) ) === $source ) {
		return new WP_Error( 'rankrush_home', __( 'The home page cannot be redirected.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	if ( mb_strlen( $source ) > 400 ) {
		return new WP_Error( 'rankrush_too_long', __( 'That address is too long to redirect.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	$target = wp_parse_args(
		$target,
		array(
			'type'     => 'post',
			'id'       => 0,
			'taxonomy' => '',
			'url'      => '',
		)
	);
	if ( 'url' === $target['type'] && ! rankrush_is_this_site( $target['url'] ) ) {
		return new WP_Error( 'rankrush_not_this_site', __( 'A redirect can only point at a page of this site.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	$follow = rankrush_follow( $target, array( $source ) );
	if ( $follow['loop'] ) {
		return new WP_Error( 'rankrush_loop', __( 'That redirect would lead back to its own address.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	return rankrush_write_redirect_row(
		array(
			'source'          => $source,
			'target_type'     => $target['type'],
			'target_id'       => 'url' === $target['type'] ? 0 : (int) $target['id'],
			'target_taxonomy' => 'term' === $target['type'] ? (string) $target['taxonomy'] : '',
			'target_url'      => 'url' === $target['type'] ? esc_url_raw( $target['url'] ) : null,
			'reason'          => in_array( $reason, array( 'merge', 'slug', 'manual' ), true ) ? $reason : 'manual',
			'source_object'   => (int) $source_object,
		)
	);
}

/** One row as the API returns it. `$full` adds what the redirects screen and /redirects/all need. */
function rankrush_redirect_item( $row, $full = false ) {
	$item = array(
		'id'     => (int) $row->id,
		'url'    => rankrush_key_url( $row->source ),
		'from'   => (int) $row->source_object,
		'at'     => (string) $row->created_at,
		'reason' => (string) $row->reason,
		'hits'   => (int) $row->hits,
	);
	if ( $full ) {
		$target           = rankrush_row_target( $row );
		$follow           = rankrush_follow( $target, array( (string) $row->source ) );
		$item['source']   = (string) $row->source;
		$item['code']     = (int) $row->code;
		$item['last_hit'] = $row->last_hit ? (string) $row->last_hit : null;
		$item['target']   = array(
			'type'     => $target['type'],
			'id'       => $target['id'],
			'taxonomy' => $target['taxonomy'],
			'title'    => rankrush_target_title( $target ),
			// Where a visit lands today ('' when nothing live is reached).
			'url'      => $follow['url'],
		);
	}
	return $item;
}

function rankrush_target_title( $target ) {
	if ( 'post' === $target['type'] ) {
		return get_the_title( (int) $target['id'] );
	}
	if ( 'term' === $target['type'] ) {
		$term = get_term( (int) $target['id'], $target['taxonomy'] );
		return $term instanceof WP_Term ? $term->name : '';
	}
	return '';
}

/** The term a URL of this site is the archive of, or null. Matches the last path segment as a slug, then the whole address. */
function rankrush_url_to_term( $url ) {
	$key  = rankrush_redirect_key( $url );
	$slug = basename( $key );
	if ( '' === $slug ) {
		return null;
	}
	foreach ( rankrush_taxonomies() as $taxonomy ) {
		// Slugs are stored percent-encoded (lower case) when they hold non-ASCII letters.
		foreach ( array_unique( array( $slug, strtolower( rawurlencode( $slug ) ) ) ) as $candidate ) {
			$term = get_term_by( 'slug', $candidate, $taxonomy );
			if ( $term instanceof WP_Term ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) && rankrush_redirect_key( $link ) === $key ) {
					return $term;
				}
			}
		}
	}
	return null;
}

/** A path ("old-page", "/shop/old") or a URL of this site → path key, or a WP_Error. A bare path is relative to the site's home. */
function rankrush_address_key( $address ) {
	$address = trim( (string) $address );
	if ( '' === $address ) {
		return new WP_Error( 'rankrush_empty', __( 'Enter an address.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	if ( preg_match( '#^https?://#i', $address ) ) {
		if ( ! rankrush_is_this_site( $address ) ) {
			return new WP_Error( 'rankrush_not_this_site', __( 'Only addresses on this site can be redirected.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
		}
		return rankrush_redirect_key( $address );
	}
	return rankrush_redirect_key( home_url( '/' . ltrim( $address, '/' ) ) );
}

/**
 * A redirect by hand: from an address of this site to a URL of this site.
 * A target that is a post or a term is stored as that object, so the
 * redirect follows it when it moves; anything else is kept as a URL.
 *
 * @return int|WP_Error The row id.
 */
function rankrush_add_manual_redirect( $source, $target ) {
	$key = rankrush_address_key( $source );
	if ( is_wp_error( $key ) ) {
		return $key;
	}
	$target = trim( (string) $target );
	if ( '' !== $target && ! preg_match( '#^https?://#i', $target ) ) {
		$target = home_url( '/' . ltrim( $target, '/' ) );
	}
	$target = esc_url_raw( $target, array( 'http', 'https' ) );
	if ( '' === $target || ! rankrush_is_this_site( $target ) ) {
		return new WP_Error( 'rankrush_not_this_site', __( 'A redirect can only point at a page of this site.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	$post_id = url_to_postid( $target );
	if ( $post_id && 'publish' === get_post_status( $post_id ) ) {
		return rankrush_insert_redirect(
			$key,
			array(
				'type' => 'post',
				'id'   => $post_id,
			),
			'manual'
		);
	}
	$term = rankrush_url_to_term( $target );
	if ( $term ) {
		return rankrush_insert_redirect(
			$key,
			array(
				'type'     => 'term',
				'id'       => $term->term_id,
				'taxonomy' => $term->taxonomy,
			),
			'manual'
		);
	}
	return rankrush_insert_redirect(
		$key,
		array(
			'type' => 'url',
			'url'  => $target,
		),
		'manual'
	);
}

// ---- automatic: an address changed ------------------------------------------

/**
 * A published post moved to a new address (slug or parent changed): the old
 * address follows it. And whatever moved to an address makes that address
 * live again, so a redirect from it is removed.
 */
function rankrush_post_address_changed( $post_id, $after, $before ) {
	if ( 'publish' !== $after->post_status || ! in_array( $after->post_type, rankrush_post_types(), true ) || ! rankrush_redirects_ready() ) {
		return;
	}
	$new = rankrush_redirect_key( get_permalink( $after ) );
	$old = 'publish' === $before->post_status ? rankrush_redirect_key( get_permalink( $before ) ) : '';
	if ( 'publish' === $before->post_status && $old === $new ) {
		return;
	}
	rankrush_delete_redirect_source( $new );
	if ( '' !== $old ) {
		rankrush_insert_redirect(
			$old,
			array(
				'type' => 'post',
				'id'   => (int) $post_id,
			),
			'slug'
		);
	}
}
add_action( 'post_updated', 'rankrush_post_address_changed', 10, 3 );

/** A new post published straight away: its address is live. */
function rankrush_new_post_address( $post_id, $post, $update ) {
	if ( ! $update && 'publish' === $post->post_status && in_array( $post->post_type, rankrush_post_types(), true ) ) {
		rankrush_delete_redirect_source( rankrush_redirect_key( get_permalink( $post ) ) );
	}
}
add_action( 'wp_insert_post', 'rankrush_new_post_address', 10, 3 );

/** Addresses of a term (and of its sub-terms, whose addresses contain it) before an edit: path keys by term id. */
$GLOBALS['rankrush_term_keys_before'] = array();

function rankrush_term_before_edit( $term_id, $taxonomy ) {
	if ( ! in_array( $taxonomy, rankrush_taxonomies(), true ) ) {
		return;
	}
	$ids = array( (int) $term_id );
	if ( is_taxonomy_hierarchical( $taxonomy ) ) {
		$children = get_term_children( (int) $term_id, $taxonomy );
		if ( is_array( $children ) ) {
			$ids = array_merge( $ids, array_slice( array_map( 'intval', $children ), 0, 200 ) );
		}
	}
	$before = array();
	foreach ( $ids as $id ) {
		$link = get_term_link( $id, $taxonomy );
		if ( ! is_wp_error( $link ) ) {
			$before[ $id ] = rankrush_redirect_key( $link );
		}
	}
	$GLOBALS['rankrush_term_keys_before'][ $taxonomy ] = $before;
}
add_action( 'edit_terms', 'rankrush_term_before_edit', 10, 2 );

function rankrush_term_after_edit( $term_id, $tt_id, $taxonomy ) {
	if ( empty( $GLOBALS['rankrush_term_keys_before'][ $taxonomy ] ) || ! rankrush_redirects_ready() ) {
		return;
	}
	$before = $GLOBALS['rankrush_term_keys_before'][ $taxonomy ];
	unset( $GLOBALS['rankrush_term_keys_before'][ $taxonomy ] );
	foreach ( $before as $id => $old ) {
		$link = get_term_link( (int) $id, $taxonomy );
		$new  = is_wp_error( $link ) ? '' : rankrush_redirect_key( $link );
		if ( '' === $new || $new === $old ) {
			continue;
		}
		rankrush_delete_redirect_source( $new );
		rankrush_insert_redirect(
			$old,
			array(
				'type'     => 'term',
				'id'       => (int) $id,
				'taxonomy' => $taxonomy,
			),
			'slug'
		);
	}
}
add_action( 'edited_term', 'rankrush_term_after_edit', 10, 3 );

function rankrush_new_term_address( $term_id, $tt_id, $taxonomy ) {
	if ( in_array( $taxonomy, rankrush_taxonomies(), true ) ) {
		$link = get_term_link( (int) $term_id, $taxonomy );
		if ( ! is_wp_error( $link ) ) {
			rankrush_delete_redirect_source( rankrush_redirect_key( $link ) );
		}
	}
}
add_action( 'created_term', 'rankrush_new_term_address', 10, 3 );

// ---- the front end ----------------------------------------------------------

/**
 * True when WordPress found nothing live for this request: a 404, or a post
 * that is not published. The second case is a logged-in editor visiting a
 * page that was merged away: WordPress shows them the draft instead of a 404,
 * and they should land where everyone else does.
 */
function rankrush_nothing_live_here() {
	if ( is_404() ) {
		return true;
	}
	// is_preview() is true here too (WordPress counts showing a draft to its
	// editor as a preview), so only an explicit ?preview= is a real preview.
	if ( ! is_singular() || '' !== (string) get_query_var( 'preview' ) ) {
		return false;
	}
	$post = get_queried_object();
	return $post instanceof WP_Post && in_array( $post->post_status, array( 'draft', 'pending', 'trash' ), true );
}

/** A redirected address answers 301 (or the row's code), before WordPress's own 404 handling and old-slug guess. */
function rankrush_serve_redirect() {
	if ( is_admin() || ! rankrush_redirects_ready() || ! rankrush_nothing_live_here() ) {
		return;
	}
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$key = rankrush_redirect_key( $uri );
	$row = '' === $key ? null : rankrush_redirect_by_source( $key );
	if ( ! $row ) {
		return;
	}
	$follow = rankrush_follow( rankrush_row_target( $row ), array( $key ) );
	$url    = $follow['url'];
	if ( '' === $url ) {
		return;
	}
	global $wpdb;
	// The hit counter on our own table (no WordPress API for it); not cached on purpose, it changes on every hit.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_hit = %s WHERE id = %d', rankrush_redirects_table(), gmdate( 'Y-m-d H:i:s' ), $row->id ) );

	$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
	if ( '' !== $query ) {
		$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $query;
	}
	$code = in_array( (int) $row->code, array( 301, 302, 307, 308 ), true ) ? (int) $row->code : 301;
	wp_safe_redirect( $url, $code, 'RankRush' );
	exit;
}
add_action( 'template_redirect', 'rankrush_serve_redirect', 1 );

// ---- REST -------------------------------------------------------------------

/** The target named by a request: { type, id, taxonomy }, a term's taxonomy taken from the term itself. */
function rankrush_rest_target( WP_REST_Request $request ) {
	$type   = 'term' === $request->get_param( 'type' ) ? 'term' : 'post';
	$target = array(
		'type'     => $type,
		'id'       => (int) $request->get_param( 'target' ),
		'taxonomy' => '',
		'url'      => '',
	);
	if ( 'term' === $type ) {
		$term               = get_term( $target['id'], (string) $request->get_param( 'taxonomy' ) );
		$target['taxonomy'] = $term instanceof WP_Term ? $term->taxonomy : sanitize_key( (string) $request->get_param( 'taxonomy' ) );
	}
	return $target;
}

function rankrush_can_redirect_to( WP_REST_Request $request ) {
	$target = rankrush_rest_target( $request );
	if ( ! $target['id'] ) {
		return false;
	}
	return 'term' === $target['type'] ? current_user_can( 'edit_term', $target['id'] ) : current_user_can( 'edit_post', $target['id'] );
}

function rankrush_can_manage_redirects() {
	return current_user_can( 'edit_others_posts' );
}

function rankrush_rest_list_redirects( WP_REST_Request $request ) {
	$target = rankrush_rest_target( $request );
	return rest_ensure_response( array( 'redirects' => rankrush_redirects_to( $target['id'], $target['type'] ) ) );
}

/** Merge: each source page goes back to draft and its address redirects to the target. */
function rankrush_rest_add_redirects( WP_REST_Request $request ) {
	$target = rankrush_rest_target( $request );
	$live   = rankrush_target_live_url( $target );
	if ( '' === $live ) {
		return new WP_Error( 'rankrush_target', __( 'The page to keep must be published first.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	$target_key = rankrush_redirect_key( $live );
	$home_key   = rankrush_redirect_key( home_url( '/' ) );
	$done       = array();
	$skipped    = array();

	foreach ( (array) $request->get_param( 'sources' ) as $url ) {
		$url  = esc_url_raw( (string) $url, array( 'http', 'https' ) );
		$key  = rankrush_redirect_key( $url );
		$skip = '';
		if ( '' === $url || ! rankrush_is_this_site( $url ) ) {
			$skip = 'not_this_site';
		} elseif ( '' === $key || $home_key === $key ) {
			$skip = 'home';
		} elseif ( $key === $target_key ) {
			$skip = 'same_page';
		}
		if ( $skip ) {
			$skipped[] = array(
				'url'    => $url,
				'reason' => $skip,
			);
			continue;
		}
		// Already merged here (a second click, or the app retrying): report it as done.
		$existing = rankrush_redirect_by_source( $key );
		if ( $existing && 'merge' === $existing->reason && $existing->target_type === $target['type'] && (int) $existing->target_id === $target['id'] ) {
			$done[] = array(
				'url'  => $url,
				'from' => (int) $existing->source_object,
			);
			continue;
		}
		$from = url_to_postid( $url );
		if ( $from && 'post' === $target['type'] && $from === $target['id'] ) {
			$skip = 'same_page';
		} elseif ( ! $from || 'publish' !== get_post_status( $from ) ) {
			$skip = 'not_a_published_page';
		} elseif ( ! current_user_can( 'edit_post', $from ) ) {
			$skip = 'no_permission';
		}
		if ( $skip ) {
			$skipped[] = array(
				'url'    => $url,
				'reason' => $skip,
			);
			continue;
		}
		// The page's own address, which is what visitors and search engines have.
		$id = rankrush_insert_redirect( rankrush_post_key( $from ), $target, 'merge', $from );
		if ( is_wp_error( $id ) ) {
			$skipped[] = array(
				'url'    => $url,
				'reason' => $id->get_error_code(),
			);
			continue;
		}
		// Back to draft: its address stops being a page; the content stays for Undo or for copying from.
		$drafted = wp_update_post(
			array(
				'ID'          => $from,
				'post_status' => 'draft',
			),
			true
		);
		if ( is_wp_error( $drafted ) ) {
			rankrush_delete_redirect( $id );
			$skipped[] = array(
				'url'    => $url,
				'reason' => 'draft_failed',
			);
			continue;
		}
		$done[] = array(
			'url'  => $url,
			'from' => (int) $from,
		);
	}
	return rest_ensure_response(
		array(
			'redirected' => $done,
			'skipped'    => $skipped,
		)
	);
}

/**
 * Undo every merge to the target: republish each source page and remove its
 * redirect. Slug and manual redirects to the target stay.
 * `restored` is { url, from } per page; `undone` (the URLs alone) is 0.1.4's shape.
 */
function rankrush_rest_undo_redirects( WP_REST_Request $request ) {
	$target   = rankrush_rest_target( $request );
	$restored = array();
	$undone   = array();
	$skipped  = array();
	foreach ( rankrush_redirect_rows_to( $target['id'], $target['type'], 'merge' ) as $row ) {
		$url  = rankrush_key_url( $row->source );
		$from = (int) $row->source_object;
		// Undoing a merge changes the source page too, so the caller must be allowed to edit it, not only the
		// target. A source page that no longer exists: only someone who manages redirects may drop its redirect.
		$allowed = $from && get_post( $from ) ? current_user_can( 'edit_post', $from ) : rankrush_can_manage_redirects();
		if ( ! $allowed ) {
			$skipped[] = array(
				'url'    => $url,
				'reason' => 'no_permission',
			);
			continue;
		}
		rankrush_delete_redirect( $row->id );
		if ( $from && 'draft' === get_post_status( $from ) ) {
			wp_update_post(
				array(
					'ID'          => $from,
					'post_status' => 'publish',
				)
			);
		}
		$restored[] = array(
			'url'  => $url,
			'from' => $from,
		);
		$undone[]   = $url;
	}
	return rest_ensure_response(
		array(
			'restored' => $restored,
			'undone'   => $undone,
			'skipped'  => $skipped,
		)
	);
}

function rankrush_rest_all_redirects( WP_REST_Request $request ) {
	list( $rows, $total ) = rankrush_query_redirects( (string) $request->get_param( 'search' ), max( 1, (int) $request->get_param( 'page' ) ) );
	$items                = array();
	foreach ( $rows as $row ) {
		$items[] = rankrush_redirect_item( $row, true );
	}
	return rest_ensure_response(
		array(
			'redirects' => $items,
			'total'     => $total,
		)
	);
}

function rankrush_rest_manual_redirect( WP_REST_Request $request ) {
	$id = rankrush_add_manual_redirect( $request->get_param( 'source' ), $request->get_param( 'target' ) );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	return rest_ensure_response( array( 'redirect' => rankrush_redirect_item( rankrush_redirect_by_id( $id ), true ) ) );
}

function rankrush_rest_delete_redirect( WP_REST_Request $request ) {
	$id = (int) $request->get_param( 'id' );
	if ( ! rankrush_redirect_by_id( $id ) ) {
		return new WP_Error( 'rankrush_not_found', __( 'No such redirect.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 404 ) );
	}
	rankrush_delete_redirect( $id );
	return rest_ensure_response( array( 'deleted' => $id ) );
}

function rankrush_register_redirect_routes() {
	$target = array(
		'target'   => array(
			'type'     => 'integer',
			'required' => true,
		),
		'type'     => array(
			'type'    => 'string',
			'enum'    => array( 'post', 'term' ),
			'default' => 'post',
		),
		'taxonomy' => array(
			'type'    => 'string',
			'default' => '',
		),
	);
	register_rest_route(
		'rankrush/v1',
		'/redirects',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'rankrush_rest_list_redirects',
				'permission_callback' => 'rankrush_can_redirect_to',
				'args'                => $target,
			),
			array(
				'methods'             => 'POST',
				'callback'            => 'rankrush_rest_add_redirects',
				'permission_callback' => 'rankrush_can_redirect_to',
				'args'                => $target + array(
					'sources' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
						'required' => true,
						'maxItems' => 50,
					),
				),
			),
			array(
				'methods'             => 'DELETE',
				'callback'            => 'rankrush_rest_undo_redirects',
				'permission_callback' => 'rankrush_can_redirect_to',
				'args'                => $target,
			),
		)
	);
	register_rest_route(
		'rankrush/v1',
		'/redirects/all',
		array(
			'methods'             => 'GET',
			'callback'            => 'rankrush_rest_all_redirects',
			'permission_callback' => 'rankrush_can_manage_redirects',
			'args'                => array(
				'search' => array(
					'type'    => 'string',
					'default' => '',
				),
				'page'   => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
			),
		)
	);
	register_rest_route(
		'rankrush/v1',
		'/redirects/manual',
		array(
			'methods'             => 'POST',
			'callback'            => 'rankrush_rest_manual_redirect',
			'permission_callback' => 'rankrush_can_manage_redirects',
			'args'                => array(
				'source' => array(
					'type'     => 'string',
					'required' => true,
				),
				'target' => array(
					'type'     => 'string',
					'required' => true,
				),
			),
		)
	);
	register_rest_route(
		'rankrush/v1',
		'/redirects/(?P<id>\d+)',
		array(
			'methods'             => 'DELETE',
			'callback'            => 'rankrush_rest_delete_redirect',
			'permission_callback' => 'rankrush_can_manage_redirects',
		)
	);
}
add_action( 'rest_api_init', 'rankrush_register_redirect_routes' );
