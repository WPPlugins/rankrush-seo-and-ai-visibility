<?php
/**
 * This site's own address, for every module.
 *
 *   rankrush_home_host()    the host of home_url(), as WordPress has it
 *   rankrush_path_url()     a stored path (which keeps the install's sub folder) as a full URL on this site
 *   rankrush_is_this_site() true when a URL is on this site's host (www. or not)
 *   rankrush_server_value() one $_SERVER value of the current request, sanitized, '' when absent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function rankrush_home_host() {
	return (string) wp_parse_url( home_url(), PHP_URL_HOST );
}

/** Stored paths keep the install's sub folder, so they go on the host, not on home_url(). */
function rankrush_path_url( $path ) {
	$home = wp_parse_url( home_url() );
	$port = isset( $home['port'] ) ? ':' . $home['port'] : '';
	return $home['scheme'] . '://' . $home['host'] . $port . $path;
}

function rankrush_is_this_site( $url ) {
	return rankrush_same_host( $url, rankrush_home_host() );
}

/**
 * One value of the current request (REQUEST_METHOD, HTTP_USER_AGENT, HTTP_ACCEPT_LANGUAGE ...), unslashed and
 * sanitized as text; '' when the request has none. The one place modules read request headers from.
 *
 * @param string $name The $_SERVER key.
 */
function rankrush_server_value( $name ) {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized on this line.
	return isset( $_SERVER[ $name ] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER[ $name ] ) ) : '';
}

/**
 * The request's URI, unslashed but NOT sanitized: sanitize_text_field() would strip its %-escapes. Callers reduce it
 * at once (rankrush_request_path(), rankrush_redirect_key()) and only ever write it through $wpdb->prepare().
 */
function rankrush_request_uri() {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see the comment above.
	return isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
}
