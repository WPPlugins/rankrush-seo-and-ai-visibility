<?php
/**
 * The post meta RankRush owns, and what the page currently says.
 *
 * Every key is registered for the REST API, so the RankRush app can write it
 * with the Application Password the site is already connected with
 * (POST /wp-json/wp/v2/posts/<id> { meta: { _rankrush_title: … } }). Keys
 * start with an underscore so they stay out of the Custom Fields box; the
 * auth callback is what lets REST write them anyway, for users who can edit
 * the post.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_META_TITLE       = '_rankrush_title';
const RANKRUSH_META_DESCRIPTION = '_rankrush_description';
const RANKRUSH_META_KEYWORD     = '_rankrush_focus_keyword';
const RANKRUSH_META_KEYWORDS    = '_rankrush_keywords';
// Instructions written by the RankRush app for this page, shown in the box:
// a JSON array of { "type": "seo" | "geo", "text": "…", "detail": "…" }.
const RANKRUSH_META_GUIDANCE    = '_rankrush_guidance';
// On a draft copy RankRush sent: the id of the post it revises. Its Publish
// puts the copy over that post (includes/revisions/revision.php).
const RANKRUSH_META_REVISION_OF    = '_rankrush_revision_of';
// On the original, once a copy was published over it: { copy, at, by }.
// RankRush reads it back to know the revision is live.
const RANKRUSH_META_PUBLISHED_FROM = '_rankrush_published_from';

/** Post types that get the box and the meta: every public type except media. */
function rankrush_post_types() {
	$types = get_post_types( array( 'public' => true ), 'names' );
	unset( $types['attachment'] );
	return array_values( $types );
}

function rankrush_can_edit_meta( $allowed, $meta_key, $post_id ) {
	return current_user_can( 'edit_post', $post_id );
}

/**
 * Keep the detail as plain text, tags included: it carries code examples
 * (schema, markup) to paste, and it is only ever printed through esc_html().
 */
function rankrush_plain_text( $value, $max ) {
	$value = wp_check_invalid_utf8( str_replace( "\0", '', (string) $value ) );
	return trim( mb_substr( $value, 0, $max ) );
}

/** REST reads: the strategy fields are visible only to people who can edit posts. */
function rankrush_private_in_rest( $value ) {
	return current_user_can( 'edit_posts' ) ? $value : null;
}

function rankrush_sanitize_guidance( $value ) {
	$items = json_decode( (string) $value, true );
	if ( ! is_array( $items ) ) {
		return '';
	}
	$clean = array();
	foreach ( $items as $item ) {
		if ( ! is_array( $item ) || empty( $item['text'] ) ) {
			continue;
		}
		// `track`: the tracking line RankRush writes once a revision is published.
		$type  = ( isset( $item['type'] ) && in_array( $item['type'], array( 'geo', 'merge', 'track' ), true ) ) ? $item['type'] : 'seo';
		$entry = array(
			'type'   => $type,
			'text'   => sanitize_text_field( $item['text'] ),
			'detail' => isset( $item['detail'] ) ? rankrush_plain_text( $item['detail'], 4000 ) : '',
		);
		// open | done: done lines show with a check mark.
		if ( isset( $item['status'] ) && in_array( $item['status'], array( 'open', 'done' ), true ) ) {
			$entry['status'] = $item['status'];
		}
		// A `merge` line carries the pages that compete with this one.
		if ( 'merge' === $type && ! empty( $item['links'] ) && is_array( $item['links'] ) ) {
			$entry['links'] = array();
			foreach ( array_slice( $item['links'], 0, 20 ) as $link ) {
				$url = ( is_array( $link ) && isset( $link['url'] ) ) ? esc_url_raw( $link['url'], array( 'http', 'https' ) ) : '';
				if ( '' === $url ) {
					continue;
				}
				$action                = ( isset( $link['action'] ) && in_array( $link['action'], array( 'link', 'link_to_shop' ), true ) ) ? $link['action'] : 'merge';
				$entry['links'][]      = array(
					'url'    => $url,
					'action' => $action,
					'why'    => isset( $link['why'] ) ? sanitize_text_field( $link['why'] ) : '',
				);
			}
		}
		$clean[] = $entry;
	}
	return $clean ? wp_json_encode( $clean ) : '';
}

