<?php
/**
 * AI visits, the counting half: assets/ai-visit.js inlined on every public
 * page, and the one route it calls.
 *
 * Why a browser script and not PHP: page caches (WP Rocket, LiteSpeed,
 * Cloudflare) answer most visits before WordPress runs, and a landing page is
 * exactly the page a cache holds. The script is part of the cached HTML, so it
 * runs on every visit; it sends nothing unless the visitor came from an AI
 * assistant (the referrer or the link's utm_source names one).
 *
 *   POST /rankrush/v1/ai-visit   body (text/plain JSON): { host, utm, path }
 *        → 204, always, whatever happened: the answer tells a caller nothing.
 *
 * Public on purpose (a visitor's browser has no credentials, and a cached page
 * cannot carry a nonce), so it is the narrowest write the plugin has: it only
 * counts up one bounded row, only for an assistant the server itself
 * recognises, only when the request says it comes from a page of this site,
 * and never from a bot's User-Agent. Like any visit counter it can be inflated
 * by someone who scripts it on purpose; it cannot be used to store text.
 *
 * Filters:
 *   rankrush_log_ai_visits  return false to stop counting (the script is then not printed either).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_AI_VISIT_BODY_MAX = 4000;

function rankrush_ai_visits_on() {
	return rankrush_referrals_ready() && apply_filters( 'rankrush_log_ai_visits', true );
}

/** The script, read once per request from assets/ai-visit.js. */
function rankrush_ai_visit_script() {
	static $script = null;
	if ( null === $script ) {
		// A file shipped inside this plugin, read from disk: not a remote request, and WP_Filesystem is not loaded on the front end.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$found  = file_get_contents( RANKRUSH_DIR . 'assets/ai-visit.js' );
		$script = is_string( $found ) ? $found : '';
	}
	return $script;
}

function rankrush_enqueue_ai_visit() {
	// The site's own team is not counted (and a cache usually skips logged-in visits anyway).
	if ( is_admin() || ! rankrush_ai_visits_on() || current_user_can( 'edit_posts' ) ) {
		return;
	}
	$script = rankrush_ai_visit_script();
	if ( '' === $script ) {
		return;
	}
	$config = array(
		'endpoint' => rest_url( 'rankrush/v1/ai-visit' ),
		'sources'  => rankrush_ai_sources(),
		'utm'      => rankrush_ai_utm_words(),
	);
	// No file to load: a handle without a source, so the few lines print inline and cost no extra request.
	wp_register_script( 'rankrush-ai-visit', false, array(), RANKRUSH_VERSION, array( 'in_footer' => true ) );
	wp_enqueue_script( 'rankrush-ai-visit' );
	wp_add_inline_script( 'rankrush-ai-visit', 'window.rankrushAiVisit=' . wp_json_encode( $config ) . ";\n" . $script );
}
add_action( 'wp_enqueue_scripts', 'rankrush_enqueue_ai_visit' );

function rankrush_rest_ai_visit( WP_REST_Request $request ) {
	$done = new WP_REST_Response( null, 204 );
	if ( ! rankrush_ai_visits_on() ) {
		return $done;
	}
	// Sent from a page of this site: sendBeacon carries an Origin header, and a Referer when the page allows it.
	$from = (string) $request->get_header( 'origin' );
	if ( '' === $from || 'null' === $from ) {
		$from = (string) $request->get_header( 'referer' );
	}
	if ( ! rankrush_is_this_site( $from ) ) {
		return $done;
	}
	if ( rankrush_is_automated_ua( (string) $request->get_header( 'user_agent' ) ) ) {
		return $done;
	}
	$raw = (string) $request->get_body();
	if ( '' === $raw || strlen( $raw ) > RANKRUSH_AI_VISIT_BODY_MAX ) {
		return $done;
	}
	$body = json_decode( $raw, true );
	if ( ! is_array( $body ) || ! isset( $body['path'] ) || ! is_string( $body['path'] ) || '/' !== substr( $body['path'], 0, 1 ) ) {
		return $done;
	}
	$hit = rankrush_ai_referral(
		isset( $body['host'] ) && is_string( $body['host'] ) ? $body['host'] : '',
		isset( $body['utm'] ) && is_string( $body['utm'] ) ? $body['utm'] : ''
	);
	if ( null === $hit ) {
		return $done;
	}
	rankrush_record_ai_referral( $hit['source'], $hit['via'], rankrush_request_path( $body['path'] ) );
	return $done;
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'rankrush/v1',
			'/ai-visit',
			array(
				'methods'             => 'POST',
				'callback'            => 'rankrush_rest_ai_visit',
				// Public on purpose: see the header of this file for what the route can and cannot do.
				'permission_callback' => '__return_true',
			)
		);
	}
);
