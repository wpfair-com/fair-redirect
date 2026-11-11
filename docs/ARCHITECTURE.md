# Architecture

## What the plugin does

Fair Redirect redirects old URLs to new ones and shows which URLs on the site end in a 404 error, and which links in the content are broken. It creates redirects when a permalink changes, counts hits without storing personal data, and imports the redirects of the plugins listed in `docs/IMPORT-SOURCES.md`, offered right after activation. Free in the WordPress.org directory, no Pro version, no limits.

This file describes the target of V1 (milestone V1, issues #1 to #40). A part that is not built yet links its issue; the issue says what is done.

## Structure

| Path | Holds |
|---|---|
| `fair-redirect.php` | Plugin header, loads `build/build.php` and `src/`, admin menu, translations, activation; deactivation clears the cron events (`fair_redirect_deactivate()`), the next request after a reactivation plans them again |
| `uninstall.php` | Removes cron events, the capability, caches and the trace every time; the tables and the settings only when "Delete redirects" is on |
| `src/plugin.php` | Loads the classes and registers their hooks; runs without the build, so redirects work while the admin page is not built |
| `src/settings.php` | The settings option: defaults, schema, sanitizing, roles, preload (#15) |
| `src/system-info.php` | System information for support on the Settings tab and in Site Health, from the boilerplate (#115 there) |
| `src/schema.php` | Migration runner and migrations, ported from wpfair-com/boilerplate#62 (#4) |
| `src/class-redirect-store.php`, `src/class-error-store.php`, `src/class-stats-store.php` | All SQL of the plugin's tables, `$wpdb->prepare()` only (#4, #11, #12) |
| `src/class-path.php` | Normalises paths: relative to the home URL, decoded, one leading slash; hashes for the lookup |
| `src/class-conditions.php` | Condition types, sanitizing and checks (#8) |
| `src/class-matcher.php` | Finds the redirect for a path; no side effects, also used by the URL tester (#5, #14) |
| `src/class-redirector.php` | Front-end hook: match, send, hand 404s to the log (#5, #8) |
| `src/class-stats.php` | Hit counting per day and referring host, summaries, cleanup (#11) |
| `src/class-auto-redirects.php` | Redirects on permalink changes, trash and delete notices, undo (#9) |
| `assets/editor.js` | Block editor: shows the notices of #9 after a save; plain script without build |
| `assets/short-links.js`, `assets/short-links.css`, `src/class-editor-links.php` | Block editor: the Short link format button (search or create a short link, insert it with `rel`); admin bar New › Short link; plain script, texts translated in PHP (#59) |
| `src/class-error-log.php` | 404 logging, filters, cleanup, privacy text, suggestions (#12, #13): up to 3 posts, scored by the mean of slug similarity and the share of the URL's words in the post's slug; a word most candidates share does not count, below 50 is no suggestion (#113) |
| `src/class-trace.php` | Redirect trace: for 15 to 60 minutes records every redirect of the site (any plugin, theme, WordPress) with the code that called `wp_redirect()`; secrets in URLs masked, no IP addresses, database only |
| `src/class-health.php` | URL tester (trace) and health check: loops, chains, missing targets, expired schedules, hidden pages (#14) |
| `src/class-rotation.php` | Rotation of short links: chooses the target of a hit (by weight or in turn) and counts it; used by the Redirector after the match, so Matcher, URL tester and Check stay deterministic (#64) |
| `src/class-target-check.php` | Target check: asks external targets in batches of 10 whether they answer, on request or weekly when turned on (#60) |
| `src/class-link-scan.php` | Broken links: reads links and images of published content, ACF fields, blocks and options pages (#93) and custom menu links, keeps them current on save, checks internal links on the site and external ones only while the setting `check_external` is on (#89) |
| `src/rest/` | One `WP_REST_Controller` per resource under `fair-redirect/v1` (#6, #12, #14, #16, #17) |
| `src/import/` | Import framework and one source class per plugin (#17, #18 to #37) |
| `src/class-onboarding.php` | The import notice after activation: detection once on the next visit of the Plugins screen, one notice with one action, gone for good after import or "Not now" (#38) |
| `src/class-cli.php` | `wp fair-redirect` list, get, add, update, delete, enable, disable, test, check, import, export, 404, flush-cache (#39) |
| `src/patterns/` | Admin UI patterns from the boilerplate (list in `docs/DESIGN.md`); do not fork, backport instead |
| `routes/main/` | The admin page: tabs Overview, Redirects, 404 errors (`errors.tsx`), Broken links (`links.tsx`; both redirect through `redirect-drawer.tsx`), Short links, Tools (Trace redirects, Test URL, Health check, Import from plugins, Import from file, Export; one `SettingsGroup` each, links reach a group with `?tab=tools#<id>`), Settings (#3). `api.ts` holds the REST types and requests, one file per tab, `editor.tsx` the drawer for redirects and short links, `post-search.ts` the search of posts and pages shared by the editor and `redirect-drawer.tsx` (#113), `stats.tsx` the click chart, `qr.ts` and `qr-dialog.tsx` the QR code of a short link, `input.ts` the help while typing (pasted URLs become paths, the match type follows the source) |
| `routes/dev/` | The Development page, local only, never ships |
| `build/` | Generated by `pnpm build`, not in git |
| `languages/`, `bin/`, `tests/` | As in the boilerplate; PHPUnit in `tests/php/` |
| `docs/` | This file, `DESIGN.md`, `DEVELOPMENT.md` (build, local WordPress, tests, translations, release), `IMPORT-SOURCES.md` (where other plugins store their data, #1), `LINKING-CONCEPT.md` (proposal for link rewriting and keyword auto-linking, #66, not built) |

Class files live in the namespace `Fair\Redirect`; functions and hooks are prefixed `fair_redirect_`.

### How a route becomes a menu page

1. `package.json` lists the page IDs in `wpPlugin.pages`; `routes/main/package.json` maps the route to the page `fair-redirect`.
2. `pnpm build` runs `@wordpress/build`. It generates, per page, the slug `<page>-wp-admin`, a render callback `fair_redirect_<page>_wp_admin_render_page` and the hook `<page>-wp-admin_init`; `bin/patch-build.mts` then makes that PHP pass Plugin Check.
3. `fair_redirect_register_menu()` in the main file adds the top-level entry, one submenu entry per page and one per further tab (`&tab=redirects`). Pages missing from the build are skipped, not fatal. Every entry checks `fair_redirect_manage`.
4. The route's `stage` renders `PluginPage` (`src/patterns/core.tsx`): header, tabs, content, save bar. The active tab lives in the URL.
5. Strings in the route go through `@wordpress/i18n`; the main file gives every route module the plugin's text domain and the bundled JSON translations.

### Packages at runtime

Most `@wordpress/*` packages are not bundled: the page uses the copy inside WordPress (`components`, `data`, `element`, `i18n`, `notices`, `theme`, `api-fetch`). `dataviews`, `ui`, `admin-ui` and `icons` are bundled. WordPress 7.0 ships older versions of the external ones, so an export can be missing there; open the page on 7.0 after every `@wordpress/*` major.

## Data

| Name | Type | Content | Removed on uninstall |
|---|---|---|---|
| `{prefix}fair_redirect` | table | one row per redirect or short link, see below | only with "Delete redirects" |
| `{prefix}fair_redirect_404` | table | one row per URL that ended in a 404: `url`, `url_hash` (unique), `hits`, `first_seen`, `last_seen`, `referrer`, `agent`, `status` (open, ignored, fixed), `redirect_id`, `imported_hits` (hits an import brought in, so a second import does not count them again). URLs at most 500 characters, query values that look like credentials masked, referrer without query; above its row limit plus 10 % a new URL is not added (checked in the insert itself), known URLs still count up until the daily cleanup | only with "Delete redirects" |
| `{prefix}fair_redirect_stats` | table | per redirect and UTC day: `hits`, `mobile`, `bots`; primary key `(redirect_id, day)` | only with "Delete redirects" |
| `{prefix}fair_redirect_referrers` | table | per redirect and referring host: `hits`, `last_seen`; at most 100 hosts per redirect, more count as `other` | only with "Delete redirects" |
| `{prefix}fair_redirect_breakdown` | table | per redirect, UTC day, `dimension` (device, browser, country) and `value`: `hits`; device type and browser family come from the user agent, which is not kept; country only from the source chosen in the settings, else `unknown`; cleaned with the statistics retention (#65) | only with "Delete redirects" |
| `{prefix}fair_redirect_rotation` | table | per rotating short link and target (`slot` 0 is its own target): `hits`; slot 999 is the counter of "in turn", advanced with `LAST_INSERT_ID()` so parallel requests never get the same number (#64) | only with "Delete redirects" |
| `{prefix}fair_redirect_links` | table | one row per post or custom menu link and URL it links to: `object_type` (post, menu), `object_id`, `url` (absolute, without fragment), `url_hash`, `internal`, `kind` (link, image), `place` (ACF field or block, '' for the content, #93), `status` (HTTP status, 1 no answer, 2 skipped, 0 not checked), `location` (where an internal redirect leads), `checked`, `seen` (last scan or save), `ignored`; at most 500 links per post; a found link is public content, no visitor data (#89) | always: the next scan finds them again |
| `{prefix}fair_redirect_trace` | table | the last 200 traced redirects as JSON, one row each (no lost entries under parallel requests), removed after 7 days | always |
| `fair_redirect_settings` | option | settings of #15, defaults in `src/settings.php` | only with "Delete redirects" |
| `fair_redirect_db_version` | option, autoloaded | schema version (`src/schema.php`) | yes |
| `fair_redirect_patterns` | option, autoloaded up to 100 KB | the lookup cache, rebuilt on every change: number of exact redirects with a filter of their hashes (up to 10,000), and per wildcard or regex redirect its ID, compiled regex, literal prefix and flags, indexed by first path segment | yes |
| `fair_redirect_onboarding` | option | detected import sources and whether the notice was dismissed (#38) | yes |
| `fair_redirect_dismissed` | option | import sources whose "still redirects" warning was closed; a new import of the source opens it again | yes |
| `fair_redirect_manage` | capability | given to administrators on activation, to further roles in the settings | yes |
| `fair_redirect_trace` | option, autoloaded | while a trace runs: until, started, user; so the check costs no query | yes |
| `fair_redirect_health` | transient | last result of the check, cleared when redirects or content change | yes |
| `fair_redirect_daily` | cron event | cleanup of the 404 log and old statistics | yes |
| `fair_redirect_link_scan` | option | state of the current or last link scan: phase, start, end, cursor, whether external links are checked, whether the site could not reach itself (#89) | yes |
| `fair_redirect_link_check` | option | secret of the link check's own requests and until when it is valid, 10 minutes after its last use (#89) | yes |
| `fair_redirect_link_scan` | cron event, weekly | only while the setting "Scan links every week" is on; a new scan, with external links only while "Also check links to other sites" is on, `fair_redirect_link_scan_more` continues it after 25 seconds | yes |
| `fair_redirect_target_check` | cron event, weekly | only while the setting "Check external targets every week" is on; `fair_redirect_target_check_more` continues a run that did not finish in 25 seconds | yes |

Columns of `{prefix}fair_redirect`: `id`, `source` (path with leading slash, or pattern), `source_hash` (md5 of the normalised source, indexed), `match_type` (exact, wildcard, regex), `ignore_case`, `ignore_slash`, `query_mode` (pass, ignore, exact), `target_type` (url, post, term, none), `target`, `target_id`, `status_code` (301, 302, 303, 307, 308, 410, 451), `conditions` (JSON, #8), `group_name`, `note`, `enabled`, `position`, `starts_at`, `ends_at` (UTC), `max_hits` (0 = no limit), `fallback` (URL after the end, #61), `target_status` and `target_checked` (answer of an external target and when, #60), `rotation` (JSON: mode, weight of the own target, further targets with weights, short links only, #64), `hits`, `last_hit`, `origin` (manual, auto, `import:<source>`, `import-file`), `kind` (redirect, short), `nofollow`, `created_by`, `created_at`, `updated_at`.

Nothing personal is stored: no IP addresses, no cookies. The 404 log keeps the last referrer and user agent only when the settings allow it, and is cleaned by age and by a row limit.

### Migrations

`src/schema.php` runs the migrations a site is missing on activation and on `init`; the version option is autoloaded, so the check costs no query. A step that fails keeps the previous version and runs again on a later request. Version 1 creates all tables. Every table change adds a version, since test sites already ran version 1 (version 2: #61, version 3: #60, version 4: #64, version 5: #65, version 6: #89, version 7: #93). A later schema change adds a version with the full new definition for `dbDelta()` and a data step that is safe to run twice. Multisite: network activation installs on every site, a new site gets the tables when it is created (#4).

## Entry points

- Admin page `admin.php?page=fair-redirect-wp-admin` with the tabs Overview, Redirects, 404 errors, Broken links, Short links, Tools, Settings; capability `fair_redirect_manage`, the Settings tab `manage_options` (it saves through `/wp/v2/settings`).
- Notices on the Plugins screen only: the import offer after activation (#38). In the editors: the undo notice after an automatic redirect (#9).
- REST under `fair-redirect/v1`, every route with a `permission_callback` on `fair_redirect_manage`, nonce from `apiFetch`:
  - `redirects`, `redirects/<id>`, `redirects/<id>/stats`, `redirects/batch` (#6, #11)
  - `404s` (list; DELETE clears the log only with `all=true`, or the entries of one `status`, and otherwise answers 400, because WordPress drops the trailing slash of `404s/` and a delete with an empty ID lands here, #115), `404s/<id>`, `404s/batch` (ignore, reopen, delete, redirect to one target), `404s/<id>/suggestions` (#12, #13)
  - `test` (URL tester), `health`, `health/<id>/shorten`, `overview` (#11, #14); `stats` (DELETE, every statistic, only with `all=true`, #115)
  - `conditions` (condition types for the editor, #8)
  - `import/sources`, `import/<source>` (dry run with every item, and run), `import/<source>/items` (the items the user chose), `import/file`, `export` (#16, #17)
  - `links` (links with a problem, numbers, state of the scan), `links/scan` (start or continue, 15 seconds per request), `links/batch` (ignore, open, check again, redirect to one target), `links/<id>/suggestions` (#89)
  - `trace` (state and log, start, stop), `trace/log` (clear); `manage_options`, not `fair_redirect_manage`: the trace sees every user's requests
  - `system-info` (GET, the system information as text); `manage_options`, like the Settings tab that shows it
- Settings through the core route `/wp/v2/settings` (field `fair_redirect_settings`). The Settings tab ends with the system information and then the danger zone: "Delete redirects when the plugin is deleted" (turning it on asks for a typed word, turning it off asks nothing), clear the 404 log, delete all statistics.
- System information for support on the Settings tab (`src/system-info.php`): plugin, schema, WordPress and PHP versions, multisite, language, theme, active plugins, settings (switches, numbers and fixed choices as they are, free text such as the paths to leave out, the prefix and the roles only as set or empty), then Fair Redirect's own lines: number of redirects, short links, 404 log entries and found links, state of the link scan, trace on or off, and the next run of the weekly link scan, the weekly target check and the daily cleanup. Each build reads the plugin's three main tables once (`COUNT(*)` of the 404 log and of the found links, one `GROUP BY kind` over the redirects, whose `kind` has no index), so it is built only on demand: the Settings tab fetches it from `fair-redirect/v1/system-info` (GET, `manage_options`) when it opens, and Site Health → Info shows the plugin's lines (all but WordPress, PHP, multisite, language, theme and plugins) through `debug_information`. No other admin view pays for it. No URL, no site address, no user data.
- WP-CLI `wp fair-redirect` (#39).
- Hooks for other code: `fair_redirect_matched` (filter, change or cancel a redirect before it is sent), `fair_redirect_hit` and `fair_redirect_404` (actions), `fair_redirect_redirects_changed` (action, for page caches), `fair_redirect_protected_paths` (filter, paths never redirected), `fair_redirect_country_header` (filter, the server variable with the visitor's country), `fair_redirect_import_sources` (filter, add an import source), `fair_redirect_system_info` (filter, lines of the system information, label => value), `fair_redirect_migration_failed` (action). Names are final once released.

## Request flow

1. `Redirector::handle()` runs on `template_redirect` at priority 1 (before `redirect_canonical()`) for front-end GET and HEAD requests only. Admin, login, REST, cron, AJAX, XML-RPC and the paths of `fair_redirect_protected_paths` (`/wp-admin`, `/wp-login.php`, `/wp-json`, `/xmlrpc.php`, `/wp-cron.php`, `/wp-content`, `/wp-includes`) never redirect. So a redirect from such a path is refused when it is saved (REST, import, CLI: `Redirect_Store::protected_root()`; a pattern only when its literal start already lies below one, so `^/(.*)$` stays possible), the URL tester reports the path as `protected`, the Check lists a redirect saved from one earlier (problem `protected`), and the 404 log and Broken links offer no "Redirect" for it (`redirectable`, #105).
2. The path is normalised (relative to the home URL, decoded, one leading slash). The cache `fair_redirect_patterns` is read (autoloaded while it is at most 100 KB).
3. Exact redirects: the four hashes of the path (case and trailing slash) are looked up in the filter of the cache, the sorted first 8 characters of every stored hash. No hit: no query. A hit, or more than 10,000 exact redirects (no filter): one indexed query on `source_hash`. Candidates are checked against date window, query mode and conditions.
4. Wildcard and regex redirects: only those under the first path segment of the request plus those whose source requires no segment, in `position` order; a literal prefix of the source (ASCII only) is compared before the regex runs. A path beyond ASCII tries every pattern, because Unicode case folding (`ſ`, the Kelvin sign) can match letters the ASCII index would rule out. A match loads its row by primary key.
5. A match passes the filter `fair_redirect_matched`, fires `fair_redirect_hit` (statistics: the redirect's counter, one `INSERT … ON DUPLICATE KEY UPDATE` on the daily row, one on the referring host) and sends the status code with `X-Redirect-By: Fair Redirect`. 410 and 451 have no target: the theme's 404 template is shown with that status.
6. WordPress has resolved the request before `template_redirect`, so the condition "only when the page does not exist" is decided in the same pass. A 404 without a match is checked again at the end of `template_redirect`: WordPress redirects some 404s itself after priority 1 (old slugs, guessed permalinks, `/admin`, `/login`), and so may other plugins. Only a request still ending in a 404 fires `fair_redirect_404`, and the 404 log records the URL (#12).

A page view without a redirect costs no query (up to 10,000 exact redirects), a redirect one or two, plus the statistics writes when it fires or one write when a 404 is logged.

### Speed

Measured with `bin/bench.php` (local Docker, PHP 8.2, MariaDB 10.11; averages of 300 lookups, in microseconds; `docs/DEVELOPMENT.md`). "No redirect" is a page view without a redirect, the case of almost every page view.

| Exact | Patterns | No redirect, before | No redirect, after | Exact hit | Last pattern hit | Cache |
|---|---|---|---|---|---|---|
| 0 | 0 | 1.6 | 1.9 | – | – | 0.1 KB |
| 100 | 0 | 107 | 3.7 | 117 | – | 0.9 KB |
| 10,000 | 0 | 97 | 5.7 | 112 | – | 78 KB |
| 100,000 | 0 | 101 | 90 | 110 | – | 0.1 KB |
| 0 | 100 | 81 | 16 | – | 107 | 13 KB |
| 10,000 | 100 | 164 | 20 | 138 | 126 | 91 KB |
| 0 | 1,000 | 829 | 154 | – | 299 | 138 KB, not autoloaded |
| 0 | 10,000 | 48,820 | 1,482 | – | 2,069 | 1.4 MB, not autoloaded |
| 100,000 | 10,000 | 53,978 | 1,640 | 1,715 | 1,758 | 1.4 MB, not autoloaded |

"Before" is the cache with full rows, every pattern tried in turn (4.4 MB autoloaded with 10,000 patterns). What changed: the hash filter takes the query off page views without a redirect; the segment index and the literal prefix keep the regex engine to the few patterns that can match (above about 4,000 regexes PHP's compiled-pattern cache overflows, which made 10,000 patterns cost 49 ms); and the cache holds only what the match needs, because WordPress unserializes it on every page view. What remains with many patterns is that unserialize, about 0.15 µs per pattern. Sites with thousands of patterns are better served by rules in the web server (#45).

The statistics of a redirect that fires add up to five writes (counter, daily row, referring host, one row each for device type, browser and country in one statement, and the target of a rotating short link), see Stats::record().

## Import

`src/import/class-source.php` is the base class; `src/import/sources/` holds one class per source plugin, each with `detect()` (cheap count) and `read()` (normalised redirects, skip items with a reason, or several redirects for one row), and `detect_404()`/`read_404()` where the plugin logs 404s. `class-importer.php` registers every class in that folder, runs dry runs and batches, and undoes an import by origin; `class-exporter.php` writes CSV, JSON, .htaccess and Nginx, for all redirects or the chosen ones (see Server export below). The import is read-only towards the other plugin, runs in batches through REST, skips what already exists (same normalised source and match type) and marks rows with `origin = import:<source>`, so one import can be undone as a whole. After an import, a source whose plugin is still active and still has redirects is named in the result and, until it is turned off, on the Overview (`Importer::still_active()`, `overview` route): it may answer first, as Rank Math does on `wp`, before Fair Redirect on `template_redirect`. The notice says where to turn its redirects off (`Source::turn_off()`); the import never does it. Rank Math counts as active only with its module Redirections on; for other plugins users close the warning once they turned the redirects off (`fair_redirect_dismissed`). `docs/IMPORT-SOURCES.md` lists the formats; the onboarding notice (#38) runs the detection once after activation and caches the result in `fair_redirect_onboarding`.

## Server export

The Redirects list (bulk action "Export for the web server"), the Tools tab (all redirects), `wp fair-redirect export --format=htaccess|nginx --ids=…` and `GET export?format=…&ids[]=…` write rules that answer like Fair Redirect: same match, status code and target with the same query string (#45).

- **Order:** exact redirects first, then wildcard and regex, each by position, as the matcher; the first matching rule wins in both servers.
- **Path:** tested decoded, with the folder of the site: Apache on `%{REQUEST_URI}` in a `RewriteCond` (captures `%1` … `%9`), Nginx with `if ($uri ~ …)` on the server level, where `return` ends the request before any location. Exact and wildcard sources are quoted (`/?` when the trailing slash is ignored); a regex keeps its own pattern, with the folder added after `^/`. Ignore case: `[NC]` and `(?i)`.
- **Query string:** arguments of the source must be there in any order, each as the last one with its key, because the matcher reads the query with `parse_str()` (lookaheads on `QUERY_STRING`, or for Nginx on `"$uri?$args"`, set once at the top); Exact allows no other keys. Ignore and Exact drop the visitor's query (`QSD`), Pass on appends it; with a fragment in the target the query goes before it.
- **Target:** absolute and cleaned like `wp_redirect()`. In Apache a literal `%` is written `\%`, so it cannot read as a back-reference. 410 is `[G]` and `return 410`, 451 `[R=451]` and `return 451`; the server shows its own error page, not the theme's.
- **Left out, with the reason in the file and the dialog:** turned off; conditions; start or end date; a target that is not published; Pass on with a query string in the source or the target (Fair Redirect leaves those arguments out, a server cannot); a regex that tests the query string; a capture that could change the host; for Nginx a regex with Exact; on a site in a folder a regex that does not start with `^/`; a list argument (`a[]=1`) in the source.
- **Differences that remain:** a captured "ü" or space is sent as UTF-8 by the servers and encoded by Fair Redirect, the same URL for browsers; ignore case folds only ASCII letters in the servers; query values are compared in their RFC 3986 form, so `a+b` in a request does not match `a b` in a source.

`tests/server/check.sh` (and `check.sh /sub` for a site in a folder) runs the rules of 28 cases in `httpd:2.4` and `nginx:1.27` and compares 69 URLs with Fair Redirect's own answers (`docs/DEVELOPMENT.md`).

## Broken links

The scan of #89 runs in steps through REST (15 seconds each) or the weekly event (25 seconds, then `fair_redirect_link_scan_more`): published posts of every public post type but attachments, then custom menu links, then removing links of content the scan did not see, then the check. Its state is one option, so the admin page and the event continue the same scan.

- **Read:** `href` of `a` and `src` of `img` in the stored content, through `WP_HTML_Tag_Processor`. Relative links are made absolute against the post's permalink, the fragment is dropped; mail, phone, script and data links, placeholders, the admin and the login are left out. Content that a shortcode, a dynamic block or a widget prints is not read.
- **ACF (#93):** the post's meta keys `K` whose `_K` holds an ACF field key (`field_…`), so Flexible Content, Repeater and Group sub fields count at any depth and other plugins' meta does not; it works without ACF being active. HTML values go through the same parser, a URL or path on its own is taken as it is, a Link field by its `url`. ACF blocks: the same values in the `data` attribute of `acf/…` blocks. Options pages: the `options_…` options with their `_options_…` field key, and the same for every options page registered with its own storage ID (`post_id` => `options2`), as one source "ACF options", read once per scan and when ACF saves an options page. `acf/save_post` also rescans a post, because `acf_form()` saves fields without `save_post`. `place` keeps the field (meta key or block and field); the list shows the field's ACF label with it when ACF is active. Image fields store an attachment ID and are not read.
- **Current:** saving, unpublishing, trashing or deleting a post or a menu link replaces its rows right away (only on a site that was scanned once); a new link takes the answer another link to the same URL already has. A changed redirect marks internal links that did not work for the next check.
- **Internal links** are checked on the site, each URL once: a redirect of Fair Redirect as the URL tester follows it; a file in the WordPress or content folder; a published, public post or a term archive at exactly its permalink. What is left (archives, page numbers, private posts, other plugins' redirects, WordPress's canonical redirects) is asked from the site itself through `wp_safe_remote_head()`: only on the home URL's host and port (another port of the same host, or a URL with a user, is never asked; an http link on an https site is asked as it is, without the secret, so its redirect shows), without following redirects, with the header `X-Fair-Redirect-Check` holding a random secret that expires 10 minutes after its last use (option `fair_redirect_link_check`). The Redirector answers such a request without counting a hit, moving a rotation or logging a 404; it reads the option only when the header is there. When the site cannot reach itself (no loopback, password protection), the scan stops asking it and decides with `Health::exists()`; the list says so.
- **External links** use the request of the target check (#60): `HEAD`, `GET` when refused, 5 seconds, no redirects followed, one at a time, each URL once per scan however many posts link it. Only while the setting "Also check links to other sites" (`check_external`, off by default) is on, then on every scan, by hand or weekly.
- **Listed:** no answer, 404, 410, 451 and 5xx as broken; an internal 3xx as a redirect with the URL it leads to; an external 3xx works, and so does an internal 3xx below the short-link prefix (`/go/…`): the site's own short links redirect by design (`Link_Scan::problem()` with the URL; the REST list leaves them out). Ignoring a link ignores every link to its URL. "Redirect" creates one exact redirect per internal URL outside the protected paths (a missing upload under `/wp-content` cannot be redirected, #105), which also closes its 404 log entry (`fair_redirect_created`), and checks the links again, so the link moves from broken to redirect.
- **Shown:** the tab opens on open, broken links; links that pass a redirect sit under the filter "Problem: Passes a redirect". The Overview counts the same open, broken links (`Link_Scan::open_count()`). Whether a scan checks links to other sites is the setting `check_external` in Settings, Weekly checks; the tab has no checkbox for it, and while it is off and links to other sites wait, a line says so with "Change in settings" (jumps to `#weekly-checks`). REST `links/scan` reads the setting and takes no `external` argument.

## Decisions

- 2026-11-03: Slug `fair-redirect`, display name Fair Redirect, as decided in Notion on 02.11. and confirmed by Chris. #41. On 2026-11-09 the repository was renamed from `fair-redirects` to `fair-redirect` to match the slug; GitHub forwards the old URLs.
- 2026-11-03: The feature set of the earlier prototype (`_archiv/fair-plugins-test/fair-redirects`) is rebuilt on the boilerplate, not copied. Minimum PHP 8.2 and WordPress 7.0 instead of 7.4 and 6.2.
- 2026-11-03: Own tables instead of posts or options: one indexed lookup per page view, regardless of the number of redirects. Pattern redirects in an autoloaded option, so they cost no query.
- 2026-11-04: The lookup cache holds a filter of the exact hashes and compiled, indexed patterns (#46). A page view without a redirect costs no query; the cache is autoloaded only up to 100 KB, so thousands of patterns do not weigh on admin, REST and cron requests.
- 2026-11-03: The 404 log has one row per URL with a counter, not one row per hit, so a scan cannot fill the database.
- 2026-11-03: No IP addresses, no cookies, statistics aggregated per day. No consent banner needed.
- 2026-11-03: Importing never changes or deletes the other plugin's data. Some plugins delete their data when they are deleted (`docs/IMPORT-SOURCES.md`), so the notice tells users to import first.
- 2026-11-03: Uninstall removes everything by default; "Keep redirects when the plugin is deleted" is a setting (`.wpfair/.claude/rules/core.md`). The prototype kept data by default. Superseded on 2026-11-05.
- 2026-11-05: Deleting the plugin keeps redirects, 404 log, statistics and settings; "Delete redirects when the plugin is deleted" (`delete_data`, off) removes them. Chris turned the default around for every wpfair plugin (wpfair-com/conventions#41): deleting data needs the user's explicit choice.
- 2026-11-10: The switch sits in the danger zone, the last block of the Settings tab, and turning it on asks in a dialog with a typed word, as in the boilerplate (#130 there, `.wpfair/.claude/rules/design.md`). Its label stays "Delete redirects …" until the wording is decided. Unlike the boilerplate, which embeds the system information in every load of the admin page, Fair Redirect fetches it through REST when the Settings tab opens: its counts read whole tables (the 404 log up to `log_max` rows, the found links without a limit).
- 2026-11-03: Top-level admin menu as in the boilerplate, not Tools › Redirects like the prototype.
- 2026-11-03: Six tabs at most (design.md): troubleshooting (trace, URL tester, check) and import and export share the Tools tab. A running trace shows a header badge and a banner on the Overview, like any mode that changes behaviour.
- 2026-11-03: The redirect trace stores entries in its own table, never in a file: nothing of it can be fetched from outside, and uninstall removes it. Fragments, passwords in URLs, credential-like arguments (also inside return URLs) and long random values are masked; it is for administrators only.
- 2026-11-03: Anonymous visitors write to the 404 log and the referrer table, so both have limits that hold between the daily cleanups (row limit at write time, 100 hosts per redirect).
- 2026-11-03: Paths are decoded once, when they come in (request, input, import). Stored sources and 404 URLs are read with `Path::stored()` and never decoded again; code that matches a stored path like a request encodes it with `Path::encode()` first.
- 2026-11-03: Automatic redirects target the post or term, not its URL, and carry the condition "only when the page does not exist": later renames need no new redirect, no chain appears, and new content at the old URL is never hidden.
- 2026-11-04: The server export writes only rules that answer exactly like Fair Redirect; everything else is left out with its reason and, where there is one, the setting that makes it exportable (#45).
- 2026-11-04: The country condition reads only the one source chosen in the settings (`country_source`: Cloudflare, CloudFront, Vercel, App Engine or the server's GeoIP module); none by default. A visitor can send any of these headers, so only a source the host overwrites on every request is trusted, and the settings show which ones the current request carries. No IP lookup and no external service, unlike Pretty Links, which sends the IP to a geolocation service. Time of day and weekday use the site's time zone. #63.
- 2026-11-04: A redirect can end after a number of hits (`max_hits`) as well as on a date, and send visitors to a fallback URL after the end (`Redirect_Store::ended()`, #61). The limit reads the hit counter Stats keeps, so parallel requests can overshoot it by a few; no lock on the hot path. A 410 or 451 goes to its fallback with 302. Before the start nothing applies, the fallback neither. With statistics off the counter still moves for redirects with a limit; deleting the statistics turns a used-up limit into an end date and keeps what is left of a running one. The Check still finds loops through fallbacks, but offers no shortening for an ended redirect. Migration 2 adds the columns, because a test site already ran version 1.
- 2026-11-04: QR codes of short links are made in the browser (`routes/main/qr.ts`, library `uqr`, MIT, bundled), never on the server: no public endpoint that anyone can call to make images, no PHP library, no external service. Error correction H for print. #62.
- 2026-11-04: External targets are checked only on request or, when the user turns it on, once a week (`core.md`: no external calls without opt-in). HEAD, GET when HEAD is refused, 5 seconds each, no redirects followed (a 3xx shows the target is alive and keeps one target under 10 seconds), at most 1 KB of body, protocol-relative targets over HTTPS, through `wp_safe_remote_*()`; no new target starts after a deadline (15 seconds per REST batch, 25 per cron run), and an answer is stored only if the target did not change meanwhile; local, private and pattern targets are skipped, a domain that does not resolve counts as no answer. 404, 410, 5xx and no answer count as failing; 401, 403 and 429 do not, because shops answer bots that way. The start of a manual check comes from the server, so a browser clock cannot keep targets due. #60.
- 2026-11-04: The Short link button of the block editor is a plain script like `assets/editor.js`, not a build route: it needs only the editor's own packages, and its texts come translated through `wp_localize_script()`. It inserts a core link (`core/link`) with `rel="nofollow sponsored"` as the settings say, so the post keeps working without the plugin. Only users with `fair_redirect_manage` get it. #59.
- 2026-11-04: Rotation chooses per hit, without a cookie, so no consent is needed; a visitor who clicks again may land on another target. It is for short links only, applies before the filter `fair_redirect_matched`, not after the end (the fallback wins), and the server export leaves it out. #64.
- 2026-11-04: Hits by device type, browser family and country are daily counts, like the other statistics: no row per click, no IP address, no user agent kept (Pretty Links keeps all three per click). One multi-row statement per hit. #65.
- 2026-11-11: Redirects from the protected paths (`/wp-content` and the others of `fair_redirect_protected_paths`) are refused when saved instead of being stored and never applied (#105, Chris). Redirecting missing uploads would only work where the web server hands missing files to WordPress (Apache's default rules do, many Nginx setups do not); it stays open for later.
- 2026-11-09: Broken links are found by a scan of the stored content, shown on the 404 errors tab next to the log and fixed through the same redirect drawer (#89). Internal and external links in V1; external ones only on request or weekly when turned on (`core.md`: no external calls without opt-in). Internal links are decided on the site where it can answer for sure, and asked from the site itself otherwise, so a scan of a large site needs few requests. The table is derived data and is dropped on uninstall.
- 2026-11-10: One tab per main function, ordered by how much people search for it (conventions #60): Overview, Redirects, 404 errors, Broken links, Short links, Tools, Settings, each with its submenu entry. Broken links leave the 404 errors tab; the two still share the redirect drawer. Supersedes the six-tab limit of 2026-11-03 and the placement of 2026-11-09.
- 2026-11-10: Broken links after André's visual review (#110): the list and the Overview count only broken links; an internal link that passes a redirect is a filter, not an open problem, so a link fixed with "Redirect" leaves the list. Own short links are no problem at all. Short links imported with a path outside the prefix still count as redirects: telling them apart would need the scan to store which redirect answered (left for Chris).
- 2026-11-10: "Also check links to other sites" is a setting (`check_external`, off), not a checkbox next to "Scan links" (André, check of the visual review): one choice for scans by hand and the weekly scan, which until now always checked them. `core.md`: still no external calls without opt-in.
- 2026-11-10: The Tools tab is laid out like Settings (André, visual review, #116): narrow width and one `SettingsGroup` per tool, so the contents list appears by itself; no section headings. The trace table stays in the narrow column too (at 1440 px the full width would add only about 140 px); DataViews scrolls it sideways inside its group when it does not fit. Group anchors are slugs of the English titles (`#health-check`), so links from the Overview and the import notice open the right tool in every language.

## Known limits

- Plugin Check reports 9 warnings in the PHP that `@wordpress/build` generates and one for `load_plugin_textdomain()`; see the boilerplate README.
- Plugin Check reports 10 more warnings (`UnescapedDBParameter`): 9 where a WHERE clause is built from filters, and one where the link scan writes the links of a post in one multi-row INSERT: the SQL holds placeholders only and every value goes through `$wpdb->prepare()`. They are warnings, not errors; the directory does not reject them.
- The server export leaves out what a web server cannot answer like Fair Redirect, each with its reason (Server export).
- The link scan reads stored content and ACF fields: links that a shortcode, a dynamic block, a widget or another field plugin (Meta Box, Pods, Carbon Fields) holds are not found. A host name other than the home URL's (`www.` or not) counts as an external site.
- Redirects handled by the web server or a page cache run before WordPress; Fair Redirect cannot see or count them. The URL tester says so when a cached response differs.
- The AIOSEO Pro redirect row is checked against the admin code of 4.4.5.1; the 404 log columns are not public and are read only when they match (#21). Yoast SEO Premium is checked against 28.8 (`docs/IMPORT-SOURCES.md`).
