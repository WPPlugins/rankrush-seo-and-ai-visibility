<?php
/**
 * Count requests from AI crawlers. The hot path: this runs on every request
 * WordPress serves, so a request that is not from a known bot costs one
 * User-Agent check against the autoloaded list and nothing else.
 *
 * On `shutdown`, so the final status code is known (a 404, a redirect) and
 * the count never delays the page. Requests a page cache answers never reach
 * PHP and are not counted.
 *
 * Filters:
 *   rankrush_log_crawlers      return false to stop counting.
 *   rankrush_crawler_client_ip the address checked against the bot's ranges
 *                              (default REMOTE_ADDR; a site behind a trusted
 *                              proxy can hand in the real client address).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function rankrush_log_crawler_hit() {
	if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	$user_agent = rankrush_server_value( 'HTTP_USER_AGENT' );
	if ( '' === $user_agent ) {
		return;
	}
	$registry = rankrush_crawler_bots();
	$bot      = rankrush_ua_match( $user_agent, $registry['bots'] );
	if ( '' === $bot || ! rankrush_crawlers_ready() || ! apply_filters( 'rankrush_log_crawlers', true ) ) {
		return;
	}
	$ip = (string) apply_filters( 'rankrush_crawler_client_ip', rankrush_server_value( 'REMOTE_ADDR' ) );
	rankrush_record_crawler_hit(
		gmdate( 'Y-m-d' ),
		$bot,
		rankrush_request_path( rankrush_request_uri() ),
		rankrush_crawler_status_class( http_response_code() ),
		rankrush_crawler_verify( $ip, rankrush_crawler_ranges( $bot ) )
	);
}
add_action( 'shutdown', 'rankrush_log_crawler_hit' );
