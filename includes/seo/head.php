<?php
/**
 * Put the RankRush title and description on the live page.
 *
 * With Yoast or Rank Math active we hand our values to their filters, so the
 * page keeps one <title> and one description and their schema and social
 * tags pick the values up too. Without an SEO plugin we print them ourselves.
 * An empty RankRush field changes nothing.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The post the current front-end request is about, or 0 (archives, search, 404). */
function rankrush_current_post_id() {
	if ( is_admin() || ! ( is_singular() || ( is_home() && ! is_front_page() ) ) ) {
		return 0;
	}
	return (int) get_queried_object_id();
}

/**
 * The RankRush field for the current front-end request: the post's, a
 * supported category / tag / product category archive's (term meta), or for
 * the WooCommerce shop, the shop page's (the shop is a product archive that
 * WooCommerce draws from a page, and that page is where the box saves).
 */
function rankrush_current_value( $key ) {
	if ( is_admin() ) {
		return '';
	}
	if ( function_exists( 'is_shop' ) && function_exists( 'wc_get_page_id' ) && is_shop() ) {
		$shop = (int) wc_get_page_id( 'shop' );
		return $shop > 0 ? trim( (string) get_post_meta( $shop, $key, true ) ) : '';
	}
	if ( is_category() || is_tag() || is_tax() ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term && in_array( $term->taxonomy, rankrush_taxonomies(), true ) ) {
			return trim( (string) get_term_meta( $term->term_id, $key, true ) );
		}
		return '';
	}
	$post_id = rankrush_current_post_id();
	return $post_id ? trim( (string) get_post_meta( $post_id, $key, true ) ) : '';
}

/** Filter callback factory: our value when set, otherwise whatever came in. */
function rankrush_prefer( $key ) {
	return function ( $value ) use ( $key ) {
		$ours = rankrush_current_value( $key );
		return '' !== $ours ? $ours : $value;
	};
}

function rankrush_hook_head() {
	$plugin = rankrush_seo_plugin();

	if ( 'yoast' === $plugin ) {
		add_filter( 'wpseo_title', rankrush_prefer( RANKRUSH_META_TITLE ) );
		add_filter( 'wpseo_opengraph_title', rankrush_prefer( RANKRUSH_META_TITLE ) );
		add_filter( 'wpseo_metadesc', rankrush_prefer( RANKRUSH_META_DESCRIPTION ) );
		add_filter( 'wpseo_opengraph_desc', rankrush_prefer( RANKRUSH_META_DESCRIPTION ) );
		return;
	}

	if ( 'rankmath' === $plugin ) {
		add_filter( 'rank_math/frontend/title', rankrush_prefer( RANKRUSH_META_TITLE ) );
		add_filter( 'rank_math/frontend/description', rankrush_prefer( RANKRUSH_META_DESCRIPTION ) );
		add_filter( 'rank_math/opengraph/facebook/og_title', rankrush_prefer( RANKRUSH_META_TITLE ) );
		add_filter( 'rank_math/opengraph/facebook/og_description', rankrush_prefer( RANKRUSH_META_DESCRIPTION ) );
		return;
	}

	// No SEO plugin we know (or one we don't): own the <title>. Late priority so
	// we win over a theme's own filter.
	add_filter(
		'pre_get_document_title',
		function ( $title ) {
			$ours = rankrush_current_value( RANKRUSH_META_TITLE );
			return '' !== $ours ? $ours : $title;
		},
		99
	);

	// Another SEO plugin prints its own description; a second one would be a duplicate.
	if ( 'other' === $plugin ) {
		return;
	}

	add_action(
		'wp_head',
		function () {
			$desc  = rankrush_current_value( RANKRUSH_META_DESCRIPTION );
			$title = rankrush_current_value( RANKRUSH_META_TITLE );
			if ( '' !== $desc ) {
				echo '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
				echo '<meta property="og:description" content="' . esc_attr( $desc ) . '" />' . "\n";
			}
			if ( '' !== $title ) {
				echo '<meta property="og:title" content="' . esc_attr( $title ) . '" />' . "\n";
			}
		},
		1
	);
}
add_action( 'wp', 'rankrush_hook_head' );
