<?php
/**
 * The sitemap at /sitemap.xml, with a <lastmod> on every page.
 *
 * WordPress (5.5+) already builds a good sitemap, but at /wp-sitemap.xml and
 * without a last-modified date. This module does not build a second one: it
 * serves WordPress's own sitemap index at /sitemap.xml too, names that address
 * in robots.txt, and adds each post's modified time to its entry, so search
 * engines and AI crawlers (and RankRush's own audit) can tell what changed.
 * /wp-sitemap.xml keeps working, for anyone who submitted it.
 *
 * It steps aside, and WordPress's behaviour is untouched, when:
 *   - WordPress's sitemaps are off: an SEO plugin with its own sitemap (Yoast,
 *     Rank Math, All in One SEO and SEOPress switch them off), or a site that
 *     asks search engines not to index it;
 *   - the site uses plain permalinks (no pretty address to serve);
 *   - `rankrush_sitemap` returns false.
 *
 * Hot path: one string compare per front-end request (on `request`); nothing
 * is stored, nothing is fetched.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** True when /sitemap.xml is served by this plugin (see the file header for when it is not). */
function rankrush_sitemap_on() {
	if ( ! apply_filters( 'rankrush_sitemap', true ) || ! function_exists( 'wp_sitemaps_get_server' ) ) {
		return false;
	}
	global $wp_rewrite;
	if ( ! $wp_rewrite || ! $wp_rewrite->using_permalinks() ) {
		return false;
	}
	$server = wp_sitemaps_get_server();
	return $server && $server->sitemaps_enabled();
}

/** The address the sitemap index is served at. */
function rankrush_sitemap_url() {
	return home_url( '/sitemap.xml' );
}

/** True when the current request is for /sitemap.xml. */
function rankrush_is_sitemap_request() {
	return rankrush_is_sitemap_path(
		rankrush_request_path( rankrush_request_uri() ),
		(string) wp_parse_url( home_url(), PHP_URL_PATH )
	);
}

/**
 * /sitemap.xml becomes WordPress's own sitemap index route (sitemap=index), which WordPress then renders on
 * template_redirect exactly as it renders /wp-sitemap.xml.
 *
 * @param array $query_vars The query vars WordPress parsed from the request.
 */
function rankrush_sitemap_request( $query_vars ) {
	if ( is_admin() || ! rankrush_is_sitemap_request() || ! rankrush_sitemap_on() ) {
		return $query_vars;
	}
	rankrush_state( 'sitemap.served', true );
	return array( 'sitemap' => 'index' );
}
add_filter( 'request', 'rankrush_sitemap_request' );

/**
 * WordPress's canonical redirect would send /sitemap.xml on to /wp-sitemap.xml (the one index address it knows);
 * the request this plugin routed stays where it is.
 *
 * @param string|false $redirect_url Where WordPress would redirect.
 */
function rankrush_sitemap_no_canonical( $redirect_url ) {
	return rankrush_state( 'sitemap.served' ) ? false : $redirect_url;
}
add_filter( 'redirect_canonical', 'rankrush_sitemap_no_canonical' );

/**
 * robots.txt names /sitemap.xml instead of /wp-sitemap.xml. Runs after WordPress adds its line (priority 0).
 *
 * @param string $output    robots.txt so far.
 * @param bool   $is_public Whether the site asks to be indexed.
 */
function rankrush_sitemap_robots( $output, $is_public ) {
	if ( ! $is_public || ! rankrush_sitemap_on() ) {
		return $output;
	}
	$core_url = esc_url( wp_sitemaps_get_server()->index->get_index_url() );
	return rankrush_robots_sitemap_line( $output, $core_url, esc_url( rankrush_sitemap_url() ) );
}
add_filter( 'robots_txt', 'rankrush_sitemap_robots', 1, 2 );

/**
 * Every post, page and product entry carries <lastmod>: the post's last modified time, in UTC (W3C format). Applies
 * to /wp-sitemap.xml too, whenever WordPress's sitemaps are the site's sitemap.
 *
 * @param array   $entry The entry: loc, and whatever other plugins added.
 * @param WP_Post $post  The post.
 */
function rankrush_sitemap_lastmod( $entry, $post ) {
	if ( ! isset( $entry['lastmod'] ) && apply_filters( 'rankrush_sitemap', true ) ) {
		$modified = get_post_modified_time( DATE_W3C, true, $post );
		if ( $modified ) {
			$entry['lastmod'] = $modified;
		}
	}
	return $entry;
}
add_filter( 'wp_sitemaps_posts_entry', 'rankrush_sitemap_lastmod', 10, 2 );

rankrush_add_feature( 'sitemap', 'rankrush_sitemap_on' );
