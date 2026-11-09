<?php
/**
 * The agent endpoint: an MCP server (Streamable HTTP, JSON responses, no
 * SSE) at POST /wp-json/rankrush/v1/mcp. Public and read only: it answers
 * from what the site already shows any visitor (tools.php), so it needs no
 * login. Every tools/call is counted in the agent calls table (store.php):
 * the question, the filters and which assistant asked, never who.
 *
 *   initialize                → protocolVersion, serverInfo, capabilities.tools
 *   notifications/initialized → 202, no body
 *   ping                      → {}
 *   tools/list                → { tools }
 *   tools/call { name, arguments } → { content: [text], structuredContent, isError? }
 *
 * GET and DELETE answer 405: this server keeps no stream and no session state
 * beyond a one-day note of the client's name.
 *
 * Switched off by the option rankrush_agents_enabled = '0' (RankRush ›
 * AI agents, or POST /agents/settings), or the filter rankrush_agent_endpoint.
 * Rate limited site-wide: rankrush_agent_rate_limit calls a minute (default 120).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_MCP_PROTOCOLS = array( '2025-06-18', '2025-03-26', '2024-11-05' );

function rankrush_agents_enabled() {
	return '0' !== (string) get_option( 'rankrush_agents_enabled', '1' ) && (bool) apply_filters( 'rankrush_agent_endpoint', true );
}

function rankrush_agent_endpoint_url() {
	return rest_url( 'rankrush/v1/mcp' );
}

function rankrush_mcp_result( $id, $result ) {
	return new WP_REST_Response(
		array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		),
		200
	);
}

function rankrush_mcp_error( $id, $code, $message, $status = 200 ) {
	return new WP_REST_Response(
		array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => array(
				'code'    => $code,
				'message' => $message,
			),
		),
		$status
	);
}

/** True while the site is under its per-minute call limit; counts this call. */
function rankrush_agent_rate_ok() {
	$limit  = (int) apply_filters( 'rankrush_agent_rate_limit', 120 );
	$minute = gmdate( 'YmdHi' );
	$state  = get_transient( 'rankrush_agent_rate' );
	$state  = is_array( $state ) && isset( $state['m'], $state['n'] ) && $state['m'] === $minute ? $state : array(
		'm' => $minute,
		'n' => 0,
	);
	if ( $limit > 0 && $state['n'] >= $limit ) {
		return false;
	}
	++$state['n'];
	set_transient( 'rankrush_agent_rate', $state, 2 * MINUTE_IN_SECONDS );
	return true;
}

/** The calling assistant's bucket: from the session note left by initialize, else the User-Agent. */
function rankrush_agent_request_client( WP_REST_Request $request, $client_name = '' ) {
	$session = (string) $request->get_header( 'mcp_session_id' );
	if ( '' === $client_name && '' !== $session ) {
		$noted       = get_transient( 'rankrush_mcp_' . md5( $session ) );
		$client_name = is_string( $noted ) ? $noted : '';
	}
	return rankrush_agent_client( (string) $request->get_header( 'user_agent' ), $client_name );
}

