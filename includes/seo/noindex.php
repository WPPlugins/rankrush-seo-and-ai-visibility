<?php
/**
 * Per-page noindex: RankRush hides a page from search engines ("shrink the indexable site"); the plugin applies it.
 *
 * Which pages is RankRush's decision (CLAUDE.md rule 1). The plugin stores the flag as private meta
 * `_rankrush_noindex` ('1' or absent) on posts and on the supported terms, and applies it:
 *
 *   - the page's robots meta: `noindex, follow`. With Yoast or Rank Math active it is handed to their robots filter
 *     (they print the tag); otherwise WordPress's own `wp_robots`. With another SEO plugin (`seo_plugin: 'other'` in
 *     GET /status) only `wp_robots` is set, which that plugin may replace: the app tells the owner to check it;
 *   - the sitemap: the page leaves WordPress's sitemap, Yoast's and Rank Math's.
 *
 * A flag is live on the next page render a cache does not answer.
 *
 *   POST /rankrush/v1/seo/noindex { urls: [url…] (≤ 500), noindex: bool }   (edit_posts, + edit per object)
 *        → { results: [{ url, status: ok | not_found | not_this_site | home | no_permission, object?, id? }] }
 *   GET  /rankrush/v1/seo/noindex → { pages: [{ url, object, id }] }       (the pages RankRush hid, ≤ 5,000)
 *   /status features += "noindex"
 *
 * Written with update_metadata(), never through /wp/v2, so a flip never moves a page's modified date. The change log
 * records every flip (field `noindex`).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_META_NOINDEX = '_rankrush_noindex';
const RANKRUSH_NOINDEX_MAX  = 500;
const RANKRUSH_NOINDEX_LIST = 5000;

/** The flag as stored: '1' or '' (absent). */
function rankrush_sanitize_noindex( $value ) {
	return ( true === $value || '1' === (string) $value || 'true' === (string) $value ) ? '1' : '';
}

function rankrush_register_noindex_meta() {
	$args = array(
		'type'              => 'string',
		'single'            => true,
		'show_in_rest'      => true,
		'sanitize_callback' => 'rankrush_sanitize_noindex',
	);
	foreach ( rankrush_post_types() as $type ) {
		register_post_meta( $type, RANKRUSH_META_NOINDEX, $args + array( 'auth_callback' => 'rankrush_can_edit_meta' ) );
	}
	foreach ( rankrush_taxonomies() as $taxonomy ) {
		register_term_meta( $taxonomy, RANKRUSH_META_NOINDEX, $args + array( 'auth_callback' => 'rankrush_can_edit_term_meta' ) );
	}
}
// After WooCommerce registers its taxonomies (init, priority 5), like the other SEO meta.
add_action( 'init', 'rankrush_register_noindex_meta', 20 );

/**
 * Who hides this post or term from search today: 'rankrush', 'yoast', 'rankmath', or '' when nobody does. The box
 * shows it, so the owner sees what the page prints.
 *
 * @param string $object post | term.
 * @param int    $id     The post or term id.
 */
function rankrush_noindex_source( $object, $id ) {
	$id = (int) $id;
	if ( '1' === get_metadata( $object, $id, RANKRUSH_META_NOINDEX, true ) ) {
		return 'rankrush';
	}
	$plugin = rankrush_seo_plugin();
	if ( 'rankmath' === $plugin ) {
		$robots = get_metadata( $object, $id, 'rank_math_robots', true );
		return is_array( $robots ) && in_array( 'noindex', $robots, true ) ? 'rankmath' : '';
	}
	if ( 'yoast' !== $plugin ) {
		return '';
	}
	if ( 'post' === $object ) {
		return '1' === (string) get_post_meta( $id, '_yoast_wpseo_meta-robots-noindex', true ) ? 'yoast' : '';
	}
	$term = get_term( $id );
	if ( $term instanceof WP_Term && class_exists( 'WPSEO_Taxonomy_Meta' ) && method_exists( 'WPSEO_Taxonomy_Meta', 'get_term_meta' ) ) {
		return 'noindex' === WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy, 'noindex' ) ? 'yoast' : '';
	}
	return '';
}

