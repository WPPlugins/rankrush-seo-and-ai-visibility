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
	$since   = gmdate( 'Y-m-d', strtotime( gmdate( 'Y-m-d' ) . ' -30 days' ) );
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
			<p>
				<?php
				/* translators: %s: a number of calls */
				echo esc_html( sprintf( __( '%s calls.', 'rankrush-seo-and-ai-visibility' ), number_format_i18n( $summary['total'] ) ) );
				foreach ( $summary['clients'] as $client => $calls ) {
					echo ' ' . esc_html( $client . ': ' . number_format_i18n( $calls ) );
				}
				?>
			</p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Question', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th><?php esc_html_e( 'Tool', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th><?php esc_html_e( 'Country', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th><?php esc_html_e( 'Language', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th><?php esc_html_e( 'Times asked', 'rankrush-seo-and-ai-visibility' ); ?></th>
						<th><?php esc_html_e( 'Results', 'rankrush-seo-and-ai-visibility' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $summary['top'] as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['query'] ); ?></td>
							<td><code><?php echo esc_html( $row['tool'] ); ?></code></td>
							<td><?php echo esc_html( '' === $row['country'] ? '—' : $row['country'] ); ?></td>
							<td><?php echo esc_html( '' === $row['language'] ? '—' : $row['language'] ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $row['calls'] ) ); ?></td>
							<td><?php echo esc_html( 0 === $row['results'] ? __( 'none found', 'rankrush-seo-and-ai-visibility' ) : number_format_i18n( $row['results'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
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
