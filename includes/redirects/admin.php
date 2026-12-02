<?php
/**
 * RankRush › Redirects: every redirect on the site in one list, with
 * search, paging, Delete per row and a form to add one by hand.
 *
 * RankRush has its own admin menu (after Settings). Redirects is its first
 * submenu, and the top-level item opens it; later screens (Settings) are
 * added as further submenus of RANKRUSH_MENU. 0.3.0 had the screen under
 * Tools; that address forwards here.
 *
 * Plain WordPress admin markup on purpose (a wp-list-table styled table, no
 * script), so it looks like the rest of wp-admin and works without a build.
 * Everything it changes goes through includes/redirects/.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The top-level menu's slug. It differs from Redirects' on purpose: WordPress hides a menu's only submenu when
// the two share a slug, and the top-level item links to its first submenu anyway (Redirects).
const RANKRUSH_MENU           = 'rankrush';
const RANKRUSH_REDIRECTS_PAGE = 'rankrush-redirects';

// The menu icon: the RankRush "R" mark (the app's favicon), as a base64 SVG. WordPress repaints its fill in the
// admin colour scheme's icon colour (grey, white when hovered or open), like every other menu icon.
const RANKRUSH_MENU_ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9Ii0yLjE0IDAgNTYgNTYiPjxwYXRoIGZpbGw9ImJsYWNrIiBkPSJNMzYuNDQsMzguNDhjLjI0LS4wNi40OC0uMTEuNzEtLjE3LDguMzgtMi4xNiwxNC41Ny05Ljc4LDE0LjU3LTE4Ljg0QzUxLjcyLDkuMDEsNDMuNDkuNDgsMzMuMTUuMDJjLS4wNy0uMDItLjE1LS4wMi0uMjItLjAySDEuODJDLjgxLDAsMCwuODEsMCwxLjgydjkuMjRjMCwxLjAxLjgxLDEuODIsMS44MiwxLjgyaDMwLjQ0YzMuOTIsMCw3LjEsMi4wOSw3LjEsNi41OSwwLDQuMTYtMy4xOCw2LjYxLTcuMSw2LjYxaC0xNS42MnMtLjAzLDAtLjA0LDBoLTEuMXMwLDAsMCwwaC0xLjU2cy02LjA4LjAyLTYuMDguMDJjLS41NiwwLS45OS41My0xLjEzLjg2LS4yMS41LS4wMy45NC4zMywxLjQzbDIwLjI0LDI2LjRjLjYxLjc5LDEuMjEsMS4yMiwyLjI1LDEuMjJoMTAuODJjLjUtLjAyLjk2LS40MSwxLjEyLS43NC4yMi0uNDMuMjUtLjk3LS4wNy0xLjM5bC0xMS4wMi0xNC40Ni0uMzUtLjQ2aDIuMjFjMS40NCwwLDIuODQtLjE3LDQuMTktLjQ3WiIvPjwvc3ZnPg==';

function rankrush_add_redirects_page() {
	add_menu_page(
		__( 'RankRush', 'rankrush-seo-and-ai-visibility' ),
		__( 'RankRush', 'rankrush-seo-and-ai-visibility' ),
		'edit_others_posts',
		RANKRUSH_MENU,
		'rankrush_render_redirects_page',
		RANKRUSH_MENU_ICON,
		81 // Just after Settings (80).
	);
	add_submenu_page(
		RANKRUSH_MENU,
		__( 'RankRush Redirects', 'rankrush-seo-and-ai-visibility' ),
		__( 'Redirects', 'rankrush-seo-and-ai-visibility' ),
		'edit_others_posts',
		RANKRUSH_REDIRECTS_PAGE,
		'rankrush_render_redirects_page'
	);
	// WordPress adds the parent itself as the first submenu ("RankRush"); the menu lists its screens only.
	remove_submenu_page( RANKRUSH_MENU, RANKRUSH_MENU );
}
add_action( 'admin_menu', 'rankrush_add_redirects_page' );

/**
 * The 0.3.0 address (Tools › RankRush Redirects) forwards to the new one,
 * search and page kept. On admin_menu, because WordPress refuses an unknown
 * tools.php?page= right after the menus are built, before admin_init.
 */
