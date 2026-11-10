<?php
/**
 * Pure helpers for the agent endpoint: no WordPress calls, tested in
 * tests/php/agents-test.php. Text, country and language cleaning are shared
 * with other modules and live in includes/core/text.php.
 *
 *   rankrush_agent_client()   which assistant is calling, from the User-Agent
 *   rankrush_agent_filters()  the filters an agent sent, reduced to a short, known set
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which assistant is calling: a short token from the User-Agent (and the MCP
 * clientInfo name, when the session sent one). The app owns what each token
 * means; the plugin only buckets.
 *
 * @param string $user_agent  The request's User-Agent.
 * @param string $client_name The clientInfo name from initialize, if known.
 * @return string chatgpt | claude | gemini | perplexity | copilot | cursor | other
 */
function rankrush_agent_client( $user_agent, $client_name = '' ) {
	$haystack = strtolower( (string) $client_name . ' ' . (string) $user_agent );
	$known    = array(
		'chatgpt'    => array( 'chatgpt', 'openai' ),
		'claude'     => array( 'claude', 'anthropic' ),
		'gemini'     => array( 'gemini', 'google' ),
		'perplexity' => array( 'perplexity' ),
		'copilot'    => array( 'copilot', 'microsoft', 'bing' ),
		'cursor'     => array( 'cursor' ),
	);
	foreach ( $known as $token => $needles ) {
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $haystack, $needle ) ) {
				return $token;
			}
		}
	}
	return 'other';
}

/**
 * The filters an agent sent, kept to a known set and short values, as a
 * stable JSON string (sorted keys) so the same question groups into one row.
 *
 * @param array $args Tool arguments.
 * @return string JSON object, '{}' when there are none.
 */
function rankrush_agent_filters( $args ) {
	$args = is_array( $args ) ? $args : array();
	$out  = array();
	foreach ( array( 'min_price', 'max_price' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) ) {
			$out[ $key ] = round( (float) $args[ $key ], 2 );
		}
	}
	if ( ! empty( $args['in_stock_only'] ) ) {
		$out['in_stock_only'] = true;
	}
	if ( isset( $args['category'] ) && is_string( $args['category'] ) && '' !== trim( $args['category'] ) ) {
		$out['category'] = rankrush_clean_text( substr( $args['category'], 0, 80 ) );
	}
	ksort( $out );
	return empty( $out ) ? '{}' : (string) json_encode( $out );
}
