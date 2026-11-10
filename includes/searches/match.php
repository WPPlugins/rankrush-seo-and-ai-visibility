<?php
/**
 * The pure half of the site search log: which search a request is. No
 * WordPress calls, tested in tests/php/searches-test.php.
 *
 * The search text itself is cleaned by rankrush_clean_text()
 * (includes/agents/query.php): the same rules for what a person typed into
 * the site's search box as for what an agent asked.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which search box a search came from: 'product' for a WooCommerce product
 * search (post_type=product, and only product), 'site' for everything else.
 *
 * @param mixed $post_type The post_type query var: '', a string or a list.
 * @return string site | product
 */
function rankrush_search_scope( $post_type ) {
	$types = array_values( array_unique( array_filter( array_map( 'strval', (array) $post_type ) ) ) );
	return array( 'product' ) === $types ? 'product' : 'site';
}

/**
 * True when the request is the browser fetching a page ahead of time (link
 * prefetch, prerender): the person has not searched yet, and may never.
 *
 * @param string $purpose The Sec-Purpose or Purpose header.
 */
function rankrush_is_prefetch( $purpose ) {
	return 1 === preg_match( '/prefetch|prerender/i', (string) $purpose );
}
