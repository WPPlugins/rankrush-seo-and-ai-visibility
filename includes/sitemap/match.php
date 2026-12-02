<?php
/**
 * The pure half of the sitemap module: which request is the sitemap address,
 * and robots.txt pointing at it. No WordPress calls, tested in
 * tests/php/sitemap-test.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * True when a request path is this site's /sitemap.xml.
 *
 * @param string $request_path The request path as rankrush_request_path() gives it (lower case, no query string).
 * @param string $home_path    The path of home_url(): '' or '/' for a site at the root, '/blog' for one in a folder.
 */
function rankrush_is_sitemap_path( $request_path, $home_path ) {
	$base = rtrim( strtolower( (string) $home_path ), '/' );
	return $base . '/sitemap.xml' === (string) $request_path;
}

/**
 * robots.txt with WordPress's Sitemap: line pointing at /sitemap.xml instead of /wp-sitemap.xml. Only the line
 * WordPress itself wrote (the exact URL it gave) is changed; a Sitemap: line another plugin or the owner added stays.
 * Adds the line when robots.txt has none and the site is public.
 *
 * @param string $output    robots.txt as WordPress built it.
 * @param string $core_url  WordPress's own index URL (/wp-sitemap.xml).
 * @param string $ours      The URL to name instead (/sitemap.xml).
 */
function rankrush_robots_sitemap_line( $output, $core_url, $ours ) {
	$output = (string) $output;
	if ( '' !== $core_url && false !== strpos( $output, 'Sitemap: ' . $core_url ) ) {
		return str_replace( 'Sitemap: ' . $core_url, 'Sitemap: ' . $ours, $output );
	}
	if ( false !== strpos( $output, 'Sitemap: ' . $ours ) ) {
		return $output;
	}
	return rtrim( $output, "\n" ) . "\nSitemap: " . $ours . "\n";
}