/**
 * The From RankRush panel once a revision is live: only its `merge` lines
 * stay. The "a revision is waiting" lines are done; RankRush writes the
 * tracking line on its next check. Null when the panel holds nothing.
 */
function rankrush_guidance_after_publish( $json ) {
	$panel = json_decode( (string) $json, true );
	if ( ! is_array( $panel ) ) {
		return null;
	}
	return wp_json_encode(
		array_values(
			array_filter(
				$panel,
				function ( $item ) {
					return is_array( $item ) && isset( $item['type'] ) && 'merge' === $item['type'];
				}
			)
		)
	);
}

function rankrush_register_meta() {
	// Title and description are public anyway (they are in the page's <head>);
	// keywords and instructions are the site's strategy, so anonymous REST
	// reads get null for them.
	$private   = array( RANKRUSH_META_KEYWORD, RANKRUSH_META_KEYWORDS, RANKRUSH_META_GUIDANCE );
	$text_keys = array(
		RANKRUSH_META_TITLE       => 'sanitize_text_field',
		RANKRUSH_META_DESCRIPTION => 'sanitize_text_field',
		RANKRUSH_META_KEYWORD     => 'sanitize_text_field',
		RANKRUSH_META_KEYWORDS    => 'sanitize_text_field',
		RANKRUSH_META_GUIDANCE    => 'rankrush_sanitize_guidance',
	);
	foreach ( rankrush_post_types() as $type ) {
		// REST only exposes `meta` on post types that support custom fields.
		add_post_type_support( $type, 'custom-fields' );
		foreach ( $text_keys as $key => $sanitize ) {
			register_post_meta(
				$type,
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => in_array( $key, $private, true ) ? array( 'prepare_callback' => 'rankrush_private_in_rest' ) : true,
					'sanitize_callback' => $sanitize,
					'auth_callback'     => 'rankrush_can_edit_meta',
				)
			);
		}
		register_post_meta(
			$type,
			RANKRUSH_META_REVISION_OF,
			array(
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => array( 'prepare_callback' => 'rankrush_private_in_rest' ),
				'sanitize_callback' => 'absint',
				'auth_callback'     => 'rankrush_can_edit_meta',
			)
		);
		register_post_meta(
			$type,
			RANKRUSH_META_PUBLISHED_FROM,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => array( 'prepare_callback' => 'rankrush_private_in_rest' ),
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => 'rankrush_can_edit_meta',
			)
		);
	}
}
add_action( 'init', 'rankrush_register_meta', 20 );

/** 'yoast' | 'rankmath' | 'other' | '' — the SEO plugin also printing title and description. */
function rankrush_seo_plugin() {
	if ( defined( 'WPSEO_VERSION' ) ) {
		return 'yoast';
	}
	if ( class_exists( 'RankMath' ) ) {
		return 'rankmath';
	}
	if ( defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
		return 'other';
	}
	return '';
}

/** The page builder that owns this post's content, or '' when the editor does. */
function rankrush_builder( $post_id ) {
	if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
		return 'Elementor';
	}
	if ( 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) ) {
		return 'Divi';
	}
	return '';
}

/**
 * The title and description the active SEO plugin has stored for this post,
 * variables resolved, so the box can show what the page prints today.
 * Empty when the post has none (the plugin then falls back to its template).
 */
function rankrush_inherited_seo( $post ) {
	$title = '';
	$desc  = '';
	$plugin = rankrush_seo_plugin();

	if ( 'yoast' === $plugin ) {
		$title = (string) get_post_meta( $post->ID, '_yoast_wpseo_title', true );
		$desc  = (string) get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true );
		if ( function_exists( 'wpseo_replace_vars' ) ) {
			$title = $title ? wpseo_replace_vars( $title, $post ) : '';
			$desc  = $desc ? wpseo_replace_vars( $desc, $post ) : '';
		}
	} elseif ( 'rankmath' === $plugin ) {
		$title = (string) get_post_meta( $post->ID, 'rank_math_title', true );
		$desc  = (string) get_post_meta( $post->ID, 'rank_math_description', true );
		if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'replace_vars' ) ) {
			$title = $title ? \RankMath\Helper::replace_vars( $title, $post ) : '';
			$desc  = $desc ? \RankMath\Helper::replace_vars( $desc, $post ) : '';
		}
	}

	return array(
		'title'       => wp_strip_all_tags( $title ),
		'description' => wp_strip_all_tags( $desc ),
	);
}
