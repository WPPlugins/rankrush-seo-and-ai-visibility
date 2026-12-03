# Plan: site files and site-wide signals (0.9.1 → 0.10.x)

Status: worked out against the code at 0.9.0, 2026-12-03. Origin: rankrush.ai moved to WordPress (2026-12-02), and
the move broke things the Actions plan depends on: `/llms.txt`, the IndexNow key file, the Organization `sameAs`, the
AI-crawler lines in robots.txt. They were patched in the rankrush.ai theme, but every client site needs the same
things. So they belong here, applied from what the app sends, the way `crawlers/registry` and `page-notes` already
work.

## The split

| Where | What |
|---|---|
| **Plugin** (this repo) | Serves and applies what the app sends: robots.txt rules, llms.txt, the Organization entity, the IndexNow key file, per-page noindex, redirects. Records 404s. |
| **App** (`rankrush`) | Decides the content (rules, llms.txt body, entity, which pages to noindex), sends the IndexNow pings (the plugin never calls out, rule 2), offers it all over MCP. |
| **Theme** (client's, e.g. `rankrush-web`) | Templates, copy, design, page-type schema (Product, SoftwareApplication, FAQPage, BlogPosting). Never prints robots.txt, llms.txt, Organization schema or meta tags the plugin owns. |

## Shared decisions (apply to every section)

- **Module shape** (CLAUDE.md): a folder under `includes/`, every file required from `core/bootstrap.php`, pure logic
  in `match.php` with `tests/php/<module>-test.php`, a `tests/wp/run.php` case per hook, route and screen, a feature in
  `GET /status`, a README section, routes under `rankrush/v1`.
- **Config pushes** are `POST`, `edit_others_posts`, whole-set replace, like `crawlers/registry`. Each push carries a
  `version` (the app's hash of what it sent, ≤ 40 chars). Every validation error is `400 rankrush_bad_<module>`; the
  code is contract.
- **One status read tells the app what to push.** `GET /status` gains `config: { robots, llms, entity, indexnow }`,
  each the stored `version` or `null`. The app's regular sync compares and pushes only what differs: one GET, not
  four, and no write when nothing changed.
- **Options.** One option per module, read only on the request that needs it (rule 3), autoload off. The exception is
  `entity` (read on every page): autoloaded, capped at 8 KB on push, so it can never grow. robots.txt and the root
  files are read on their own paths only.
- **Root files: one core helper.** sitemap, llms and IndexNow all ask "is this request this exact file at the site
  root?". `rankrush_is_sitemap_path()` moves to `core/request.php` as `rankrush_is_root_file( $request_path,
  $home_path, $file )` (pure, tested), and `sitemap/match.php` calls it (Reuse first, rule 1, in the llms PR).
- **"Who serves it": one core helper.** `rankrush_physical_file( $name )` in `core/site.php`: true when
  `get_home_path() . $name` exists, in which case the web server answers and WordPress never runs. robots, llms and
  IndexNow report it in `GET /status` so the app never claims a file is live when it is not.
- **Site-level changes in the change log.** The table's `object` column is `post|term`. Config pushes log as
  `object: 'site'`, `object_id: 0`, `object_type: robots|llms|entity|indexnow`, `field: 'config'`,
  `detail: <version>`. An older app reading `GET /changes` does not know `site`, so those rows are returned **only
  when the request asks `include=site`** (contract only grows, rule 7). No schema change: `site` fits `varchar(4)`.
- **Release.** 1 ships alone as 0.9.1. 2–4 land, then 0.10.0. 5–7 are 0.10.x. Version fields are bumped only in the
  release PR (header `Version`, `RANKRUSH_VERSION`, Stable tag, changelog line together).

## 1. Exact URL → object (fix, 0.9.1)

**Bug:** `rankrush_add_manual_redirect()` runs `url_to_postid()` on the target. For a URL a theme serves through its
own rewrite (rankrush.ai's rule pages `/resources/seo-rulebook/<rule>/`), that returns the parent page, and the
redirect lands on `/resources/seo-rulebook/` instead. Seen 2026-12-03 on `resources/ai-crawlers/gptbot`.

**It is not only redirects.** The same guess sits in five places: `redirects/targets.php:255` (manual target),
`redirects/rest.php:86` (merge source: a rewrite child would set the PARENT to draft), `core/site.php`
`rankrush_url_to_object()` (page notes, `seo/notes.php:178`), `agents/tools.php:220` and `seo/editor-box.php:275`.

**Fix, in core once:**

- `rankrush_url_to_post( $url )` in `core/site.php`: `url_to_postid()`, then keep the id only when
  `rankrush_path_key( get_permalink( $id ) ) === rankrush_path_key( $url )` (the static front page for the home key).
  0 otherwise.
- `rankrush_url_to_object()` uses it. The five callers above use one of the two; no bare `url_to_postid()` left in
  `includes/` (add the pattern to `check:structure`, naming the helper).
- `rankrush_add_manual_redirect()`: post, then term (`rankrush_url_to_term()` already checks the permalink), else
  `type: url`. A `url` target is followed by `rankrush_follow()` exactly as now.
- Pagination and feeds (`/page/2/`, `/feed/`) now resolve to nothing instead of the post. Check each caller wants
  that: redirects and merges do; the agents tool should say "not a page" rather than answer about the parent.

**Tests** (`tests/wp`): a rewrite rule serving `/<page>/<child>/` from a real page; a manual redirect to the child
stays `type: url` and lands on the child; a merge from the child is skipped `not_a_published_page` and the parent
stays published; page notes for the child are refused.

## 2. Per-page noindex (extend `seo/`, 0.10.0)

Unblocks the Actions card "shrink the indexable site", so it goes right after the fix.

**Built (branch `feat/noindex`), as below except:** all of it lives in one new file `seo/noindex.php`; "who hides
it" is `rankrush_noindex_source()` there instead of a key in `rankrush_inherited_seo()`; there is no
`noindex: 'partial'` status key, because `/status` already says `seo_plugin: 'other'` and the app derives it; a
`GET /seo/noindex` lists the hidden pages (≤ 5,000) so the app can check what is live; Yoast's own noindex flag is
logged in the change history too. Yoast and Rank Math hooks are untested here (no copy in Playground): check on a
site running each before tagging 0.10.0.

- **Meta** `_rankrush_noindex` (`'1'` or absent) in `seo/meta.php`, registered for REST like `_rankrush_title` on
  `rankrush_post_types()`, and as term meta on `rankrush_taxonomies()` in `seo/terms.php`. Added to the change log's
  watched fields (`changes/log.php` `$fields`), so every flip shows in the page history with who did it.
- **Applied** where the page's robots meta is built, mirroring `head.php`; the current object comes from
  `rankrush_current_value()` (same post / term / shop-page resolution as titles):
  - no SEO plugin: `wp_robots` → `noindex: true, follow: true`;
  - Yoast: `wpseo_robots_array`; Rank Math: `rank_math/frontend/robots`;
  - `other` (AIOSEO, SEOPress, TSF): `wp_robots` only, and `GET /status` says `noindex: 'partial'`, so the app can
    tell the owner to check that plugin's own setting. Never print a second robots tag.
- **Sitemaps**: WordPress's own via `wp_sitemaps_posts_query_args` (`meta_query` NOT EXISTS) and
  `wp_sitemaps_taxonomies_query_args`; Yoast via `wpseo_exclude_from_sitemap_by_post_ids` /
  `wpseo_exclude_from_sitemap_by_term_ids`; Rank Math via `rank_math/sitemap/entry` (return false). Sitemaps are not
  the hot path, so one meta query there is fine. Verify each hook name against current Yoast / Rank Math source first.
- **Bulk route** `POST /rankrush/v1/seo/noindex { urls: [..], noindex: bool }`, max 500, `edit_posts` plus
  `edit_post` / `edit_term` per object. Resolves each URL with `rankrush_url_to_object()` (section 1). Answers per
  URL `ok`, `not_found`, `not_this_site`, `home` (the front page and the posts page are refused, as redirects refuse
  the home page), `no_permission`. Writes with `update_post_meta()` / `delete_post_meta()`, which does not move the
  modified time (good: `<lastmod>` should not jump for a robots flip).
- **Inherited value**: `rankrush_inherited_seo()` also returns `noindex: bool` from `_yoast_wpseo_meta-robots-noindex`
  (`'1'`) or `rank_math_robots` (array containing `noindex`), so the box shows what the page prints today. The box
  gets a read-only "Hidden from search" line; switching stays in the app (rule 1).
- **Caches**: live on the next uncached render. README says so; the plugin purges nothing.
- Feature: `noindex`. Tests (`tests/wp`): meta registered for REST on page + product + term, robots tag on a
  noindexed page with no SEO plugin, sitemap without it, bulk route answers and skips, change-log row.

## 3. llms.txt (`llms/`, 0.10.0)

- `POST /rankrush/v1/llms { version, body, full? }`. `body` ≤ 200 KB, `full` ≤ 2 MB, valid UTF-8, no NUL. Two options
  (`rankrush_llms`, `rankrush_llms_full`) so `/llms.txt` never loads the full file. `body: ''` removes both. The
  plugin does not write the text: what goes in is the app's decision (rule 1). `GET` returns
  `{ version, updated_at, bytes, full_bytes, served_by }`, never the body (the app has it).
- **Served on `parse_request`** when `rankrush_is_root_file( path, home_path, 'llms.txt' | 'llms-full.txt' )`:
  `200 text/plain; charset=utf-8`, `X-Robots-Tag: noindex`, `Cache-Control: public, max-age=3600`, then `exit`. One
  string compare on every other request. Nothing pushed → falls through to WordPress's 404.
- `GET /status` `llms: { served_by: 'wordpress' | 'file' | 'subfolder' | 'none', version }`: `file` =
  `rankrush_physical_file( 'llms.txt' )`; `subfolder` = home is not at the domain root (`/blog`), where `/llms.txt`
  is out of WordPress's reach; `none` = nothing pushed.
- **Other plugins.** Yoast's llms.txt feature writes a physical file → reported as `file`, which is the truth (the
  owner switches Yoast's off). Rank Math serves it from PHP: ours answers first on `parse_request`; prove that order
  in `tests/wp` with a stub hooked where Rank Math hooks.
- Change-log `site` row on every push. Feature: `llms`.
- Open question unchanged: no local fallback generator (a business rule); revisit only if WordPress.org reviewers or
  users ask.

## 4. robots.txt rules (`robots/`, 0.10.0)

- `POST /rankrush/v1/robots { version, groups: [{ agents: [..], allow: [..], disallow: [..] }] }` replaces the set;
  `groups: []` removes it. At most 50 groups, 20 agents and 100 paths each. A path starts with `/` or `*`, may end
  with `$`, ≤ 200 chars, no whitespace or control characters (a newline would inject lines). Agent tokens are
  `[A-Za-z0-9._*-]{1,40}`.
- Tokens are checked against `rankrush_crawler_bots()`; an unknown one is kept and listed in the answer's
  `unknown_agents`. `GET` returns the stored set and the robots.txt as WordPress serves it now.
- **Applied** on `robots_txt`, priority 5 (WordPress's lines at 0, the sitemap line at 1), only when `$is_public`: a
  site that asks not to be indexed keeps WordPress's `Disallow: /` and nothing else. The pure
  `rankrush_robots_merge( $output, $groups )` in `robots/match.php`:
  - a pushed group whose agent set equals an existing group's (WordPress's own `User-agent: *`) adds its lines to that
    group: never a second `*` group (crawlers disagree on merging duplicates);
  - other groups go above the first `Sitemap:` line, so Sitemap lines stay last;
  - idempotent; tested on WordPress's default output, Yoast-edited output and an empty input.
- `GET /status` `robots: { served_by: 'wordpress' | 'file', version }` via `rankrush_physical_file( 'robots.txt' )`.
- Admin: the current rules, read-only, on RankRush › AI crawlers, with a warning when `served_by` is `file`.
- Change-log `site` row on every push. Feature: `robots`.

## 5. Organization entity (`entity/`, 0.10.x)

- `POST /rankrush/v1/entity { version, name, url, logo, description?, sameAs: [..], founder?, foundingDate?,
  address? }`. `sameAs` ≤ 20 https URLs; `url` must be this site; `logo` a URL of this site or an attachment id
  (`rankrush_bad_logo` otherwise); `foundingDate` `YYYY` or `YYYY-MM-DD`; `address` a PostalAddress with known keys
  only. Stored as the JSON-LD node, ≤ 8 KB, autoloaded (read on every page). `{}` removes it.
- One node `@id: <home>/#organization`, the id Yoast and Rank Math use too, so the theme's page schema and theirs
  point at one entity:
  - no SEO plugin / `other`: printed in `wp_head` on every public page as its own `application/ld+json`. Next to an
    `other` plugin's Organization it shares the `@id`, so consumers merge them;
  - Yoast: `wpseo_schema_organization` (merge our keys into its piece); when Yoast represents a Person there is no
    Organization piece, so add ours with `wpseo_schema_graph_pieces`;
  - Rank Math: `rank_math/json_ld`, merged into its `publisher` entity.
  Verify each filter's array shape in their current source first.
- `GET /status` `entity: { merged_into: 'yoast' | 'rankmath' | 'none', version }`.
- Feature: `entity`. Tests: printed once with no SEO plugin, valid JSON, right `@id`; logo and sameAs validation.

## 6. IndexNow key file (`indexnow/`, 0.10.x)

- `POST /rankrush/v1/indexnow { key }`: 8–128 of `[a-zA-Z0-9-]` (the IndexNow spec, not only hex). `key: ''` removes.
- Served at `/<key>.txt` on `parse_request`: a regex on the path first (`^[a-zA-Z0-9-]{8,128}\.txt$` at the root),
  the option read only on a match, so other requests pay one regex. `200 text/plain`, body = key,
  `X-Robots-Tag: noindex`. Root only: the key file's location limits which URLs may be submitted.
- `GET /status` `indexnow: { served_by, key_location }`, so the app builds `keyLocation` from what the site says.
- The plugin does **not** ping (rule 2). The app pings `api.indexnow.org` after its own publishes and after pulling
  `GET /changes`, all changed URLs of one pull in one request.
- Rank Math and Yoast Premium can run IndexNow with their own key: two keys on one host are fine.
- Feature: `indexnow`.

## 7. Not-found log (`notfound/`, 0.10.x)

- Table `{prefix}rankrush_not_found`: key `(day, path_hash)`, `path` (≤ 400, through `rankrush_request_path()`, no
  query string), `people`, `automated` (split by `rankrush_is_automated_ua()`), `internal` (hits whose referrer host
  is this site: a broken internal link, which wants a link fix rather than a redirect; the host is compared, never
  stored). `RANKRUSH_DB_VERSION` → `0.10.0`; the module checks `rankrush_db_at_least( '0.10.0' )`.
- Written on `template_redirect` priority 99: after redirect serving (1, exits) and WordPress's `redirect_canonical`
  guess (10), so only real 404s count. `is_404()`, the visitor-count skips (wp-admin, REST, cron, the site's team),
  `rankrush_log_full()` before, `rankrush_log_new_row()` after, a literal `INSERT … ON DUPLICATE KEY UPDATE`.
  `rankrush_log_notfound` switches it off. Cached 404s are not counted.
- `GET /rankrush/v1/not-found` (`rankrush_register_read_route()`, `rankrush_rest_not_ready(
  'rankrush_not_found_not_ready' )`), rows summed over `since`, most hits first.
- RankRush › Not found: `rankrush_admin_table()`, path / people / automated / internal / last seen, each row with
  "Redirect…" opening the Redirects screen with `?from=<path>` filling the form (small change in
  `redirects/admin.php`, read with `sanitize_text_field`). The screen says cached pages are not counted.
- readme.txt "Does it track my visitors?" lists it (path and daily counts only). Feature: `not_found`.

## App side (rankrush repo, not this plan's code)

- **Sync**: on connect and on the integration's regular sync, read `GET /status` `config` and push only the modules
  whose `version` differs, each gated on its feature.
- **Sources**: robots groups from the crawler policy (`_shared/integrations/bots.ts` purposes), llms.txt from the
  profile and its sitemap pages, the entity from the profile, one IndexNow key per profile (generated once, kept with
  the integration's credentials).
- **MCP `redirectsWrite`**: add, list and remove manual redirects (`POST /redirects/manual`, `DELETE /redirects/<id>`,
  both exist), with an optional Actions card id so the work is logged and tracked. Covers old addresses and retired
  pages; merges stay in `wpRevision redirect`.
- **Noindex**: the "shrink the indexable site" card calls `POST /seo/noindex` with its URL list.
- **IndexNow pings**: one batched POST per changes pull or publish.
- **Not-found rows**: a `notfound` entry in `providers/wordpress/feeds.ts` + a daily table (integrations spec: a new
  plugin log is a list entry + a migration) → redirect suggestions on "301 the old URLs" (external hits) and link
  fixes (internal hits).
- **Change log**: send `include=site` once the app handles `object: 'site'`.

## rankrush.ai after this ships

In `rankrush-web`: delete `inc/llms.php`, drop Organization from the home JSON-LD, push the entity (`sameAs`: X,
LinkedIn, Crunchbase, WordPress.org, Product Hunt, Trustpilot), the robots rules and the IndexNow key
(`8bb8ff6b6669ad510f8c646b35f23b15`, used before the move) from the app. Copy `_yoast_wpseo_meta-robots-noindex`
flags into `_rankrush_noindex` (one bulk call). Confirm no physical `robots.txt` or `llms.txt` is left in the web root
(`GET /status` says).

## Order and PRs

| # | PR | Release | Needs |
|---|---|---|---|
| 1 | Exact URL → object in core (+ structure check) | 0.9.1 | — |
| 2 | Per-page noindex | 0.10.0 | 1 |
| 3 | llms.txt + `rankrush_is_root_file()` + `rankrush_physical_file()` + status `config` + change-log `site` rows | 0.10.0 | — |
| 4 | robots.txt rules | 0.10.0 | 3 |
| 5 | Organization entity | 0.10.x | 3 |
| 6 | IndexNow key file | 0.10.x | 3 |
| 7 | Not-found log (table, DB 0.10.0) | 0.10.x | — |

Each PR: `check:structure`, `test`, `test:php`, `test:wp` (latest and WordPress 6.2 / PHP 7.4) green; its README
contract section; readme.txt description and changelog line. Each merge deploys to okusi-istre: check it there before
the release tag.

## Open questions

- `other` SEO plugins (AIOSEO, SEOPress): hand noindex and the entity to their filters too, or report `partial` and
  stop? Plan: report; add adapters only when a connected site needs them.
- Entity on every page or only the front page when no SEO plugin is active? Plan: every page (page schema references
  it by `@id`); the 8 KB cap keeps it cheap.
