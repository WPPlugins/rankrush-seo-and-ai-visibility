<?php
/**
 * RankRush › AI crawlers: the crawler counts as a dashboard, inside WordPress.
 *
 * The same rows the RankRush app reads (GET /rankrush/v1/crawlers), added up:
 * totals, reads per day, per bot and per page. What a bot is for (training,
 * search, a user's question) and what the counts mean stay the app's to say,
 * so this screen shows bot names, not categories.
 *
 * wp-admin markup with one small stylesheet, no script: it looks like the
 * rest of wp-admin and works without a build.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_CRAWLERS_PAGE = 'rankrush-crawlers';

function rankrush_add_crawlers_page() {
	$hook = add_submenu_page(
		RANKRUSH_MENU,
		__( 'RankRush AI crawlers', 'rankrush-seo-and-ai-visibility' ),
		__( 'AI crawlers', 'rankrush-seo-and-ai-visibility' ),
		'edit_others_posts',
		RANKRUSH_CRAWLERS_PAGE,
		'rankrush_render_crawlers_page'
	);
	if ( $hook ) {
		add_action(
			'admin_print_styles-' . $hook,
			function () {
				wp_enqueue_style( 'rankrush-crawlers', RANKRUSH_URL . 'assets/crawlers-admin.css', array(), RANKRUSH_VERSION );
			}
		);
	}
}
// After Redirects (priority 10), so Redirects stays the menu's first screen.
add_action( 'admin_menu', 'rankrush_add_crawlers_page', 11 );

/** A stored path as a link on this site (paths keep the install's sub folder, so it goes on the host). */
function rankrush_crawler_path_url( $path ) {
	$home = wp_parse_url( home_url() );
	$port = isset( $home['port'] ) ? ':' . $home['port'] : '';
	return $home['scheme'] . '://' . $home['host'] . $port . $path;
}

function rankrush_crawler_ago( $gmt ) {
	if ( ! $gmt ) {
		return '—';
	}
	/* translators: %s: a time span, e.g. "3 hours" */
	return sprintf( __( '%s ago', 'rankrush-seo-and-ai-visibility' ), human_time_diff( strtotime( $gmt . ' UTC' ) ) );
}

