<?php
/**
 * REST routes under rankrush/v1/redirects (the contract is in store.php's header).
 *
 * Part of the redirects module: see store.php for what a redirect is and the REST contract.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ---- REST -------------------------------------------------------------------

/** The target named by a request: { type, id, taxonomy }, a term's taxonomy taken from the term itself. */
function rankrush_rest_target( WP_REST_Request $request ) {
	$type   = 'term' === $request->get_param( 'type' ) ? 'term' : 'post';
	$target = array(
		'type'     => $type,
		'id'       => (int) $request->get_param( 'target' ),
		'taxonomy' => '',
		'url'      => '',
	);
	if ( 'term' === $type ) {
		$term               = get_term( $target['id'], (string) $request->get_param( 'taxonomy' ) );
		$target['taxonomy'] = $term instanceof WP_Term ? $term->taxonomy : sanitize_key( (string) $request->get_param( 'taxonomy' ) );
	}
	return $target;
}

function rankrush_can_redirect_to( WP_REST_Request $request ) {
	$target = rankrush_rest_target( $request );
	if ( ! $target['id'] ) {
		return false;
	}
	return 'term' === $target['type'] ? current_user_can( 'edit_term', $target['id'] ) : current_user_can( 'edit_post', $target['id'] );
}

function rankrush_can_manage_redirects() {
	return current_user_can( 'edit_others_posts' );
}

function rankrush_rest_list_redirects( WP_REST_Request $request ) {
	$target = rankrush_rest_target( $request );
	return rest_ensure_response( array( 'redirects' => rankrush_redirects_to( $target['id'], $target['type'] ) ) );
}

