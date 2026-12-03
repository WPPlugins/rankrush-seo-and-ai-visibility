<?php
/**
 * The pure half of the change log: which fields are tracked, a value as it is
 * stored, who made a change. No WordPress calls, tested in
 * tests/php/changes-test.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_CHANGE_VALUE_MAX = 300;

/**
 * The SEO meta keys whose changes are logged, on posts and terms: key => { field, by }. `by` names the plugin that
 * owns the key, shown next to the change ("SEO title, Yoast SEO").
 *
 * @return array
 */
function rankrush_change_meta_fields() {
	return array(
		'_rankrush_title'          => array( 'seo_title', 'RankRush' ),
		'_rankrush_description'    => array( 'meta_description', 'RankRush' ),
		'_rankrush_focus_keyword'  => array( 'focus_keyword', 'RankRush' ),
		'_rankrush_keywords'       => array( 'keywords', 'RankRush' ),
		'_rankrush_noindex'        => array( 'noindex', 'RankRush' ),
		'_yoast_wpseo_title'       => array( 'seo_title', 'Yoast SEO' ),
		'_yoast_wpseo_metadesc'    => array( 'meta_description', 'Yoast SEO' ),
		'_yoast_wpseo_focuskw'     => array( 'focus_keyword', 'Yoast SEO' ),
		'_yoast_wpseo_meta-robots-noindex' => array( 'noindex', 'Yoast SEO' ),
		'rank_math_title'          => array( 'seo_title', 'Rank Math' ),
		'rank_math_description'    => array( 'meta_description', 'Rank Math' ),
		'rank_math_focus_keyword'  => array( 'focus_keyword', 'Rank Math' ),
	);
}

/**
 * A value as the log keeps it: text only, one line, at most 300 characters ("…" when cut).
 *
 * @param mixed $value Anything a field or meta value can be.
 * @return string
 */
function rankrush_change_value( $value ) {
	if ( is_array( $value ) || is_object( $value ) ) {
		$value = json_encode( $value );
	}
	return rankrush_html_to_text( $value, RANKRUSH_CHANGE_VALUE_MAX );
}

/** How many words a post body or term description holds (tags, shortcodes and block comments left out). */
function rankrush_change_words( $html ) {
	// Any [shortcode]: the log has no registry to ask, and a word count does not need one.
	$text = rankrush_html_to_text( preg_replace( '/\[[^\]]*\]/', ' ', (string) $html ) );
	return '' === $text ? 0 : count( preg_split( '/\s+/u', $text ) );
}

/** "+120 words", "-8 words", "same length" for a content change. */
function rankrush_change_word_delta( $before, $after ) {
	$delta = rankrush_change_words( $after ) - rankrush_change_words( $before );
	if ( 0 === $delta ) {
		return 'same length';
	}
	return ( $delta > 0 ? '+' : '' ) . $delta . ' words';
}

/**
 * Who made a change: `rankrush` when the request logged in with RankRush's Application Password (the app names it
 * "RankRush") or the change is a RankRush revision being put in place, else `user`.
 *
 * @param string $app_password_name The Application Password this request logged in with, or ''.
 * @param bool   $rankrush_revision True while a RankRush revision is being published.
 * @return string rankrush | user
 */
function rankrush_change_actor( $app_password_name, $rankrush_revision = false ) {
	if ( $rankrush_revision ) {
		return 'rankrush';
	}
	return false !== stripos( (string) $app_password_name, 'rankrush' ) ? 'rankrush' : 'user';
}
