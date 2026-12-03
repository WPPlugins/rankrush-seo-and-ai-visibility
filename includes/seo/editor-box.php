<?php
/**
 * The RankRush box under the editor: Google preview, SEO title, slug, meta
 * description, focus keywords, and the SEO / GEO checks.
 *
 * A classic meta box on purpose: the block editor and the classic editor both
 * render and save it, so one implementation covers every site. The checks run
 * in the browser (assets/checks.js) on what the editor currently holds.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function rankrush_add_box() {
	foreach ( rankrush_post_types() as $type ) {
		add_meta_box( 'rankrush-box', 'RankRush', 'rankrush_render_box', $type, 'normal', 'high' );
	}
}
add_action( 'add_meta_boxes', 'rankrush_add_box' );

function rankrush_enqueue( $hook ) {
	if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
		return;
	}
	$screen = get_current_screen();
	if ( ! $screen || ! in_array( $screen->post_type, rankrush_post_types(), true ) ) {
		return;
	}
	wp_enqueue_style( 'rankrush-box', RANKRUSH_URL . 'assets/editor-box.css', array(), RANKRUSH_VERSION );
	wp_enqueue_script( 'rankrush-checks', RANKRUSH_URL . 'assets/checks.js', array(), RANKRUSH_VERSION, true );
	wp_enqueue_script( 'rankrush-box', RANKRUSH_URL . 'assets/editor-box.js', array( 'rankrush-checks' ), RANKRUSH_VERSION, true );
}
add_action( 'admin_enqueue_scripts', 'rankrush_enqueue' );

/** The permalink with the slug left as a placeholder, e.g. https://site.com/blog/%postname%/. */
function rankrush_permalink_template( $post ) {
	if ( ! function_exists( 'get_sample_permalink' ) ) {
		require_once ABSPATH . 'wp-admin/includes/post.php';
	}
	list( $template ) = get_sample_permalink( $post->ID );
	return str_replace( '%pagename%', '%postname%', $template );
}

/** What a competing-pages link asks for, by its `action`. Shared by the post box and the term box. */
function rankrush_link_action_labels() {
	return array(
		'merge'        => __( 'Merge into this page', 'rankrush-seo-and-ai-visibility' ),
		'link'         => __( 'Point at this page', 'rankrush-seo-and-ai-visibility' ),
		'link_to_shop' => __( 'Point at the shop page', 'rankrush-seo-and-ai-visibility' ),
	);
}

/** One From RankRush line's tag, check mark, text and detail. Shared by the post box and the term box. */
function rankrush_render_guidance_head( $item ) {
	$kind       = $item['type'] ?? 'seo';
	$is_done    = 'done' === ( $item['status'] ?? '' );
	$tag_labels = array(
		'geo'   => 'GEO',
		'merge' => __( 'Competing pages', 'rankrush-seo-and-ai-visibility' ),
		'track' => __( 'Tracking', 'rankrush-seo-and-ai-visibility' ),
	);
	?>
	<span class="rankrush-tag<?php echo in_array( $kind, array( 'merge', 'track' ), true ) ? ' rankrush-tag--' . esc_attr( $kind ) : ''; ?>"><?php echo esc_html( $tag_labels[ $kind ] ?? 'SEO' ); ?></span>
	<?php if ( $is_done ) : ?>
		<span class="rankrush-done" aria-label="<?php esc_attr_e( 'Done', 'rankrush-seo-and-ai-visibility' ); ?>">&#10003;</span>
	<?php endif; ?>
	<strong<?php echo $is_done ? ' class="rankrush-guidance-done"' : ''; ?>><?php echo esc_html( $item['text'] ?? '' ); ?></strong>
	<?php if ( ! empty( $item['detail'] ) ) : ?>
		<span class="rankrush-guidance-detail"><?php echo esc_html( $item['detail'] ); ?></span>
	<?php endif; ?>
	<?php
}

/** Is this post the WooCommerce shop page? WooCommerce prints its body (the product grid) itself. */
function rankrush_is_shop_page( $post_id ) {
	return function_exists( 'wc_get_page_id' ) && (int) $post_id > 0 && (int) wc_get_page_id( 'shop' ) === (int) $post_id;
}

