<?php
/**
 * What every rankrush/v1 route shares.
 *
 *   rankrush_rest_since()          the `since` day of a read route: default 30 days ago, never older than kept
 *   rankrush_rest_page()           the `page` of a read route, 1 or more
 *   rankrush_rest_not_ready()      the 503 a module answers before its table exists
 *   rankrush_register_read_route() a GET route the app reads with its Application Password (edit_posts)
 *   rankrush_add_feature()         a key in GET /status features, once the module is ready
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The days a read route serves from: `since` (Y-m-d), default 30 days ago, never older than the $keep_days kept. */
function rankrush_rest_since( WP_REST_Request $request, $keep_days ) {
	$since = (string) $request->get_param( 'since' );
	return max( '' === $since ? rankrush_days_ago( 30 ) : $since, rankrush_days_ago( $keep_days ) );
}

function rankrush_rest_page( WP_REST_Request $request ) {
	return max( 1, (int) $request->get_param( 'page' ) );
}

/**
 * The answer before a module's table exists. The code is part of the contract: the app treats it as "try later",
 * never as "no rows".
 *
 * @param string $code e.g. rankrush_searches_not_ready.
 */
function rankrush_rest_not_ready( $code ) {
	return new WP_Error( $code, __( 'This RankRush table is not installed yet. Try again in a minute.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 503 ) );
}

/**
 * A GET route under rankrush/v1 for the app, readable with `edit_posts`, taking `since` (Y-m-d) and `page`.
 *
 * @param string   $path     e.g. '/searches'.
 * @param callable $callback Receives the WP_REST_Request.
 * @param array    $args     Extra or replacement args; default since + page.
 */
function rankrush_register_read_route( $path, $callback, $args = null ) {
	add_action(
		'rest_api_init',
		function () use ( $path, $callback, $args ) {
			register_rest_route(
				'rankrush/v1',
				$path,
				array(
					'methods'             => 'GET',
					'callback'            => $callback,
					'permission_callback' => function () {
						return current_user_can( 'edit_posts' );
					},
					'args'                => null !== $args ? $args : array(
						'since' => array(
							'type'    => 'string',
							'pattern' => '^\d{4}-\d{2}-\d{2}$',
						),
						'page'  => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				)
			);
		}
	);
}

/**
 * Advertise a feature in GET /status `features` once $ready() says the module can serve it (CLAUDE.md rule 6).
 *
 * @param string   $key   The feature key, part of the contract.
 * @param callable $ready e.g. 'rankrush_searches_ready'.
 */
function rankrush_add_feature( $key, $ready ) {
	add_filter(
		'rankrush_features',
		function ( $features ) use ( $key, $ready ) {
			if ( call_user_func( $ready ) ) {
				$features[] = $key;
			}
			return $features;
		}
	);
}
