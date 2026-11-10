<?php
/**
 * RankRush › AI agents: the agent endpoint's switch, its address, and what
 * agents asked in the last 30 days. The same rows the RankRush app reads
 * (GET /rankrush/v1/agents/calls), added up.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_AGENTS_PAGE = 'rankrush-agents';

function rankrush_add_agents_page() {
	add_submenu_page(
		RANKRUSH_MENU,
		__( 'RankRush AI agents', 'rankrush-seo-and-ai-visibility' ),
		__( 'AI agents', 'rankrush-seo-and-ai-visibility' ),
		'manage_options',
		RANKRUSH_AGENTS_PAGE,
		'rankrush_render_agents_page'
	);
}
// After AI crawlers (priority 11).
add_action( 'admin_menu', 'rankrush_add_agents_page', 12 );

function rankrush_render_agents_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$enabled = rankrush_agents_enabled();
	$since   = rankrush_days_ago( 30 );
	$summary = rankrush_agents_ready() ? rankrush_agent_summary( $since ) : array(
		'total'   => 0,
		'clients' => array(),
		'top'     => array(),
	);
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a notice after our own redirect.
	$saved = isset( $_GET['saved'] );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'AI agents', 'rankrush-seo-and-ai-visibility' ); ?></h1>
		<?php if ( $saved ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Saved.', 'rankrush-seo-and-ai-visibility' ); ?></p></div>
		<?php endif; ?>
		<p><?php esc_html_e( 'AI assistants and shopping agents can ask this site questions directly: search products, read a product, read shipping and returns, search pages. Read only, from what any visitor can already see. Each question is counted here, without anything about who asked.', 'rankrush-seo-and-ai-visibility' ); ?></p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="rankrush_agents_settings" />
			<?php wp_nonce_field( 'rankrush_agents_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Agent endpoint', 'rankrush-seo-and-ai-visibility' ); ?></th>
					<td>
						<label><input type="checkbox" name="enabled" value="1" <?php checked( $enabled ); ?> /> <?php esc_html_e( 'Let AI agents query this site', 'rankrush-seo-and-ai-visibility' ); ?></label>
						<p class="description"><code><?php echo esc_html( rankrush_agent_endpoint_url() ); ?></code></p>
						<p class="description"><?php esc_html_e( 'An MCP server. Add this address as a connector in an AI assistant that supports MCP to try it.', 'rankrush-seo-and-ai-visibility' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save', 'rankrush-seo-and-ai-visibility' ) ); ?>
		</form>

		<h2><?php esc_html_e( 'Last 30 days', 'rankrush-seo-and-ai-visibility' ); ?></h2>
		<?php if ( ! $summary['total'] ) : ?>
			<p><?php esc_html_e( 'No agent has asked this site anything yet.', 'rankrush-seo-and-ai-visibility' ); ?></p>
		<?php else : ?>
			<?php
			/* translators: %s: a number of calls */
			rankrush_admin_breakdown( sprintf( __( '%s calls.', 'rankrush-seo-and-ai-visibility' ), rankrush_admin_number( $summary['total'] ) ), $summary['clients'] );
			rankrush_admin_table(
				array(
					array(
						'label' => __( 'Question', 'rankrush-seo-and-ai-visibility' ),
						'text'  => function ( $row ) {
							return $row['query'];
						},
					),
					array(
						'label' => __( 'Tool', 'rankrush-seo-and-ai-visibility' ),
						'code'  => true,
						'text'  => function ( $row ) {
							return $row['tool'];
						},
					),
					array(
						'label' => __( 'Country', 'rankrush-seo-and-ai-visibility' ),
						'width' => '6em',
						'text'  => function ( $row ) {
							return '' === $row['country'] ? '—' : $row['country'];
						},
					),
					array(
						'label' => __( 'Language', 'rankrush-seo-and-ai-visibility' ),
						'width' => '6em',
						'text'  => function ( $row ) {
							return '' === $row['language'] ? '—' : $row['language'];
						},
					),
					array(
						'label' => __( 'Times asked', 'rankrush-seo-and-ai-visibility' ),
						'num'   => true,
						'text'  => function ( $row ) {
							return rankrush_admin_number( $row['calls'] );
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
						'label' => __( 'Last asked', 'rankrush-seo-and-ai-visibility' ),
						'text'  => function ( $row ) {
							return rankrush_admin_datetime( $row['last_at'] );
						},
					),
				),
				$summary['top']
			);
			?>
		<?php endif; ?>
	</div>
	<?php
}

function rankrush_admin_agents_settings() {
	check_admin_referer( 'rankrush_agents_settings' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to change this.', 'rankrush-seo-and-ai-visibility' ) );
	}
	update_option( 'rankrush_agents_enabled', isset( $_POST['enabled'] ) ? '1' : '0', false );
	wp_safe_redirect(
		add_query_arg(
			array(
				'page'  => RANKRUSH_AGENTS_PAGE,
				'saved' => '1',
			),
			admin_url( 'admin.php' )
		)
	);
	exit;
}
add_action( 'admin_post_rankrush_agents_settings', 'rankrush_admin_agents_settings' );
