<?php
/**
 * Log every change to a post of any public post type (pages, posts,
 * products, custom post types) and a term of any public taxonomy
 * (categories, tags, product categories, custom taxonomies): title, slug,
 * body, excerpt, status, name, description, the SEO fields (RankRush, Yoast,
 * Rank Math), RankRush revisions sent and published, and redirects pointed at
 * the page.
 *
 * Only on edits, never on a page view. Revisions, autosaves, auto-drafts and
 * the draft copies RankRush sends (they are logged on the page they revise)
 * are skipped.
 *
 * Who: the request's Application Password tells RankRush from a person
 * (rankrush_change_actor()); a RankRush revision being published counts as
 * RankRush, whoever pressed Publish.
 *
 * Filters:
 *   rankrush_log_changes  return false to stop logging.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Request state (core/state.php): changes.app = the Application Password name, changes.rankrush = how many RankRush
// revisions are being published right now, changes.term_before = terms as they were before an edit.

/** The Application Password this request logged in with: WordPress tells us once it accepted it. */
function rankrush_change_note_app_password( $user, $item ) {
	rankrush_state( 'changes.app', is_array( $item ) && isset( $item['name'] ) ? (string) $item['name'] : '' );
}
add_action( 'application_password_did_authenticate', 'rankrush_change_note_app_password', 10, 2 );

/** How many RankRush revisions are being published right now, moved by $step. */
function rankrush_change_publishing( $step ) {
	return rankrush_state( 'changes.rankrush', max( 0, (int) rankrush_state( 'changes.rankrush' ) + $step ) );
}

// A RankRush revision being published (includes/revisions/revision.php, includes/seo/terms-publish.php): its changes
// are RankRush's, whoever pressed Publish. Nested publishes count.
add_action(
	'rankrush_revision_publishing',
	function () {
		rankrush_change_publishing( 1 );
	}
);
add_action(
	'rankrush_revision_published',
	function ( $object, $object_type, $object_id, $detail ) {
		rankrush_record_change( $object, $object_type, $object_id, 'revision_published', '', '', (string) $detail );
		rankrush_change_publishing( -1 );
	},
	10,
	4
);
add_action(
	'rankrush_revision_publish_failed',
	function () {
		rankrush_change_publishing( -1 );
	}
);

/**
 * Who is making the change now.
 *
 * @return array { actor: rankrush|user, user_id, via: '' or 'via <another app>' }
 */
function rankrush_change_who() {
	$app      = (string) rankrush_state( 'changes.app' );
	$revision = rankrush_change_publishing( 0 ) > 0;
	$actor    = rankrush_change_actor( $app, $revision );
	return array(
		'actor'   => $actor,
		'user_id' => get_current_user_id(),
		// Another integration (Zapier, a mobile app) logging in with its own Application Password is still a person's change, named.
		'via'     => 'user' === $actor && '' !== $app ? 'via ' . $app : '',
	);
}

/** True for a post whose changes are logged: a public type, not a revision, autosave or RankRush draft copy. */
function rankrush_change_tracks_post( $post ) {
	if ( ! $post instanceof WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
		return false;
	}
	if ( 'auto-draft' === $post->post_status || ! in_array( $post->post_type, rankrush_post_types(), true ) ) {
		return false;
	}
	return ! rankrush_revision_of( $post->ID );
}

/** True for a term of a public taxonomy. */
function rankrush_change_tracks_taxonomy( $taxonomy ) {
	$object = get_taxonomy( $taxonomy );
	return $object && $object->public;
}

// Posts: title, slug, body, excerpt, status.

