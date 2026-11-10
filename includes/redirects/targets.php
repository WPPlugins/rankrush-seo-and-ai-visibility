<?php
/**
 * Redirect targets: what a row points at, following chains, adding a redirect (rankrush_insert_redirect(), the one way in), the API shape of a row.
 *
 * Part of the redirects module: see store.php for what a redirect is and the REST contract.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ---- targets ----------------------------------------------------------------

/** A row's target as { type, id, taxonomy, url }. */
function rankrush_row_target( $row ) {
	return array(
		'type'     => (string) $row->target_type,
		'id'       => (int) $row->target_id,
		'taxonomy' => (string) $row->target_taxonomy,
		'url'      => (string) $row->target_url,
	);
}

/** The path key a post has, or had while it was published: drafts and the trash keep their old address in mind. */
function rankrush_post_key( $post ) {
	$post = get_post( $post );
	if ( ! $post ) {
		return '';
	}
	if ( 'publish' === $post->post_status ) {
		return rankrush_redirect_key( get_permalink( $post ) );
	}
	// get_permalink() of a draft is ?p=<id>; the 'sample' filter makes it build the pretty address (as get_sample_permalink() does).
	$sample              = clone $post;
	$sample->post_status = 'publish';
	$sample->filter      = 'sample';
	if ( 'trash' === $post->post_status ) {
		$desired = (string) get_post_meta( $post->ID, '_wp_desired_post_slug', true );
		if ( '' !== $desired ) {
			$sample->post_name = $desired;
		}
	}
	return '' === $sample->post_name ? '' : rankrush_redirect_key( get_permalink( $sample ) );
}

/** Where a target is live now: its URL, or '' when it is not (an unpublished post, a deleted term). */
function rankrush_target_live_url( $target ) {
	if ( 'post' === $target['type'] ) {
		$post = get_post( (int) $target['id'] );
		return ( $post && 'publish' === $post->post_status ) ? (string) get_permalink( $post ) : '';
	}
	if ( 'term' === $target['type'] ) {
		$term = get_term( (int) $target['id'], (string) $target['taxonomy'] );
		if ( ! $term instanceof WP_Term ) {
			return '';
		}
		$link = get_term_link( $term );
		return is_wp_error( $link ) ? '' : (string) $link;
	}
	return rankrush_is_this_site( $target['url'] ) ? (string) $target['url'] : '';
}

/** The address a target has or had, as a path key, even when it is not live: how a chain is followed. */
function rankrush_target_key( $target ) {
	if ( 'post' === $target['type'] ) {
		return rankrush_post_key( (int) $target['id'] );
	}
	$live = rankrush_target_live_url( $target );
	return '' === $live ? '' : rankrush_redirect_key( $live );
}

/**
 * Where a redirect to $target lands: the target's URL while it is live, else
 * wherever the redirect from the target's own address lands, at most
 * RANKRUSH_REDIRECT_HOPS hops. A chain is followed here, not collapsed when
 * it is written, so Undo on one link of it puts the rest back as it was.
 *
 * @param array    $target { type, id, taxonomy, url }.
 * @param string[] $seen   Path keys already on the way (the source first).
 * @return array { url: '' when nothing live is reached, loop: true when the chain comes back to $seen }
 */
function rankrush_follow( $target, $seen ) {
	for ( $hop = 0; $hop <= RANKRUSH_REDIRECT_HOPS; $hop++ ) {
		$own = rankrush_target_key( $target );
		if ( '' !== $own && in_array( $own, $seen, true ) ) {
			return array(
				'url'  => '',
				'loop' => true,
			);
		}
		$live = rankrush_target_live_url( $target );
		// A plain URL is not known to be live when its address is itself redirected (a -> /b/, b -> /c/): follow it.
		$row = '' === $own ? null : rankrush_redirect_by_source( $own );
		if ( 'url' === $target['type'] && $row ) {
			$live = '';
		}
		if ( '' !== $live ) {
			return array(
				'url'  => $live,
				'loop' => false,
			);
		}
		if ( ! $row ) {
			break;
		}
		$seen[] = $own;
		$target = rankrush_row_target( $row );
	}
	return array(
		'url'  => '',
		'loop' => false,
	);
}

/**
 * Add one redirect. Every redirect on the site is written through here.
 *
 * Refuses the home page as a source and a target that leads back to the
 * source; a row with the same source is replaced (the newest redirect from an
 * address wins). A target that is itself redirected away is left as it is:
 * the chain is followed when someone visits.
 *
 * @param string $source        Path key (rankrush_redirect_key()).
 * @param array  $target        { type: post|term|url, id, taxonomy, url }.
 * @param string $reason        merge | slug | manual.
 * @param int    $source_object For merge: the post set to draft, so Undo can republish it.
 * @return int|WP_Error The row id.
 */
