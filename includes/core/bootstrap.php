<?php
/**
 * Loads every module. One folder per module under includes/; a module owns
 * its hooks, its REST routes and its admin screen (see CLAUDE.md).
 *
 * Order matters only where a file uses another's constant while loading:
 * core first, then the modules as they were loaded before the folders.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once RANKRUSH_DIR . 'includes/core/schema.php';
require_once RANKRUSH_DIR . 'includes/core/status.php';

require_once RANKRUSH_DIR . 'includes/seo/meta.php';
require_once RANKRUSH_DIR . 'includes/seo/editor-box.php';
require_once RANKRUSH_DIR . 'includes/seo/head.php';
require_once RANKRUSH_DIR . 'includes/revisions/revision.php';
require_once RANKRUSH_DIR . 'includes/redirects/redirects.php';
require_once RANKRUSH_DIR . 'includes/redirects/admin.php';
require_once RANKRUSH_DIR . 'includes/seo/terms.php';

require_once RANKRUSH_DIR . 'includes/crawlers/match.php';
require_once RANKRUSH_DIR . 'includes/crawlers/registry.php';
require_once RANKRUSH_DIR . 'includes/crawlers/store.php';
require_once RANKRUSH_DIR . 'includes/crawlers/log.php';
require_once RANKRUSH_DIR . 'includes/crawlers/rest.php';
require_once RANKRUSH_DIR . 'includes/crawlers/admin.php';

require_once RANKRUSH_DIR . 'includes/agents/query.php';
require_once RANKRUSH_DIR . 'includes/agents/store.php';
require_once RANKRUSH_DIR . 'includes/agents/tools.php';
require_once RANKRUSH_DIR . 'includes/agents/mcp.php';
require_once RANKRUSH_DIR . 'includes/agents/rest.php';
require_once RANKRUSH_DIR . 'includes/agents/admin.php';
