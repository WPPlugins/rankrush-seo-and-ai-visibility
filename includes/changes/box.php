<?php
/**
 * The change log on each edit screen: a "RankRush history" box under the
 * editor of every post of every public post type, and a "RankRush history"
 * section on the edit screen of every term of every public taxonomy.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** What each field is called on screen. */
function rankrush_change_field_label( $field ) {
	$labels = array(
		'created'            => __( 'Created', 'rankrush-seo-and-ai-visibility' ),
		'title'              => __( 'Title', 'rankrush-seo-and-ai-visibility' ),
		'name'               => __( 'Name', 'rankrush-seo-and-ai-visibility' ),
		'slug'               => __( 'Slug', 'rankrush-seo-and-ai-visibility' ),
		'content'            => __( 'Content', 'rankrush-seo-and-ai-visibility' ),
		'description'        => __( 'Description', 'rankrush-seo-and-ai-visibility' ),
		'excerpt'            => __( 'Excerpt', 'rankrush-seo-and-ai-visibility' ),
		'status'             => __( 'Status', 'rankrush-seo-and-ai-visibility' ),
		'seo_title'          => __( 'SEO title', 'rankrush-seo-and-ai-visibility' ),
		'meta_description'   => __( 'Meta description', 'rankrush-seo-and-ai-visibility' ),
		'focus_keyword'      => __( 'Focus keyword', 'rankrush-seo-and-ai-visibility' ),
		'keywords'           => __( 'Related keywords', 'rankrush-seo-and-ai-visibility' ),
		'noindex'            => __( 'Hidden from search (1 = hidden)', 'rankrush-seo-and-ai-visibility' ),
		'revision_sent'      => __( 'RankRush revision sent', 'rankrush-seo-and-ai-visibility' ),
		'revision_published' => __( 'RankRush revision published', 'rankrush-seo-and-ai-visibility' ),
		'redirect'           => __( 'Redirect to this page', 'rankrush-seo-and-ai-visibility' ),
	);
	return isset( $labels[ $field ] ) ? $labels[ $field ] : $field;
}

/** Who, as shown: "RankRush", "RankRush, published by Ana", "Ana". */
function rankrush_change_who_label( $row ) {
	if ( 'rankrush' === $row['actor'] ) {
		if ( 'revision_published' === $row['field'] && $row['user_name'] ) {
			/* translators: %s: the name of the person who pressed Publish */
			return sprintf( __( 'RankRush, published by %s', 'rankrush-seo-and-ai-visibility' ), $row['user_name'] );
		}
		return 'RankRush';
	}
	return $row['user_name'] ? $row['user_name'] : __( 'Someone on WordPress', 'rankrush-seo-and-ai-visibility' );
}

/** The change itself: "old → new", or the detail alone. */
function rankrush_change_text( $row ) {
	$parts = array();
	if ( '' !== $row['old'] || '' !== $row['new'] ) {
		$old     = '' === $row['old'] ? __( '(empty)', 'rankrush-seo-and-ai-visibility' ) : $row['old'];
		$new     = '' === $row['new'] ? __( '(empty)', 'rankrush-seo-and-ai-visibility' ) : $row['new'];
		$parts[] = 'created' === $row['field'] || 'redirect' === $row['field'] ? $new : $old . ' → ' . $new;
	}
	if ( '' !== $row['detail'] ) {
		$parts[] = $row['detail'];
	}
	return implode( ' · ', $parts );
}

/** The history table for one post or term. */
function rankrush_render_changes( $object, $object_id ) {
	$rows = rankrush_object_changes( $object, $object_id );
	if ( ! $rows ) {
		echo '<p class="description">' . esc_html__( 'No changes recorded yet. From now on every change to this page, by RankRush or by anyone on WordPress, is listed here.', 'rankrush-seo-and-ai-visibility' ) . '</p>';
		return;
	}
	rankrush_admin_table(
		array(
			array(
				'label' => __( 'When', 'rankrush-seo-and-ai-visibility' ),
				'width' => '16em',
				'text'  => function ( $row ) {
					return rankrush_admin_datetime( $row['at'] );
				},
			),
			array(
				'label' => __( 'Who', 'rankrush-seo-and-ai-visibility' ),
				'width' => '12em',
				'text'  => 'rankrush_change_who_label',
			),
			array(
				'label' => __( 'What', 'rankrush-seo-and-ai-visibility' ),
				'width' => '12em',
				'text'  => function ( $row ) {
					return rankrush_change_field_label( $row['field'] );
				},
			),
			array(
				'label' => __( 'Change', 'rankrush-seo-and-ai-visibility' ),
				'text'  => 'rankrush_change_text',
			),
		),
		$rows
	);
	echo '<p class="description">' . esc_html__( 'The last 50 changes, newest first. Kept for a year.', 'rankrush-seo-and-ai-visibility' ) . '</p>';
}

// Posts: a box of its own, so it shows on every public post type whatever else the screen has.

function rankrush_add_changes_box() {
	if ( ! rankrush_changes_ready() ) {
		return;
	}
	foreach ( rankrush_post_types() as $type ) {
		add_meta_box( 'rankrush-history', __( 'RankRush history', 'rankrush-seo-and-ai-visibility' ), 'rankrush_render_changes_box', $type, 'normal', 'low' );
	}
}
add_action( 'add_meta_boxes', 'rankrush_add_changes_box' );

function rankrush_render_changes_box( $post ) {
	if ( rankrush_revision_of( $post->ID ) ) {
		echo '<p class="description">' . esc_html__( 'This is a RankRush revision. Its changes are listed on the page it revises once it is published.', 'rankrush-seo-and-ai-visibility' ) . '</p>';
		return;
	}
	rankrush_render_changes( 'post', $post->ID );
}

// Terms: a section at the end of the edit form of every public taxonomy.

function rankrush_term_changes_hooks() {
	foreach ( get_taxonomies( array( 'public' => true ), 'names' ) as $taxonomy ) {
		add_action( "{$taxonomy}_edit_form", 'rankrush_render_term_changes', 20, 2 );
	}
}
add_action( 'init', 'rankrush_term_changes_hooks', 22 );

function rankrush_render_term_changes( $term, $taxonomy ) {
	if ( ! rankrush_changes_ready() || ! current_user_can( 'edit_term', $term->term_id ) ) {
		return;
	}
	?>
	<div class="rankrush-term-history">
		<h2><?php esc_html_e( 'RankRush history', 'rankrush-seo-and-ai-visibility' ); ?></h2>
		<?php rankrush_render_changes( 'term', $term->term_id ); ?>
	</div>
	<?php
}