function rankrush_insert_redirect( $source, $target, $reason, $source_object = 0 ) {
	if ( ! rankrush_redirects_ready() ) {
		return new WP_Error( 'rankrush_db', __( 'The RankRush redirects table is not ready yet. Reload the page and try again.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 503 ) );
	}
	$source = strtolower( trim( (string) $source, '/' ) );
	if ( '' === $source || rankrush_redirect_key( home_url( '/' ) ) === $source ) {
		return new WP_Error( 'rankrush_home', __( 'The home page cannot be redirected.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	if ( mb_strlen( $source ) > 400 ) {
		return new WP_Error( 'rankrush_too_long', __( 'That address is too long to redirect.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	$target = wp_parse_args(
		$target,
		array(
			'type'     => 'post',
			'id'       => 0,
			'taxonomy' => '',
			'url'      => '',
		)
	);
	if ( 'url' === $target['type'] && ! rankrush_is_this_site( $target['url'] ) ) {
		return new WP_Error( 'rankrush_not_this_site', __( 'A redirect can only point at a page of this site.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	$follow = rankrush_follow( $target, array( $source ) );
	if ( $follow['loop'] ) {
		return new WP_Error( 'rankrush_loop', __( 'That redirect would lead back to its own address.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	$reason = in_array( $reason, array( 'merge', 'slug', 'manual' ), true ) ? $reason : 'manual';
	$id     = rankrush_write_redirect_row(
		array(
			'source'          => $source,
			'target_type'     => $target['type'],
			'target_id'       => 'url' === $target['type'] ? 0 : (int) $target['id'],
			'target_taxonomy' => 'term' === $target['type'] ? (string) $target['taxonomy'] : '',
			'target_url'      => 'url' === $target['type'] ? esc_url_raw( $target['url'] ) : null,
			'reason'          => $reason,
			'source_object'   => (int) $source_object,
		)
	);
	if ( ! is_wp_error( $id ) ) {
		/**
		 * A redirect now points at a page (the change log records it on that page).
		 *
		 * @param string $source The redirected path key.
		 * @param array  $target { type, id, taxonomy, url }.
		 * @param string $reason merge | slug | manual.
		 */
		do_action( 'rankrush_redirect_added', $source, $target, $reason );
	}
	return $id;
}

/** One row as the API returns it. `$full` adds what the redirects screen and /redirects/all need. */
function rankrush_redirect_item( $row, $full = false ) {
	$item = array(
		'id'     => (int) $row->id,
		'url'    => rankrush_key_url( $row->source ),
		'from'   => (int) $row->source_object,
		'at'     => (string) $row->created_at,
		'reason' => (string) $row->reason,
		'hits'   => (int) $row->hits,
	);
	if ( $full ) {
		$target           = rankrush_row_target( $row );
		$follow           = rankrush_follow( $target, array( (string) $row->source ) );
		$item['source']   = (string) $row->source;
		$item['code']     = (int) $row->code;
		$item['last_hit'] = $row->last_hit ? (string) $row->last_hit : null;
		$item['target']   = array(
			'type'     => $target['type'],
			'id'       => $target['id'],
			'taxonomy' => $target['taxonomy'],
			'title'    => rankrush_target_title( $target ),
			// Where a visit lands today ('' when nothing live is reached).
			'url'      => $follow['url'],
		);
	}
	return $item;
}

function rankrush_target_title( $target ) {
	if ( 'post' === $target['type'] ) {
		return get_the_title( (int) $target['id'] );
	}
	if ( 'term' === $target['type'] ) {
		$term = get_term( (int) $target['id'], $target['taxonomy'] );
		return $term instanceof WP_Term ? $term->name : '';
	}
	return '';
}

/** The term a URL of this site is the archive of, or null. Matches the last path segment as a slug, then the whole address. */
function rankrush_url_to_term( $url ) {
	$key  = rankrush_redirect_key( $url );
	$slug = basename( $key );
	if ( '' === $slug ) {
		return null;
	}
	foreach ( rankrush_taxonomies() as $taxonomy ) {
		// Slugs are stored percent-encoded (lower case) when they hold non-ASCII letters.
		foreach ( array_unique( array( $slug, strtolower( rawurlencode( $slug ) ) ) ) as $candidate ) {
			$term = get_term_by( 'slug', $candidate, $taxonomy );
			if ( $term instanceof WP_Term ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) && rankrush_redirect_key( $link ) === $key ) {
					return $term;
				}
			}
		}
	}
	return null;
}

/** A path ("old-page", "/shop/old") or a URL of this site → path key, or a WP_Error. A bare path is relative to the site's home. */
function rankrush_address_key( $address ) {
	$address = trim( (string) $address );
	if ( '' === $address ) {
		return new WP_Error( 'rankrush_empty', __( 'Enter an address.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	if ( preg_match( '#^https?://#i', $address ) ) {
		if ( ! rankrush_is_this_site( $address ) ) {
			return new WP_Error( 'rankrush_not_this_site', __( 'Only addresses on this site can be redirected.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
		}
		return rankrush_redirect_key( $address );
	}
	return rankrush_redirect_key( home_url( '/' . ltrim( $address, '/' ) ) );
}

/**
 * A redirect by hand: from an address of this site to a URL of this site.
 * A target that is a post or a term is stored as that object, so the
 * redirect follows it when it moves; anything else is kept as a URL.
 *
 * @return int|WP_Error The row id.
 */
function rankrush_add_manual_redirect( $source, $target ) {
	$key = rankrush_address_key( $source );
	if ( is_wp_error( $key ) ) {
		return $key;
	}
	$target = trim( (string) $target );
	if ( '' !== $target && ! preg_match( '#^https?://#i', $target ) ) {
		$target = home_url( '/' . ltrim( $target, '/' ) );
	}
	$target = esc_url_raw( $target, array( 'http', 'https' ) );
	if ( '' === $target || ! rankrush_is_this_site( $target ) ) {
		return new WP_Error( 'rankrush_not_this_site', __( 'A redirect can only point at a page of this site.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	$post_id = url_to_postid( $target );
	if ( $post_id && 'publish' === get_post_status( $post_id ) ) {
		return rankrush_insert_redirect(
			$key,
			array(
				'type' => 'post',
				'id'   => $post_id,
			),
			'manual'
		);
	}
	$term = rankrush_url_to_term( $target );
	if ( $term ) {
		return rankrush_insert_redirect(
			$key,
			array(
				'type'     => 'term',
				'id'       => $term->term_id,
				'taxonomy' => $term->taxonomy,
			),
			'manual'
		);
	}
	return rankrush_insert_redirect(
		$key,
		array(
			'type' => 'url',
			'url'  => $target,
		),
		'manual'
	);
}

