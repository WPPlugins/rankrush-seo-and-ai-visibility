<?php
/**
 * RankRush revision copies: WordPress's own Publish puts the copy over the
 * page it revises.
 *
 * RankRush sends a revision as a draft copy of a page, with
 * _rankrush_revision_of = the page's id. When someone presses Publish on that
 * copy (block editor or classic editor), the copy's title, content, excerpt
 * and RankRush SEO fields are written over the original (same URL and id;
 * WordPress keeps the original's previous version under Revisions), the
 * original is stamped with _rankrush_published_from so RankRush can tell the
 * revision is live, and the copy goes to the trash. The copy never stays live
 * as a second page.
 *
 * Publishing is refused while the copy still holds a [blank] to fill in.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_BLANK = '/\[[^\[\]<>]{1,40}\]/';

/** The original's id when $post_id is a RankRush revision copy, else 0. */
function rankrush_revision_of( $post_id ) {
	return (int) get_post_meta( (int) $post_id, RANKRUSH_META_REVISION_OF, true );
}

/** The [blanks] still in a title + content, unique. */
function rankrush_open_blanks( $title, $content ) {
	preg_match_all( RANKRUSH_BLANK, wp_strip_all_tags( (string) $title . "\n" . (string) $content ), $m );
	return array_values( array_unique( $m[0] ) );
}

function rankrush_blanks_message( $blanks ) {
	/* translators: %s: the blanks still to fill, e.g. [number] */
	return sprintf( __( 'Fill in %s before publishing this RankRush revision.', 'rankrush-seo-and-ai-visibility' ), implode( ', ', $blanks ) );
}

/**
 * Block editor (REST): refuse a publish while a blank is open. The editor
 * shows the message as an error notice and the copy stays a draft.
 */
function rankrush_rest_refuse_blanks( $prepared, $request ) {
	if ( empty( $prepared->ID ) || ! rankrush_revision_of( $prepared->ID ) ) {
		return $prepared;
	}
	$status = isset( $prepared->post_status ) ? $prepared->post_status : get_post_status( $prepared->ID );
	if ( 'publish' !== $status && 'future' !== $status ) {
		return $prepared;
	}
	$current = get_post( $prepared->ID );
	$title   = isset( $prepared->post_title ) ? $prepared->post_title : $current->post_title;
	$content = isset( $prepared->post_content ) ? $prepared->post_content : $current->post_content;
	$blanks  = rankrush_open_blanks( wp_unslash( $title ), wp_unslash( $content ) );
	if ( $blanks ) {
		return new WP_Error( 'rankrush_blanks', rankrush_blanks_message( $blanks ), array( 'status' => 400 ) );
	}
	return $prepared;
}

function rankrush_hook_rest_refusal() {
	foreach ( rankrush_post_types() as $type ) {
		add_filter( "rest_pre_insert_{$type}", 'rankrush_rest_refuse_blanks', 10, 2 );
	}
}
add_action( 'rest_api_init', 'rankrush_hook_rest_refusal' );

/**
 * Classic editor (and any non-REST save): keep a copy with open blanks a draft
 * and say why on the next screen.
 */
function rankrush_keep_blanks_draft( $data, $postarr ) {
	$id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
	if ( ! $id || 'publish' !== $data['post_status'] || ! rankrush_revision_of( $id ) ) {
		return $data;
	}
	$blanks = rankrush_open_blanks( wp_unslash( $data['post_title'] ), wp_unslash( $data['post_content'] ) );
	if ( $blanks ) {
		$data['post_status'] = 'draft';
		set_transient( 'rankrush_notice_' . get_current_user_id(), array( 'error', rankrush_blanks_message( $blanks ) ), 60 );
	}
	return $data;
}
add_filter( 'wp_insert_post_data', 'rankrush_keep_blanks_draft', 10, 2 );

// The original a copy was just published over, in this request (for the classic editor's redirect): request state
// revisions.published_over (core/state.php).

/**
 * A RankRush copy was published: write it over the original, stamp the
 * original, trash the copy. Runs after the copy's own meta is saved.
 */
function rankrush_publish_over_original( $post_id, $post ) {
	static $running = false;
	if ( $running || 'publish' !== $post->post_status ) {
		return;
	}
	$original_id = rankrush_revision_of( $post_id );
	$original    = $original_id ? get_post( $original_id ) : null;
	if ( ! $original || 'trash' === $original->post_status || ! current_user_can( 'edit_post', $original_id ) ) {
		return;
	}
	$running = true;
	/** A RankRush revision is being put in place: what follows is RankRush's change, whoever pressed Publish. */
	do_action( 'rankrush_revision_publishing', 'post', $original->post_type, $original_id );

	wp_update_post(
		wp_slash(
			array(
				'ID'           => $original_id,
				// The original keeps its address: the revision changes the page, never where it lives.
				'post_name'    => $original->post_name,
				'post_title'   => $post->post_title,
				'post_content' => $post->post_content,
				'post_excerpt' => $post->post_excerpt,
			)
		)
	);
	foreach ( array( RANKRUSH_META_TITLE, RANKRUSH_META_DESCRIPTION, RANKRUSH_META_KEYWORD, RANKRUSH_META_KEYWORDS ) as $key ) {
		$value = get_post_meta( $post_id, $key, true );
		if ( '' !== $value ) {
			update_post_meta( $original_id, $key, wp_slash( $value ) );
		}
	}
	// The original's panel loses "a revision is waiting"; RankRush writes the tracking line on its next check.
	$kept = rankrush_guidance_after_publish( get_post_meta( $original_id, RANKRUSH_META_GUIDANCE, true ) );
	if ( null !== $kept ) {
		update_post_meta( $original_id, RANKRUSH_META_GUIDANCE, wp_slash( $kept ) );
	}
	update_post_meta(
		$original_id,
		RANKRUSH_META_PUBLISHED_FROM,
		wp_slash(
			wp_json_encode(
				array(
					'copy' => (int) $post_id,
					'at'   => gmdate( 'Y-m-d H:i:s' ),
					'by'   => get_current_user_id(),
				)
			)
		)
	);
	/**
	 * The revision is in place. Every rankrush_revision_publishing is closed by exactly one of
	 * rankrush_revision_published or rankrush_revision_publish_failed.
	 */
	do_action( 'rankrush_revision_published', 'post', $original->post_type, $original_id, sprintf( 'draft #%d', (int) $post_id ) );
	wp_trash_post( $post_id );

	rankrush_state( 'revisions.published_over', $original_id );
	set_transient(
		'rankrush_notice_' . get_current_user_id(),
		array( 'success', __( 'RankRush revision published over this page. RankRush is tracking whether it lands.', 'rankrush-seo-and-ai-visibility' ) ),
		60
	);
	$running = false;
}
add_action( 'wp_after_insert_post', 'rankrush_publish_over_original', 10, 2 );

/** Classic editor: after Publish, open the original (the copy is in the trash now). */
function rankrush_redirect_to_original( $location ) {
	$original_id = (int) rankrush_state( 'revisions.published_over' );
	if ( ! $original_id ) {
		return $location;
	}
	return add_query_arg( 'rankrush_published', '1', get_edit_post_link( $original_id, 'url' ) );
}
add_filter( 'redirect_post_location', 'rankrush_redirect_to_original' );

/** Classic editor screens: the message left by the last save. */
function rankrush_admin_notice() {
	$key    = 'rankrush_notice_' . get_current_user_id();
	$notice = get_transient( $key );
	if ( ! is_array( $notice ) ) {
		return;
	}
	delete_transient( $key );
	printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
}
add_action( 'admin_notices', 'rankrush_admin_notice' );