/** Merge: each source page goes back to draft and its address redirects to the target. */
function rankrush_rest_add_redirects( WP_REST_Request $request ) {
	$target = rankrush_rest_target( $request );
	$live   = rankrush_target_live_url( $target );
	if ( '' === $live ) {
		return new WP_Error( 'rankrush_target', __( 'The page to keep must be published first.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	$target_key = rankrush_redirect_key( $live );
	$home_key   = rankrush_redirect_key( home_url( '/' ) );
	$done       = array();
	$skipped    = array();

	foreach ( (array) $request->get_param( 'sources' ) as $url ) {
		$url  = esc_url_raw( (string) $url, array( 'http', 'https' ) );
		$key  = rankrush_redirect_key( $url );
		$skip = '';
		if ( '' === $url || ! rankrush_is_this_site( $url ) ) {
			$skip = 'not_this_site';
		} elseif ( '' === $key || $home_key === $key ) {
			$skip = 'home';
		} elseif ( $key === $target_key ) {
			$skip = 'same_page';
		}
		if ( $skip ) {
			$skipped[] = array(
				'url'    => $url,
				'reason' => $skip,
			);
			continue;
		}
		// Already merged here (a second click, or the app retrying): report it as done.
		$existing = rankrush_redirect_by_source( $key );
		if ( $existing && 'merge' === $existing->reason && $existing->target_type === $target['type'] && (int) $existing->target_id === $target['id'] ) {
			$done[] = array(
				'url'  => $url,
				'from' => (int) $existing->source_object,
			);
			continue;
		}
		$from = url_to_postid( $url );
		if ( $from && 'post' === $target['type'] && $from === $target['id'] ) {
			$skip = 'same_page';
		} elseif ( ! $from || 'publish' !== get_post_status( $from ) ) {
			$skip = 'not_a_published_page';
		} elseif ( ! current_user_can( 'edit_post', $from ) ) {
			$skip = 'no_permission';
		}
		if ( $skip ) {
			$skipped[] = array(
				'url'    => $url,
				'reason' => $skip,
			);
			continue;
		}
		// The page's own address, which is what visitors and search engines have.
		$id = rankrush_insert_redirect( rankrush_post_key( $from ), $target, 'merge', $from );
		if ( is_wp_error( $id ) ) {
			$skipped[] = array(
				'url'    => $url,
				'reason' => $id->get_error_code(),
			);
			continue;
		}
		// Back to draft: its address stops being a page; the content stays for Undo or for copying from.
		$drafted = wp_update_post(
			array(
				'ID'          => $from,
				'post_status' => 'draft',
			),
			true
		);
		if ( is_wp_error( $drafted ) ) {
			rankrush_delete_redirect( $id );
			$skipped[] = array(
				'url'    => $url,
				'reason' => 'draft_failed',
			);
			continue;
		}
		$done[] = array(
			'url'  => $url,
			'from' => (int) $from,
		);
	}
	return rest_ensure_response(
		array(
			'redirected' => $done,
			'skipped'    => $skipped,
		)
	);
}

/**
 * Undo every merge to the target: republish each source page and remove its
 * redirect. Slug and manual redirects to the target stay.
 * `restored` is { url, from } per page; `undone` (the URLs alone) is 0.1.4's shape.
 */
function rankrush_rest_undo_redirects( WP_REST_Request $request ) {
	$target   = rankrush_rest_target( $request );
	$restored = array();
	$undone   = array();
	$skipped  = array();
	foreach ( rankrush_redirect_rows_to( $target['id'], $target['type'], 'merge' ) as $row ) {
		$url  = rankrush_key_url( $row->source );
		$from = (int) $row->source_object;
		// Undoing a merge changes the source page too, so the caller must be allowed to edit it, not only the
		// target. A source page that no longer exists: only someone who manages redirects may drop its redirect.
		$allowed = $from && get_post( $from ) ? current_user_can( 'edit_post', $from ) : rankrush_can_manage_redirects();
		if ( ! $allowed ) {
			$skipped[] = array(
				'url'    => $url,
				'reason' => 'no_permission',
			);
			continue;
		}
		rankrush_delete_redirect( $row->id );
		if ( $from && 'draft' === get_post_status( $from ) ) {
			wp_update_post(
				array(
					'ID'          => $from,
					'post_status' => 'publish',
				)
			);
		}
		$restored[] = array(
			'url'  => $url,
			'from' => $from,
		);
		$undone[]   = $url;
	}
	return rest_ensure_response(
		array(
			'restored' => $restored,
			'undone'   => $undone,
			'skipped'  => $skipped,
		)
	);
}

function rankrush_rest_all_redirects( WP_REST_Request $request ) {
	list( $rows, $total ) = rankrush_query_redirects( (string) $request->get_param( 'search' ), max( 1, (int) $request->get_param( 'page' ) ) );
	$items                = array();
	foreach ( $rows as $row ) {
		$items[] = rankrush_redirect_item( $row, true );
	}
	return rest_ensure_response(
		array(
			'redirects' => $items,
			'total'     => $total,
		)
	);
}

function rankrush_rest_manual_redirect( WP_REST_Request $request ) {
	$id = rankrush_add_manual_redirect( $request->get_param( 'source' ), $request->get_param( 'target' ) );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	return rest_ensure_response( array( 'redirect' => rankrush_redirect_item( rankrush_redirect_by_id( $id ), true ) ) );
}

function rankrush_rest_delete_redirect( WP_REST_Request $request ) {
	$id = (int) $request->get_param( 'id' );
	if ( ! rankrush_redirect_by_id( $id ) ) {
		return new WP_Error( 'rankrush_not_found', __( 'No such redirect.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 404 ) );
	}
	rankrush_delete_redirect( $id );
	return rest_ensure_response( array( 'deleted' => $id ) );
}

function rankrush_register_redirect_routes() {
	$target = array(
		'target'   => array(
			'type'     => 'integer',
			'required' => true,
		),
		'type'     => array(
			'type'    => 'string',
			'enum'    => array( 'post', 'term' ),
			'default' => 'post',
		),
		'taxonomy' => array(
			'type'    => 'string',
			'default' => '',
		),
	);
	register_rest_route(
		'rankrush/v1',
		'/redirects',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'rankrush_rest_list_redirects',
				'permission_callback' => 'rankrush_can_redirect_to',
				'args'                => $target,
			),
			array(
				'methods'             => 'POST',
				'callback'            => 'rankrush_rest_add_redirects',
				'permission_callback' => 'rankrush_can_redirect_to',
				'args'                => $target + array(
					'sources' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
						'required' => true,
						'maxItems' => 50,
					),
				),
			),
			array(
				'methods'             => 'DELETE',
				'callback'            => 'rankrush_rest_undo_redirects',
				'permission_callback' => 'rankrush_can_redirect_to',
				'args'                => $target,
			),
		)
	);
	register_rest_route(
		'rankrush/v1',
		'/redirects/all',
		array(
			'methods'             => 'GET',
			'callback'            => 'rankrush_rest_all_redirects',
			'permission_callback' => 'rankrush_can_manage_redirects',
			'args'                => array(
				'search' => array(
					'type'    => 'string',
					'default' => '',
				),
				'page'   => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
			),
		)
	);
	register_rest_route(
		'rankrush/v1',
		'/redirects/manual',
		array(
			'methods'             => 'POST',
			'callback'            => 'rankrush_rest_manual_redirect',
			'permission_callback' => 'rankrush_can_manage_redirects',
			'args'                => array(
				'source' => array(
					'type'     => 'string',
					'required' => true,
				),
				'target' => array(
					'type'     => 'string',
					'required' => true,
				),
			),
		)
	);
	register_rest_route(
		'rankrush/v1',
		'/redirects/(?P<id>\d+)',
		array(
			'methods'             => 'DELETE',
			'callback'            => 'rankrush_rest_delete_redirect',
			'permission_callback' => 'rankrush_can_manage_redirects',
		)
	);
}
add_action( 'rest_api_init', 'rankrush_register_redirect_routes' );