// ---- the page's robots meta --------------------------------------------------------------------------------------

/** True when the current front-end request is a page RankRush hid. */
function rankrush_current_noindex() {
	return '1' === rankrush_current_value( RANKRUSH_META_NOINDEX );
}

/**
 * WordPress's own robots meta (wp_robots, 5.7+): noindex, follow.
 *
 * @param array $robots directive => value.
 */
function rankrush_noindex_wp_robots( $robots ) {
	if ( ! rankrush_current_noindex() ) {
		return $robots;
	}
	unset( $robots['index'] );
	$robots['noindex'] = true;
	$robots['follow']  = true;
	return $robots;
}

/**
 * Yoast's (`wpseo_robots_array`) and Rank Math's (`rank_math/frontend/robots`) robots arrays: index => noindex.
 *
 * @param array $robots key => directive.
 */
function rankrush_noindex_plugin_robots( $robots ) {
	if ( ! rankrush_current_noindex() || ! is_array( $robots ) ) {
		return $robots;
	}
	$robots['index'] = 'noindex';
	return $robots;
}

function rankrush_hook_noindex() {
	$plugin = rankrush_seo_plugin();
	if ( 'yoast' === $plugin ) {
		add_filter( 'wpseo_robots_array', 'rankrush_noindex_plugin_robots' );
	} elseif ( 'rankmath' === $plugin ) {
		add_filter( 'rank_math/frontend/robots', 'rankrush_noindex_plugin_robots' );
	} else {
		add_filter( 'wp_robots', 'rankrush_noindex_wp_robots', 20 );
	}
}
add_action( 'wp', 'rankrush_hook_noindex' );

// ---- sitemaps (not the hot path: a meta query here is fine) --------------------------------------------------------

