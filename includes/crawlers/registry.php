<?php
/**
 * Which bots are counted, and the IP ranges that prove a request is really
 * from one.
 *
 * The list belongs to the RankRush app (it serves every platform, and it
 * changes when a vendor adds a bot): the app pushes it with
 * POST /rankrush/v1/crawlers/registry whenever the plugin's copy is older.
 * Until the first push the built-in default below is used, without ranges, so
 * every hit reads "unknown" rather than "verified".
 *
 * Two options, split for the hot path: the bot list is small and autoloaded
 * (every request matches its User-Agent against it); the ranges can run to
 * thousands of entries, are not autoloaded and are read only when a bot
 * matched.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_CRAWLER_BOTS_OPTION   = 'rankrush_crawler_bots';
const RANKRUSH_CRAWLER_RANGES_OPTION = 'rankrush_crawler_ranges';
const RANKRUSH_CRAWLER_MAX_BOTS      = 100;
const RANKRUSH_CRAWLER_MAX_RANGES    = 20000;

/**
 * The built-in list: token => User-Agent substrings. More specific tokens
 * first, the first match wins. What each bot is for (training, search, a
 * user's question) is the app's to say, not the plugin's.
 */
function rankrush_crawler_default_bots() {
	return array(
		'version' => 'builtin-1',
		'bots'    => array(
			'ChatGPT-User'     => array( 'ChatGPT-User' ),
			'OAI-SearchBot'    => array( 'OAI-SearchBot' ),
			'GPTBot'           => array( 'GPTBot' ),
			'Claude-User'      => array( 'Claude-User' ),
			'Claude-SearchBot' => array( 'Claude-SearchBot' ),
			'ClaudeBot'        => array( 'ClaudeBot' ),
			'Perplexity-User'  => array( 'Perplexity-User' ),
			'PerplexityBot'    => array( 'PerplexityBot' ),
			'Google-Extended'  => array( 'Google-Extended' ),
			'Googlebot'        => array( 'Googlebot' ),
			'bingbot'          => array( 'bingbot' ),
			'Applebot'         => array( 'Applebot' ),
			'Amazonbot'        => array( 'Amazonbot' ),
			'meta-externalagent' => array( 'meta-externalagent', 'meta-externalfetcher' ),
			'DuckAssistBot'    => array( 'DuckAssistBot' ),
			'MistralAI-User'   => array( 'MistralAI-User' ),
			'CCBot'            => array( 'CCBot' ),
			'Bytespider'       => array( 'Bytespider' ),
		),
	);
}

/** { version, bots: token => [ User-Agent substring ] }: the pushed list, or the default. */
function rankrush_crawler_bots() {
	$stored = get_option( RANKRUSH_CRAWLER_BOTS_OPTION );
	if ( is_array( $stored ) && isset( $stored['version'], $stored['bots'] ) && is_array( $stored['bots'] ) ) {
		return $stored;
	}
	return rankrush_crawler_default_bots();
}

/** The CIDR ranges for one bot ([] when none were pushed). */
function rankrush_crawler_ranges( $token ) {
	$ranges = get_option( RANKRUSH_CRAWLER_RANGES_OPTION );
	return is_array( $ranges ) && isset( $ranges[ $token ] ) && is_array( $ranges[ $token ] ) ? $ranges[ $token ] : array();
}

/**
 * Check and store a pushed list.
 *
 * @param array $body { version: string, bots: [ { token, ua: [string], ranges?: [cidr] } ] }.
 * @return array|WP_Error { version, bots, ranges } (counts stored), or why it was refused.
 */
function rankrush_save_crawler_registry( $body ) {
	$version = isset( $body['version'] ) ? sanitize_text_field( (string) $body['version'] ) : '';
	if ( '' === $version || strlen( $version ) > 40 ) {
		return new WP_Error( 'rankrush_bad_registry', __( 'The registry needs a version of at most 40 characters.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	if ( empty( $body['bots'] ) || ! is_array( $body['bots'] ) || count( $body['bots'] ) > RANKRUSH_CRAWLER_MAX_BOTS ) {
		return new WP_Error( 'rankrush_bad_registry', __( 'The registry needs between 1 and 100 bots.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	$bots        = array();
	$ranges      = array();
	$range_count = 0;
	foreach ( $body['bots'] as $bot ) {
		$token = is_array( $bot ) && isset( $bot['token'] ) ? (string) $bot['token'] : '';
		if ( 1 !== preg_match( '/^[A-Za-z0-9._-]{1,40}$/', $token ) ) {
			return new WP_Error( 'rankrush_bad_registry', __( 'A bot token is missing or not a plain name.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
		}
		$ua = array();
		foreach ( isset( $bot['ua'] ) ? (array) $bot['ua'] : array() as $needle ) {
			$needle = sanitize_text_field( (string) $needle );
			if ( '' !== $needle && strlen( $needle ) <= 60 ) {
				$ua[] = $needle;
			}
		}
		if ( ! $ua || count( $ua ) > 5 ) {
			return new WP_Error( 'rankrush_bad_registry', __( 'Each bot needs 1 to 5 User-Agent strings of at most 60 characters.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
		}
		$bots[ $token ] = $ua;
		foreach ( isset( $bot['ranges'] ) ? (array) $bot['ranges'] : array() as $cidr ) {
			$cidr = trim( (string) $cidr );
			// A range that matches its own network address is well formed.
			if ( ! rankrush_ip_in_cidr( explode( '/', $cidr, 2 )[0], $cidr ) ) {
				return new WP_Error( 'rankrush_bad_registry', __( 'A range is not a valid IP or CIDR.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
			}
			$ranges[ $token ][] = $cidr;
			if ( ++$range_count > RANKRUSH_CRAWLER_MAX_RANGES ) {
				return new WP_Error( 'rankrush_bad_registry', __( 'Too many ranges (at most 20,000).', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
			}
		}
	}
	update_option( RANKRUSH_CRAWLER_BOTS_OPTION, array( 'version' => $version, 'bots' => $bots ), true );
	update_option( RANKRUSH_CRAWLER_RANGES_OPTION, $ranges, false );
	return array( 'version' => $version, 'bots' => count( $bots ), 'ranges' => $range_count );
}
