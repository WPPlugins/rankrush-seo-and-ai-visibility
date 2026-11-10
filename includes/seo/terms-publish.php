<?php
/**
 * Term revisions: Publish and Restore (rankrush_publish_term(), rankrush_restore_term()) and their REST routes.
 *
 * Part of the term module: see terms.php for the pending-revision format and the meta.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A term's pending revision as an array, or null. */
function rankrush_term_pending( $term_id ) {
	$pending = json_decode( (string) get_term_meta( (int) $term_id, RANKRUSH_META_PENDING, true ), true );
	return is_array( $pending ) ? $pending : null;
}

function rankrush_term_previous( $term_id ) {
	$previous = json_decode( (string) get_term_meta( (int) $term_id, RANKRUSH_META_PREVIOUS, true ), true );
	return is_array( $previous ) ? $previous : null;
}

/** A supported term, or a WP_Error (404). */
function rankrush_supported_term( $term_id, $taxonomy ) {
	$term = get_term( (int) $term_id, (string) $taxonomy );
	if ( ! $term instanceof WP_Term || ! in_array( $term->taxonomy, rankrush_taxonomies(), true ) ) {
		return new WP_Error( 'rankrush_no_term', __( 'RankRush does not revise that term.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 404 ) );
	}
	return $term;
}

/** The term as the API returns it. */
function rankrush_term_item( $term ) {
	$term = get_term( $term->term_id, $term->taxonomy );
	$link = get_term_link( $term );
	return array(
		'id'          => (int) $term->term_id,
		'taxonomy'    => $term->taxonomy,
		'name'        => $term->name,
		'slug'        => $term->slug,
		'link'        => is_wp_error( $link ) ? '' : $link,
		'description' => $term->description,
	);
}

/** Set or clear one RankRush field of a term ('' clears it). */
function rankrush_set_term_field( $term_id, $key, $value ) {
	if ( '' === (string) $value ) {
		delete_term_meta( $term_id, $key );
	} else {
		update_term_meta( $term_id, $key, wp_slash( (string) $value ) );
	}
}

/**
 * Description and slug through wp_update_term (so the slug redirect and the
 * description HTML rules above apply). Only what changes is passed.
 */
function rankrush_update_term_content( $term, $description, $slug ) {
	$args = array();
	if ( null !== $description && $description !== $term->description ) {
		$args['description'] = $description;
	}
	if ( null !== $slug && '' !== $slug && $slug !== $term->slug ) {
		$args['slug'] = $slug;
	}
	if ( ! $args ) {
		return true;
	}
	// wp_update_term() unslashes what it is given.
	$result = wp_update_term( $term->term_id, $term->taxonomy, wp_slash( $args ) );
	if ( is_wp_error( $result ) ) {
		// A slug another term already has, most often.
		$result->add_data( array( 'status' => 409 ) );
		return $result;
	}
	return true;
}

/**
 * Publish a term's pending RankRush revision. Used by the box button and by
 * REST.
 *
 * Refused while a [blank] is still open in the description, SEO title or
 * meta description (WP_Error rankrush_blanks, data.toFill = the blanks).
 *
 * @return array|WP_Error { term, published_from }
 */
function rankrush_publish_term( $term_id, $taxonomy ) {
	$term = rankrush_supported_term( $term_id, $taxonomy );
	if ( is_wp_error( $term ) ) {
		return $term;
	}
	$pending = rankrush_term_pending( $term->term_id );
	if ( ! $pending ) {
		return new WP_Error( 'rankrush_no_revision', __( 'There is no RankRush revision waiting for this term.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 404 ) );
	}
	$blanks = rankrush_open_blanks( ( $pending['title'] ?? '' ) . "\n" . ( $pending['meta_description'] ?? '' ), $pending['description'] ?? '' );
	if ( $blanks ) {
		return new WP_Error(
			'rankrush_blanks',
			rankrush_blanks_message( $blanks ),
			array(
				'status' => 409,
				'toFill' => $blanks,
			)
		);
	}

	// What this replaces, for Restore: terms keep no revisions of their own.
	$previous = array(
		'at'               => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'description'      => $term->description,
		'title'            => (string) get_term_meta( $term->term_id, RANKRUSH_META_TITLE, true ),
		'meta_description' => (string) get_term_meta( $term->term_id, RANKRUSH_META_DESCRIPTION, true ),
		'slug'             => $term->slug,
	);

	// The same events as a page's revision (includes/revisions/revision.php).
	do_action( 'rankrush_revision_publishing', 'term', $term->taxonomy, $term->term_id );
	$applied = rankrush_update_term_content( $term, $pending['description'] ?? null, $pending['slug'] ?? null );
	if ( is_wp_error( $applied ) ) {
		do_action( 'rankrush_revision_publish_failed', 'term', $term->taxonomy, $term->term_id );
		return $applied;
	}
	update_term_meta( $term->term_id, RANKRUSH_META_PREVIOUS, wp_slash( wp_json_encode( $previous ) ) );
	$fields = array(
		'title'            => RANKRUSH_META_TITLE,
		'meta_description' => RANKRUSH_META_DESCRIPTION,
		'focus_keyword'    => RANKRUSH_META_KEYWORD,
		'keywords'         => RANKRUSH_META_KEYWORDS,
	);
	foreach ( $fields as $field => $key ) {
		if ( isset( $pending[ $field ] ) ) {
			rankrush_set_term_field( $term->term_id, $key, $pending[ $field ] );
		}
	}
	delete_term_meta( $term->term_id, RANKRUSH_META_PENDING );
	$published_from = array(
		'sent_at' => (string) ( $pending['sent_at'] ?? '' ),
		'at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'by'      => get_current_user_id(),
	);
	update_term_meta( $term->term_id, RANKRUSH_META_PUBLISHED_FROM, wp_slash( wp_json_encode( $published_from ) ) );
	$kept = rankrush_guidance_after_publish( get_term_meta( $term->term_id, RANKRUSH_META_GUIDANCE, true ) );
	if ( null !== $kept ) {
		update_term_meta( $term->term_id, RANKRUSH_META_GUIDANCE, wp_slash( $kept ) );
	}
	do_action( 'rankrush_revision_published', 'term', $term->taxonomy, $term->term_id, '' );

	return array(
		'term'           => rankrush_term_item( $term ),
		'published_from' => $published_from,
	);
}

/**
 * Put back what the last Publish replaced (description, SEO title, meta
 * description, slug) and forget it. A slug put back moves the term again, so
 * the usual slug redirect follows it.
 *
 * @return array|WP_Error { term }
 */
function rankrush_restore_term( $term_id, $taxonomy ) {
	$term = rankrush_supported_term( $term_id, $taxonomy );
	if ( is_wp_error( $term ) ) {
		return $term;
	}
	$previous = rankrush_term_previous( $term->term_id );
	if ( ! $previous ) {
		return new WP_Error( 'rankrush_nothing_to_restore', __( 'There is no earlier version of this term to restore.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 404 ) );
	}
	$applied = rankrush_update_term_content( $term, (string) ( $previous['description'] ?? '' ), (string) ( $previous['slug'] ?? '' ) );
	if ( is_wp_error( $applied ) ) {
		return $applied;
	}
	rankrush_set_term_field( $term->term_id, RANKRUSH_META_TITLE, (string) ( $previous['title'] ?? '' ) );
	rankrush_set_term_field( $term->term_id, RANKRUSH_META_DESCRIPTION, (string) ( $previous['meta_description'] ?? '' ) );
	delete_term_meta( $term->term_id, RANKRUSH_META_PREVIOUS );
	return array( 'term' => rankrush_term_item( $term ) );
}

// ---- REST -------------------------------------------------------------------

function rankrush_can_edit_requested_term( WP_REST_Request $request ) {
	$id = (int) $request->get_param( 'id' );
	return $id && current_user_can( 'edit_term', $id );
}

/** A WP_Error as a REST response; rankrush_blanks also carries toFill at the top level. */
function rankrush_term_rest_error( WP_Error $error ) {
	$data   = (array) $error->get_error_data();
	$status = isset( $data['status'] ) ? (int) $data['status'] : 400;
	$body   = array(
		'code'    => $error->get_error_code(),
		'message' => $error->get_error_message(),
		'data'    => $data,
	);
	if ( isset( $data['toFill'] ) ) {
		$body['toFill'] = $data['toFill'];
	}
	return new WP_REST_Response( $body, $status );
}

function rankrush_rest_publish_term( WP_REST_Request $request ) {
	$result = rankrush_publish_term( (int) $request->get_param( 'id' ), (string) $request->get_param( 'taxonomy' ) );
	return is_wp_error( $result ) ? rankrush_term_rest_error( $result ) : rest_ensure_response( $result );
}

function rankrush_rest_restore_term( WP_REST_Request $request ) {
	$result = rankrush_restore_term( (int) $request->get_param( 'id' ), (string) $request->get_param( 'taxonomy' ) );
	return is_wp_error( $result ) ? rankrush_term_rest_error( $result ) : rest_ensure_response( $result );
}

function rankrush_register_term_routes() {
	$args = array(
		'taxonomy' => array(
			'type'     => 'string',
			'required' => true,
		),
		'id'       => array(
			'type'     => 'integer',
			'required' => true,
		),
	);
	register_rest_route(
		'rankrush/v1',
		'/terms/publish',
		array(
			'methods'             => 'POST',
			'callback'            => 'rankrush_rest_publish_term',
			'permission_callback' => 'rankrush_can_edit_requested_term',
			'args'                => $args,
		)
	);
	register_rest_route(
		'rankrush/v1',
		'/terms/restore',
		array(
			'methods'             => 'POST',
			'callback'            => 'rankrush_rest_restore_term',
			'permission_callback' => 'rankrush_can_edit_requested_term',
			'args'                => $args,
		)
	);
}
add_action( 'rest_api_init', 'rankrush_register_term_routes' );

