<?php
/**
 * Plugin Name:       RankRush.ai - SEO and AI Visibility
 * Description:       SEO and GEO on every page: the title tag, meta description, slug and focus keywords, with live checks for Google and for AI answers.
 * Version:           0.5.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Rankrush Ltd
 * Author URI:        https://rankrush.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       rankrush-seo-and-ai-visibility
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RANKRUSH_VERSION', '0.5.0' );
define( 'RANKRUSH_FILE', __FILE__ );
define( 'RANKRUSH_DIR', plugin_dir_path( __FILE__ ) );
define( 'RANKRUSH_URL', plugin_dir_url( __FILE__ ) );

require_once RANKRUSH_DIR . 'includes/core/bootstrap.php';