function rankrush_change_post_updated( $post_id, $after, $before ) {
	if ( ! rankrush_change_tracks_post( $after ) ) {
		return;
	}
	if ( 'auto-draft' === $before->post_status ) {
		rankrush_record_change( 'post', $after->post_type, $post_id, 'created', '', rankrush_change_value( $after->post_status ) );
		return;
	}
	$fields = array(
		'title'   => 'post_title',
		'slug'    => 'post_name',
		'excerpt' => 'post_excerpt',
		'status'  => 'post_status',
	);
	foreach ( $fields as $field => $column ) {
		if ( (string) $before->$column !== (string) $after->$column ) {
			rankrush_record_change( 'post', $after->post_type, $post_id, $field, rankrush_change_value( $before->$column ), rankrush_change_value( $after->$column ) );
		}
	}
	if ( (string) $before->post_content !== (string) $after->post_content ) {
		rankrush_record_change( 'post', $after->post_type, $post_id, 'content', '', '', rankrush_change_word_delta( $before->post_content, $after->post_content ) );
	}
}
add_action( 'post_updated', 'rankrush_change_post_updated', 10, 3 );

// Post and term SEO meta: logged before WordPress writes it, so the old value is still there.

/**
 * A tracked meta key is about to change: log old → new. Returns $check untouched (these are short-circuit filters).
 *
 * @param string $object post | term.
 * @param string $op     update | add | delete: the filter that called.
 */
function rankrush_change_meta( $object, $op, $check, $object_id, $meta_key, $new ) {
	$fields = rankrush_change_meta_fields();
	if ( null !== $check || ! isset( $fields[ $meta_key ] ) ) {
		return $check;
	}
	// update_metadata() on a key the object does not have yet falls through to add_metadata(): log it there, once.
	if ( 'update' === $op && ! metadata_exists( $object, $object_id, $meta_key ) ) {
		return $check;
	}
	if ( 'post' === $object ) {
		$post = get_post( $object_id );
		if ( ! rankrush_change_tracks_post( $post ) ) {
			return $check;
		}
		$type = $post->post_type;
	} else {
		$term = get_term( $object_id );
		if ( ! $term instanceof WP_Term || ! rankrush_change_tracks_taxonomy( $term->taxonomy ) ) {
			return $check;
		}
		$type = $term->taxonomy;
	}
	$old = rankrush_change_value( get_metadata( $object, $object_id, $meta_key, true ) );
	// WordPress has already unslashed the value when these filters run.
	$new = rankrush_change_value( $new );
	if ( $old !== $new ) {
		rankrush_record_change( $object, $type, $object_id, $fields[ $meta_key ][0], $old, $new, $fields[ $meta_key ][1] );
	}
	return $check;
}

// One handler on update / add / delete of post and term meta. A delete logs the value going to ''.
foreach ( array( 'post', 'term' ) as $rankrush_meta_object ) {
	foreach ( array( 'update', 'add', 'delete' ) as $rankrush_meta_op ) {
		add_filter(
			"{$rankrush_meta_op}_{$rankrush_meta_object}_metadata",
			function ( $check, $object_id, $meta_key, $meta_value = '' ) use ( $rankrush_meta_object, $rankrush_meta_op ) {
				return rankrush_change_meta( $rankrush_meta_object, $rankrush_meta_op, $check, $object_id, $meta_key, 'delete' === $rankrush_meta_op ? '' : $meta_value );
			},
			10,
			4
		);
	}
}
unset( $rankrush_meta_object, $rankrush_meta_op );

// RankRush revisions sent: a draft copy of a page (logged on the page it revises) or a term's pending revision.

function rankrush_change_revision_sent( $meta_id, $object_id, $meta_key, $meta_value ) {
	if ( RANKRUSH_META_REVISION_OF !== $meta_key ) {
		return;
	}
	$original = get_post( (int) $meta_value );
	if ( $original && in_array( $original->post_type, rankrush_post_types(), true ) ) {
		rankrush_record_change( 'post', $original->post_type, $original->ID, 'revision_sent', '', '', sprintf( 'draft #%d', (int) $object_id ) );
	}
}
add_action( 'added_post_meta', 'rankrush_change_revision_sent', 10, 4 );

