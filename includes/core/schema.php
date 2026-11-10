<?php
/**
 * The plugin's own tables: one version for all of them, one installer.
 *
 * Tables are created and upgraded on plugins_loaded whenever the option
 * rankrush_db_version is below RANKRUSH_DB_VERSION, never on activation: the
 * plugin is updated by FTP on some sites, and activation hooks never fire then.
 *
 * A module that owns a table:
 *   - adds its installer to rankrush_install_schema(); the installer is safe to
 *     run twice and returns true only when its table really exists;
 *   - checks rankrush_db_at_least( <the version its table last changed in> )
 *     before touching the table, so one module's failed install never switches
 *     another module off.
 * Bump RANKRUSH_DB_VERSION with every table change.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_DB_VERSION = '0.7.0';

/** True when the installed schema is at least $version. */
function rankrush_db_at_least( $version ) {
	return version_compare( (string) get_option( 'rankrush_db_version', '0' ), $version, '>=' );
}

function rankrush_install_schema() {
	if ( rankrush_db_at_least( RANKRUSH_DB_VERSION ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	// Only call it done when every table is really there; otherwise the next request tries again.
	$installed = rankrush_install_redirects();
	$installed = rankrush_install_crawlers() && $installed;
	$installed = rankrush_install_agents() && $installed;
	$installed = rankrush_install_searches() && $installed;
	$installed = rankrush_install_referrals() && $installed;
	$installed = rankrush_install_changes() && $installed;
	if ( $installed ) {
		update_option( 'rankrush_db_version', RANKRUSH_DB_VERSION );
	}
}
add_action( 'plugins_loaded', 'rankrush_install_schema' );