function rankrush_forward_old_redirects_page() {
	global $pagenow;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reading which screen was asked for.
	if ( 'tools.php' !== $pagenow || ! isset( $_GET['page'] ) || RANKRUSH_REDIRECTS_PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
		return;
	}
	$keep = array();
	foreach ( array( 's', 'paged' ) as $arg ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET[ $arg ] ) ) {
			$keep[ $arg ] = sanitize_text_field( wp_unslash( $_GET[ $arg ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}
	wp_safe_redirect( rankrush_redirects_page_url( $keep ) );
	exit;
}
add_action( 'admin_menu', 'rankrush_forward_old_redirects_page', 1 );

function rankrush_redirects_page_url( $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => RANKRUSH_REDIRECTS_PAGE ), $args ), admin_url( 'admin.php' ) );
}

function rankrush_render_redirects_page() {
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading the list's own search and page.
	$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
	// phpcs:enable
	$per_page             = 50;
	list( $rows, $total ) = rankrush_query_redirects( $search, $paged, $per_page );
	$reasons              = array(
		'merge'  => __( 'Merged page', 'rankrush-seo-and-ai-visibility' ),
		'slug'   => __( 'Address changed', 'rankrush-seo-and-ai-visibility' ),
		'manual' => __( 'Added by hand', 'rankrush-seo-and-ai-visibility' ),
	);
	?>
	<div class="wrap">
		<h1 class="wp-heading-inline"><?php esc_html_e( 'RankRush Redirects', 'rankrush-seo-and-ai-visibility' ); ?></h1>
		<p><?php esc_html_e( 'Every permanent (301) redirect RankRush answers on this site: competing pages merged into one, addresses that changed when a slug was edited, and redirects added here. A redirect only answers when nothing is published at its address.', 'rankrush-seo-and-ai-visibility' ); ?></p>

		<h2><?php esc_html_e( 'Add a redirect', 'rankrush-seo-and-ai-visibility' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="rankrush_redirect_add" />
			<?php wp_nonce_field( 'rankrush_redirect_add' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="rankrush-redirect-from"><?php esc_html_e( 'From', 'rankrush-seo-and-ai-visibility' ); ?></label></th>
					<td>
						<input type="text" id="rankrush-redirect-from" name="from" class="regular-text" placeholder="<?php echo esc_attr( home_url( '/old-page/' ) ); ?>" required />
						<p class="description"><?php esc_html_e( 'An address on this site: the full URL, or the path after the domain.', 'rankrush-seo-and-ai-visibility' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="rankrush-redirect-to"><?php esc_html_e( 'To', 'rankrush-seo-and-ai-visibility' ); ?></label></th>
					<td>
						<input type="text" id="rankrush-redirect-to" name="to" class="regular-text" placeholder="<?php echo esc_attr( home_url( '/new-page/' ) ); ?>" required />
						<p class="description"><?php esc_html_e( 'A page of this site. When it is a post, page, product or category, the redirect follows it if its address changes later.', 'rankrush-seo-and-ai-visibility' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Add redirect', 'rankrush-seo-and-ai-visibility' ), 'secondary' ); ?>
		</form>

		<form method="get" class="search-form">
			<input type="hidden" name="page" value="<?php echo esc_attr( RANKRUSH_REDIRECTS_PAGE ); ?>" />
			<p class="search-box">
				<label class="screen-reader-text" for="rankrush-redirect-search"><?php esc_html_e( 'Search redirects', 'rankrush-seo-and-ai-visibility' ); ?></label>
				<input type="search" id="rankrush-redirect-search" name="s" value="<?php echo esc_attr( $search ); ?>" />
				<?php submit_button( __( 'Search redirects', 'rankrush-seo-and-ai-visibility' ), '', '', false ); ?>
			</p>
		</form>

		<?php
		/* translators: %s: number of redirects */
		$count_text = sprintf( _n( '%s redirect', '%s redirects', $total, 'rankrush-seo-and-ai-visibility' ), number_format_i18n( $total ) );
		$paging     = rankrush_admin_paging( $total, $per_page, $paged, rankrush_redirects_page_url( array( 's' => $search ) ) );
		$items      = array_map(
			function ( $row ) {
				return rankrush_redirect_item( $row, true );
			},
			$rows
		);
		rankrush_admin_tablenav( $paging, $count_text );
		rankrush_admin_table(
			array(
				array(
					'label'  => __( 'From', 'rankrush-seo-and-ai-visibility' ),
					'render' => 'rankrush_render_redirect_from',
				),
				array(
					'label'  => __( 'To', 'rankrush-seo-and-ai-visibility' ),
					'render' => 'rankrush_render_redirect_to',
				),
				array(
					'label' => __( 'Reason', 'rankrush-seo-and-ai-visibility' ),
					'width' => '9em',
					'text'  => function ( $item ) use ( $reasons ) {
						return $reasons[ $item['reason'] ] ?? $item['reason'];
					},
				),
				array_merge( rankrush_admin_count_column( __( 'Hits', 'rankrush-seo-and-ai-visibility' ), 'hits' ), array( 'width' => '5em' ) ),
				array(
					'label' => __( 'Last hit', 'rankrush-seo-and-ai-visibility' ),
					'width' => '11em',
					'text'  => function ( $item ) {
						return $item['last_hit'] ? rankrush_local_datetime( $item['last_hit'] ) : '—';
					},
				),
				array(
					'label' => __( 'Created', 'rankrush-seo-and-ai-visibility' ),
					'width' => '11em',
					'text'  => function ( $item ) {
						return rankrush_local_datetime( $item['at'] );
					},
				),
			),
			$items,
			'' !== $search ? __( 'No redirect matches that search.', 'rankrush-seo-and-ai-visibility' ) : __( 'No redirects yet.', 'rankrush-seo-and-ai-visibility' )
		);
		rankrush_admin_tablenav( $paging );
		?>
	</div>
	<?php
}

/** The From cell: the redirected address, and Delete. */
function rankrush_render_redirect_from( $item ) {
	$delete = wp_nonce_url(
		add_query_arg(
			array(
				'action' => 'rankrush_redirect_delete',
				'id'     => $item['id'],
			),
			admin_url( 'admin-post.php' )
		),
		'rankrush_redirect_delete_' . $item['id']
	);
	?>
	<a href="<?php echo esc_url( $item['url'] ); ?>" target="_blank" rel="noopener">/<?php echo esc_html( $item['source'] ); ?></a>
	<div class="row-actions">
		<span class="delete"><a class="submitdelete" href="<?php echo esc_url( $delete ); ?>" onclick="return window.confirm('<?php echo esc_js( __( 'Delete this redirect? Its address will show a 404 again (a merged page stays a draft).', 'rankrush-seo-and-ai-visibility' ) ); ?>');"><?php esc_html_e( 'Delete', 'rankrush-seo-and-ai-visibility' ); ?></a></span>
	</div>
	<?php
}

/** The To cell: where it goes, or why it does nothing yet. */
function rankrush_render_redirect_to( $item ) {
	$title = $item['target']['title'];
	if ( '' !== $item['target']['url'] ) {
		echo '<a href="' . esc_url( $item['target']['url'] ) . '" target="_blank" rel="noopener">' . esc_html( '' !== $title ? $title : $item['target']['url'] ) . '</a>';
		if ( '' !== $title ) {
			echo '<br /><span class="description">' . esc_html( $item['target']['url'] ) . '</span>';
		}
		return;
	}
	echo esc_html( '' !== $title ? $title : __( '(deleted)', 'rankrush-seo-and-ai-visibility' ) );
	echo '<br /><span class="description">' . esc_html__( 'Not published: this redirect does nothing until it is.', 'rankrush-seo-and-ai-visibility' ) . '</span>';
}

function rankrush_redirects_page_done( $type, $message ) {
	set_transient( 'rankrush_notice_' . get_current_user_id(), array( $type, $message ), 60 );
	wp_safe_redirect( rankrush_redirects_page_url() );
	exit;
}

function rankrush_admin_add_redirect() {
	check_admin_referer( 'rankrush_redirect_add' );
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		wp_die( esc_html__( 'You are not allowed to manage redirects.', 'rankrush-seo-and-ai-visibility' ), 403 );
	}
	$from = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
	$to   = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
	$id   = rankrush_add_manual_redirect( $from, $to );
	if ( is_wp_error( $id ) ) {
		rankrush_redirects_page_done( 'error', $id->get_error_message() );
	}
	rankrush_redirects_page_done( 'success', __( 'Redirect added.', 'rankrush-seo-and-ai-visibility' ) );
}
add_action( 'admin_post_rankrush_redirect_add', 'rankrush_admin_add_redirect' );

function rankrush_admin_delete_redirect() {
	$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
	check_admin_referer( 'rankrush_redirect_delete_' . $id );
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		wp_die( esc_html__( 'You are not allowed to manage redirects.', 'rankrush-seo-and-ai-visibility' ), 403 );
	}
	rankrush_delete_redirect( $id );
	rankrush_redirects_page_done( 'success', __( 'Redirect deleted.', 'rankrush-seo-and-ai-visibility' ) );
}
add_action( 'admin_post_rankrush_redirect_delete', 'rankrush_admin_delete_redirect' );
