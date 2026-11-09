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

function rankrush_agent_limit( $args, $default = 5 ) {
	$limit = isset( $args['limit'] ) ? (int) $args['limit'] : $default;
	return max( 1, min( RANKRUSH_AGENT_MAX_RESULTS, $limit ) );
}

function rankrush_agent_text( $html, $max ) {
	$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( (string) $html ) ) ) );
	return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
}

/** True for a product any visitor could see: published, not private or hidden from the catalogue. */
function rankrush_agent_product_public( $product ) {
	return $product && 'publish' === $product->get_status() && '' === (string) $product->get_post_password() && $product->is_visible();
}

/**
 * A product as tools return it.
 *
 * @param WC_Product $product The product.
 * @param bool       $full    Add description, attributes and variants.
 */
function rankrush_agent_product( $product, $full = false ) {
	$id   = $product->get_id();
	$cats = wp_get_post_terms( $id, 'product_cat', array( 'fields' => 'names' ) );
	$out  = array(
		'id'            => $id,
		'name'          => $product->get_name(),
		'url'           => get_permalink( $id ),
		'price'         => '' === (string) $product->get_price() ? null : wc_format_decimal( $product->get_price() ),
		'regular_price' => '' === (string) $product->get_regular_price() ? null : wc_format_decimal( $product->get_regular_price() ),
		'on_sale'       => $product->is_on_sale(),
		'currency'      => get_woocommerce_currency(),
		'in_stock'      => $product->is_in_stock(),
		'stock_status'  => $product->get_stock_status(),
		'sku'           => (string) $product->get_sku(),
		'categories'    => is_array( $cats ) ? array_values( $cats ) : array(),
		'rating'        => (float) $product->get_average_rating(),
		'review_count'  => (int) $product->get_review_count(),
		'summary'       => rankrush_agent_text( $product->get_short_description() ? $product->get_short_description() : $product->get_description(), 300 ),
		'image'         => $product->get_image_id() ? wp_get_attachment_url( $product->get_image_id() ) : null,
	);
	if ( $product->is_type( 'variable' ) ) {
		$out['price_range'] = array(
			'min' => wc_format_decimal( $product->get_variation_price( 'min' ) ),
			'max' => wc_format_decimal( $product->get_variation_price( 'max' ) ),
		);
	}
	if ( ! $full ) {
		return $out;
	}
	$out['description'] = rankrush_agent_text( $product->get_description(), 1500 );
	$out['attributes']  = array();
	foreach ( $product->get_attributes() as $attribute ) {
		if ( ! is_a( $attribute, 'WC_Product_Attribute' ) || ! $attribute->get_visible() ) {
			continue;
		}
		$values = $attribute->is_taxonomy()
			? wc_get_product_terms( $id, $attribute->get_name(), array( 'fields' => 'names' ) )
			: $attribute->get_options();
		$out['attributes'][] = array(
			'name'   => wc_attribute_label( $attribute->get_name(), $product ),
			'values' => array_values( array_map( 'strval', (array) $values ) ),
		);
	}
	if ( $product->get_weight() ) {
		$out['weight'] = $product->get_weight() . ' ' . get_option( 'woocommerce_weight_unit' );
	}
	if ( $product->is_type( 'variable' ) ) {
		$out['variants'] = array();
		foreach ( array_slice( $product->get_children(), 0, 30 ) as $child_id ) {
			$variant = wc_get_product( $child_id );
			if ( ! $variant || 'publish' !== $variant->get_status() ) {
				continue;
			}
			$out['variants'][] = array(
				'id'         => $child_id,
				'attributes' => (object) $variant->get_attributes(),
				'price'      => '' === (string) $variant->get_price() ? null : wc_format_decimal( $variant->get_price() ),
				'in_stock'   => $variant->is_in_stock(),
				'sku'        => (string) $variant->get_sku(),
			);
		}
	}
	return $out;
}

/** The product category term a tool argument names (slug first, then name), or null. */
function rankrush_agent_category( $value ) {
	if ( ! is_string( $value ) || '' === trim( $value ) ) {
		return null;
	}
	$term = get_term_by( 'slug', sanitize_title( $value ), 'product_cat' );
	if ( ! $term ) {
		$term = get_term_by( 'name', sanitize_text_field( $value ), 'product_cat' );
	}
	return $term ? $term : null;
}

/**
 * Whether and how the store ships to a country, for an agent that said where the shopper is.
 *
 * @param string $country rankrush_agent_country() code.
 * @return array|null { country, name, ships, zone, methods } or null when no country was given.
 */
function rankrush_agent_shipping_for( $country ) {
	if ( '' === $country || ! function_exists( 'WC' ) || ! WC()->countries ) {
		return null;
	}
	$shipping = (array) WC()->countries->get_shipping_countries();
	$all      = (array) WC()->countries->get_countries();
	$out      = array(
		'country' => $country,
		'name'    => isset( $all[ $country ] ) ? $all[ $country ] : $country,
		'ships'   => isset( $shipping[ $country ] ),
		'zone'    => null,
		'methods' => array(),
	);
	if ( $out['ships'] && class_exists( 'WC_Shipping_Zones' ) ) {
		$zone = WC_Shipping_Zones::get_zone_matching_package(
			array(
				'destination' => array(
					'country'  => $country,
					'state'    => '',
					'postcode' => '',
				),
			)
		);
		if ( $zone ) {
			$out['zone'] = $zone->get_zone_name();
			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				$out['methods'][] = $method->get_title();
			}
		}
	}
	return $out;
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
	$ship = rankrush_agent_shipping_for( rankrush_agent_country( isset( $args['country'] ) ? $args['country'] : '' ) );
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
		$id = (int) url_to_postid( esc_url_raw( $args['url'] ) );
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
		'excerpt' => rankrush_agent_text( get_post_field( 'post_content', $page_id ), 800 ),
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
			'for_country'        => rankrush_agent_shipping_for( rankrush_agent_country( isset( $args['country'] ) ? $args['country'] : '' ) ),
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
			'excerpt'  => rankrush_agent_text( has_excerpt( $post ) ? $post->post_excerpt : $post->post_content, 300 ),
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
