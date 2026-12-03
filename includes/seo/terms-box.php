<?php
/**
 * The term edit screen: the RankRush box on categories, tags and product categories, and its Publish / Discard / Restore actions.
 *
 * Part of the term module: see terms.php for the pending-revision format and the meta.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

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
		'siteHost'        => rankrush_home_host(),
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
					'hidden'            => rankrush_noindex_source( 'term', $term->term_id ),
					'note'              => function () use ( $term, $guidance ) {
						rankrush_render_page_note( rankrush_page_note( 'term', $term->term_id ), ! empty( $guidance ) );
					},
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
		$sent   = rankrush_local_datetime( $pending['sent_at'] ?? '' );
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
				echo esc_html( sprintf( __( 'Restore the version before RankRush\'s revision (%s)', 'rankrush-seo-and-ai-visibility' ), rankrush_local_datetime( $previous['at'] ?? '' ) ) );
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
