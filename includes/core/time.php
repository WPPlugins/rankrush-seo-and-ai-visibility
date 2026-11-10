<?php
/**
 * Stored times shown on screen. Every table stores UTC ("Y-m-d H:i:s", or an
 * ISO string ending in Z / an offset); every screen shows the site's time
 * zone and date / time format.
 *
 *   rankrush_gmt_timestamp()   a stored UTC time as a Unix timestamp, or 0
 *   rankrush_local_datetime()  "10. studenoga 2026. 01:12", or ''
 *   rankrush_time_ago()        "3 hours ago", or '—'
 *   rankrush_admin_datetime()  "10. studenoga 2026. 01:12 (3 hours ago)", or '—'
 *   rankrush_days_ago()        the UTC day N days before today, as Y-m-d (the logs' day keys)
 *   rankrush_local_day()       a stored Y-m-d day in the site's date format
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A stored UTC time as a timestamp; 0 when there is none or it does not parse. */
function rankrush_gmt_timestamp( $gmt ) {
	$gmt = trim( (string) $gmt );
	if ( '' === $gmt || '0000-00-00 00:00:00' === $gmt ) {
		return 0;
	}
	$time = strtotime( $gmt . ( preg_match( '/(Z|[+-]\d\d:?\d\d)$/', $gmt ) ? '' : ' UTC' ) );
	return $time ? (int) $time : 0;
}

/** The site's date and time format, in its time zone; '' when there is no time. */
function rankrush_local_datetime( $gmt ) {
	$time = rankrush_gmt_timestamp( $gmt );
	return $time ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : '';
}

/** How long ago; '—' when there is no time. */
function rankrush_time_ago( $gmt ) {
	$time = rankrush_gmt_timestamp( $gmt );
	if ( ! $time ) {
		return '—';
	}
	/* translators: %s: a time span, e.g. "3 hours" */
	return sprintf( __( '%s ago', 'rankrush-seo-and-ai-visibility' ), human_time_diff( $time ) );
}

/** Both: the date and time, and how long ago. '—' when there is no time. */
function rankrush_admin_datetime( $gmt ) {
	$time = rankrush_gmt_timestamp( $gmt );
	if ( ! $time ) {
		return '—';
	}
	/* translators: 1: a date and time, 2: a time span, e.g. "3 hours" */
	return sprintf( __( '%1$s (%2$s ago)', 'rankrush-seo-and-ai-visibility' ), rankrush_local_datetime( $gmt ), human_time_diff( $time ) );
}

/** The UTC day $days before today (0 = today), Y-m-d: what every log keys its rows by. */
function rankrush_days_ago( $days ) {
	return gmdate( 'Y-m-d', strtotime( gmdate( 'Y-m-d' ) . ' -' . (int) $days . ' days' ) );
}

/** A stored Y-m-d day in the site's date format. A day has no time zone: shown as the UTC day it is. */
function rankrush_local_day( $day ) {
	$time = strtotime( (string) $day . ' 00:00:00 UTC' );
	return $time ? wp_date( get_option( 'date_format' ), $time, new DateTimeZone( 'UTC' ) ) : '';
}
