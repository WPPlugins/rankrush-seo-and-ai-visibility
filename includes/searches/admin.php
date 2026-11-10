<?php
/**
 * RankRush › Site searches: what visitors typed into the site's search box in
 * the last 30 days, and which searches found nothing. The same rows the
 * RankRush app reads (GET /rankrush/v1/searches), added up.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_SEARCHES_PAGE = 'rankrush-searches';

function rankrush_add_searches_page() {
	add_submenu_page(
		RANKRUSH_MENU,
		__( 'RankRush site searches', 'rankrush-seo-and-ai-visibility' ),
		__( 'Site searches', 'rankrush-seo-and-ai-visibility' ),
		'edit_others_posts',
		RANKRUSH_SEARCHES_PAGE,
		'rankrush_render_searches_page'
	);
}
// After AI agents (priority 12).
add_action( 'admin_menu', 'rankrush_add_searches_page', 13 );

/** One table of searches. */
function rankrush_render_search_table( $rows ) {
	rankrush_admin_table(
		array(
			array(
				'label' => __( 'Search', 'rankrush-seo-and-ai-visibility' ),
				'text'  => function ( $row ) {
					return $row['query'];
				},
			),
			array(
				'label' => __( 'Box', 'rankrush-seo-and-ai-visibility' ),
				'width' => '7em',
				'text'  => function ( $row ) {
					return 'product' === $row['scope'] ? __( 'Products', 'rankrush-seo-and-ai-visibility' ) : __( 'Site', 'rankrush-seo-and-ai-visibility' );
				},
			),
			array(
				'label' => __( 'Times searched', 'rankrush-seo-and-ai-visibility' ),
				'num'   => true,
				'text'  => function ( $row ) {
					return rankrush_admin_number( $row['searches'] );
				},
			),
			array(
				'label' => __( 'Results', 'rankrush-seo-and-ai-visibility' ),
				'num'   => true,
				'text'  => function ( $row ) {
					return rankrush_admin_results( $row['results'] );
				},
			),
			array(
				'label' => __( 'Last searched', 'rankrush-seo-and-ai-visibility' ),
				'text'  => function ( $row ) {
					return rankrush_admin_datetime( $row['last_at'] );
				},
			),
		),
		$rows
	);
}

function rankrush_render_searches_page() {
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		return;
	}
	$since   = rankrush_days_ago( 30 );
	$summary = rankrush_searches_ready() ? rankrush_search_summary( $since ) : array(
		'total'      => 0,
		'none_found' => 0,
		'top'        => array(),
		'empty'      => array(),
		'latest'     => array(),
	);
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Site searches', 'rankrush-seo-and-ai-visibility' ); ?></h1>
		<p><?php esc_html_e( 'What visitors typed into this site\'s search box, counted per day, without anything about who searched. Searches by bots and by your own team are not counted.', 'rankrush-seo-and-ai-visibility' ); ?></p>

		<h2><?php esc_html_e( 'Last 30 days', 'rankrush-seo-and-ai-visibility' ); ?></h2>
		<?php if ( ! $summary['total'] ) : ?>
			<p><?php esc_html_e( 'Nobody has searched this site yet.', 'rankrush-seo-and-ai-visibility' ); ?></p>
		<?php else : ?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: a number of searches, 2: how many of them found nothing */
						__( '%1$s searches, %2$s found nothing.', 'rankrush-seo-and-ai-visibility' ),
						number_format_i18n( $summary['total'] ),
						number_format_i18n( $summary['none_found'] )
					)
				);
				?>
			</p>
			<?php if ( $summary['empty'] ) : ?>
				<h3><?php esc_html_e( 'Searches that found nothing', 'rankrush-seo-and-ai-visibility' ); ?></h3>
				<?php rankrush_render_search_table( $summary['empty'] ); ?>
			<?php endif; ?>
			<h3><?php esc_html_e( 'Most searched', 'rankrush-seo-and-ai-visibility' ); ?></h3>
			<?php rankrush_render_search_table( $summary['top'] ); ?>
			<h3><?php esc_html_e( 'Most recent', 'rankrush-seo-and-ai-visibility' ); ?></h3>
			<?php rankrush_render_search_table( $summary['latest'] ); ?>
		<?php endif; ?>
	</div>
	<?php
}
