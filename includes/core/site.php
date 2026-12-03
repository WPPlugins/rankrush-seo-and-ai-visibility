<?php
/**
 * This site's own address, for every module.
 *
 *   rankrush_home_host()    the host of home_url(), as WordPress has it
 *   rankrush_path_url()     a stored path (which keeps the install's sub folder) as a full URL on this site
 *   rankrush_is_this_site() true when a URL is on this site's host (www. or not)
 *   rankrush_path_key()     a URL's path as a lookup key: lower case, decoded, no slashes at the ends, '' for home
 *   rankrush_url_to_term()  the term a URL of this site is the archive of, or null
 *   rankrush_url_to_post()  the post whose own address IS a URL of this site (home page included), or 0
 *   rankrush_url_to_object() the post (home page included) or term a URL of this site shows, or null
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

/** A URL's path as the lookup key: lower case, decoded, no leading or trailing slash, '' for the home page. */
function rankrush_path_key( $url ) {
	$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
	return strtolower( trim( rawurldecode( $path ), '/' ) );
}

/**
 * The term a URL of this site is the archive of, or null. Matches the last path segment as a slug, then the whole
 * address.
 *
 * @param string $url        The URL.
 * @param array  $taxonomies The taxonomies to look in.
 */
function rankrush_url_to_term( $url, $taxonomies ) {
	$key  = rankrush_path_key( $url );
	$slug = basename( $key );
	if ( '' === $slug ) {
		return null;
	}
	foreach ( (array) $taxonomies as $taxonomy ) {
		// Slugs are stored percent-encoded (lower case) when they hold non-ASCII letters.
		foreach ( array_unique( array( $slug, strtolower( rawurlencode( $slug ) ) ) ) as $candidate ) {
			$term = get_term_by( 'slug', $candidate, $taxonomy );
			if ( $term instanceof WP_Term ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) && rankrush_path_key( $link ) === $key ) {
					return $term;
				}
			}
		}
	}
	return null;
}

/**
 * The post whose own address is this URL of this site (the static front page for the home page), or 0.
 *
 * url_to_postid() alone guesses: a rewrite rule a theme added (/rulebook/<rule>/ served by the page /rulebook/), a
 * page of a paged post (/post/2/) or a feed resolve to the parent post. Its answer is kept only when that post's
 * permalink is the same address.
 *
 * @param string $url The URL.
 */
function rankrush_url_to_post( $url ) {
	if ( ! rankrush_is_this_site( $url ) ) {
		return 0;
	}
	$key = rankrush_path_key( $url );
	// The home page, unless the URL names a post by query (?p=12, ?page_id=7): url_to_postid() reads those.
	if ( '' === $key && '' === (string) wp_parse_url( $url, PHP_URL_QUERY ) ) {
		return (int) get_option( 'page_on_front' );
	}
	$id = (int) url_to_postid( $url ); // structure-ok: the one guarded call, checked against the permalink below.
	if ( $id <= 0 ) {
		return 0;
	}
	// ?p= / ?page_id= on the home address names the post by id: nothing to guess.
	if ( '' === $key ) {
		return $id;
	}
	$link = get_permalink( $id );
	return ( $link && rankrush_path_key( $link ) === $key ) ? $id : 0;
}

/**
 * What a URL of this site shows: a post of any type (the static front page for the home page), else a term of one of
 * $taxonomies.
 *
 * @param string $url        The URL.
 * @param array  $taxonomies The taxonomies a term may be in.
 * @return array|null { object: post|term, id, type: post type or taxonomy }
 */
function rankrush_url_to_object( $url, $taxonomies ) {
	if ( ! rankrush_is_this_site( $url ) ) {
		return null;
	}
	$id = rankrush_url_to_post( $url );
	if ( $id > 0 && get_post( $id ) ) {
		return array(
			'object' => 'post',
			'id'     => $id,
			'type'   => get_post_type( $id ),
		);
	}
	$term = rankrush_url_to_term( $url, $taxonomies );
	return $term ? array(
		'object' => 'term',
		'id'     => (int) $term->term_id,
		'type'   => $term->taxonomy,
	) : null;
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
 * at once (rankrush_request_path(), rankrush_path_key()) and only ever write it through $wpdb->prepare().
 */
function rankrush_request_uri() {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see the comment above.
	return isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
}
