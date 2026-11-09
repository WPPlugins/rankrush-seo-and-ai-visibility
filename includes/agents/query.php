<?php
/**
 * Pure helpers for the agent endpoint: no WordPress calls, tested in
 * tests/php/agents-test.php.
 *
 *   rankrush_agent_clean_query()  the question an agent sent, as it is stored
 *   rankrush_agent_client()       which assistant is calling, from the User-Agent
 *   rankrush_agent_filters()      the filters an agent sent, reduced to a short, known set
 *   rankrush_agent_country()      an ISO 3166-1 alpha-2 country code, or ''
 *   rankrush_agent_language()     a BCP 47 language tag, lower case, or ''
 *   rankrush_agent_header_language() the first language of an Accept-Language header, or ''
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_AGENT_QUERY_MAX = 200;

/**
 * The search text as it is stored: one line, lower case, at most 200
 * characters, with anything that looks like an email address, a phone or card
 * number, or a URL query string removed. Agents sometimes pass on what the
 * person typed; nothing personal is kept.
 *
 * @param string $text Raw text from the tool call.
 * @return string
 */
function rankrush_agent_clean_query( $text ) {
	$text = is_string( $text ) ? $text : '';
	// Emails.
	$text = preg_replace( '/[^\s@]+@[^\s@]+\.[^\s@]+/u', ' ', $text );
	// Runs of 6+ digits, with spaces, dots, dashes or parentheses in between (phones, card numbers, order numbers).
	$text = preg_replace( '/\+?\(?\d[\d\s().\-]{4,}\d/u', ' ', $text );
	// Query strings and fragments of URLs.
	$text = preg_replace( '/[?#]\S*/u', ' ', $text );
	$text = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $text );
	$text = preg_replace( '/\s+/u', ' ', $text );
	$text = trim( function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text ) );
	if ( function_exists( 'mb_substr' ) ) {
		return trim( mb_substr( $text, 0, RANKRUSH_AGENT_QUERY_MAX, 'UTF-8' ) );
	}
	return trim( substr( $text, 0, RANKRUSH_AGENT_QUERY_MAX ) );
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
		$out['category'] = rankrush_agent_clean_query( substr( $args['category'], 0, 80 ) );
	}
	ksort( $out );
	return empty( $out ) ? '{}' : (string) json_encode( $out );
}

/**
 * The shopper's country an agent sent: two letters, upper case (HR, DE, US), or ''.
 * Country level only, so it never identifies anyone.
 *
 * @param mixed $value Tool argument.
 * @return string
 */
function rankrush_agent_country( $value ) {
	if ( ! is_string( $value ) ) {
		return '';
	}
	$value = strtoupper( trim( $value ) );
	if ( 'UK' === $value ) {
		$value = 'GB';
	}
	return preg_match( '/^[A-Z]{2}$/', $value ) ? $value : '';
}

/**
 * The shopper's language an agent sent, as a short BCP 47 tag: the language and, when given, the region
 * (hr, en, en-gb, pt-br), lower case, or ''.
 *
 * @param mixed $value Tool argument.
 * @return string
 */
function rankrush_agent_language( $value ) {
	if ( ! is_string( $value ) ) {
		return '';
	}
	$value = strtolower( str_replace( '_', '-', trim( $value ) ) );
	if ( ! preg_match( '/^([a-z]{2,3})(?:-([a-z]{2}|\d{3}))?(?:-|$)/', $value, $m ) ) {
		return '';
	}
	return isset( $m[2] ) && '' !== $m[2] ? $m[1] . '-' . $m[2] : $m[1];
}

/**
 * The first language of an Accept-Language header (only the language, no region), or ''.
 * A weak hint: server-side connectors often send a default.
 *
 * @param string $header The header.
 * @return string
 */
function rankrush_agent_header_language( $header ) {
	if ( ! is_string( $header ) || '' === trim( $header ) ) {
		return '';
	}
	$first = trim( explode( ',', $header )[0] );
	$first = trim( explode( ';', $first )[0] );
	if ( '*' === $first ) {
		return '';
	}
	$tag = rankrush_agent_language( $first );
	return '' === $tag ? '' : explode( '-', $tag )[0];
}
