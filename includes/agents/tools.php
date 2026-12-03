<?php
/**
 * The tools an AI agent can call on this site. Read only: they answer from
 * what the site already shows to any visitor (published, visible products and
 * pages, prices, stock, shipping zones, policy pages). No cart, no checkout,
 * no orders, no customer data.
 *
 *   search_products  WooCommerce: products matching a question, with filters
 *   get_product      WooCommerce: one product in full (by id, URL or SKU)
 *   store_policies   WooCommerce: shipping, returns, terms, currency
 *   search_pages     any site: posts and pages matching a question
 *
 * Each tool returns plain data; mcp.php wraps it for the protocol and
 * records the call.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_AGENT_MAX_RESULTS = 10;

function rankrush_agent_has_store() {
	return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
}

/** The tool list as MCP tools/list returns it. */
function rankrush_agent_tools() {
	$tools = array();
	if ( rankrush_agent_has_store() ) {
		$tools[] = array(
			'name'        => 'search_products',
			'description' => 'Search this store\'s products. Returns matching products with price, currency, stock and a link. Use it to answer what this store sells, what fits a need or a budget, and whether it is in stock.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'query'         => array(
						'type'        => 'string',
						'description' => 'What the shopper is looking for, in their words.',
					),
					'category'      => array(
						'type'        => 'string',
						'description' => 'Optional product category name or slug.',
					),
					'min_price'     => array( 'type' => 'number' ),
					'max_price'     => array( 'type' => 'number' ),
					'in_stock_only' => array( 'type' => 'boolean' ),
					'limit'         => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => RANKRUSH_AGENT_MAX_RESULTS,
					),
					'country'       => array(
						'type'        => 'string',
						'description' => 'Optional. The shopper\'s country as a two-letter ISO code (HR, DE, US). The answer then says whether and how the store ships there.',
					),
					'language'      => array(
						'type'        => 'string',
						'description' => 'Optional. The language the shopper is writing in, as a BCP 47 tag (hr, en, de).',
					),
				),
				'required'   => array( 'query' ),
			),
			'annotations' => array( 'readOnlyHint' => true ),
		);
		$tools[] = array(
			'name'        => 'get_product',
			'description' => 'One product in full: description, attributes, variants with price and stock, rating and reviews count. Give its id, its page URL or its SKU.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'id'  => array( 'type' => 'integer' ),
					'url' => array( 'type' => 'string' ),
					'sku' => array( 'type' => 'string' ),
				),
			),
			'annotations' => array( 'readOnlyHint' => true ),
		);
		$tools[] = array(
			'name'        => 'store_policies',
			'description' => 'How this store sells: currency, whether prices include tax, where it ships, shipping zones and methods, and its returns and terms pages. Give the shopper\'s country to get the shipping that applies to them.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'country'       => array(
						'type'        => 'string',
						'description' => 'Optional. The shopper\'s country as a two-letter ISO code (HR, DE, US). The answer then says whether and how the store ships there.',
					),
					'language'      => array(
						'type'        => 'string',
						'description' => 'Optional. The language the shopper is writing in, as a BCP 47 tag (hr, en, de).',
					),
				),
			),
			'annotations' => array( 'readOnlyHint' => true ),
		);
	}
	$tools[] = array(
		'name'        => 'search_pages',
		'description' => 'Search this site\'s published pages and articles. Returns titles, links and a short excerpt.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'query' => array( 'type' => 'string' ),
				'limit' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => RANKRUSH_AGENT_MAX_RESULTS,
				),
			),
			'required'   => array( 'query' ),
		),
		'annotations' => array( 'readOnlyHint' => true ),
	);
	return $tools;
}

/**
 * Run one tool.
 *
 * @return array|WP_Error { data, results, query } or an error the caller shows the agent.
 */
function rankrush_agent_run_tool( $name, $args ) {
	$args = is_array( $args ) ? $args : array();
	switch ( $name ) {
		case 'search_products':
			return rankrush_agent_search_products( $args );
		case 'get_product':
			return rankrush_agent_get_product( $args );
		case 'store_policies':
			return rankrush_agent_store_policies( $args );
		case 'search_pages':
			return rankrush_agent_search_pages( $args );
	}
	return new WP_Error( 'rankrush_unknown_tool', __( 'There is no tool with that name.', 'rankrush-seo-and-ai-visibility' ) );
}

