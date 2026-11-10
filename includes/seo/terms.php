<?php
/**
 * Categories, tags and product categories: the RankRush fields, and
 * RankRush revisions of a term.
 *
 * Terms have no draft status, so a revision cannot be a draft copy the way a
 * page's is (includes/revisions/revision.php). It waits in the term's _rankrush_pending
 * meta instead, written by the app over REST
 * (POST /wp-json/wp/v2/<rest_base>/<id> { meta: { _rankrush_pending } }), and
 * is applied when someone presses Publish revision on the term's edit screen
 * or the app calls POST /rankrush/v1/terms/publish. Both go through
 * rankrush_publish_term().
 *
 * _rankrush_pending is JSON: { v: 1, sent_at, draft_url, description, title,
 * meta_description, focus_keyword, keywords, slug }. Every field but v and
 * sent_at may be absent, and absent means "leave that alone". The term's
 * name is never in it: renaming moves menus and breadcrumbs, so it stays a
 * manual step. The app discards a revision by writing it back as ''.
 *
 * Terms have no revision history either, so Publish first keeps what it
 * replaces in _rankrush_previous ({ at, description, title, meta_description,
 * slug }), and Restore (the box, or POST /rankrush/v1/terms/restore) puts it
 * back.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_META_PENDING  = '_rankrush_pending';
const RANKRUSH_META_PREVIOUS = '_rankrush_previous';

/**
 * The taxonomies RankRush revises: categories and tags, and with WooCommerce
 * product categories and product tags. Filterable (rankrush_taxonomies);
 * only taxonomies that exist are kept, so call it after init.
 */
function rankrush_taxonomies() {
	$taxonomies = array( 'category', 'post_tag' );
	if ( class_exists( 'WooCommerce' ) ) {
		$taxonomies[] = 'product_cat';
		$taxonomies[] = 'product_tag';
	}
	$taxonomies = (array) apply_filters( 'rankrush_taxonomies', $taxonomies );
	return array_values( array_unique( array_filter( $taxonomies, 'taxonomy_exists' ) ) );
}

function rankrush_can_edit_term_meta( $allowed, $meta_key, $term_id ) {
	return current_user_can( 'edit_term', $term_id );
}

/**
 * A pending revision as stored: the description through wp_kses_post (the
 * same HTML a post may hold), everything else as plain text. Anything that
 * is not a revision object stores as '' (no revision).
 */
function rankrush_sanitize_pending( $value ) {
	$in = json_decode( (string) $value, true );
	if ( ! is_array( $in ) ) {
		return '';
	}
	$out = array(
		'v'       => 1,
		'sent_at' => isset( $in['sent_at'] ) ? sanitize_text_field( (string) $in['sent_at'] ) : gmdate( 'Y-m-d\TH:i:s\Z' ),
	);
	if ( isset( $in['draft_url'] ) ) {
		$out['draft_url'] = esc_url_raw( (string) $in['draft_url'], array( 'http', 'https' ) );
	}
	if ( isset( $in['description'] ) ) {
		$out['description'] = wp_kses_post( (string) $in['description'] );
	}
	foreach ( array( 'title', 'meta_description', 'focus_keyword', 'keywords' ) as $field ) {
		if ( isset( $in[ $field ] ) ) {
			$out[ $field ] = sanitize_text_field( (string) $in[ $field ] );
		}
	}
	if ( isset( $in['slug'] ) && '' !== sanitize_title( (string) $in['slug'] ) ) {
		$out['slug'] = sanitize_title( (string) $in['slug'] );
	}
	return wp_json_encode( $out );
}

/** What a Publish replaced, as stored: same rules as a pending revision. */
function rankrush_sanitize_previous( $value ) {
	$in = json_decode( (string) $value, true );
	if ( ! is_array( $in ) ) {
		return '';
	}
	return wp_json_encode(
		array(
			'at'               => isset( $in['at'] ) ? sanitize_text_field( (string) $in['at'] ) : '',
			'description'      => isset( $in['description'] ) ? wp_kses_post( (string) $in['description'] ) : '',
			'title'            => isset( $in['title'] ) ? sanitize_text_field( (string) $in['title'] ) : '',
			'meta_description' => isset( $in['meta_description'] ) ? sanitize_text_field( (string) $in['meta_description'] ) : '',
			'slug'             => isset( $in['slug'] ) ? sanitize_title( (string) $in['slug'] ) : '',
		)
	);
}

function rankrush_register_term_meta() {
	// As on posts: title and description are public anyway (they are in the
	// archive's <head>); the rest is the site's strategy or unpublished work,
	// so anonymous REST reads get null for it.
	$keys = array(
		RANKRUSH_META_TITLE          => array( 'sanitize_text_field', false ),
		RANKRUSH_META_DESCRIPTION    => array( 'sanitize_text_field', false ),
		RANKRUSH_META_KEYWORD        => array( 'sanitize_text_field', true ),
		RANKRUSH_META_KEYWORDS       => array( 'sanitize_text_field', true ),
		RANKRUSH_META_GUIDANCE       => array( 'rankrush_sanitize_guidance', true ),
		RANKRUSH_META_PENDING        => array( 'rankrush_sanitize_pending', true ),
		RANKRUSH_META_PUBLISHED_FROM => array( 'sanitize_text_field', true ),
		RANKRUSH_META_PREVIOUS       => array( 'rankrush_sanitize_previous', true ),
	);
	foreach ( rankrush_taxonomies() as $taxonomy ) {
		foreach ( $keys as $key => $how ) {
			register_term_meta(
				$taxonomy,
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => $how[1] ? array( 'prepare_callback' => 'rankrush_private_in_rest' ) : true,
					'sanitize_callback' => $how[0],
					'auth_callback'     => 'rankrush_can_edit_term_meta',
				)
			);
		}
	}
}
// After WooCommerce registers its taxonomies (init, priority 5).
add_action( 'init', 'rankrush_register_term_meta', 20 );

rankrush_add_feature( 'term_revisions', '__return_true' );

/**
 * Term descriptions of the supported taxonomies keep the HTML a post may
 * hold. Core runs every term description through wp_filter_kses, which keeps
 * inline tags only (no h2, p, ul), for administrators too: a description
 * RankRush wrote would lose its headings on Publish, and again the next time
 * anyone saved the term. Here the value goes through the post rules instead
 * (wp_filter_post_kses), so it is exactly as safe as post content.
 *
 * Only when core's filter is in its default place: a site that already
 * removed it (to allow more) keeps what it chose.
 */
function rankrush_term_description_before_kses( $value ) {
	rankrush_state( 'terms.raw_description', $value );
	return $value;
}
add_filter( 'pre_term_description', 'rankrush_term_description_before_kses', 9 );

function rankrush_term_description_after_kses( $value, $taxonomy = '' ) {
	$raw = rankrush_state( 'terms.raw_description' );
	rankrush_state( 'terms.raw_description', null );
	if ( null === $raw || 10 !== has_filter( 'pre_term_description', 'wp_filter_kses' ) || ! in_array( $taxonomy, rankrush_taxonomies(), true ) ) {
		return $value;
	}
	return wp_filter_post_kses( $raw );
}
add_filter( 'pre_term_description', 'rankrush_term_description_after_kses', 11, 2 );

