<?php
/**
 * RankRush › AI visits: the people AI assistants sent to this site in the
 * last 30 days, per assistant and per landing page. The same rows the
 * RankRush app reads (GET /rankrush/v1/ai-referrals), added up.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_REFERRALS_PAGE = 'rankrush-ai-visits';

function rankrush_add_referrals_page() {
	add_submenu_page(
		RANKRUSH_MENU,
		__( 'RankRush AI visits', 'rankrush-seo-and-ai-visibility' ),
		__( 'AI visits', 'rankrush-seo-and-ai-visibility' ),
		'edit_others_posts',
		RANKRUSH_REFERRALS_PAGE,
		'rankrush_render_referrals_page'
	);
}
// After Site searches (priority 13).
add_action( 'admin_menu', 'rankrush_add_referrals_page', 14 );

function rankrush_render_referrals_page() {
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		return;
	}
	$since   = rankrush_days_ago( 30 );
	$summary = rankrush_referrals_ready() ? rankrush_referral_summary( $since ) : array(
		'total'   => 0,
		'sources' => array(),
		'pages'   => array(),
		'latest'  => array(),
	);
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'AI visits', 'rankrush-seo-and-ai-visibility' ); ?></h1>
		<p><?php esc_html_e( 'People who clicked through to this site from an AI assistant (ChatGPT, Perplexity, Claude, Gemini, Copilot and others), counted per day and landing page, without anything about who they are. Assistants do not say what the person asked; RankRush matches these pages to the questions it tracks.', 'rankrush-seo-and-ai-visibility' ); ?></p>

		<h2><?php esc_html_e( 'Last 30 days', 'rankrush-seo-and-ai-visibility' ); ?></h2>
		<?php if ( ! $summary['total'] ) : ?>
			<p><?php esc_html_e( 'No visits from an AI assistant yet.', 'rankrush-seo-and-ai-visibility' ); ?></p>
		<?php else : ?>
			<?php
			/* translators: %s: a number of visits */
			rankrush_admin_breakdown( sprintf( __( '%s visits.', 'rankrush-seo-and-ai-visibility' ), rankrush_admin_number( $summary['total'] ) ), $summary['sources'] );
			$page_column = rankrush_admin_path_column( __( 'Landing page', 'rankrush-seo-and-ai-visibility' ), RANKRUSH_REFERRAL_OVERFLOW_PATH );
			rankrush_admin_table(
				array(
					$page_column,
					array(
						'label' => __( 'Sent by', 'rankrush-seo-and-ai-visibility' ),
						'text'  => function ( $row ) {
							return $row['sources'];
						},
					),
					array(
						'label' => __( 'Visits', 'rankrush-seo-and-ai-visibility' ),
						'num'   => true,
						'text'  => function ( $row ) {
							return rankrush_admin_number( $row['visits'] );
						},
					),
					array(
						'label' => __( 'Last visit', 'rankrush-seo-and-ai-visibility' ),
						'text'  => function ( $row ) {
							return rankrush_admin_datetime( $row['last_at'] );
						},
					),
				),
				$summary['pages']
			);
			?>
			<h3><?php esc_html_e( 'Most recent', 'rankrush-seo-and-ai-visibility' ); ?></h3>
			<?php
			rankrush_admin_table(
				array(
					array(
						'label' => __( 'Last visit', 'rankrush-seo-and-ai-visibility' ),
						'text'  => function ( $row ) {
							return rankrush_admin_datetime( $row['last_at'] );
						},
					),
					$page_column,
					array(
						'label' => __( 'Sent by', 'rankrush-seo-and-ai-visibility' ),
						'text'  => function ( $row ) {
							return $row['source'];
						},
					),
					array(
						'label' => __( 'Known from', 'rankrush-seo-and-ai-visibility' ),
						'text'  => function ( $row ) {
							return 'utm' === $row['via'] ? __( 'link tag (utm_source)', 'rankrush-seo-and-ai-visibility' ) : __( 'referrer', 'rankrush-seo-and-ai-visibility' );
						},
					),
					array(
						'label' => __( 'Visits that day', 'rankrush-seo-and-ai-visibility' ),
						'num'   => true,
						'text'  => function ( $row ) {
							return rankrush_admin_number( $row['visits'] );
						},
					),
				),
				$summary['latest']
			);
			?>
		<?php endif; ?>
	</div>
	<?php
}
