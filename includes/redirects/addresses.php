<?php
/**
 * Automatic slug redirects: a published post or term whose address changed keeps its old address, which now follows it.
 *
 * Part of the redirects module: see store.php for what a redirect is and the REST contract.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ---- automatic: an address changed ------------------------------------------

/**
 * A published post moved to a new address (slug or parent changed): the old
 * address follows it. And whatever moved to an address makes that address
 * live again, so a redirect from it is removed.
 */
function rankrush_post_address_changed( $post_id, $after, $before ) {
	if ( 'publish' !== $after->post_status || ! in_array( $after->post_type, rankrush_post_types(), true ) || ! rankrush_redirects_ready() ) {
		return;
	}
	$new = rankrush_redirect_key( get_permalink( $after ) );
	$old = 'publish' === $before->post_status ? rankrush_redirect_key( get_permalink( $before ) ) : '';
	if ( 'publish' === $before->post_status && $old === $new ) {
		return;
	}
	rankrush_delete_redirect_source( $new );
	if ( '' !== $old ) {
		rankrush_insert_redirect(
			$old,
			array(
				'type' => 'post',
				'id'   => (int) $post_id,
			),
			'slug'
		);
	}
}
add_action( 'post_updated', 'rankrush_post_address_changed', 10, 3 );

/** A new post published straight away: its address is live. */
function rankrush_new_post_address( $post_id, $post, $update ) {
	if ( ! $update && 'publish' === $post->post_status && in_array( $post->post_type, rankrush_post_types(), true ) ) {
		rankrush_delete_redirect_source( rankrush_redirect_key( get_permalink( $post ) ) );
	}
}
add_action( 'wp_insert_post', 'rankrush_new_post_address', 10, 3 );

/**
 * Addresses of a term (and of its sub-terms, whose addresses contain it) before an edit: path keys by term id, kept
 * in the request state as redirects.term_keys.<taxonomy> (core/state.php) until edited_term.
 */
function rankrush_term_before_edit( $term_id, $taxonomy ) {
	if ( ! in_array( $taxonomy, rankrush_taxonomies(), true ) ) {
		return;
	}
	$ids = array( (int) $term_id );
	if ( is_taxonomy_hierarchical( $taxonomy ) ) {
		$children = get_term_children( (int) $term_id, $taxonomy );
		if ( is_array( $children ) ) {
			$ids = array_merge( $ids, array_slice( array_map( 'intval', $children ), 0, 200 ) );
		}
	}
	$before = array();
	foreach ( $ids as $id ) {
		$link = get_term_link( $id, $taxonomy );
		if ( ! is_wp_error( $link ) ) {
			$before[ $id ] = rankrush_redirect_key( $link );
		}
	}
	rankrush_state( 'redirects.term_keys.' . $taxonomy, $before );
}
add_action( 'edit_terms', 'rankrush_term_before_edit', 10, 2 );

function rankrush_term_after_edit( $term_id, $tt_id, $taxonomy ) {
	$before = (array) rankrush_state( 'redirects.term_keys.' . $taxonomy );
	rankrush_state( 'redirects.term_keys.' . $taxonomy, null );
	if ( ! $before || ! rankrush_redirects_ready() ) {
		return;
	}
	foreach ( $before as $id => $old ) {
		$link = get_term_link( (int) $id, $taxonomy );
		$new  = is_wp_error( $link ) ? '' : rankrush_redirect_key( $link );
		if ( '' === $new || $new === $old ) {
			continue;
		}
		rankrush_delete_redirect_source( $new );
		rankrush_insert_redirect(
			$old,
			array(
				'type'     => 'term',
				'id'       => (int) $id,
				'taxonomy' => $taxonomy,
			),
			'slug'
		);
	}
}
add_action( 'edited_term', 'rankrush_term_after_edit', 10, 3 );

function rankrush_new_term_address( $term_id, $tt_id, $taxonomy ) {
	if ( in_array( $taxonomy, rankrush_taxonomies(), true ) ) {
		$link = get_term_link( (int) $term_id, $taxonomy );
		if ( ! is_wp_error( $link ) ) {
			rankrush_delete_redirect_source( rankrush_redirect_key( $link ) );
		}
	}
}
add_action( 'created_term', 'rankrush_new_term_address', 10, 3 );

