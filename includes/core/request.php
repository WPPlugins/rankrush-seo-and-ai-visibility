<?php
/**
 * A request reduced to what modules store or decide on: pure, no WordPress
 * calls, tested in tests/php/core-test.php.
 *
 *   rankrush_request_path()     a request path as stored (no query string, decoded, lower case, 400 chars)
 *   rankrush_ua_match()         which entry of a User-Agent list a User-Agent names, or ''
 *   rankrush_is_automated_ua()  true for a bot, script, link preview or AI fetcher, false for a person's browser
 *   rankrush_clean_host()       a host as compared: lower case, no port, no leading www
 *   rankrush_url_host()         the cleaned host of a URL, or ''
 *   rankrush_same_host()        true when a URL is on a given host (www. or not)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_PATH_MAX = 400;

/**
 * The request path as stored: no query string or fragment (they carry visitor data and would split one page into
 * many rows), decoded, lower case, at most 400 characters, '/' for the home page.
 */
function rankrush_request_path( $request_uri ) {
	$path    = explode( '?', (string) $request_uri, 2 )[0];
	$path    = explode( '#', $path, 2 )[0];
	$decoded = rawurldecode( $path );
	// Not valid UTF-8 once decoded: keep it encoded, the columns are utf8mb4. (preg //u, not mbstring: not every host has it.)
	$path = 1 === preg_match( '//u', $decoded ) ? $decoded : $path;
	$path = '/' . ltrim( $path, '/' );
	if ( function_exists( 'mb_strtolower' ) ) {
		return mb_substr( mb_strtolower( $path, 'UTF-8' ), 0, RANKRUSH_PATH_MAX, 'UTF-8' );
	}
	// Without mbstring: ASCII lower case, and cut on a character boundary.
	$path = strtolower( $path );
	return 1 === preg_match( '/^.{0,' . RANKRUSH_PATH_MAX . '}/us', $path, $m ) ? $m[0] : substr( $path, 0, RANKRUSH_PATH_MAX );
}

/**
 * The entry of a User-Agent list a User-Agent names, or ''.
 *
 * @param string $user_agent The request's User-Agent.
 * @param array  $list       token => list of User-Agent substrings, checked in order, case-insensitive.
 */
function rankrush_ua_match( $user_agent, $list ) {
	$user_agent = (string) $user_agent;
	if ( '' === $user_agent ) {
		return '';
	}
	foreach ( (array) $list as $token => $needles ) {
		foreach ( (array) $needles as $needle ) {
			if ( '' !== (string) $needle && false !== stripos( $user_agent, (string) $needle ) ) {
				return (string) $token;
			}
		}
	}
	return '';
}

/**
 * True when a User-Agent is not a person's browser: empty, or naming a bot, a crawler, an AI assistant fetching for
 * someone (ChatGPT-User, Claude-User, meta-externalagent), an HTTP library or a headless browser. Keeps the visitor
 * counts (site searches, AI visits) to people; the crawler counts match the crawler registry instead.
 *
 * @param string $user_agent The request's User-Agent.
 */
function rankrush_is_automated_ua( $user_agent ) {
	$user_agent = trim( (string) $user_agent );
	if ( '' === $user_agent ) {
		return true;
	}
	return 1 === preg_match( '/bot\b|bot\/|crawl|spider|slurp|preview|scrap|-user\/|externalagent|externalfetcher|curl|wget|python|java\/|go-http|okhttp|axios|node-fetch|undici|libwww|httpclient|http-client|headless|phantom|lighthouse|pingdom|uptime|monitor|facebookexternalhit|embedly/i', $user_agent );
}

/** A host as compared: lower case, no port, no leading www. */
function rankrush_clean_host( $host ) {
	$host = strtolower( trim( (string) $host ) );
	$host = preg_replace( '/:\d+$/', '', $host );
	return (string) preg_replace( '/^www\./', '', $host );
}

/** The cleaned host of a URL (an Origin or Referer header, a link), or '' when it has none. */
function rankrush_url_host( $url ) {
	// A pure file (no WordPress loaded in its tests): wp_parse_url() is not available here.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	$host = parse_url( (string) $url, PHP_URL_HOST );
	return is_string( $host ) ? rankrush_clean_host( $host ) : '';
}

/** True when a URL is on $host (www. or not, any port). */
function rankrush_same_host( $url, $host ) {
	$found = rankrush_url_host( $url );
	return '' !== $found && rankrush_clean_host( $host ) === $found;
}