function rankrush_change_term_revision_sent( $meta_id, $object_id, $meta_key, $meta_value ) {
	if ( RANKRUSH_META_PENDING !== $meta_key || '' === (string) $meta_value ) {
		return;
	}
	$term = get_term( $object_id );
	if ( $term instanceof WP_Term && rankrush_change_tracks_taxonomy( $term->taxonomy ) ) {
		rankrush_record_change( 'term', $term->taxonomy, $term->term_id, 'revision_sent', '', '' );
	}
}
add_action( 'added_term_meta', 'rankrush_change_term_revision_sent', 10, 4 );
add_action( 'updated_term_meta', 'rankrush_change_term_revision_sent', 10, 4 );

// Terms: name, slug, description. edit_terms fires before the write, edited_term after.

function rankrush_change_before_term( $term_id, $taxonomy ) {
	if ( rankrush_change_tracks_taxonomy( $taxonomy ) ) {
		$term = get_term( $term_id, $taxonomy );
		if ( $term instanceof WP_Term ) {
			$before                    = (array) rankrush_state( 'changes.term_before' );
			$before[ (int) $term_id ] = $term;
			rankrush_state( 'changes.term_before', $before );
		}
	}
}
add_action( 'edit_terms', 'rankrush_change_before_term', 10, 2 );

function rankrush_change_term_edited( $term_id, $tt_id, $taxonomy ) {
	$all    = (array) rankrush_state( 'changes.term_before' );
	$before = isset( $all[ (int) $term_id ] ) ? $all[ (int) $term_id ] : null;
	unset( $all[ (int) $term_id ] );
	rankrush_state( 'changes.term_before', $all );
	$after = get_term( $term_id, $taxonomy );
	if ( ! $before || ! $after instanceof WP_Term ) {
		return;
	}
	foreach ( array(
		'name' => 'name',
		'slug' => 'slug',
	) as $field => $column ) {
		if ( (string) $before->$column !== (string) $after->$column ) {
			rankrush_record_change( 'term', $taxonomy, $term_id, $field, rankrush_change_value( $before->$column ), rankrush_change_value( $after->$column ) );
		}
	}
	if ( (string) $before->description !== (string) $after->description ) {
		rankrush_record_change( 'term', $taxonomy, $term_id, 'description', '', '', rankrush_change_word_delta( $before->description, $after->description ) );
	}
}
add_action( 'edited_term', 'rankrush_change_term_edited', 10, 3 );

function rankrush_change_term_created( $term_id, $tt_id, $taxonomy ) {
	if ( rankrush_change_tracks_taxonomy( $taxonomy ) ) {
		rankrush_record_change( 'term', $taxonomy, $term_id, 'created', '', '' );
	}
}
add_action( 'created_term', 'rankrush_change_term_created', 10, 3 );

// Redirects pointed at a page or term (merges and manual ones; slug redirects follow a slug change already logged).

function rankrush_change_redirect_added( $source, $target, $reason ) {
	if ( 'slug' === $reason || ! is_array( $target ) || empty( $target['id'] ) ) {
		return;
	}
	if ( 'term' === $target['type'] ) {
		$term = get_term( (int) $target['id'], (string) $target['taxonomy'] );
		if ( $term instanceof WP_Term && rankrush_change_tracks_taxonomy( $term->taxonomy ) ) {
			rankrush_record_change( 'term', $term->taxonomy, $term->term_id, 'redirect', '', rankrush_change_value( '/' . $source ), $reason );
		}
		return;
	}
	$post = get_post( (int) $target['id'] );
	if ( rankrush_change_tracks_post( $post ) ) {
		rankrush_record_change( 'post', $post->post_type, $post->ID, 'redirect', '', rankrush_change_value( '/' . $source ), $reason );
	}
}
add_action( 'rankrush_redirect_added', 'rankrush_change_redirect_added', 10, 3 );