function rankrush_render_box( $post ) {
	$guidance  = json_decode( (string) get_post_meta( $post->ID, RANKRUSH_META_GUIDANCE, true ), true );
	$inherited = rankrush_inherited_seo( $post );
	$builder   = rankrush_builder( $post->ID );
	$modified  = rankrush_gmt_timestamp( $post->post_modified_gmt );
	$shop      = rankrush_is_shop_page( $post->ID );

	$config = array(
		'permalink'       => rankrush_permalink_template( $post ),
		'siteName'        => get_bloginfo( 'name' ),
		'siteHost'        => rankrush_home_host(),
		'separator'       => apply_filters( 'document_title_separator', '-' ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter, read so the preview matches the live title.
		'inheritedTitle'  => $inherited['title'],
		'inheritedDesc'   => $inherited['description'],
		'seoPlugin'       => rankrush_seo_plugin(),
		'builder'         => $builder,
		// The checks' mode (assets/checks.js): the shop page has no body of its own to check.
		'mode'            => $shop ? 'shop' : 'page',
		'modifiedDaysAgo' => ( 'auto-draft' === $post->post_status || ! $modified ) ? null : (int) floor( ( time() - $modified ) / DAY_IN_SECONDS ),
	);
	// Competing pages already merged here (includes/redirects/), and how the box asks for more.
	// Slug and manual redirects to this page are not the competing pages, so they do not count.
	$redirected_keys = array();
	foreach ( rankrush_redirects_to( $post->ID, 'post', 'merge' ) as $r ) {
		$redirected_keys[ rankrush_path_key( $r['url'] ) ] = true;
	}
	$config['postId']    = $post->ID;
	$config['redirects'] = array(
		'url'   => esc_url_raw( rest_url( 'rankrush/v1/redirects' ) ),
		'nonce' => wp_create_nonce( 'wp_rest' ),
	);
	// A RankRush revision copy: the editor says what its Publish does (includes/revisions/revision.php).
	$original_id = rankrush_revision_of( $post->ID );
	if ( $original_id && get_post( $original_id ) ) {
		$config['revisionOf'] = array(
			'title'    => get_the_title( $original_id ),
			'editLink' => get_edit_post_link( $original_id, 'raw' ),
		);
	}

	if ( $shop ) {
		$notice = __( 'WooCommerce prints the body of the shop page (the product grid), so the content checks are off. The SEO title, meta description and keywords here are yours: they go on the live shop page.', 'rankrush-seo-and-ai-visibility' );
	} elseif ( $builder ) {
		/* translators: %s: page builder name */
		$notice = sprintf( __( 'This page is built with %s, so the content checks are off. Title, description and slug checks still run.', 'rankrush-seo-and-ai-visibility' ), $builder );
	} else {
		$notice = '';
	}

	wp_nonce_field( 'rankrush_save', 'rankrush_nonce' );
	rankrush_render_box_markup(
		array(
			'config'            => $config,
			'title'             => (string) get_post_meta( $post->ID, RANKRUSH_META_TITLE, true ),
			'description'       => (string) get_post_meta( $post->ID, RANKRUSH_META_DESCRIPTION, true ),
			'keyword'           => (string) get_post_meta( $post->ID, RANKRUSH_META_KEYWORD, true ),
			'keywords'          => (string) get_post_meta( $post->ID, RANKRUSH_META_KEYWORDS, true ),
			'title_placeholder' => $inherited['title'] ? $inherited['title'] : get_the_title( $post ) . ' ' . $config['separator'] . ' ' . $config['siteName'],
			'desc_placeholder'  => $inherited['description'],
			'slug'              => $post->post_name,
			'notice'            => $notice,
			'hidden'            => rankrush_noindex_source( 'post', $post->ID ),
			'note'              => function () use ( $post, $guidance ) {
				rankrush_render_page_note( rankrush_page_note( 'post', $post->ID ), ! empty( $guidance ) );
			},
			'guidance'          => function () use ( $post, $guidance, $redirected_keys ) {
				rankrush_render_post_guidance( $post, $guidance, $redirected_keys );
			},
		)
	);
}

/**
 * The RankRush box itself, the same on the post editor and on a category /
 * tag / product category edit screen: focus keywords, Google preview, SEO
 * title, slug, meta description, From RankRush, and the SEO / GEO checks
 * (assets/editor-box.js reads data-config and keeps it all live).
 *
 * @param array $args {
 *     config, title, description, keyword, keywords, title_placeholder, desc_placeholder,
 *     slug      string, or null when the screen has its own slug field (a term's #slug),
 *     notice    why some checks are off ('' for none),
 *     hidden    who hides the page from search (rankrush | yoast | rankmath, noindex.php), '' when nobody,
 *     note     callable printing the page's note from RankRush (status line + its Actions card, notes.php), or absent,
 *     before    callable printing a section above the fields (a term's waiting revision), or absent,
 *     guidance  callable printing the From RankRush section, or absent.
 * }
 */
function rankrush_render_box_markup( $args ) {
	$config       = $args['config'];
	$plugin       = $config['seoPlugin'];
	$plugin_names = array(
		'yoast'    => 'Yoast SEO',
		'rankmath' => 'Rank Math',
	);
	?>
	<div class="rankrush" data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">

		<?php
		if ( ! empty( $args['note'] ) ) {
			call_user_func( $args['note'] );
		}
		if ( ! empty( $args['hidden'] ) ) {
			$by = 'rankrush' === $args['hidden'] ? 'RankRush' : ( $plugin_names[ $args['hidden'] ] ?? $args['hidden'] );
			/* translators: %s: RankRush, Yoast SEO or Rank Math */
			echo '<p class="rankrush-section rankrush-hidden">' . esc_html( sprintf( __( 'Hidden from search engines (set in %s): this page tells them not to index it.', 'rankrush-seo-and-ai-visibility' ), $by ) ) . '</p>';
		}
		if ( ! empty( $args['before'] ) ) {
			call_user_func( $args['before'] );
		}
		?>

		<div class="rankrush-section">
			<label class="rankrush-label" for="rankrush-keyword"><?php esc_html_e( 'Focus keyword', 'rankrush-seo-and-ai-visibility' ); ?></label>
			<input type="text" id="rankrush-keyword" name="rankrush_focus_keyword" class="widefat" value="<?php echo esc_attr( $args['keyword'] ); ?>" placeholder="<?php esc_attr_e( 'The search this page should win, e.g. dentist in Zagreb', 'rankrush-seo-and-ai-visibility' ); ?>" />
			<label class="rankrush-label" for="rankrush-keywords"><?php esc_html_e( 'Related keywords', 'rankrush-seo-and-ai-visibility' ); ?></label>
			<input type="text" id="rankrush-keywords" name="rankrush_keywords" class="widefat" value="<?php echo esc_attr( $args['keywords'] ); ?>" placeholder="<?php esc_attr_e( 'Comma separated', 'rankrush-seo-and-ai-visibility' ); ?>" />
		</div>

		<div class="rankrush-section">
			<h3 class="rankrush-heading"><?php esc_html_e( 'Google preview', 'rankrush-seo-and-ai-visibility' ); ?></h3>
			<div class="rankrush-serp" aria-live="polite">
				<div class="rankrush-serp-site">
					<span class="rankrush-serp-name"></span>
					<span class="rankrush-serp-url"></span>
				</div>
				<div class="rankrush-serp-title"></div>
				<div class="rankrush-serp-desc"></div>
			</div>

			<label class="rankrush-label" for="rankrush-title"><?php esc_html_e( 'SEO title', 'rankrush-seo-and-ai-visibility' ); ?></label>
			<input type="text" id="rankrush-title" name="rankrush_title" class="widefat" value="<?php echo esc_attr( $args['title'] ); ?>" placeholder="<?php echo esc_attr( $args['title_placeholder'] ); ?>" />
			<div class="rankrush-meter" data-for="rankrush-title"><span></span></div>

			<?php if ( null !== $args['slug'] ) : ?>
				<label class="rankrush-label" for="rankrush-slug"><?php esc_html_e( 'Slug', 'rankrush-seo-and-ai-visibility' ); ?></label>
				<input type="text" id="rankrush-slug" name="rankrush_slug" class="widefat" value="<?php echo esc_attr( $args['slug'] ); ?>" />
			<?php endif; ?>

			<label class="rankrush-label" for="rankrush-description"><?php esc_html_e( 'Meta description', 'rankrush-seo-and-ai-visibility' ); ?></label>
			<textarea id="rankrush-description" name="rankrush_description" class="widefat" rows="3" placeholder="<?php echo esc_attr( $args['desc_placeholder'] ? $args['desc_placeholder'] : __( 'Without one, Google picks a sentence from the page.', 'rankrush-seo-and-ai-visibility' ) ); ?>"><?php echo esc_textarea( $args['description'] ); ?></textarea>
			<div class="rankrush-meter" data-for="rankrush-description"><span></span></div>

			<?php if ( isset( $plugin_names[ $plugin ] ) ) : ?>
				<p class="description">
					<?php
					/* translators: %s: Yoast SEO or Rank Math */
					printf( esc_html__( 'Fields left empty keep what %s prints. Filled fields replace it on the live page.', 'rankrush-seo-and-ai-visibility' ), esc_html( $plugin_names[ $plugin ] ) );
					?>
				</p>
			<?php elseif ( 'other' === $plugin ) : ?>
				<p class="description"><?php esc_html_e( 'Another SEO plugin is active. RankRush sets the title tag; that plugin keeps printing the meta description.', 'rankrush-seo-and-ai-visibility' ); ?></p>
			<?php endif; ?>
		</div>

		<?php
		if ( ! empty( $args['guidance'] ) ) {
			call_user_func( $args['guidance'] );
		}
		?>

		<div class="rankrush-section">
			<div class="rankrush-tabs" role="tablist">
				<button type="button" role="tab" class="rankrush-tab is-active" aria-selected="true" data-tab="seo">
					<span class="rankrush-dot" data-score="seo"></span><?php esc_html_e( 'SEO analysis', 'rankrush-seo-and-ai-visibility' ); ?>
				</button>
				<button type="button" role="tab" class="rankrush-tab" aria-selected="false" data-tab="geo">
					<span class="rankrush-dot" data-score="geo"></span><?php esc_html_e( 'GEO analysis', 'rankrush-seo-and-ai-visibility' ); ?>
				</button>
			</div>
			<?php if ( '' !== $args['notice'] ) : ?>
				<p class="description rankrush-checks-note"><?php echo esc_html( $args['notice'] ); ?></p>
			<?php endif; ?>
			<ul class="rankrush-checks" data-panel="seo" role="tabpanel"></ul>
			<ul class="rankrush-checks" data-panel="geo" role="tabpanel" hidden></ul>
		</div>
	</div>
	<?php
}

/** The From RankRush section of the post box, with the competing pages' "Redirect these pages here" / Undo. */
function rankrush_render_post_guidance( $post, $guidance, $redirected_keys ) {
	if ( ! is_array( $guidance ) || ! $guidance ) {
		return;
	}
	?>
	<div class="rankrush-section">
		<h3 class="rankrush-heading"><?php esc_html_e( 'From RankRush', 'rankrush-seo-and-ai-visibility' ); ?></h3>
		<ul class="rankrush-guidance">
			<?php foreach ( $guidance as $item ) : ?>
				<li>
					<?php
					$kind          = $item['type'] ?? 'seo';
					$action_labels = rankrush_link_action_labels();
					rankrush_render_guidance_head( $item );
					?>
					<?php if ( ! empty( $item['links'] ) ) : ?>
						<ul class="rankrush-links">
							<?php foreach ( $item['links'] as $link ) : ?>
								<?php
								$url     = $link['url'];
								$label   = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
								$page_id = rankrush_url_to_post( $url );
								$edit    = ( $page_id && current_user_can( 'edit_post', $page_id ) ) ? get_edit_post_link( $page_id, 'raw' ) : '';
								?>
								<li data-redirect-key="<?php echo esc_attr( rankrush_path_key( $url ) ); ?>">
									<span class="rankrush-link-action"><?php echo esc_html( $action_labels[ $link['action'] ?? 'merge' ] ?? $action_labels['merge'] ); ?></span>
									<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( '' !== $label ? $label : $url ); ?></a>
									<?php if ( $edit ) : ?>
										<a class="rankrush-link-edit" href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit', 'rankrush-seo-and-ai-visibility' ); ?></a>
									<?php endif; ?>
									<span class="rankrush-redirected"<?php echo isset( $redirected_keys[ rankrush_path_key( $url ) ] ) ? '' : ' hidden'; ?>>&#10003; <?php esc_html_e( 'Redirected here', 'rankrush-seo-and-ai-visibility' ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
						<?php
						// Only pages to merge are redirected; "point at this page" means a link, not a redirect.
						$merge_urls = array_values(
							array_map(
								function ( $l ) {
									return $l['url'];
								},
								array_filter(
									$item['links'],
									function ( $l ) {
										return 'merge' === ( $l['action'] ?? 'merge' );
									}
								)
							)
						);
						?>
						<?php if ( 'merge' === $kind && $merge_urls && 'publish' === $post->post_status && current_user_can( 'edit_post', $post->ID ) ) : ?>
							<p class="rankrush-redirect-actions" data-urls="<?php echo esc_attr( wp_json_encode( $merge_urls ) ); ?>">
								<button type="button" class="button rankrush-redirect"<?php echo count( array_intersect_key( $redirected_keys, array_flip( array_map( 'rankrush_path_key', $merge_urls ) ) ) ) === count( $merge_urls ) ? ' hidden' : ''; ?>>
									<?php
									/* translators: %d: number of competing pages */
									echo esc_html( sprintf( _n( 'Redirect %d page here', 'Redirect these %d pages here', count( $merge_urls ), 'rankrush-seo-and-ai-visibility' ), count( $merge_urls ) ) );
									?>
								</button>
								<button type="button" class="button-link rankrush-unredirect"<?php echo $redirected_keys ? '' : ' hidden'; ?>><?php esc_html_e( 'Undo redirects', 'rankrush-seo-and-ai-visibility' ); ?></button>
								<span class="rankrush-redirect-status" role="status"></span>
							</p>
						<?php endif; ?>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
	<?php
}

function rankrush_save_box( $post_id, $post ) {
	if ( ! isset( $_POST['rankrush_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['rankrush_nonce'] ) ), 'rankrush_save' ) ) {
		return;
	}
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	// Only the post this form belongs to. Publishing a RankRush copy saves the ORIGINAL inside the copy's
	// own request (revision.php); without this check the copy's box fields (its slug above all) were
	// written onto the original, which renamed it (Okusi post 4486, 2026-10-18).
	if ( ! isset( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $post_id ) {
		return;
	}

	$fields = array(
		'rankrush_title'         => RANKRUSH_META_TITLE,
		'rankrush_description'   => RANKRUSH_META_DESCRIPTION,
		'rankrush_focus_keyword' => RANKRUSH_META_KEYWORD,
		'rankrush_keywords'      => RANKRUSH_META_KEYWORDS,
	);
	foreach ( $fields as $field => $key ) {
		if ( ! isset( $_POST[ $field ] ) ) {
			continue;
		}
		$value = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
		if ( '' === $value ) {
			delete_post_meta( $post_id, $key );
		} else {
			update_post_meta( $post_id, $key, $value );
		}
	}

	// The block editor saves the slug itself (the box keeps it in sync), so
	// this only changes anything from the classic editor or when the two differ.
	if ( isset( $_POST['rankrush_slug'] ) ) {
		$slug = sanitize_title( wp_unslash( $_POST['rankrush_slug'] ) );
		if ( '' !== $slug && $slug !== $post->post_name ) {
			$slug = wp_unique_post_slug( $slug, $post_id, $post->post_status, $post->post_type, $post->post_parent );
			remove_action( 'save_post', 'rankrush_save_box', 10 );
			wp_update_post(
				array(
					'ID'        => $post_id,
					'post_name' => $slug,
				)
			);
			add_action( 'save_post', 'rankrush_save_box', 10, 2 );
		}
	}
}
add_action( 'save_post', 'rankrush_save_box', 10, 2 );