function rankrush_agent_search_products( $args ) {
	if ( ! rankrush_agent_has_store() ) {
		return new WP_Error( 'rankrush_unknown_tool', __( 'There is no tool with that name.', 'rankrush-seo-and-ai-visibility' ) );
	}
	$query = isset( $args['query'] ) && is_string( $args['query'] ) ? trim( sanitize_text_field( $args['query'] ) ) : '';
	if ( '' === $query ) {
		return new WP_Error( 'rankrush_bad_args', __( 'query is required.', 'rankrush-seo-and-ai-visibility' ) );
	}
	$limit     = rankrush_agent_limit( $args );
	$tax_query = array(
		array(
			'taxonomy' => 'product_visibility',
			'field'    => 'name',
			'terms'    => array( 'exclude-from-search' ),
			'operator' => 'NOT IN',
		),
	);
	$category  = rankrush_agent_category( isset( $args['category'] ) ? $args['category'] : '' );
	if ( $category ) {
		$tax_query[] = array(
			'taxonomy' => 'product_cat',
			'field'    => 'term_id',
			'terms'    => array( (int) $category->term_id ),
		);
	}
	$found = new WP_Query(
		array(
			'post_type'           => 'product',
			'post_status'         => 'publish',
			's'                   => function_exists( 'mb_substr' ) ? mb_substr( $query, 0, 200 ) : substr( $query, 0, 200 ),
			'posts_per_page'      => 40,
			'fields'              => 'ids',
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'has_password'        => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- product visibility is a taxonomy in WooCommerce; bounded by posts_per_page.
			'tax_query'           => $tax_query,
		)
	);
	$min   = isset( $args['min_price'] ) && is_numeric( $args['min_price'] ) ? (float) $args['min_price'] : null;
	$max   = isset( $args['max_price'] ) && is_numeric( $args['max_price'] ) ? (float) $args['max_price'] : null;
	$stock = ! empty( $args['in_stock_only'] );
	$items = array();
	foreach ( $found->posts as $id ) {
		$product = wc_get_product( $id );
		if ( ! rankrush_agent_product_public( $product ) ) {
			continue;
		}
		$price = (float) $product->get_price();
		if ( ( null !== $min && $price < $min ) || ( null !== $max && $price > $max ) || ( $stock && ! $product->is_in_stock() ) ) {
			continue;
		}
		$items[] = rankrush_agent_product( $product );
		if ( count( $items ) >= $limit ) {
			break;
		}
	}
	$data = array(
		'query'    => $query,
		'currency' => get_woocommerce_currency(),
		'products' => $items,
	);
	$ship = rankrush_agent_shipping_for( rankrush_country_code( isset( $args['country'] ) ? $args['country'] : '' ) );
	if ( $ship ) {
		$data['shipping'] = $ship;
	}
	return array(
		'data'    => $data,
		'results' => count( $items ),
		'query'   => $query,
	);
}

function rankrush_agent_get_product( $args ) {
	if ( ! rankrush_agent_has_store() ) {
		return new WP_Error( 'rankrush_unknown_tool', __( 'There is no tool with that name.', 'rankrush-seo-and-ai-visibility' ) );
	}
	$id = isset( $args['id'] ) ? absint( $args['id'] ) : 0;
	if ( ! $id && ! empty( $args['sku'] ) && is_string( $args['sku'] ) ) {
		$id = (int) wc_get_product_id_by_sku( sanitize_text_field( $args['sku'] ) );
	}
	if ( ! $id && ! empty( $args['url'] ) && is_string( $args['url'] ) ) {
		$id = rankrush_url_to_post( esc_url_raw( $args['url'] ) );
	}
	$product = $id ? wc_get_product( $id ) : null;
	if ( $product && $product->is_type( 'variation' ) ) {
		$product = wc_get_product( $product->get_parent_id() );
	}
	if ( ! rankrush_agent_product_public( $product ) ) {
		return new WP_Error( 'rankrush_not_found', __( 'No public product matches that id, URL or SKU.', 'rankrush-seo-and-ai-visibility' ) );
	}
	return array(
		'data'    => rankrush_agent_product( $product, true ),
		'results' => 1,
		// The question here is which product the agent looked at.
		'query'   => $product->get_name(),
	);
}

