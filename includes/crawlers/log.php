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
	if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
		return;
	}
	$registry = rankrush_crawler_bots();
	$bot      = rankrush_crawler_match( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), $registry['bots'] );
	if ( '' === $bot || ! rankrush_crawlers_ready() || ! apply_filters( 'rankrush_log_crawlers', true ) ) {
		return;
	}
	$ip = (string) apply_filters( 'rankrush_crawler_client_ip', isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- reduced to a bare path by rankrush_crawler_path() and written through $wpdb->prepare(); sanitize_text_field() would strip its %-escapes.
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
	rankrush_record_crawler_hit(
		gmdate( 'Y-m-d' ),
		$bot,
		rankrush_crawler_path( $uri ),
		rankrush_crawler_status_class( http_response_code() ),
		rankrush_crawler_verify( $ip, rankrush_crawler_ranges( $bot ) )
	);
}
add_action( 'shutdown', 'rankrush_log_crawler_hit' );
