<?php
/**
 * Count what visitors type into the site's own search box: the WordPress
 * search (?s=) and the WooCommerce product search (?s=&post_type=product).
 *
 * On `wp`, after the main query ran, so the result count is known. Only the
 * first page of a search, only GET, only a person's browser: not wp-admin,
 * cron, AJAX or REST, not a prefetch, not a bot or script, and not the site's
 * own team (anyone who can edit posts). A search a cache plugin answers never
 * reaches PHP and is not counted (most caches never cache searches).
 *
 * Filters:
 *   rankrush_log_searches  return false to stop counting.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function rankrush_log_site_search() {
	if ( ! is_search() || is_paged() || is_admin() || wp_doing_cron() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( 'GET' !== rankrush_server_value( 'REQUEST_METHOD' ) ) {
		return;
	}
	if ( ! rankrush_searches_ready() || ! apply_filters( 'rankrush_log_searches', true ) || current_user_can( 'edit_posts' ) ) {
		return;
	}
	$purpose = rankrush_server_value( 'HTTP_SEC_PURPOSE' );
	if ( rankrush_is_prefetch( '' !== $purpose ? $purpose : rankrush_server_value( 'HTTP_PURPOSE' ) ) ) {
		return;
	}
	// Bots, scripts and AI fetchers (rankrush_is_automated_ua() also names ChatGPT-User, Claude-User and the like).
	if ( rankrush_is_automated_ua( rankrush_server_value( 'HTTP_USER_AGENT' ) ) ) {
		return;
	}
	$query = rankrush_clean_text( get_search_query( false ) );
	if ( '' === $query ) {
		return;
	}
	global $wp_query;
	rankrush_record_site_search(
		rankrush_search_scope( get_query_var( 'post_type' ) ),
		$query,
		isset( $wp_query->found_posts ) ? (int) $wp_query->found_posts : 0,
		rankrush_header_language( rankrush_server_value( 'HTTP_ACCEPT_LANGUAGE' ) )
	);
}
add_action( 'wp', 'rankrush_log_site_search' );
