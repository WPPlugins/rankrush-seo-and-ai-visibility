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

add_filter(
	'rankrush_features',
	function ( $features ) {
		$features[] = 'term_revisions';
		return $features;
	}
);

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
$GLOBALS['rankrush_raw_term_description'] = null;

function rankrush_term_description_before_kses( $value ) {
	$GLOBALS['rankrush_raw_term_description'] = $value;
	return $value;
}
add_filter( 'pre_term_description', 'rankrush_term_description_before_kses', 9 );

function rankrush_term_description_after_kses( $value, $taxonomy = '' ) {
	$raw                                      = $GLOBALS['rankrush_raw_term_description'];
	$GLOBALS['rankrush_raw_term_description'] = null;
	if ( null === $raw || 10 !== has_filter( 'pre_term_description', 'wp_filter_kses' ) || ! in_array( $taxonomy, rankrush_taxonomies(), true ) ) {
		return $value;
	}
	return wp_filter_post_kses( $raw );
}
add_filter( 'pre_term_description', 'rankrush_term_description_after_kses', 11, 2 );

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

	$applied = rankrush_update_term_content( $term, $pending['description'] ?? null, $pending['slug'] ?? null );
	if ( is_wp_error( $applied ) ) {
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

// ---- the term edit screen -----------------------------------------------------

function rankrush_term_box_hooks() {
	foreach ( rankrush_taxonomies() as $taxonomy ) {
		add_action( "{$taxonomy}_edit_form", 'rankrush_render_term_box', 10, 2 );
		add_action( "edited_{$taxonomy}", 'rankrush_save_term_box', 10, 1 );
	}
}
add_action( 'init', 'rankrush_term_box_hooks', 21 );

function rankrush_enqueue_term_box() {
	$screen = get_current_screen();
	if ( ! $screen || 'term' !== $screen->base || ! in_array( $screen->taxonomy, rankrush_taxonomies(), true ) ) {
		return;
	}
	// The same files as the post box (includes/seo/editor-box.php): one box, one set of checks.
	wp_enqueue_style( 'rankrush-box', RANKRUSH_URL . 'assets/editor-box.css', array(), RANKRUSH_VERSION );
	wp_enqueue_script( 'rankrush-checks', RANKRUSH_URL . 'assets/checks.js', array(), RANKRUSH_VERSION, true );
	wp_enqueue_script( 'rankrush-box', RANKRUSH_URL . 'assets/editor-box.js', array( 'rankrush-checks' ), RANKRUSH_VERSION, true );
}
add_action( 'admin_enqueue_scripts', 'rankrush_enqueue_term_box' );

/** A Publish / Discard / Restore link: admin-post with a nonce, back to this screen afterwards. */
function rankrush_term_action_url( $action, $term ) {
	return wp_nonce_url(
		add_query_arg(
			array(
				'action'   => $action,
				'taxonomy' => $term->taxonomy,
				'tag_ID'   => $term->term_id,
			),
			admin_url( 'admin-post.php' )
		),
		$action . '_' . $term->term_id
	);
}

/** A stored GMT date ("2026-10-18T09:30:00Z" or "2026-10-18 09:30:00") in the site's own format and time zone. */
function rankrush_local_date( $gmt ) {
	$time = strtotime( (string) $gmt . ( preg_match( '/(Z|[+-]\d\d:?\d\d)$/', (string) $gmt ) ? '' : ' UTC' ) );
	return $time ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : '';
}

/**
 * The term's address with its slug left as a placeholder
 * (https://site.com/category/%postname%/), the same shape the post box's
 * Google preview fills in. With plain permalinks (?cat=3) there is no slug
 * in the address, so it is returned as it is.
 */
function rankrush_term_permalink_template( $term ) {
	$link = get_term_link( $term );
	if ( is_wp_error( $link ) ) {
		return home_url( '/%postname%/' );
	}
	if ( false !== strpos( $link, '?' ) ) {
		return $link;
	}
	$path = untrailingslashit( $link );
	return substr( $path, 0, strrpos( $path, '/' ) + 1 ) . '%postname%' . ( '/' === substr( $link, -1 ) ? '/' : '' );
}

/**
 * The SEO title and description Yoast / Rank Math have stored for this
 * term, variables resolved, so the box can show what the archive prints
 * today. Empty when there are none (the plugin falls back to its template).
 */
function rankrush_inherited_term_seo( $term ) {
	$title  = '';
	$desc   = '';
	$plugin = rankrush_seo_plugin();
	if ( 'yoast' === $plugin && class_exists( 'WPSEO_Taxonomy_Meta' ) && method_exists( 'WPSEO_Taxonomy_Meta', 'get_term_meta' ) ) {
		$title = (string) WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy, 'title' );
		$desc  = (string) WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy, 'desc' );
		if ( function_exists( 'wpseo_replace_vars' ) ) {
			$title = $title ? wpseo_replace_vars( $title, $term ) : '';
			$desc  = $desc ? wpseo_replace_vars( $desc, $term ) : '';
		}
	} elseif ( 'rankmath' === $plugin ) {
		$title = (string) get_term_meta( $term->term_id, 'rank_math_title', true );
		$desc  = (string) get_term_meta( $term->term_id, 'rank_math_description', true );
		if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'replace_vars' ) ) {
			$title = $title ? \RankMath\Helper::replace_vars( $title, $term ) : '';
			$desc  = $desc ? \RankMath\Helper::replace_vars( $desc, $term ) : '';
		}
	}
	return array(
		'title'       => wp_strip_all_tags( $title ),
		'description' => wp_strip_all_tags( $desc ),
	);
}