/** A query's meta_query with "not hidden by RankRush" added. */
function rankrush_noindex_meta_query( $args ) {
	$clause = array(
		'key'     => RANKRUSH_META_NOINDEX,
		'compare' => 'NOT EXISTS',
	);
	$args['meta_query'] = empty( $args['meta_query'] ) ? array( $clause ) : array( 'relation' => 'AND', $clause, $args['meta_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- sitemap queries only, not the front end.
	return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'rankrush_noindex_meta_query' );
add_filter( 'wp_sitemaps_taxonomies_query_args', 'rankrush_noindex_meta_query' );

/**
 * The ids RankRush hid, of posts or of terms, at most RANKRUSH_NOINDEX_LIST.
 *
 * @param string $object post | term.
 * @return int[]
 */
function rankrush_noindexed_ids( $object ) {
	global $wpdb;
	$table = 'term' === $object ? $wpdb->termmeta : $wpdb->postmeta;
	$id    = 'term' === $object ? 'term_id' : 'post_id';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed read on meta_key, for sitemaps and the app's list.
	$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i WHERE meta_key = %s AND meta_value = %s LIMIT %d', $id, $table, RANKRUSH_META_NOINDEX, '1', RANKRUSH_NOINDEX_LIST ) );
	return array_map( 'intval', $ids );
}

/**
 * Yoast's sitemap: the hidden posts and terms are left out.
 *
 * @param int[] $ids Ids already left out.
 */
function rankrush_noindex_yoast_posts( $ids ) {
	return array_merge( (array) $ids, rankrush_noindexed_ids( 'post' ) );
}
add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', 'rankrush_noindex_yoast_posts' );

function rankrush_noindex_yoast_terms( $ids ) {
	return array_merge( (array) $ids, rankrush_noindexed_ids( 'term' ) );
}
add_filter( 'wpseo_exclude_from_sitemap_by_term_ids', 'rankrush_noindex_yoast_terms' );

/**
 * Rank Math's sitemap: an entry for a hidden post or term is dropped.
 *
 * @param array|false $url    The entry.
 * @param string      $type   post | term | user.
 * @param object      $object The WP_Post or WP_Term.
 */
function rankrush_noindex_rankmath_entry( $url, $type, $object ) {
	if ( $object instanceof WP_Post && '1' === get_post_meta( $object->ID, RANKRUSH_META_NOINDEX, true ) ) {
		return false;
	}
	if ( $object instanceof WP_Term && '1' === get_term_meta( $object->term_id, RANKRUSH_META_NOINDEX, true ) ) {
		return false;
	}
	return $url;
}
add_filter( 'rank_math/sitemap/entry', 'rankrush_noindex_rankmath_entry', 10, 3 );

// ---- REST ----------------------------------------------------------------------------------------------------------

/**
 * Hide or show pages, by URL.
 *
 * @param string[] $urls    Pages of this site.
 * @param bool     $noindex Hide (true) or show again (false).
 * @return array[] One { url, status, object?, id? } per URL, in order.
 */
function rankrush_set_noindex( $urls, $noindex ) {
	$protected = array_filter( array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ) );
	$results   = array();
	foreach ( array_slice( (array) $urls, 0, RANKRUSH_NOINDEX_MAX ) as $url ) {
		$url    = esc_url_raw( (string) $url, array( 'http', 'https' ) );
		$result = array( 'url' => $url );
		$target = rankrush_is_this_site( $url ) ? rankrush_url_to_object( $url, rankrush_taxonomies() ) : null;
		if ( '' === $url || ! rankrush_is_this_site( $url ) ) {
			$result['status'] = 'not_this_site';
		} elseif ( '' === rankrush_path_key( $url ) || ( $target && 'post' === $target['object'] && in_array( $target['id'], $protected, true ) ) ) {
			$result['status'] = 'home';
		} elseif ( ! $target ) {
			$result['status'] = 'not_found';
		} elseif ( ! current_user_can( 'post' === $target['object'] ? 'edit_post' : 'edit_term', $target['id'] ) ) {
			$result['status'] = 'no_permission';
		} else {
			if ( $noindex ) {
				update_metadata( $target['object'], $target['id'], RANKRUSH_META_NOINDEX, '1' );
			} else {
				delete_metadata( $target['object'], $target['id'], RANKRUSH_META_NOINDEX );
			}
			$result += array(
				'status' => 'ok',
				'object' => $target['object'],
				'id'     => $target['id'],
			);
		}
		$results[] = $result;
	}
	return $results;
}

function rankrush_rest_set_noindex( WP_REST_Request $request ) {
	return rest_ensure_response( array( 'results' => rankrush_set_noindex( $request->get_param( 'urls' ), (bool) $request->get_param( 'noindex' ) ) ) );
}

function rankrush_rest_list_noindex() {
	$pages = array();
	foreach ( rankrush_noindexed_ids( 'post' ) as $id ) {
		$pages[] = array(
			'url'    => (string) get_permalink( $id ),
			'object' => 'post',
			'id'     => $id,
		);
	}
	foreach ( rankrush_noindexed_ids( 'term' ) as $id ) {
		$link    = get_term_link( $id );
		$pages[] = array(
			'url'    => is_wp_error( $link ) ? '' : (string) $link,
			'object' => 'term',
			'id'     => $id,
		);
	}
	return rest_ensure_response( array( 'pages' => $pages ) );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'rankrush/v1',
			'/seo/noindex',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => 'rankrush_rest_list_noindex',
					'permission_callback' => function () {
						return current_user_can( 'edit_posts' );
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => 'rankrush_rest_set_noindex',
					'permission_callback' => function () {
						return current_user_can( 'edit_posts' );
					},
					'args'                => array(
						'urls'    => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'string' ),
							'required' => true,
							'maxItems' => RANKRUSH_NOINDEX_MAX,
						),
						'noindex' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}
);

rankrush_add_feature( 'noindex', '__return_true' );