function rankrush_mcp_handle( WP_REST_Request $request ) {
	if ( ! rankrush_agents_enabled() ) {
		return new WP_Error( 'rankrush_agents_disabled', __( 'The agent endpoint is switched off on this site.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 404 ) );
	}
	$message = $request->get_json_params();
	if ( ! is_array( $message ) || isset( $message[0] ) ) {
		return rankrush_mcp_error( null, -32600, 'Send one JSON-RPC 2.0 request per POST.', 400 );
	}
	$id     = array_key_exists( 'id', $message ) ? $message['id'] : null;
	$method = isset( $message['method'] ) && is_string( $message['method'] ) ? $message['method'] : '';
	$params = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : array();

	// A notification has no id and gets no answer.
	if ( ! array_key_exists( 'id', $message ) ) {
		return new WP_REST_Response( null, 202 );
	}
	if ( ! rankrush_agent_rate_ok() ) {
		return rankrush_mcp_error( $id, -32000, 'Too many requests to this site. Try again in a minute.', 429 );
	}

	switch ( $method ) {
		case 'initialize':
			$asked    = isset( $params['protocolVersion'] ) ? (string) $params['protocolVersion'] : '';
			$protocol = in_array( $asked, RANKRUSH_MCP_PROTOCOLS, true ) ? $asked : RANKRUSH_MCP_PROTOCOLS[0];
			$name     = isset( $params['clientInfo']['name'] ) ? substr( sanitize_text_field( (string) $params['clientInfo']['name'] ), 0, 60 ) : '';
			$session  = wp_generate_password( 32, false );
			set_transient( 'rankrush_mcp_' . md5( $session ), $name, DAY_IN_SECONDS );
			$response = rankrush_mcp_result(
				$id,
				array(
					'protocolVersion' => $protocol,
					'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
					'serverInfo'      => array(
						'name'    => 'rankrush-store',
						'title'   => get_bloginfo( 'name' ),
						'version' => RANKRUSH_VERSION,
					),
					'instructions'    => rankrush_agent_has_store()
						? __( 'Read-only tools for this store: search its products, read one product in full, and read its shipping and returns policies. Prices are in the store currency.', 'rankrush-seo-and-ai-visibility' )
						: __( 'Read-only tools for this site: search its published pages and articles.', 'rankrush-seo-and-ai-visibility' ),
				)
			);
			$response->header( 'Mcp-Session-Id', $session );
			return $response;

		case 'ping':
			return rankrush_mcp_result( $id, new stdClass() );

		case 'tools/list':
			return rankrush_mcp_result( $id, array( 'tools' => rankrush_agent_tools() ) );

		case 'tools/call':
			$name = isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : '';
			$args = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
			$ran  = rankrush_agent_run_tool( $name, $args );
			if ( is_wp_error( $ran ) ) {
				if ( 'rankrush_unknown_tool' === $ran->get_error_code() ) {
					return rankrush_mcp_error( $id, -32602, $ran->get_error_message() );
				}
				return rankrush_mcp_result(
					$id,
					array(
						'content' => array(
							array(
								'type' => 'text',
								'text' => $ran->get_error_message(),
							),
						),
						'isError' => true,
					)
				);
			}
			if ( apply_filters( 'rankrush_log_agent_calls', true ) ) {
				// Country and language only when the agent sends them (any tool may); else the language from Accept-Language, marked as such.
				$language      = rankrush_agent_language( isset( $args['language'] ) ? $args['language'] : '' );
				$language_from = '' === $language ? '' : 'agent';
				if ( '' === $language ) {
					$language      = rankrush_agent_header_language( (string) $request->get_header( 'accept_language' ) );
					$language_from = '' === $language ? '' : 'header';
				}
				rankrush_record_agent_call(
					$name,
					rankrush_agent_request_client( $request ),
					rankrush_agent_clean_query( $ran['query'] ),
					rankrush_agent_filters( $args ),
					$ran['results'],
					rankrush_agent_country( isset( $args['country'] ) ? $args['country'] : '' ),
					$language,
					$language_from
				);
			}
			return rankrush_mcp_result(
				$id,
				array(
					'content'           => array(
						array(
							'type' => 'text',
							'text' => (string) wp_json_encode( $ran['data'] ),
						),
					),
					'structuredContent' => $ran['data'],
				)
			);
	}
	return rankrush_mcp_error( $id, -32601, 'Method not found.' );
}

function rankrush_mcp_no_stream() {
	$response = new WP_REST_Response(
		array(
			'code'    => 'rankrush_no_stream',
			'message' => 'This MCP server answers POST requests only.',
		),
		405
	);
	$response->header( 'Allow', 'POST' );
	return $response;
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'rankrush/v1',
			'/mcp',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => 'rankrush_mcp_handle',
					// Public on purpose: the tools are read only and answer from what any visitor of the site can already see.
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'GET, DELETE',
					'callback'            => 'rankrush_mcp_no_stream',
					'permission_callback' => '__return_true',
				),
			)
		);
	}
);