/**
 * The RankRush box on a category / tag / product category edit screen: the
 * post box's markup and scripts (rankrush_render_box_markup), so it shows
 * the same live checks with the same Apply / Copy fixes. The content it
 * checks is the term description; the slug is the term form's own Slug
 * field, so the box has none of its own. A waiting RankRush revision, or
 * Restore after one, sits at the top.
 */
function rankrush_render_term_box( $term, $taxonomy ) {
	$guidance  = json_decode( (string) get_term_meta( $term->term_id, RANKRUSH_META_GUIDANCE, true ), true );
	$inherited = rankrush_inherited_term_seo( $term );
	$separator = apply_filters( 'document_title_separator', '-' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter, read so the preview matches the live title.
	$config    = array(
		// editor-box.js reads the name, slug and description from the term form.
		'screen'          => 'term',
		'permalink'       => rankrush_term_permalink_template( $term ),
		'siteName'        => get_bloginfo( 'name' ),
		'siteHost'        => wp_parse_url( home_url(), PHP_URL_HOST ),
		'separator'       => $separator,
		'inheritedTitle'  => $inherited['title'],
		'inheritedDesc'   => $inherited['description'],
		'seoPlugin'       => rankrush_seo_plugin(),
		'builder'         => '',
		// The checks judge the description as a category text (assets/checks.js).
		'mode'            => 'archive',
		// Terms keep no modified date, so the freshness check does not run.
		'modifiedDaysAgo' => null,
	);

	wp_nonce_field( 'rankrush_term_save', 'rankrush_term_nonce' );
	?>
	<div id="rankrush-term-box" class="postbox rankrush-term-box">
		<div class="postbox-header"><h2 class="hndle"><?php esc_html_e( 'RankRush', 'rankrush-seo-and-ai-visibility' ); ?></h2></div>
		<div class="inside">
			<?php
			rankrush_render_box_markup(
				array(
					'config'            => $config,
					'title'             => (string) get_term_meta( $term->term_id, RANKRUSH_META_TITLE, true ),
					'description'       => (string) get_term_meta( $term->term_id, RANKRUSH_META_DESCRIPTION, true ),
					'keyword'           => (string) get_term_meta( $term->term_id, RANKRUSH_META_KEYWORD, true ),
					'keywords'          => (string) get_term_meta( $term->term_id, RANKRUSH_META_KEYWORDS, true ),
					'title_placeholder' => $inherited['title'] ? $inherited['title'] : $term->name . ' ' . $separator . ' ' . $config['siteName'],
					'desc_placeholder'  => $inherited['description'],
					'slug'              => null,
					'notice'            => '',
					'before'            => function () use ( $term ) {
						rankrush_render_term_revision( $term );
					},
					'guidance'          => function () use ( $guidance ) {
						rankrush_render_term_guidance( $guidance );
					},
				)
			);
			?>
		</div>
	</div>
	<?php
}

/** The top of the term box: a waiting RankRush revision (preview, Publish revision, Discard), or Restore after one. */
function rankrush_render_term_revision( $term ) {
	$pending  = rankrush_term_pending( $term->term_id );
	$previous = $pending ? null : rankrush_term_previous( $term->term_id );
	$can_edit = current_user_can( 'edit_term', $term->term_id );

	if ( $pending ) :
		$blanks = rankrush_open_blanks( ( $pending['title'] ?? '' ) . "\n" . ( $pending['meta_description'] ?? '' ), $pending['description'] ?? '' );
		$sent   = rankrush_local_date( $pending['sent_at'] ?? '' );
		?>
		<div class="rankrush-section rankrush-pending">
			<h3 class="rankrush-heading"><?php esc_html_e( 'RankRush revision waiting', 'rankrush-seo-and-ai-visibility' ); ?></h3>
			<p class="description">
				<?php
				if ( $sent ) {
					/* translators: %s: date and time */
					printf( esc_html__( 'Sent %s. Publish puts it on this archive page; nothing changes until then.', 'rankrush-seo-and-ai-visibility' ), esc_html( $sent ) );
				} else {
					esc_html_e( 'Publish puts it on this archive page; nothing changes until then.', 'rankrush-seo-and-ai-visibility' );
				}
				if ( ! empty( $pending['draft_url'] ) ) {
					echo ' <a href="' . esc_url( $pending['draft_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open in RankRush', 'rankrush-seo-and-ai-visibility' ) . '</a>';
				}
				?>
			</p>
			<dl class="rankrush-pending-fields">
				<?php if ( isset( $pending['title'] ) ) : ?>
					<dt><?php esc_html_e( 'SEO title', 'rankrush-seo-and-ai-visibility' ); ?></dt>
					<dd><?php echo esc_html( $pending['title'] ); ?></dd>
				<?php endif; ?>
				<?php if ( isset( $pending['meta_description'] ) ) : ?>
					<dt><?php esc_html_e( 'Meta description', 'rankrush-seo-and-ai-visibility' ); ?></dt>
					<dd><?php echo esc_html( $pending['meta_description'] ); ?></dd>
				<?php endif; ?>
				<?php if ( ! empty( $pending['slug'] ) && $pending['slug'] !== $term->slug ) : ?>
					<dt><?php esc_html_e( 'Slug', 'rankrush-seo-and-ai-visibility' ); ?></dt>
					<dd><code><?php echo esc_html( urldecode( $pending['slug'] ) ); ?></code> <?php esc_html_e( '(the old address redirects here)', 'rankrush-seo-and-ai-visibility' ); ?></dd>
				<?php endif; ?>
				<?php if ( isset( $pending['focus_keyword'] ) ) : ?>
					<dt><?php esc_html_e( 'Focus keyword', 'rankrush-seo-and-ai-visibility' ); ?></dt>
					<dd><?php echo esc_html( $pending['focus_keyword'] ); ?></dd>
				<?php endif; ?>
			</dl>
			<?php if ( isset( $pending['description'] ) ) : ?>
				<label class="rankrush-label"><?php esc_html_e( 'New description', 'rankrush-seo-and-ai-visibility' ); ?></label>
				<div class="rankrush-preview"><?php echo wp_kses_post( $pending['description'] ); ?></div>
			<?php endif; ?>
			<?php if ( $blanks ) : ?>
				<p class="rankrush-blanks"><?php echo esc_html( rankrush_blanks_message( $blanks ) ); ?></p>
			<?php endif; ?>
			<?php if ( $can_edit ) : ?>
				<p class="rankrush-pending-actions">
					<a class="button button-primary" href="<?php echo esc_url( rankrush_term_action_url( 'rankrush_term_publish', $term ) ); ?>"><?php esc_html_e( 'Publish revision', 'rankrush-seo-and-ai-visibility' ); ?></a>
					<a class="button-link rankrush-discard" href="<?php echo esc_url( rankrush_term_action_url( 'rankrush_term_discard', $term ) ); ?>" onclick="return window.confirm('<?php echo esc_js( __( 'Discard this RankRush revision?', 'rankrush-seo-and-ai-visibility' ) ); ?>');"><?php esc_html_e( 'Discard', 'rankrush-seo-and-ai-visibility' ); ?></a>
					<span class="description"><?php esc_html_e( 'Unsaved changes in the form are not kept: press Update first.', 'rankrush-seo-and-ai-visibility' ); ?></span>
				</p>
			<?php endif; ?>
		</div>
		<?php
	elseif ( $previous && $can_edit ) :
		?>
		<div class="rankrush-section rankrush-restore">
			<a class="button" href="<?php echo esc_url( rankrush_term_action_url( 'rankrush_term_restore', $term ) ); ?>" onclick="return window.confirm('<?php echo esc_js( __( 'Put back the description, SEO title, meta description and slug from before the RankRush revision?', 'rankrush-seo-and-ai-visibility' ) ); ?>');">
				<?php
				/* translators: %s: date and time the revision was published */
				echo esc_html( sprintf( __( 'Restore the version before RankRush\'s revision (%s)', 'rankrush-seo-and-ai-visibility' ), rankrush_local_date( $previous['at'] ?? '' ) ) );
				?>
			</a>
		</div>
		<?php
	endif;
}

/** The From RankRush section of the term box: the post box's lines, without the redirect buttons (the app redirects to a term over REST). */
function rankrush_render_term_guidance( $guidance ) {
	if ( ! is_array( $guidance ) || ! $guidance ) {
		return;
	}
	$action_labels = rankrush_link_action_labels();
	?>
	<div class="rankrush-section">
		<h3 class="rankrush-heading"><?php esc_html_e( 'From RankRush', 'rankrush-seo-and-ai-visibility' ); ?></h3>
		<ul class="rankrush-guidance">
			<?php foreach ( $guidance as $item ) : ?>
				<li>
					<?php rankrush_render_guidance_head( $item ); ?>
					<?php if ( ! empty( $item['links'] ) ) : ?>
						<ul class="rankrush-links">
							<?php foreach ( $item['links'] as $link ) : ?>
								<?php $label = trim( (string) wp_parse_url( $link['url'], PHP_URL_PATH ), '/' ); ?>
								<li>
									<span class="rankrush-link-action"><?php echo esc_html( $action_labels[ $link['action'] ?? 'merge' ] ?? $action_labels['merge'] ); ?></span>
									<a href="<?php echo esc_url( $link['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( '' !== $label ? $label : $link['url'] ); ?></a>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
	<?php
}

/** The term form's Update: save the RankRush fields. Only with the box's nonce, so REST and code edits pass by untouched. */
function rankrush_save_term_box( $term_id ) {
	if ( ! isset( $_POST['rankrush_term_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['rankrush_term_nonce'] ) ), 'rankrush_term_save' ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_term', $term_id ) ) {
		return;
	}
	// Only the term this form belongs to (another term saved in the same request must not take its fields).
	if ( ! isset( $_POST['tag_ID'] ) || (int) $_POST['tag_ID'] !== (int) $term_id ) {
		return;
	}
	$fields = array(
		'rankrush_title'         => RANKRUSH_META_TITLE,
		'rankrush_description'   => RANKRUSH_META_DESCRIPTION,
		'rankrush_focus_keyword' => RANKRUSH_META_KEYWORD,
		'rankrush_keywords'      => RANKRUSH_META_KEYWORDS,
	);
	foreach ( $fields as $field => $key ) {
		if ( isset( $_POST[ $field ] ) ) {
			rankrush_set_term_field( $term_id, $key, sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
		}
	}
}

/** The term an admin-post action is for, after its nonce and permission checks. */
function rankrush_term_action_term( $action ) {
	$term_id  = isset( $_GET['tag_ID'] ) ? absint( $_GET['tag_ID'] ) : 0;
	$taxonomy = isset( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : '';
	check_admin_referer( $action . '_' . $term_id );
	if ( ! $term_id || ! current_user_can( 'edit_term', $term_id ) ) {
		wp_die( esc_html__( 'You are not allowed to edit this term.', 'rankrush-seo-and-ai-visibility' ), 403 );
	}
	$term = rankrush_supported_term( $term_id, $taxonomy );
	if ( is_wp_error( $term ) ) {
		wp_die( esc_html( $term->get_error_message() ), 404 );
	}
	return $term;
}

function rankrush_term_action_done( $term, $type, $message ) {
	set_transient( 'rankrush_notice_' . get_current_user_id(), array( $type, $message ), 60 );
	wp_safe_redirect( get_edit_term_link( $term->term_id, $term->taxonomy ) );
	exit;
}

function rankrush_admin_publish_term() {
	$term   = rankrush_term_action_term( 'rankrush_term_publish' );
	$result = rankrush_publish_term( $term->term_id, $term->taxonomy );
	if ( is_wp_error( $result ) ) {
		rankrush_term_action_done( $term, 'error', $result->get_error_message() );
	}
	rankrush_term_action_done( $term, 'success', __( 'RankRush revision published. RankRush is tracking whether it lands.', 'rankrush-seo-and-ai-visibility' ) );
}
add_action( 'admin_post_rankrush_term_publish', 'rankrush_admin_publish_term' );

function rankrush_admin_discard_term() {
	$term = rankrush_term_action_term( 'rankrush_term_discard' );
	delete_term_meta( $term->term_id, RANKRUSH_META_PENDING );
	rankrush_term_action_done( $term, 'success', __( 'RankRush revision discarded. Nothing on the page changed.', 'rankrush-seo-and-ai-visibility' ) );
}
add_action( 'admin_post_rankrush_term_discard', 'rankrush_admin_discard_term' );

function rankrush_admin_restore_term() {
	$term   = rankrush_term_action_term( 'rankrush_term_restore' );
	$result = rankrush_restore_term( $term->term_id, $term->taxonomy );
	if ( is_wp_error( $result ) ) {
		rankrush_term_action_done( $term, 'error', $result->get_error_message() );
	}
	rankrush_term_action_done( $term, 'success', __( 'The version before the RankRush revision is back.', 'rankrush-seo-and-ai-visibility' ) );
}
add_action( 'admin_post_rankrush_term_restore', 'rankrush_admin_restore_term' );