function rankrush_render_crawlers_page() {
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading the screen's own period, search and page.
	$days    = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30;
	$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
	// phpcs:enable
	$days    = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
	$today   = gmdate( 'Y-m-d' );
	$since   = gmdate( 'Y-m-d', strtotime( $today . ' -' . ( $days - 1 ) . ' days' ) );
	$ready   = rankrush_crawlers_ready();
	$data    = $ready ? rankrush_crawler_summary( $since ) : null;
	$counted = $data && $data['total'] > 0;
	$bots    = rankrush_crawler_bots();
	$checked = $counted ? $data['verified'] + $data['not_verified'] : 0;
	?>
	<div class="wrap rankrush-crawlers">
		<h1><?php esc_html_e( 'AI crawlers', 'rankrush-seo-and-ai-visibility' ); ?></h1>
		<p class="rankrush-crawlers__lead"><?php esc_html_e( 'Requests AI crawlers made to this site: ChatGPT, Perplexity, Claude, Google, Bing and others, per day and per page. This is the same data a connected RankRush account reads.', 'rankrush-seo-and-ai-visibility' ); ?></p>

		<ul class="subsubsub">
			<?php
			$links = array();
			foreach ( array( 7, 30, 90 ) as $period ) {
				$url = add_query_arg(
					array(
						'page' => RANKRUSH_CRAWLERS_PAGE,
						'days' => $period,
					),
					admin_url( 'admin.php' )
				);
				/* translators: %d: number of days */
				$label   = sprintf( __( 'Last %d days', 'rankrush-seo-and-ai-visibility' ), $period );
				$links[] = '<li><a href="' . esc_url( $url ) . '"' . ( $period === $days ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
			}
			echo wp_kses_post( implode( ' | ', $links ) );
			?>
		</ul>
		<br class="clear" />

		<?php if ( ! $ready ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'The crawler table is not installed yet. Reload this page in a minute.', 'rankrush-seo-and-ai-visibility' ); ?></p></div>
		<?php elseif ( ! $counted ) : ?>
			<div class="rankrush-crawlers__empty">
				<h2><?php esc_html_e( 'No AI crawler visits counted yet', 'rankrush-seo-and-ai-visibility' ); ?></h2>
				<p><?php esc_html_e( 'Counting started when RankRush 0.4.0 was installed. Most sites see their first AI crawler within a day. If this stays empty for longer, a cache plugin or CDN may be answering the crawlers before WordPress does.', 'rankrush-seo-and-ai-visibility' ); ?></p>
			</div>
		<?php else : ?>
			<div class="rankrush-crawlers__cards">
				<div class="rankrush-crawlers__card">
					<span class="rankrush-crawlers__label"><?php esc_html_e( 'Reads', 'rankrush-seo-and-ai-visibility' ); ?></span>
					<strong class="rankrush-crawlers__number"><?php echo esc_html( number_format_i18n( $data['total'] ) ); ?></strong>
				</div>
				<div class="rankrush-crawlers__card">
					<span class="rankrush-crawlers__label"><?php esc_html_e( 'Pages read', 'rankrush-seo-and-ai-visibility' ); ?></span>
					<strong class="rankrush-crawlers__number"><?php echo esc_html( number_format_i18n( $data['pages'] ) ); ?></strong>
				</div>
				<div class="rankrush-crawlers__card">
					<span class="rankrush-crawlers__label"><?php esc_html_e( 'Crawlers', 'rankrush-seo-and-ai-visibility' ); ?></span>
					<strong class="rankrush-crawlers__number"><?php echo esc_html( number_format_i18n( count( $data['bots'] ) ) ); ?></strong>
				</div>
				<div class="rankrush-crawlers__card">
					<span class="rankrush-crawlers__label"><?php esc_html_e( 'Verified', 'rankrush-seo-and-ai-visibility' ); ?></span>
					<strong class="rankrush-crawlers__number">
						<?php
						echo esc_html( $checked ? number_format_i18n( 100 * $data['verified'] / $checked ) . '%' : '—' );
						?>
					</strong>
					<span class="rankrush-crawlers__hint">
						<?php
						echo esc_html(
							$checked
								/* translators: 1: reads checked against the bot's address ranges, 2: all reads */
								? sprintf( __( '%1$s of %2$s reads could be checked', 'rankrush-seo-and-ai-visibility' ), number_format_i18n( $checked ), number_format_i18n( $data['total'] ) )
								: __( 'Not checked yet: no address ranges, or the site sits behind a proxy', 'rankrush-seo-and-ai-visibility' )
						);
						?>
					</span>
				</div>
			</div>

			<h2><?php esc_html_e( 'Reads per day', 'rankrush-seo-and-ai-visibility' ); ?></h2>
			<?php $max = max( 1, max( $data['days'] ? $data['days'] : array( 0 ) ) ); ?>
			<div class="rankrush-crawlers__chart" role="img" aria-label="<?php esc_attr_e( 'AI crawler reads per day', 'rankrush-seo-and-ai-visibility' ); ?>">
				<?php
				for ( $i = $days - 1; $i >= 0; $i-- ) :
					$day  = gmdate( 'Y-m-d', strtotime( $today . ' -' . $i . ' days' ) );
					$hits = isset( $data['days'][ $day ] ) ? $data['days'][ $day ] : 0;
					/* translators: 1: date, 2: number of reads */
					$tip = sprintf( __( '%1$s: %2$s reads', 'rankrush-seo-and-ai-visibility' ), date_i18n( get_option( 'date_format' ), strtotime( $day ) ), number_format_i18n( $hits ) );
					?>
					<span class="rankrush-crawlers__bar" title="<?php echo esc_attr( $tip ); ?>"><span style="height:<?php echo esc_attr( (string) round( 100 * $hits / $max, 1 ) ); ?>%"></span></span>
				<?php endfor; ?>
			</div>
			<div class="rankrush-crawlers__axis">
				<span><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $since ) ) ); ?></span>
				<span><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $today ) ) ); ?></span>
			</div>

			<h2><?php esc_html_e( 'By crawler', 'rankrush-seo-and-ai-visibility' ); ?></h2>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Crawler', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Reads', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Pages', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Verified', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Not verified', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Not checked', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Last read', 'rankrush-seo-and-ai-visibility' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $data['bots'] as $row ) : ?>
						<?php $share = round( 100 * $row['hits'] / $data['total'] ); ?>
						<tr>
							<td>
								<strong><?php echo esc_html( $row['bot'] ); ?></strong>
								<span class="rankrush-crawlers__share"><span style="width:<?php echo esc_attr( (string) $share ); ?>%"></span></span>
							</td>
							<td class="num"><?php echo esc_html( number_format_i18n( $row['hits'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $row['pages'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $row['verified'] ) ); ?></td>
							<td class="num<?php echo $row['not_verified'] ? ' rankrush-crawlers__warn' : ''; ?>"><?php echo esc_html( number_format_i18n( $row['not_verified'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $row['unknown'] ) ); ?></td>
							<td><?php echo esc_html( rankrush_crawler_ago( $row['last_at'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description"><?php esc_html_e( 'Verified: the request came from an address the crawler\'s company publishes. Not verified: it did not, so something else used that crawler\'s name. Not checked: no published addresses for that crawler yet, or the site sits behind a proxy or CDN.', 'rankrush-seo-and-ai-visibility' ); ?></p>

			<?php
			$per_page = 50;
			$listing  = rankrush_crawler_pages( $since, $search, $paged, $per_page );
			$base     = add_query_arg(
				array(
					'page' => RANKRUSH_CRAWLERS_PAGE,
					'days' => $days,
					's'    => '' !== $search ? $search : false,
				),
				admin_url( 'admin.php' )
			);
			$pages    = (int) ceil( $listing['total'] / $per_page );
			$paging   = $pages > 1 ? paginate_links(
				array(
					'base'    => add_query_arg( 'paged', '%#%', $base ) . '#pages',
					'format'  => '',
					'current' => min( $paged, $pages ),
					'total'   => $pages,
				)
			) : '';
			/* translators: %s: number of pages */
			$count_text = sprintf( _n( '%s page', '%s pages', $listing['total'], 'rankrush-seo-and-ai-visibility' ), number_format_i18n( $listing['total'] ) );
			?>
			<h2 id="pages"><?php esc_html_e( 'Pages AI reads', 'rankrush-seo-and-ai-visibility' ); ?></h2>
			<form method="get" class="search-form" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>#pages">
				<input type="hidden" name="page" value="<?php echo esc_attr( RANKRUSH_CRAWLERS_PAGE ); ?>" />
				<input type="hidden" name="days" value="<?php echo esc_attr( (string) $days ); ?>" />
				<p class="search-box">
					<label class="screen-reader-text" for="rankrush-crawler-search"><?php esc_html_e( 'Search pages', 'rankrush-seo-and-ai-visibility' ); ?></label>
					<input type="search" id="rankrush-crawler-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Part of an address', 'rankrush-seo-and-ai-visibility' ); ?>" />
					<?php submit_button( __( 'Search pages', 'rankrush-seo-and-ai-visibility' ), '', '', false ); ?>
				</p>
			</form>
			<div class="tablenav top">
				<div class="tablenav-pages"><span class="displaying-num"><?php echo esc_html( $count_text ); ?></span> <?php echo wp_kses_post( (string) $paging ); ?></div>
				<br class="clear" />
			</div>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th scope="col" class="rankrush-crawlers__page"><?php esc_html_e( 'Page', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Reads', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Crawlers', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Errors', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Last read', 'rankrush-seo-and-ai-visibility' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $listing['rows'] ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No page matches that search.', 'rankrush-seo-and-ai-visibility' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $listing['rows'] as $row ) : ?>
						<tr>
							<td class="rankrush-crawlers__page">
								<?php if ( RANKRUSH_CRAWLER_OVERFLOW_PATH === $row['path'] ) : ?>
									<em><?php esc_html_e( 'Other pages (past 5,000 new pages in one day)', 'rankrush-seo-and-ai-visibility' ); ?></em>
								<?php else : ?>
									<a href="<?php echo esc_url( rankrush_crawler_path_url( $row['path'] ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row['path'] ); ?></a>
								<?php endif; ?>
							</td>
							<td class="num"><?php echo esc_html( number_format_i18n( $row['hits'] ) ); ?></td>
							<td><?php echo esc_html( $row['bots'] ); ?></td>
							<td class="num<?php echo $row['errors'] ? ' rankrush-crawlers__warn' : ''; ?>"><?php echo esc_html( number_format_i18n( $row['errors'] ) ); ?></td>
							<td><?php echo esc_html( rankrush_crawler_ago( $row['last_at'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $paging ) : ?>
				<div class="tablenav bottom"><div class="tablenav-pages"><?php echo wp_kses_post( $paging ); ?></div></div>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Every page AI crawlers read in this period, most-read first. Errors: reads that got a 4xx or 5xx answer (a missing page, a server error), so the crawler saw nothing.', 'rankrush-seo-and-ai-visibility' ); ?></p>
		<?php endif; ?>

		<p class="rankrush-crawlers__foot">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: version of the crawler list */
					__( 'Only requests that reach WordPress are counted: pages a cache plugin or CDN answers are not. Days are UTC. Kept for 90 days. No IP addresses and nothing about your visitors are stored. Crawler list: %s.', 'rankrush-seo-and-ai-visibility' ),
					$bots['version']
				)
			);
			?>
		</p>
	</div>
	<?php
}
