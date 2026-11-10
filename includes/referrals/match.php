<?php
/**
 * The pure half of AI visits: which AI assistant sent a visitor, from the
 * page that linked here (the referrer) or the utm_source the link carried.
 * No WordPress calls, tested in tests/php/referrals-test.php.
 *
 * The same list is handed to assets/ai-visit.js, which checks it in the
 * browser before sending anything, and is checked again here on arrival: the
 * browser never decides on its own what counts.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each assistant and the sites its links come from. A host matches its domain
 * or any subdomain of it.
 *
 * @return array source => list of domains
 */
function rankrush_ai_sources() {
	return array(
		'chatgpt'    => array( 'chatgpt.com', 'chat.openai.com' ),
		'perplexity' => array( 'perplexity.ai' ),
		'claude'     => array( 'claude.ai' ),
		'gemini'     => array( 'gemini.google.com', 'bard.google.com' ),
		'copilot'    => array( 'copilot.microsoft.com', 'copilot.cloud.microsoft', 'edgeservices.bing.com' ),
		'deepseek'   => array( 'chat.deepseek.com' ),
		'grok'       => array( 'grok.com' ),
		'meta'       => array( 'meta.ai' ),
		'mistral'    => array( 'chat.mistral.ai' ),
	);
}

/**
 * Words that name an assistant inside a utm_source ("chatgpt.com", "openai", "perplexity").
 *
 * @return array source => list of words
 */
function rankrush_ai_utm_words() {
	$words = array();
	foreach ( array_keys( rankrush_ai_sources() ) as $source ) {
		$words[ $source ] = array( $source );
	}
	$words['chatgpt'][] = 'openai';
	// "meta" is what Facebook and Instagram ads put in utm_source: Meta AI is matched by its host only.
	unset( $words['meta'] );
	return $words;
}

/** The assistant a referring host belongs to, or ''. */
function rankrush_ai_source_from_host( $host ) {
	$host = rankrush_clean_host( $host );
	if ( '' === $host ) {
		return '';
	}
	foreach ( rankrush_ai_sources() as $source => $domains ) {
		foreach ( $domains as $domain ) {
			if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
				return $source;
			}
		}
	}
	return '';
}

/** The assistant a utm_source names, or ''. */
function rankrush_ai_source_from_utm( $utm ) {
	$utm = strtolower( trim( (string) $utm ) );
	if ( '' === $utm || strlen( $utm ) > 100 ) {
		return '';
	}
	$source = rankrush_ai_source_from_host( $utm );
	if ( '' !== $source ) {
		return $source;
	}
	foreach ( rankrush_ai_utm_words() as $source => $words ) {
		foreach ( $words as $word ) {
			if ( false !== strpos( $utm, $word ) ) {
				return $source;
			}
		}
	}
	return '';
}

/**
 * Which assistant sent this visit, and how we know: the referrer first (the
 * browser said where the visitor came from), else the link's utm_source.
 *
 * @param string $referrer_host The referring page's host, or ''.
 * @param string $utm_source    The landing URL's utm_source, or ''.
 * @return array|null { source, via: referrer | utm }, or null when no assistant is named.
 */
function rankrush_ai_referral( $referrer_host, $utm_source ) {
	$source = rankrush_ai_source_from_host( $referrer_host );
	if ( '' !== $source ) {
		return array(
			'source' => $source,
			'via'    => 'referrer',
		);
	}
	$source = rankrush_ai_source_from_utm( $utm_source );
	if ( '' !== $source ) {
		return array(
			'source' => $source,
			'via'    => 'utm',
		);
	}
	return null;
}
