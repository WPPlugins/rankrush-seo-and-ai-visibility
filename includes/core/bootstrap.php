<?php
/**
 * Loads every module. One folder per module under includes/; a module owns
 * its hooks, its REST routes and its admin screen (see CLAUDE.md).
 *
 * core/ loads first and depends on nothing else: every helper two modules
 * share lives there. Modules then load in any order that keeps a file's
 * load-time constants defined before use; at run time they only call core/
 * and their own files, and talk to each other through rankrush_* actions.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Core: pure helpers first (tested in tests/php/core-test.php), then the WordPress-facing ones.
require_once RANKRUSH_DIR . 'includes/core/text.php';
require_once RANKRUSH_DIR . 'includes/core/request.php';
require_once RANKRUSH_DIR . 'includes/core/site.php';
require_once RANKRUSH_DIR . 'includes/core/state.php';
require_once RANKRUSH_DIR . 'includes/core/time.php';
require_once RANKRUSH_DIR . 'includes/core/schema.php';
require_once RANKRUSH_DIR . 'includes/core/counter.php';
require_once RANKRUSH_DIR . 'includes/core/rest.php';
require_once RANKRUSH_DIR . 'includes/core/admin-table.php';
require_once RANKRUSH_DIR . 'includes/core/status.php';

require_once RANKRUSH_DIR . 'includes/seo/meta.php';
require_once RANKRUSH_DIR . 'includes/seo/editor-box.php';
require_once RANKRUSH_DIR . 'includes/seo/head.php';
require_once RANKRUSH_DIR . 'includes/seo/notes.php';
require_once RANKRUSH_DIR . 'includes/revisions/revision.php';

require_once RANKRUSH_DIR . 'includes/redirects/store.php';
require_once RANKRUSH_DIR . 'includes/redirects/targets.php';
require_once RANKRUSH_DIR . 'includes/redirects/addresses.php';
require_once RANKRUSH_DIR . 'includes/redirects/serve.php';
require_once RANKRUSH_DIR . 'includes/redirects/rest.php';
require_once RANKRUSH_DIR . 'includes/redirects/admin.php';

require_once RANKRUSH_DIR . 'includes/seo/terms.php';
require_once RANKRUSH_DIR . 'includes/seo/terms-publish.php';
require_once RANKRUSH_DIR . 'includes/seo/terms-box.php';
require_once RANKRUSH_DIR . 'includes/seo/noindex.php';

require_once RANKRUSH_DIR . 'includes/crawlers/match.php';
require_once RANKRUSH_DIR . 'includes/crawlers/registry.php';
require_once RANKRUSH_DIR . 'includes/crawlers/store.php';
require_once RANKRUSH_DIR . 'includes/crawlers/log.php';
require_once RANKRUSH_DIR . 'includes/crawlers/rest.php';
require_once RANKRUSH_DIR . 'includes/crawlers/admin.php';

require_once RANKRUSH_DIR . 'includes/agents/query.php';
require_once RANKRUSH_DIR . 'includes/agents/store.php';
require_once RANKRUSH_DIR . 'includes/agents/catalog.php';
require_once RANKRUSH_DIR . 'includes/agents/tools.php';
require_once RANKRUSH_DIR . 'includes/agents/mcp.php';
require_once RANKRUSH_DIR . 'includes/agents/rest.php';
require_once RANKRUSH_DIR . 'includes/agents/admin.php';

require_once RANKRUSH_DIR . 'includes/searches/match.php';
require_once RANKRUSH_DIR . 'includes/searches/store.php';
require_once RANKRUSH_DIR . 'includes/searches/log.php';
require_once RANKRUSH_DIR . 'includes/searches/rest.php';
require_once RANKRUSH_DIR . 'includes/searches/admin.php';

require_once RANKRUSH_DIR . 'includes/referrals/match.php';
require_once RANKRUSH_DIR . 'includes/referrals/store.php';
require_once RANKRUSH_DIR . 'includes/referrals/beacon.php';
require_once RANKRUSH_DIR . 'includes/referrals/rest.php';
require_once RANKRUSH_DIR . 'includes/referrals/admin.php';

require_once RANKRUSH_DIR . 'includes/changes/match.php';
require_once RANKRUSH_DIR . 'includes/changes/store.php';
require_once RANKRUSH_DIR . 'includes/changes/log.php';
require_once RANKRUSH_DIR . 'includes/changes/box.php';
require_once RANKRUSH_DIR . 'includes/changes/rest.php';

require_once RANKRUSH_DIR . 'includes/sitemap/match.php';
require_once RANKRUSH_DIR . 'includes/sitemap/sitemap.php';
