<?php
/**
 * What the agent tools read from the store: result limits, products as an agent sees them, categories,
 * shipping to a country. Read only, from what any visitor can see.
 *
 * Part of the agents module: the tools themselves are in tools.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function rankrush_agent_limit( $args, $default = 5 ) {
	$limit = isset( $args['limit'] ) ? (int) $args['limit'] : $default;
	return max( 1, min( RANKRUSH_AGENT_MAX_RESULTS, $limit ) );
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
		'summary'       => rankrush_html_to_text( strip_shortcodes( (string) ( $product->get_short_description() ? $product->get_short_description() : $product->get_description() ) ), 300 ),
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
	$out['description'] = rankrush_html_to_text( strip_shortcodes( (string) $product->get_description() ), 1500 );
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
 * @param string $country rankrush_country_code() code.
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

