<?php
/**
 * The pure half of crawler logging: whether an IP sits in a published range,
 * and the status class stored. Which bot a User-Agent names and the stored
 * path are shared with other modules: rankrush_ua_match() and
 * rankrush_request_path() in includes/core/request.php.
 *
 * No WordPress calls in this file, so tests/php/crawlers-test.php runs it
 * with plain PHP.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** What rankrush_crawler_verify() answers. Stored as is; `unknown` is a value, not NULL, because it is part of the row's key. */
const RANKRUSH_CRAWLER_NOT_VERIFIED = 0;
const RANKRUSH_CRAWLER_VERIFIED     = 1;
const RANKRUSH_CRAWLER_UNKNOWN      = 2;

/** The address in packed form, an IPv4-mapped IPv6 address as IPv4; false when it is not an IP. */
function rankrush_pack_ip( $ip ) {
	if ( false === filter_var( (string) $ip, FILTER_VALIDATE_IP ) ) {
		return false;
	}
	$packed = inet_pton( (string) $ip );
	if ( 16 === strlen( $packed ) && str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
		return substr( $packed, 12 );
	}
	return $packed;
}

/** True when $ip is inside $cidr ("192.0.2.0/24", "2001:db8::/32", or a single address). */
function rankrush_ip_in_cidr( $ip, $cidr ) {
	$parts = explode( '/', (string) $cidr, 2 );
	$addr  = rankrush_pack_ip( $ip );
	$net   = rankrush_pack_ip( $parts[0] );
	if ( false === $addr || false === $net || strlen( $addr ) !== strlen( $net ) ) {
		return false;
	}
	$max = strlen( $addr ) * 8;
	if ( isset( $parts[1] ) ) {
		if ( ! ctype_digit( $parts[1] ) || (int) $parts[1] > $max ) {
			return false;
		}
		$bits = (int) $parts[1];
	} else {
		$bits = $max;
	}
	$bytes = intdiv( $bits, 8 );
	if ( $bytes > 0 && substr( $addr, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
		return false;
	}
	$rest = $bits % 8;
	if ( 0 === $rest ) {
		return true;
	}
	$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
	return ( ord( $addr[ $bytes ] ) & $mask ) === ( ord( $net[ $bytes ] ) & $mask );
}

/**
 * Is the request really from the bot it claims to be?
 *
 * Unknown when the bot has no published ranges, or when the address is
 * private or reserved: the site sits behind a proxy or CDN and REMOTE_ADDR is
 * the proxy, not the bot.
 *
 * @param string $ip     The client address.
 * @param array  $ranges The bot's CIDR ranges.
 */
function rankrush_crawler_verify( $ip, $ranges ) {
	if ( empty( $ranges ) || false === filter_var( (string) $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
		return RANKRUSH_CRAWLER_UNKNOWN;
	}
	foreach ( (array) $ranges as $cidr ) {
		if ( rankrush_ip_in_cidr( $ip, $cidr ) ) {
			return RANKRUSH_CRAWLER_VERIFIED;
		}
	}
	return RANKRUSH_CRAWLER_NOT_VERIFIED;
}

/** 2 for 2xx, 3 for 3xx, and so on; 2 when no code was set. */
function rankrush_crawler_status_class( $code ) {
	$code = (int) $code;
	if ( $code < 100 || $code > 599 ) {
		return 2;
	}
	return intdiv( $code, 100 );
}
