<?php
/**
 * Serving: a redirected address answers 301 on the front end, only when nothing is live there.
 *
 * Part of the redirects module: see store.php for what a redirect is and the REST contract.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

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
	$key = rankrush_redirect_key( rankrush_request_uri() );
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