/** A policy page as tools return it, or null when the site has none. */
function rankrush_agent_policy_page( $page_id ) {
	$page_id = (int) $page_id;
	if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) || post_password_required( $page_id ) ) {
		return null;
	}
	return array(
		'title'   => get_the_title( $page_id ),
		'url'     => get_permalink( $page_id ),
		'excerpt' => rankrush_html_to_text( strip_shortcodes( (string) get_post_field( 'post_content', $page_id ) ), 800 ),
	);
}

function rankrush_agent_store_policies( $args = array() ) {
	if ( ! rankrush_agent_has_store() ) {
		return new WP_Error( 'rankrush_unknown_tool', __( 'There is no tool with that name.', 'rankrush-seo-and-ai-visibility' ) );
	}
	$zones = array();
	if ( class_exists( 'WC_Shipping_Zones' ) ) {
		foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
			$methods = array();
			foreach ( (array) $zone['shipping_methods'] as $method ) {
				if ( 'yes' === $method->enabled ) {
					$methods[] = $method->get_title();
				}
			}
			$zones[] = array(
				'name'    => $zone['zone_name'],
				'methods' => $methods,
			);
		}
	}
	$countries = array();
	if ( function_exists( 'WC' ) && WC()->countries ) {
		$countries = array_values( array_slice( (array) WC()->countries->get_shipping_countries(), 0, 80 ) );
	}
	$returns = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'refund_returns' ) : 0;
	$terms   = function_exists( 'wc_terms_and_conditions_page_id' ) ? wc_terms_and_conditions_page_id() : 0;
	return array(
		'data'    => array(
			'store'              => get_bloginfo( 'name' ),
			'url'                => home_url( '/' ),
			'currency'           => get_woocommerce_currency(),
			'prices_include_tax' => function_exists( 'wc_prices_include_tax' ) ? wc_prices_include_tax() : null,
			'ships_to'           => $countries,
			'shipping_zones'     => $zones,
			'returns'            => rankrush_agent_policy_page( $returns ),
			'terms'              => rankrush_agent_policy_page( $terms ),
			'for_country'        => rankrush_agent_shipping_for( rankrush_country_code( isset( $args['country'] ) ? $args['country'] : '' ) ),
		),
		'results' => 1,
		'query'   => '',
	);
}

function rankrush_agent_search_pages( $args ) {
	$query = isset( $args['query'] ) && is_string( $args['query'] ) ? trim( sanitize_text_field( $args['query'] ) ) : '';
	if ( '' === $query ) {
		return new WP_Error( 'rankrush_bad_args', __( 'query is required.', 'rankrush-seo-and-ai-visibility' ) );
	}
	$found = new WP_Query(
		array(
			'post_type'           => array( 'post', 'page' ),
			'post_status'         => 'publish',
			's'                   => function_exists( 'mb_substr' ) ? mb_substr( $query, 0, 200 ) : substr( $query, 0, 200 ),
			'posts_per_page'      => rankrush_agent_limit( $args ),
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'has_password'        => false,
		)
	);
	$items = array();
	foreach ( $found->posts as $post ) {
		$items[] = array(
			'title'    => get_the_title( $post ),
			'url'      => get_permalink( $post ),
			'type'     => $post->post_type,
			'modified' => get_post_modified_time( 'Y-m-d', true, $post ),
			'excerpt'  => rankrush_html_to_text( strip_shortcodes( (string) ( has_excerpt( $post ) ? $post->post_excerpt : $post->post_content ) ), 300 ),
		);
	}
	return array(
		'data'    => array(
			'query' => $query,
			'pages' => $items,
		),
		'results' => count( $items ),
		'query'   => $query,
	);
}
