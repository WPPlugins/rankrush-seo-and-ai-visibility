<?php
/**
 * Text every module stores or compares: pure, no WordPress calls, tested in
 * tests/php/core-test.php.
 *
 *   rankrush_clean_text()       free text as it is stored (search text, agent questions)
 *   rankrush_country_code()     an ISO 3166-1 alpha-2 country code, or ''
 *   rankrush_language_tag()     a short BCP 47 language tag, lower case, or ''
 *   rankrush_header_language()  the first language of an Accept-Language header, or ''
 *   rankrush_html_to_text()     HTML as one line of plain text, optionally cut ("…") to a length
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_TEXT_MAX = 200;

/**
 * Free text as it is stored: one line, lower case, at most $max characters, with anything that looks like an email
 * address, a phone or card number, or a URL query string removed. People and agents sometimes type personal data;
 * none of it is kept.
 *
 * @param mixed $text Raw text.
 * @param int   $max  Character cap.
 * @return string
 */
function rankrush_clean_text( $text, $max = RANKRUSH_TEXT_MAX ) {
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
		return trim( mb_substr( $text, 0, $max, 'UTF-8' ) );
	}
	return trim( substr( $text, 0, $max ) );
}

/**
 * A country as two letters, upper case (HR, DE, US), or ''. Country level only, so it never identifies anyone.
 *
 * @param mixed $value What was sent.
 * @return string
 */
function rankrush_country_code( $value ) {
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
 * A language as a short BCP 47 tag: the language and, when given, the region (hr, en, en-gb, pt-br), lower case,
 * or ''.
 *
 * @param mixed $value What was sent.
 * @return string
 */
function rankrush_language_tag( $value ) {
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
 *
 * @param string $header The header.
 * @return string
 */
function rankrush_header_language( $header ) {
	if ( ! is_string( $header ) || '' === trim( $header ) ) {
		return '';
	}
	$first = trim( explode( ',', $header )[0] );
	$first = trim( explode( ';', $first )[0] );
	if ( '*' === $first ) {
		return '';
	}
	$tag = rankrush_language_tag( $first );
	return '' === $tag ? '' : explode( '-', $tag )[0];
}

/**
 * HTML as one line of plain text: block comments, scripts, styles and tags removed, entities decoded, whitespace
 * collapsed. With $max, cut to at most $max characters, the last one "…" when something was cut. Shortcodes are the
 * caller's to remove first (strip_shortcodes() knows which ones are registered).
 *
 * @param mixed $html The HTML.
 * @param int   $max  0 for no cap.
 * @return string
 */
function rankrush_html_to_text( $html, $max = 0 ) {
	$text = preg_replace( '/<!--.*?-->/s', ' ', (string) $html );
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', ' ', (string) $text );
	$text = preg_replace( '/<[^>]*>/', ' ', (string) $text );
	$text = html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' );
	$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	if ( $max <= 0 ) {
		return $text;
	}
	$len = function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	if ( $len <= $max ) {
		return $text;
	}
	$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max - 1, 'UTF-8' ) : substr( $text, 0, $max - 1 );
	return rtrim( $cut ) . '…';
}
