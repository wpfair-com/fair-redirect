# Import sources

Where other redirect plugins keep their redirects and 404 logs, read from their code, so the importers (#18 to #37) and the onboarding notice (#38) know what to read and what to watch out for. Research of 2026-11-03 for #1.

Method: metadata from the WordPress.org API, the latest stable ZIPs unpacked in `~/Projekte/wpfair/plugin-research/wpfair-redirect/<slug>/` (outside git, read only) and read with grep and sed. No foreign code was run, so runtime behaviour is inferred from the code. Premium-only parts come from other plugins' importers and vendor docs and carry a confidence tag: **[code]** read in the source, **[importer]** read in another plugin's importer, **[docs]** vendor docs or web, **[unverified]** not confirmed. File paths and line numbers refer to the unpacked copies, so a later agent can recheck them after an update.

Recheck a source before its importer ships and whenever its plugin has a new major version.

## Overview

| Plugin | Installs | Redirects stored in | 404 log | Data after deleting the plugin | Detection | Issue |
|---|---|---|---|---|---|---|
| Redirection | 2,000,000 | tables `redirection_items`, `_groups` | table `redirection_404` | dropped | table exists and has rows | #18 |
| Rank Math | 4,000,000 | table `rank_math_redirections` | table `rank_math_404_logs` | kept (unless a filter opts in) | table exists and has rows that are not trashed | #19 |
| Yoast SEO Premium | 10,000,000 (free; redirects in Premium only) | option `wpseo-premium-redirects-base` | none | verified with Premium 28.8 | option is a non-empty array | #20 |
| All in One SEO Pro | 2,000,000 (Lite; redirects in Pro only) | table `aioseo_redirects` (row checked against Pro 4.4.5.1) | tables `aioseo_redirects_404`, `_404_logs` (columns unverified) | kept (unless "delete data" is set) | table exists and has rows | #21 |
| SEOPress (free and Pro) | 300,000 | post meta `_seopress_redirections_*`; Pro: post type `seopress_404` | Pro: `seopress_404` posts without a type | kept (unless a constant opts in) | meta with `enabled = yes`; posts of type `seopress_404` | #22 |
| SiteSEO | 400,000 | post and term meta `_siteseo_redirections_*` | none in free | kept | meta exists | #22 |
| Safe Redirect Manager | 40,000 | post type `redirect_rule` with `_redirect_rule_*` meta | none | kept | posts of type `redirect_rule` | #23 |
| Simple 301 Redirects | 100,000 | option `301_redirects` | none | kept | option is a non-empty array | #24 |
| 301 Redirects – Redirect Manager (`eps-301-redirects`) | 300,000 | table `redirects`, legacy option `eps_redirects` | option `eps_redirects_404_log` | dropped | table exists and has rows | #25 |
| 301 Redirects & 404 Error Log (`301-redirects`) | 30,000 | table `ts_redirects` | option | dropped | table exists and has rows | #25 |
| Quick Page/Post Redirect | closed 2026-04-14 | options `quickppr_redirects`, `_meta`; post meta `_pprredirect_*` | none | kept | option or meta exists | #26 |
| Pretty Links | 200,000 | table `prli_links`; Pro expiry in `prli_link_metas` (`enable_expire`, `expire_type` date or clicks, `expire_date` in site time, `expire_clicks` against `uniques`, `enable_expired_url`, `expired_url`; checked against 4.0.11, #61) | none (click log only) | kept | table has live, non-pay rows | #27 |
| 404 to 301 | 100,000 | own tables (v4), legacy table and option (v3) | own table | dropped | tables exist and have rows | #28 |
| Redirect Redirection | 100,000 | own tables | own table | dropped | tables exist and have rows | #29 |
| Slim SEO | 70,000 | option `ss_redirects` | own table | kept (unless a constant opts in) | option is a non-empty array | #30 |
| SEO Redirection | 10,000 | table `WP_SEO_Redirection` | own table | kept by default | table exists and has rows | #31 |
| BetterLinks | 20,000 | table `betterlinks` | none | kept | table exists and has rows | #32 |
| Permalink Manager | 100,000 | options `permalink-manager-redirects`, `-external-redirects` | none | kept | option is a non-empty array | #33 |
| The SEO Framework, Page Links To, Simple Post Redirect | 200,000 / 100,000 / 10,000 | post meta | none | kept | meta exists | #34 |
| ThirstyAffiliates, URL Shortify | 30,000 / 10,000 | post type `thirstylink`; table `kc_us_links` | none | kept (URL Shortify unverified) | posts or rows exist | #35 |
| SmartCrawl, 404 Solution, Squirrly SEO | 10,000 / 10,000 / 30,000 | tables `smartcrawl_redirects`; own tables; table `qss` | 404 Solution: own table | kept by default (settings decide) | rows exist | #36 |
| All 404 Redirect to Homepage, Link Juice Keeper | 200,000 / 10,000 | one global target, no per-URL redirects | own table | All 404: kept; Link Juice Keeper: dropped | log table has rows | #37 |
| WordPress core old slugs | n/a | post meta `_wp_old_slug` | none | n/a | meta exists | none: core already redirects them |

"Dropped" means the plugin deletes its data when it is deleted: the import has to run before. Installs are the WordPress.org buckets of 2026-11-03.

## What every importer handles

- Sources become a path with one leading slash, no domain. Rank Math, Yoast and often AIOSEO store them without the slash; some plugins store full URLs.
- Regex flavours differ: PCRE with `@` delimiters (Redirection, Rank Math, Safe Redirect Manager), PCRE without delimiters matched against the path without leading slash (Rank Math), MySQL `REGEXP` (SEO Redirection, SmartCrawl). Every pattern is test-compiled; what does not convert is skipped with a reason.
- Contains, starts with and ends with (Rank Math, Slim SEO) are not regexes; they become wildcard or anchored regex.
- Serialized PHP (`action_data`, options, `qss`) is read with `maybe_unserialize()` without allowing classes, never `unserialize()` on raw values.
- Values saved through `esc_url()` can contain `&#038;`; decode entities.
- Per-post redirects use the post's permalink at import time as the source and keep the post as reference.
- Multisite: every source here stores per site; the importer runs per site.

## Standalone redirect managers

### Redirection (`redirection`)

#### Version, installs, split
- Version 5.10.1 (`redirection/redirection/redirection.php:6`), DB schema version `4.2` (`redirection.php:16`, `REDIRECTION_DB_VERSION`).
- Active installs: 2,000,000+. Last updated 2026-09-19. Rating 88/100 (703 ratings). Requires WP 6.7, PHP 7.4 (API: `redirection/_meta.json`).
- Free/pro: fully free, all redirects in the free version. The readme says "there's no premium version" (`readme.txt:111`).

#### Storage: custom tables (prefix = `$wpdb->prefix`, so per-site on multisite)
Source: `includes/database/schema/class-latest.php:222-317`. Tables created: `redirection_items`, `redirection_groups`, `redirection_logs`, `redirection_404`. (`redirection_modules` is only dropped on uninstall/old upgrade 2.3.2, no longer created.)

```sql
CREATE TABLE IF NOT EXISTS `{prefix}redirection_items` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `url` mediumtext NOT NULL,
  `match_url` VARCHAR(2000) DEFAULT NULL,
  `match_data` TEXT DEFAULT NULL,
  `regex` INT(11) unsigned NOT NULL DEFAULT 0,
  `position` INT(11) unsigned NOT NULL DEFAULT 0,
  `last_count` INT(10) unsigned NOT NULL DEFAULT 0,
  `last_access` datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  `group_id` INT(11) NOT NULL DEFAULT 0,
  `status` enum('enabled','disabled') NOT NULL DEFAULT 'enabled',
  `action_type` VARCHAR(20) NOT NULL,
  `action_code` INT(11) unsigned NOT NULL,
  `action_data` MEDIUMTEXT DEFAULT NULL,
  `match_type` VARCHAR(20) NOT NULL,
  `title` TEXT DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `url` (`url`(191)), KEY `status` (`status`), KEY `regex` (`regex`),
  KEY `group_idpos` (`group_id`,`position`), KEY `group` (`group_id`),
  KEY `match_url` (`match_url`(191))
);

CREATE TABLE IF NOT EXISTS `{prefix}redirection_groups` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(50) NOT NULL,
  `tracking` INT(11) NOT NULL DEFAULT 1,
  `module_id` INT(11) unsigned NOT NULL DEFAULT 0,
  `status` enum('enabled','disabled') NOT NULL DEFAULT 'enabled',
  `position` INT(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`), KEY `module_id` (`module_id`), KEY `status` (`status`)
);

CREATE TABLE IF NOT EXISTS `{prefix}redirection_logs` (   -- redirect hit log
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `created` datetime NOT NULL,
  `url` MEDIUMTEXT NOT NULL,
  `domain` VARCHAR(255) DEFAULT NULL,
  `sent_to` MEDIUMTEXT DEFAULT NULL,
  `agent` MEDIUMTEXT DEFAULT NULL,
  `referrer` MEDIUMTEXT DEFAULT NULL,
  `http_code` INT(11) unsigned NOT NULL DEFAULT 0,
  `request_method` VARCHAR(10) DEFAULT NULL,
  `request_data` MEDIUMTEXT DEFAULT NULL,
  `redirect_by` VARCHAR(50) DEFAULT NULL,
  `redirection_id` INT(11) unsigned DEFAULT NULL,
  `ip` VARCHAR(45) DEFAULT NULL,
  PRIMARY KEY (`id`), KEY `created` (`created`), KEY `redirection_id` (`redirection_id`), KEY `ip` (`ip`)
);

CREATE TABLE IF NOT EXISTS `{prefix}redirection_404` (   -- 404 log
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `created` datetime NOT NULL,
  `url` MEDIUMTEXT NOT NULL,
  `domain` VARCHAR(255) DEFAULT NULL,
  `agent` VARCHAR(255) DEFAULT NULL,
  `referrer` VARCHAR(255) DEFAULT NULL,
  `http_code` INT(11) unsigned NOT NULL DEFAULT 0,
  `request_method` VARCHAR(10) DEFAULT NULL,
  `request_data` MEDIUMTEXT DEFAULT NULL,
  `ip` VARCHAR(45) DEFAULT NULL,
  PRIMARY KEY (`id`), KEY `created` (`created`), KEY `referrer` (`referrer`(191)), KEY `ip` (`ip`)
);
```
(Charset suffix `$charset_collate` omitted.)

Options: `redirection_options` (single serialized array, `models/options.php:49`, `update_option` at `:311`), holds `database` (DB version string, `+OK` means current), `flag_query`, `flag_case`, `flag_trailing`, `flag_regex` (global defaults for new rules), `expire_redirect`, `expire_404`, `ip_logging`, `monitor_post`, `rest_api`, etc. (`options.php:60-74, 265-283`). Legacy option `redirection_version` (old DB version, `class-status.php:21,186`).

Default groups created on install (`class-latest.php:170-189`): "Redirections" (module_id 1, position 0) and "Modified Posts" (module_id 1, position 1).

Groups -> modules: `module_id` 1 = WordPress, 2 = Apache, 3 = Nginx (`modules/wordpress.php:14`, `apache.php:7`, `nginx.php:4`). Upgrades 2.3.1 and 2.3.3 force old module 3 / >2 groups to module 1 (`class-upgrade231.php:24`, `class-upgrade233.php:24`). Only module 1 (WordPress) rules are executed by PHP at request time; module 2/3 groups are exported to .htaccess/nginx files. Importer must check `module_id`.

#### Per redirect
- Source: `url` (path, plus query for exact-order match). For regex rows, `url` is the raw regex. `match_url` is a derived lookup key: lowercased, URL-encoded, no trailing slash, no query (`models/url/url-match.php`); for regex rows the literal string `regex`; for flag `exactorder` it includes the query string (`redirect-sanitizer.php:128-147`). Do not import `match_url`; recompute from `url`.
- Target: `action_data`. For `match_type='url'` with `action_type='url'` or `'pass'` it is the plain target URL string. For other match types it is a PHP-serialized array (see conditions). For `action_type` `nothing`/`error` it is NULL/empty. Sanitizer: `redirect-sanitizer.php:168-176`, matcher classes `matches/*.php`.
- Match type (source matching), by flags: exact (default), regex (`regex=1`, also `flag_regex` in `match_data`). No wildcard or prefix syntax, only regex.
  - Regex execution: pattern is `rawurldecode`d and wrapped as `@<pattern>@s` plus `i` when ignore-case; `@` inside is escaped; NOT anchored automatically, so users write `^`/`$` themselves (`models/regex.php`, `get_regex()`). Target uses `$1` style backreferences via `preg_replace` (and `keep_target_relative()` in `models/match.php` stops `//host` results).
- Flags, in `match_data` JSON (`{"source":{...},"options":{...}}`, written with `JSON_UNESCAPED_SLASHES`, `redirect.php:636,680`):
  - `source.flag_query`: `exact` (default) | `ignore` | `pass` | `exactorder` (`url-flags.php:17-20`). `exact`: query must match (order-insensitive); `ignore`: ignore query for matching; `pass`: ignore and append query to target; `exactorder`: exact incl. order.
  - `source.flag_case` (bool, true = case-insensitive), `source.flag_trailing` (bool, true = ignore trailing slash), `source.flag_regex` (bool).
  - **Defaults are stripped on save**: any flag equal to the plugin-wide default in `redirection_options` is NOT written to `match_data` (`url-flags.php get_json_without_defaults`, `redirect-sanitizer.php:82-90`). At read time missing flags are filled from `redirection_options` (`redirect.php:335-343`). An importer must therefore read `redirection_options` `flag_*` and apply them to rows with absent keys, otherwise case/trailing/query semantics are wrong. New installs default `flag_case=true`, `flag_trailing=true` (`options.php:222-224`); older installs default to false. `match_data` NULL means "all defaults".
  - `options.log_exclude` (bool): exclude this redirect from the log (`redirect-options.php`).
  - Legacy: before DB 4.0 the only flag was the `regex` column; upgrade 4.0.0 migrated it and rebuilt `match_url` (`class-upgrade400.php:97-117`). The `regex` column is still written (mirrors `flag_regex`). Read `regex` OR `match_data.source.flag_regex`.
- Status codes: `action_code`. For `action_type='url'` or `'random'`: 301, 302, 303, 304, 307, 308 (default 301). For `action_type='error'`: 400, 401, 403, 404, 410, 418, 451, 500-504 (default 404). For `nothing`/`pass`: 0 (`redirect-sanitizer.php:215-250`).
- Action types (`models/action.php:107-115`): `url` (redirect), `error` (return HTTP error), `nothing` (do nothing), `random` (random post), `pass` (pass-through: serve target content without redirect; target in `action_data`).
- Enabled flag: `redirection_items.status` enum `enabled|disabled`, plus group `status` (a disabled group disables all rules in it; query at `redirect.php:471-474` joins on group status and `module_id`).
- Groups: `group_id` -> `redirection_groups.name`; `tracking` (group-level log on/off).
- Hit counter: `last_count`. Last access: `last_access` (`1970-01-01 00:00:00` or `0000-00-00 00:00:00` means never, `redirect.php:360-368`).
- Title/notes: `title` (TEXT, max 500 chars on save).
- Conditions (match types beyond plain URL), `match_type` values (`models/match.php:269-283`): `url` (none), `referrer`, `agent`, `login`, `header`, `custom` (custom filter), `cookie`, `role`, `server`, `ip`, `page`, `language`. Encoding: the condition data live in `action_data` as a **PHP-serialized array** (read with `unserialize`, e.g. `matches/from-url.php:86-89`, `from-notfrom.php:101-103`, `login.php:91-93`). Shapes (`models/match.php:12-73`):
  - referrer: `{referrer, regex, url_from, url_notfrom}`; agent: `{agent, regex, url_from, url_notfrom}`; header/cookie: `{name, value, regex, url_from, url_notfrom}`; custom: `{filter, url_from, url_notfrom}`; role: `{role, url_from, url_notfrom}`; server: `{server, url_from, url_notfrom}`; ip: `{ip: string[], url_from, url_notfrom}`; language: `{language, url_from, url_notfrom}`; login: `{logged_in, logged_out}`; page: `{page, url}`; url-with-from: `{url}`.
  - `url_from` = target when condition matches, `url_notfrom` = target when it does not.
  - Matcher `load()` also accepts plain strings for backward compatibility (`url.php:78-88`).
- Position/order: `position` within `group_id`; effective order is `group.position * 1000 + item.position` (`redirect.php:486`), ascending.

#### 404 log and hit logs
- 404 log: table `redirection_404` (columns above). Redirect hit log: `redirection_logs` (`redirection_id` references items.id). Retention by `expire_404` / `expire_redirect` days in `redirection_options` (default 7). IP logging controlled by `ip_logging`. Both tables may be empty/pruned by default.

#### Detecting data cheaply
- `SELECT COUNT(*) FROM {prefix}redirection_items` (table exists check: `SHOW TABLES LIKE '{prefix}redirection_items'`). Plugin itself checks via option: `get_option('redirection_options')['database'] !== ''` or legacy `get_option('redirection_version')` (`class-status.php:125-190`).
- Prefer to exclude nothing by default; filter `status='enabled'` if only active ones wanted.

#### Persistence after deactivate/delete
- Deactivation: data stays. Deleting the plugin: `register_uninstall_hook` -> `Redirection_Admin::plugin_uninstall` (`redirection-admin.php:70,104`) -> `Latest::remove()` DROPs `redirection_items`, `_logs`, `_groups`, `_modules`, `_404` and deletes options `redirection_lookup`, `redirection_post`, `redirection_root`, `redirection_index`, `redirection_options`, `redirection_version` (`class-latest.php:58-73`). On multisite, uninstall runs across all sites (`class-database.php:84`). So after plugin deletion the data is gone; the importer must run while the tables still exist.

#### Quirks for mapping
- URLs stored relative. The sanitizer strips scheme+host from the source (`preg_replace('@^https?://(.*?)/@','/')`), forces leading `/` for non-regex, and URL-decodes (non-ASCII stored decoded, UTF-8). Target may be relative or absolute and is not normalised.
- Query string handling per flag (see above); `exactorder` stores the query in `match_url` and `url`.
- Regex: PCRE with `@` delimiter and `s` flag, unanchored. Translating to our delimiter needs `@` escaping handled. Case flag maps to `i`.
- `action_data` is a serialized PHP array for conditional rows: use `maybe_unserialize` with `allowed_classes => false`; do not unserialize blindly.
- `regex` column (int) and `status` enum, not booleans.
- Rules in groups of module 2/3 (Apache/Nginx) are not PHP-executed; likely skip or flag them.
- `last_access` zero-date values (`0000-00-00 00:00:00`) can occur and break strict datetime parsing.
- `match_data` JSON may contain `source: []` or be NULL.
- Multisite: tables are per-site (`$wpdb->prefix`).
- The `redirection_modules` table appears in uninstall code but is not created in the latest schema.

#### Seen in Redirection's importer of other plugins (`includes/import-export/importer/`)
Plugin registry: `class-plugin-registry.php`. Mapper: `class-redirect-item-mapper.php`.
- Simple 301 Redirects: option `301_redirects` (array source=>target). Mapper: `*` in source -> `(.*?)` and in target `$1`, regex if source has `*`, code 301 (`class-simple301.php`, mapper `:simple301`). Registry id `wp-simple-redirect`.
- 301 Redirects (EPS): table `{prefix}redirects`, `WHERE status != 'inactive'`; reads `url_from`, `url_to`, `status`, `type`; if `type='post'` target = `get_permalink((int)url_to)`; source `'/' . ltrim(url_from,'/')`; code = `(int)status` (`class-eps301-redirects.php`, mapper `:eps301`).
- Safe Redirect Manager: postmeta `_redirect_rule_%` joined to published posts; `*` in `from` -> `.*` and regex on; `from_regex==='1'` -> regex; code from `status_code`; only `publish` posts (`class-safe-redirect-manager.php`). Note: Redirection treats a `*` anywhere as regex wildcard, whereas SRM only treats a trailing `*` as wildcard.
- Quick Page/Post Redirect: option `quickppr_redirects` (array source=>target), all 301, non-regex (`class-quick-redirects.php`). Does not import the per-post `_pprredirect_*` meta nor `quickppr_redirects_meta`.
- Others (outside group A, useful for the group B researcher): Yoast SEO Premium option `wpseo-premium-redirects-base` (`origin`, `url`, `type`, `format`=`regex`; error codes mapped to `action_type='error'`); Rank Math table `{prefix}rank_math_redirections`; SEOPress postmeta `_seopress_redirections_enabled='yes'` plus CPT `seopress_404` and termmeta; Pretty Links table `{prefix}prli_links` (option `prli_db_version`); SEO Redirection table `{prefix}WP_SEO_Redirection`; Slim SEO option `ss_redirects` (conditions `exact-match`, `start-with`, `end-with`, `contain`, `regex`); "Fake Redirection"/Redirects plugin tables `{prefix}irrp_redirections` (+ `irrp_redirectionmeta`, `redirect_code`); WordPress core `_wp_old_slug` postmeta on public post types (mapped to old permalink -> new permalink, 301). Details not verified beyond the grep of storage names.

#### Files and lines relied on
`redirection/redirection/redirection.php:6,16`; `includes/database/schema/class-latest.php:58-73,170-189,222-317`; `includes/database/schema/class-upgrade400.php:97-117`; `class-upgrade231.php:24`, `class-upgrade233.php:24`; `includes/database/class-status.php:21,125-190`; `models/options.php:49,60-74,198,222-224,265-283,311`; `models/redirect/redirect-sanitizer.php:69-250,296-352`; `models/redirect/redirect.php:268-343,360-368,425-445,471-486,630-680`; `models/url/url-flags.php:17-250`; `models/url/url-match.php`; `models/regex.php`; `models/match.php:12-73,269-283`; `models/action.php:83-115`; `matches/*.php`; `redirection-admin.php:70,104`; `includes/import-export/importer/*.php`.


### Safe Redirect Manager (`safe-redirect-manager`)

#### Version, installs, split
- Version 2.3.0 (`safe-redirect-manager.php:6`). Active installs: 40,000+. Last updated 2026-09-20. Rating 94/100 (78 ratings). Requires WP 6.9, PHP 7.4.
- Free/pro: single free plugin (10up), all redirects in it. No pro version found in readme.

#### Storage: custom post type + postmeta (no custom table, no options)
- Post type `redirect_rule` (`inc/classes/class-srm-post-type.php:668-714`): `public=false`, supports only `page-attributes` (so only `menu_order`; no title, no editor). Posts are created with `post_title` empty (`inc/functions.php:399-405`).
- Meta keys per post (`inc/functions.php:92-98, 423-427`; `class-srm-post-type.php:561-602`):
  - `_redirect_rule_from` (string, source)
  - `_redirect_rule_to` (string, target; `esc_url_raw`-sanitized)
  - `_redirect_rule_status_code` (int stored as string)
  - `_redirect_rule_from_regex` (truthy/`1`; deleted when off)
  - `_redirect_rule_message` (text; only used for 403/410 `wp_die` message)
  - `_redirect_rule_notes` (text)
  - `_force_https` (bool/`1`; "Force https" column, redirect to https/http protocol rewriting)
- Order: `post.menu_order` ascending, then ID (`'orderby' => 'menu_order ID'`, `functions.php:43`).
- Enabled flag: `post_status`. Only `publish` is used at runtime (`functions.php:40`). `draft`, `pending`, `future` count as disabled/inactive (the admin duplicate check lists `publish, future, draft, pending`, `class-srm-post-type.php:175`). Trashed posts are ignored.
- Cache: transient `_srm_redirects_<max>` (default max 1000, filter `srm_max_redirects`, `functions.php:22-23,616`) and `_srm_redirects_graph` (loop detection). Transients are derived, never import from them.
- Max 1000 redirects loaded at request time by default: more rules than that exist in DB but are not active unless filter raised. Importer should read posts directly, not via limit.

#### Per redirect
- Source: `_redirect_rule_from`. Sanitizer `srm_sanitize_redirect_from` (`functions.php:469-493`): trimmed; absolute URL reduced to path (scheme+host stripped, `www.` too); leading `/` added unless regex; `@` characters removed; rejected if starts with `.` and not regex. Relative to site root, may contain query (`?`).
- Target: `_redirect_rule_to`. Sanitizer `srm_sanitize_redirect_to` (`functions.php:445-459`): `www.` prefix gets `http://`; otherwise non-http values get a leading `/`; `esc_url_raw` applied. So paths relative to site root or absolute URLs. Empty target allowed only for 403/404/410.
- Match types and encoding (`inc/classes/class-srm-redirect.php:81-250`):
  - exact: compared after `untrailingslashit`; trailing slash ignored; case-insensitive by default (filter `srm_case_insensitive_redirects`, default true). Query string: if the stored `from` has no `?`, query is ignored for matching and appended to the target; if `from` contains `?`, the whole path+query must match.
  - wildcard: only when `from` ENDS with `*`: prefix match on the base (path segment-wise via `trailingslashit`). If `to` also ends with `*`, the matched remainder is appended to `to` (`*` in the target replaced by the suffix). Without trailing `*` in `to`, the target is used as-is.
  - regex: `_redirect_rule_from_regex` true -> pattern used as `'@' . $from . '@' . 'i'` (delimiter `@`, `i` flag unless case sensitive filter), unanchored, applied to the requested path (including query) via `preg_match`; target uses `preg_replace` with `$1`-style backrefs; result gets a leading `/` if not a valid URL. Note `$redirect_from` was passed through `untrailingslashit` before the regex is built (strips a trailing `/` of the pattern).
  - No prefix mode other than trailing `*`.
- Case/trailing-slash/query flags: global behaviours, no per-rule flags. Case-insensitive, trailing slash ignored (both fixed in code, case via filter).
- Status codes (`functions.php:236-246`): 301, 302, 303, 307, 403, 404, 410 (plus any from filter `srm_additional_status_codes`). Default when invalid: 302 (filter `srm_default_direct_status`, `class-srm-redirect.php:329-336`); `srm_create_redirect()` default param is 302. 403/410 render `wp_die` with `_redirect_rule_message`; 404 sets a 404 response.
- Groups/categories: none. Hit counter: none. Last access: none. Title: none (notes in `_redirect_rule_notes`). Conditions (login/role/referrer): none; only the `force_https` flag.
- CSV import/export exists (`class-srm-export.php`, `srm_import_file`, WP-CLI `srm`), columns configurable; not a storage format.

#### 404 log / hit logs
None.

#### Detecting data cheaply
```sql
SELECT COUNT(*) FROM {prefix}posts WHERE post_type='redirect_rule' AND post_status IN ('publish','draft','pending','future');
```
(WordPress-only equivalent: `wp_count_posts('redirect_rule')`; the post type is only registered while the plugin is active, so use direct SQL or `register` your own.) The postmeta-based check Redirection uses is `meta_key='_redirect_rule_from'` joined to published posts.

#### Persistence after deactivate/delete
- No `uninstall.php`, no uninstall hook (checked: `inc/`, `safe-redirect-manager.php`). Posts and postmeta remain after deactivation and after plugin deletion. Only transients are left stale. Data remains fully readable after the plugin is gone.

#### Quirks for mapping
- Data is in `posts`/`postmeta`, so on multisite it is per-site (`$wpdb->posts` of each blog).
- `_redirect_rule_from` is stored via `update_post_meta( ..., wp_slash(...) )`, so backslashes in regexes are stored as typed (slashing is undone by WordPress); verify round-trip when reading with `get_post_meta` vs raw SQL (raw SQL returns the stored value, which should be unslashed). Not tested.
- `_redirect_rule_from_regex` may be missing (off) instead of `0`. `_force_https` likewise.
- Status code stored as a string; may be missing/invalid in imported data (fallback 302 at runtime).
- Only published rules are active; drafts should be imported as disabled (or skipped), not as active.
- `*` wildcard semantics differ from Redirection's importer (see above); an importer should convert trailing `*` rules to prefix rules, not to regex `.*` anywhere.
- `@` characters are removed from `from` on save for all rules (`str_replace('@','',$path)` in `srm_sanitize_redirect_from`, `functions.php:490`); the `$allow_regex` flag only affects the leading `.` / leading `/` handling. So stored regexes never contain `@`. At match time a trailing `/` of the pattern is stripped (`untrailingslashit`).
- Menu order may be 0 for many rules (order undefined beyond ID).
- Source may include the query (`/page?x=1`).
- `redirect_to` is stored `esc_url_raw`-escaped (e.g. `&` may be stored as `&#038;` only for `esc_url`, not for `esc_url_raw`; not verified for old data).

#### Files and lines relied on
`safe-redirect-manager/safe-redirect-manager/safe-redirect-manager.php:6`; `inc/functions.php:22-110,236-271,346-460,469-493,599-616`; `inc/classes/class-srm-redirect.php:81-345`; `inc/classes/class-srm-post-type.php:168-175,561-624,668-714,739-745,781-790`; `readme.txt:3`.


### Simple 301 Redirects (`simple-301-redirects`)

#### Version, installs, split
- Version 2.1.2 (`wp-simple-301-redirects.php:10,86`). Active installs: 100,000+. Last updated 2026-10-19. Rating 76/100 (162 ratings). Requires WP 5.3, PHP 7.4. The 2.x code is a rewrite (React admin UI, namespace `Simple301Redirects`) by WPDeveloper, which now promotes BetterLinks (`src/components/BetterLinks`).
- Free/pro: no pro version found in readme or code (searched "pro", "premium"). All redirects in the free version.

#### Storage: options (no table)
- Option `301_redirects` (constant `SIMPLE301REDIRECTS_SETTINGS_NAME`, `wp-simple-301-redirects.php:87`): serialized PHP associative array `source => destination`, e.g. `array('/old-page' => '/new-page', '/blog/*' => '/news/*')`. Written via `update_option` with `sanitize_text_field` applied to key and value (`includes/Admin/Ajax.php:85-135`).
- Option `301_redirects_wildcard`: string `'true'` or other. Wildcard matching is only active when it is exactly `'true'` (`wp-simple-301-redirects.php:136,142`). Toggled via `Ajax.php:23-30` (value from `$_POST['toggle']`).
- Other options (not redirects): `simple301redirects_version`, `simple301redirects_hide_btl_notice`, quick-setup flags (`QuickSetup::STEP_OPTION`, `SETUP_FLAG`, `BACKFILL_OPTION`), transient `simple_301_redirects_import_info`, plus a WPDeveloper usage tracker (`wpins_*` options, `includes/Admin/WPDev/PluginUsageTracker.php`). No upgrade/migration of data formats in 2.x: the Installer only updates the version option (`includes/Installer.php`).
- The format is unchanged since the legacy 1.x versions (same option name; Redirection's importer treats it the same way). I did not see any older format in the 2.1.2 code.
- Export/import CSV: columns `request,destination` (`includes/Admin/Tools.php:19,43-50,66-110`). Import merges into the array (`array_merge`) and uses `sanitize_text_field`.

#### Per redirect
- Source: array key. Destination: array value. Nothing else is stored per redirect.
- Match type: exact path, or wildcard (see below). No regex, no per-rule flags.
- Matching logic (`wp-simple-301-redirects.php:126-175`):
  - Request URL is reduced by removing `get_option('home')` (case-insensitive) and the query string (`explode('?')`). So keys are matched against the path relative to the home URL; query strings in keys never match, and rules with `?` in the key do not work.
  - Exact: `urldecode(trim($userrequest,'/')) == trim($storedrequest,'/')`, a loose `==` comparison, case-SENSITIVE, trailing/leading slashes ignored on both sides.
  - Wildcard (only if option `301_redirects_wildcard === 'true'` and key contains `*`): `*` in the key is replaced with `(.*)`, wrapped as `'/^' . str_replace('/', '\/', rtrim($key,'/')) . '/'`; `*` in the destination replaced with `$1`; `preg_replace` result used when it differs from the request. Always anchored at the start, NOT at the end (it is a prefix match; the trailing part of the request is kept because the pattern has no `$`). Other regex metacharacters in the key (`.`, `?`, `+`, `(`) are NOT escaped, so they behave as regex. Requests starting with `/wp-login` or `/wp-admin` are excluded from wildcard rules.
  - If the destination starts with `/`, `home_url()` is prepended (`:165-167`).
- Status code: always 301 (hard-coded `header('HTTP/1.1 301 Moved Permanently')`, `:168`). No other codes.
- Enabled/disabled flag, groups, hit counter, last access, notes/title, conditions, position: none. Order = array order (insertion order in the option; first match wins in practice, with a quirk: loop `else { unset($redirects); }` at `:172` is a no-op inside the loop).
- Query handling: the request query string is discarded, not appended to the destination (the code never re-adds it).

#### 404 log / hit logs
None.

#### Detecting data cheaply
```php
$r = get_option('301_redirects'); // is_array($r) && count($r) > 0
$wild = get_option('301_redirects_wildcard') === 'true';
```
SQL: `SELECT option_value FROM {prefix}options WHERE option_name='301_redirects'` (value is serialized PHP; must `unserialize`, do not parse by hand). On multisite `{prefix}` is the per-site prefix, and the option is per-site.

#### Persistence after deactivate/delete
- No `uninstall.php`, no uninstall hook found. Options `301_redirects`, `301_redirects_wildcard`, `simple301redirects_*` stay after deactivation and deletion. Data remains readable after the plugin is removed.

#### Quirks for mapping
- Serialized PHP array in a single option row: use `get_option()`, which handles it. Numeric-looking keys (e.g. `'123'`) become integer keys in PHP arrays; cast to string.
- Keys may be stored without leading slash (user typed `old-page`), with a trailing slash, or as full URLs (`https://example.com/old`). Full-URL keys are compared against a request path only, so they would not have matched at runtime; decide whether to import them (normalise to path) or skip.
- Keys are case-sensitive; trailing slash ignored; query ignored. Map to our flags accordingly (case-sensitive, ignore trailing slash, ignore query).
- Wildcard is a prefix match with `(.*)`, anchored at start only, other chars unescaped. Faithful import = regex `^<key-with-*-as-(.*)>`; a simple "prefix + capture" mapping is the sane equivalent for typical keys. Wildcard rules are only active when `301_redirects_wildcard === 'true'`; if the toggle is off, `*` keys are treated as literal strings (never match real URLs) and probably should be imported as disabled or skipped.
- Redirection's importer converts `*` to `(.*?)` (non-greedy) and always sets regex, even when the wildcard toggle is off.
- Destination may be relative (`/new`), absolute, or a bare path without leading slash (the destination is used as-is then, `Location: new-page`). `sanitize_text_field` was applied at save, so HTML entities/percent-encoding may be present (`%20` stays, `&` may be `&amp;` only if entered so; not verified).
- Duplicate keys impossible (array). Empty destination is skipped at import but may exist in old data.
- Legacy 1.x lists can be large; no limit in code.

#### Files and lines relied on
`simple-301-redirects/simple-301-redirects/wp-simple-301-redirects.php:10,87,126-175`; `includes/Admin/Ajax.php:23-30,85-135`; `includes/Admin/Tools.php:19-110`; `includes/Installer.php`; `includes/Admin/QuickSetup.php:30-50`; `readme.txt:7`.


### 301 Redirects – Redirect Manager (`eps-301-redirects`, WebFactory)

#### Version, installs, split
- Version 2.85 (`eps-301-redirects.php:5`, `readme.txt:6`). Active installs: 300,000+. Last updated 2026-08-15. Rating 94/100 (578 ratings). Requires WP 4.0, PHP 5.2 (as declared). Homepage `wp301redirects.com`.
- Free/pro: free version has plain path-to-URL redirects with 301/302/307 and an on/off switch. The readme says wildcard and regex matching, auto typo fixing, full redirect and 404 log, query-string control are in the separate paid "WP 301 Redirects PRO" (`readme.txt:35,230,234`). The free plugin refuses to run alongside the PRO plugin (conflict notice, `plugin.php` end). I could not inspect the PRO plugin's storage (it is not in the ZIP), so whether PRO uses the same table is unverified.

#### Storage: custom table `{prefix}redirects`
Source: `plugin.php:321-339` (`_create_redirect_table`, via `dbDelta`):
```sql
CREATE TABLE {prefix}redirects (
  id mediumint(9) NOT NULL AUTO_INCREMENT,
  url_from VARCHAR(1024) DEFAULT '' NOT NULL,
  url_to VARCHAR(1024) DEFAULT '' NOT NULL,
  status VARCHAR(12) DEFAULT '301' NOT NULL,
  type VARCHAR(12) DEFAULT 'url' NOT NULL,
  count mediumint(9) DEFAULT 0 NOT NULL,
  UNIQUE KEY id (id)
);
```
Note: table name is generic (`redirects`), so another plugin could create the same name. Check the columns before importing.
- Options: `eps_redirects_version` (plugin version, `plugin.php:270,806`), `eps_pointers`, `301-redirects-notices`, `eps_redirects_404_log` (404 log, see below).
- Legacy format (pre-2.0.0): option `eps_redirects` (`option_slug` in `plugin.php:20`), serialized array `from => to`. Migrated on `admin_init` when `eps_redirects_version < 2.0.0` by `_migrate_to_v2` (`plugin.php:262-307`): each pair becomes a row with `type='url'`, `status='301'`, `url_to = urldecode($to)`. The old option is not deleted by the migration and is not removed in uninstall either, so it may still exist on very old sites (uninstall.php does not delete `eps_redirects`).

#### Per redirect
- Source: `url_from`. Stored without the site root and without a leading slash: `trim(ltrim(str_replace(home_url('/'), '', $from), '/'))` (`eps-301-redirects.php:722,736`). Ex: `old-page/`, `blog/2020/x`. Query strings in `url_from` are matched literally (see matching).
- Target: `url_to`. Either a URL/path string (`type='url'`) or a post ID (`type='post'`, when the user's input is numeric; `ajax_save_redirect` sets `type = is_numeric(url_to) ? 'post' : 'url'`, `:645-650`; also `_save_redirects` converts a target URL that `url_to_postid()` resolves into the post ID, `:714-716`, but leaves `type` as supplied). At runtime target = `get_permalink(url_to)` when type is not `url` or `url_to` is numeric (`:524`). So the permalink is resolved at request time; an imported rule should resolve post IDs to current permalinks (Redirection's importer does this, see above).
- Match type: exact only. Comparison (`do_redirect`, `:493-530`): `rtrim(trim($request_uri),'/') === strtolower(rtrim('/'.urldecode(html_entity_decode(url_from)),'/'))` after `home_url()` prefix handling (`format_from_url`, `:566-574`). Case-insensitive on the stored side (`strtolower` of `from`), trailing slash ignored. Note: the request side is compared as the original request URI (`$original_request_uri` global) and is NOT lowercased in the code I read (`:510`), so mixed-case request URLs may not match; not verified at runtime. No wildcard, no regex (those are PRO).
- Query handling: the request's query string is appended to the target (`:525-526`), but the match is made against the full request including the query (`get_url()` returns the full `$original_request_uri`), so rules match only when the stored `url_from` equals the full URI including query; a request with extra query args does not match a rule without them. Not runtime-verified.
- Status: column `status` (VARCHAR) is overloaded: `301`, `302`, `307` = active redirect with that code; `inactive` = disabled (UI label "Off", `templates/template.redirect-entry-edit.php:19-23`); the code also filters out `status = 404` rows (`:774,776`, apparently a legacy marker; the 404 log is now an option). Any other string (the AJAX save default is `'disabled'` when missing, `:648`) behaves as active-but-no-header: `do_redirect` only checks `!= 'inactive'` and then sends `Location` with `(int)$redirect->status` (`:527`), so `'disabled'` would cast to 0 and PHP sends 302. Treat only `301/302/307` as valid codes and `inactive` (and unknown strings) as disabled.
- Default code 301 (`DEFAULT '301'`).
- Hit counter: `count` (incremented on each match, `increment_field`, `:815`). Last access: none. Groups: none. Title/notes: none. Conditions: none. Order: ORDER BY `id` (the runtime query orders by `id desc` by default, `get_redirects()` `:762-777`, so the NEWEST rule wins on duplicates).
- CSV export/import exist (`plugin.php:430-436, 530-`); the export excludes the table internals. Not used as storage.

#### 404 log
- Option `eps_redirects_404_log` (serialized array, newest first, default cap 50 entries, filter `eps_301_max_404_logs`): entries `{timestamp (int, site-local time via current_time('timestamp')), url (REQUEST_URI), user_agent}` (`eps-301-redirects.php:961-975`). No referrer, no IP, no counter. No redirect hit log (only `count`).

#### Detecting data cheaply
```sql
SELECT COUNT(*) FROM {prefix}redirects WHERE status <> 'inactive';   -- after: SHOW TABLES LIKE '{prefix}redirects'
```
Redirection's importer uses `information_schema.tables` for the existence check (`class-eps301-redirects.php`). Version hint: `get_option('eps_redirects_version')`.

#### Persistence after deactivate/delete
- Deactivation: data stays. Deletion: `uninstall.php` DROPs `{prefix}redirects` and deletes `eps_pointers`, `eps_redirects_404_log`, `301-redirects-notices`, `eps_redirects_version` (`uninstall.php:8-13`). Data is gone after deleting the plugin; the legacy `eps_redirects` option is not removed.

#### Quirks for mapping
- `url_from` has no leading slash, no host; may contain URL-encoded characters (the UI stores `urldecode`d input from AJAX, but older/CSV rows may be encoded: the runtime applies `urldecode(html_entity_decode(...))`, so decode both before comparing/importing).
- `url_to` may be a numeric post ID even when `type='url'` (the runtime checks `is_numeric`), or `type='post'` with an ID; resolve via `get_permalink`. IDs of deleted posts yield `false`. A numeric-only URL path as a target is therefore ambiguous.
- Targets may be relative (leading slash) or absolute; no normalisation is applied.
- `status` strings, not ints; includes `inactive` and (per code) possibly `404` marker rows or `disabled`. `count` is `mediumint` (max ~8.3M).
- Duplicates by `url_from` are possible (UI blocks them via `redirect_exists`, CSV/migration may not).
- Table is per-site on multisite (`$wpdb->prefix`).
- Generic table name `{prefix}redirects` could collide with another plugin's table; verify the five columns exist.
- Free/Pro mismatch: if the site runs PRO, the data model may differ (unverified).

#### Files and lines relied on
`eps-301-redirects/eps-301-redirects/eps-301-redirects.php:5,436-460,493-530,566-592,634-658,687-790,815,961-975`; `plugin.php:20,262-312,321-339,394-399,430-436,470-488`; `uninstall.php:1-14`; `templates/template.redirect-entry-edit.php:19-23`; `readme.txt:6,35,230,234`.


### Quick Page/Post Redirect Plugin (`quick-pagepost-redirect-plugin`)

#### Version, installs, split
- **The plugin is closed on WordPress.org** since 2026-04-14, reason "Security Issue" (API response, `quick-pagepost-redirect-plugin/_meta.json`: `"closed":true`, `"error":"closed"`). So no active installs, rating or last-updated values are returned by the API. Active installs: not available (unverified; historically large, but I have no number from this research).
- The `latest-stable.zip` URL still served a ZIP: version 5.2.4 (`page_post_redirect_plugin.php:9`, `readme.txt:9`), file timestamps 2023-06-08. This is presumably the last released version before closure. Whether newer, fixed versions exist or the download will disappear is not verifiable. Existing sites with this plugin installed will have it deactivated/flagged or still active; importer value remains because installed copies exist.
- Free/pro: single free plugin; there is no pro version in the readme (not found). A separate "Quick Page/Post Redirect Plugin Pro" is not mentioned in this ZIP (unverified).

#### Storage: options + postmeta (no table)
Two independent redirect mechanisms:

**A. "Quick Redirects" (URL-to-URL), options**
- Option `quickppr_redirects`: serialized array `request => destination` (`page_post_redirect_plugin.php:81,340-345,452-486`).
- Option `quickppr_redirects_meta`: serialized array `request => ['newwindow' => 0|1, 'nofollow' => 0|1]` (`:82,432-433,468-483`).
- Key format on save (`save_redirects()`, `:451-487`): `esc_url()`; leading `/` added unless the value contains a protocol from the allowed list; a trailing `/` is added when the request contains neither `.` nor `?` and does not end with `/`. Keys can therefore be `/old-page/`, `/file.pdf`, `/page?x=1`, or full URLs `http(s)://host/path/`. Destination: `esc_url`, a blank destination is stored as `/`. Spaces become `%20` in the AJAX save path (`:370-375`).
- Redirect type: always 301 for Quick Redirects (`apply_filters('qppr_filter_quickredirect_type', 301)`, `:2178`), no per-rule status code; the filter can change it to `meta` (HTML refresh) or other codes globally.

**B. "Individual Redirects" (per post/page/CPT), postmeta**
Meta keys on any post whose post type is allowed (option `ppr_qpprptypeok`; pages and posts by default; `ppr_use-custom-post-types` enables CPTs). Keys (`:1500-1532, 1862-1910, 1796-1802`):
- `_pprredirect_url` (destination: absolute URL, root-relative `/path`, numeric post ID, bare `www...`, or a permalink/page name, see below)
- `_pprredirect_active` (`'1'` active; missing/empty = off)
- `_pprredirect_type` (`'301'`, `'302'`, `'307'`, `'meta'`; empty = see quirk)
- `_pprredirect_newwindow` (`'_blank'` or empty), `_pprredirect_relnofollow` (`'1'` or empty), `_pprredirect_rewritelink` (`'1'` or empty: rewrite the post's permalink in menus/links to the destination)
- `_pprredirect_meta_secs` (int > 0, delay for `meta` type), plus meta-redirect extras `qppr_meta_trigger`, `qppr_meta_load`, `qppr_meta_content`, `qppr_meta_append` (`:2300-2304`).
- Source of an individual redirect = the post's own permalink (no stored source). Hits: not tracked.
- Global settings in options (affect behaviour): `ppr_override-redirect-type`, `ppr_override-active`, `ppr_override-URL` (forces ALL redirects to one URL, `:90,2192,2236`), `ppr_override-rewrite`, `ppr_override-casesensitive` (`'1'` = case-sensitive matching, default set to `'1'` on upgrade from <5.1.1 versions; empty = case-insensitive), `ppr_override-nofollow`, `ppr_override-newwindow`, `ppr_use-jquery`, `ppr_show-columns`, `ppr_meta-message`/`qppr_meta_addon_content`, `ppr_meta-seconds`/`qppr_meta_addon_sec`, `ppr_version`, `ppr_meta_clean`, etc. (full list: `:204-227`). Old option names `ppr_meta-message`/`ppr_meta-seconds` migrated to `qppr_meta_addon_*` by the version check in `:1738-1766`.

#### Per redirect
- Source: Quick = array key (path-with-slashes or full URL, may include `?query`); Individual = the post.
- Target: Quick = value (`esc_url`ed); Individual = `_pprredirect_url`.
- Match: exact only. Quick matching tries many fallbacks (`redirect()`, `:2096-2222`): request path plus query, path alone, `esc_url` variants, with/without trailing slash, http vs https, protocol+host forms, subfolder-rooted installs. Case: case-insensitive unless `ppr_override-casesensitive` is set (`:2118-2121`; lowercases both request and keys via `array_change_key_case`). Query string: if the full key including query matches, no query is appended; otherwise the request query is appended to the destination. No regex, no wildcard, no prefix.
- Status codes: Quick = 301 only. Individual = 301, 302, 307, `meta` refresh; UI default 301 (`:1807-1822`), but runtime treats empty `_pprredirect_type` as 302 (`ppr_do_redirect`, `:2227-2229`, and default `302` in `get_main_array` `:1518`). Treat missing type as 302 when importing faithfully, 301 if following the UI.
- Enabled flag: Individual `_pprredirect_active == 1` (and a non-empty, non-`http://www.example.com` URL, `:2224`); Quick has no disabled state (existence = active).
- Groups, hit counter, last access, title, conditions, ordering: none (Quick order = array order).
- Extras not mappable: new-window and nofollow flags (link rendering), `rewritelink`, meta-refresh delay/message.

#### 404 log / hit logs
None.

#### Detecting data cheaply
```php
$quick = get_option('quickppr_redirects', []);                 // is_array && count > 0
```
```sql
SELECT COUNT(*) FROM {prefix}postmeta pm JOIN {prefix}posts p ON p.ID=pm.post_id
WHERE pm.meta_key='_pprredirect_url' AND pm.meta_value<>'' AND p.post_status<>'trash';
```
(Plugin itself selects `meta_key IN (_pprredirect_active, _rewritelink, _newwindow, _relnofollow, _type, _url)` joined to non-trashed posts, `:1508`.)

#### Persistence after deactivate/delete
- No `uninstall.php` and no uninstall hook found (searched the main file). Options and postmeta remain after deactivation and deletion. They are only removed by the plugin's own "delete all settings / redirects" admin AJAX actions (`:195-262`: deletes postmeta keys listed above and options `quickppr_redirects`, `quickppr_redirects_meta`, `ppr_*`, `qppr_*`). Data is readable after the plugin is gone.

#### Quirks for mapping
- Keys/targets are `esc_url`-processed: percent-encoding, `&#038;`-style entities possible in stored values (`esc_url` converts `&` to `&#038;` for display; the stored value from `esc_url()` (not `_raw`) may contain `&#038;`, so decode HTML entities when importing). Not runtime-verified.
- Keys may be full URLs including scheme and host, or paths; must normalise (strip home URL) and decide about trailing-slash handling (trailing slash added automatically for folder-style keys).
- Query strings can be part of the key (exact-match with query) or appended.
- Individual redirect destinations can be a numeric post ID (`?p=ID`), a root-relative path, `www.` host without scheme, or a permalink/page-name appended to home (`:2236-2255`); the source is the post's permalink at the time of import (resolve `get_permalink`, which depends on permalink structure, and the post may be unpublished).
- Individual redirects exist for every post type in `ppr_qpprptypeok`, including drafts/private posts; only non-trashed posts are read.
- Case sensitivity is a global option (default case-sensitive since 5.1.1 upgrade; fresh installs: option unset = case-insensitive).
- Global overrides (`ppr_override-URL`, `ppr_override-redirect-type`, `ppr_override-active`) change the effective behaviour of ALL rules; an importer should warn if these are set.
- Because the plugin is closed for a security issue, target sites may have it deactivated but the data is still present (no uninstall cleanup).
- Redirection's importer only reads `quickppr_redirects` (all as 301, non-regex) and ignores the individual postmeta redirects and `quickppr_redirects_meta`.

#### Files and lines relied on
`quick-pagepost-redirect-plugin/quick-pagepost-redirect-plugin/page_post_redirect_plugin.php:9,79-99,195-262,330-345,366-433,451-487,500,1500-1532,1738-1766,1796-1822,1862-1910,2096-2255`; `readme.txt:9`; `quick-pagepost-redirect-plugin/_meta.json` (closure).


### Not verified (standalone managers)
- Nothing was run: no PHP, no live WordPress, no real data. All behaviour (matching order, trailing-slash handling, entity encoding) is from reading code.
- Quick Page/Post: active installs and rating (plugin closed, API returns no stats); whether the 5.2.4 ZIP is the last release; whether a Pro version exists.
- 301 Redirects (EPS): the PRO plugin's storage; the request-side lowercase behaviour in `do_redirect` and query-string matching at runtime; whether `status = 404` rows are ever written by this version.
- Safe Redirect Manager: raw-SQL vs `get_post_meta` backslash handling for regexes; exact stored form of `&` in `_redirect_rule_to` for old data.
- Simple 301 Redirects: entity/percent-encoding of stored destinations; exact behaviour of 1.x versions (only 2.1.2 inspected).
- Redirection: behaviour of module 2/3 (Apache/Nginx) groups for sites that use them; `redirection_logs`/`_404` retention in practice.

## SEO suites

### Yoast SEO Premium

**Verified on 2026-11-04 with Yoast SEO and Yoast SEO Premium 28.8** on a local site at the root, permalinks `/%postname%/` (#20). 14 redirects created with Yoast's own CLI (`wp yoast redirect create`: plain and regex, 301, 302, 307, 410, 451, query, umlaut, external and relative targets), every test URL requested with Yoast active, then imported and requested again with Premium deactivated. What Premium's code (`classes/redirect/`, `src/initializers/redirect-handler.php`) and the test showed, and what the importer does with it:

- The option is a list (not keyed by origin) of `origin`, `url`, `type` (int) and `format`. Plain origins and targets are stored without leading and trailing slashes (`/about/` becomes `about`); regex origins exactly as typed.
- Plain: matched against the decoded request URI including its query string, case-sensitive, trailing slash ignored. The import keeps the site's defaults instead (case and query passed on), so `/OLD-PAGE` and `/old?utm=1` now also redirect; they were 404s before. An origin with a query keeps `query_mode = exact`.
- Regex: matched with backtick delimiters and no flags, so case-sensitive and unanchored, against the request path relative to the home URL: with the leading slash on a site at the root, without it in a subfolder. The import keeps the regex as it is (a site at the root) or adds the slash after `^` (a subfolder), and imports it case-sensitive. A regex that never matched in Yoast, such as `^category/` at the root, does not start to match.
- Targets: relative targets go below the home URL, with a trailing slash when the permalink structure ends in one and the target has no query, fragment or file extension. The import writes them that way (`about` becomes `/about/`), so no second redirect follows. A target that ends in a capture (`/news/$1`) stays without the slash: Yoast adds it after filling in the capture, unless the result has an extension, which the import cannot know.
- 410 and 451 have an empty target and answer with the theme's 404 template; same in wpfair Redirect.
- Result: 17 of 23 test URLs answer identically; the rest are the broader plain matching above and the missing slash after `$1`, which WordPress adds with its canonical redirect.

Research before the test (kept for reference):

- **Version:** free `wordpress-seo` 28.8 downloaded (10,000,000+ active installs, API). Premium is a separate plugin (`wordpress-seo-premium`), not downloadable; its version was not checked. The redirect manager is **Premium only**.
- **Code in free:** none. `grep` for `wpseo-premium-redirects`, `WPSEO_Redirect` in `YO/` finds nothing. [code]
- **Storage (Premium, PHP-redirect method):** WordPress options. [importer + docs]
  - `wpseo-premium-redirects-base`: the source of truth. A PHP array of redirect arrays. Rank Math (`RM/includes/admin/importers/class-yoast.php` `redirections()`, ~l.739-780) and Redirection (`RED/includes/import-export/importer/class-yoast-seo.php`, `class-redirect-item-mapper.php` `yoast_seo()` l.263-284) both do `get_option('wpseo-premium-redirects-base')` and iterate values with `foreach`. [importer, high]
  - Per entry keys: `origin` (source), `url` (target), `type` (HTTP code, int or numeric string), `format` (`'plain'` or `'regex'`). Confirmed by importers and by a public gist building `new WPSEO_Redirect( $origin, $url, $type, $format )` with `type` default 301 and `format` default `plain` (https://gist.github.com/joshuadavidnelson/3b320988859efc054d0f7ec5aba61519). [importer + docs, high]
  - Whether the outer array is keyed by `origin` (likely, in my recollection of `WPSEO_Redirect_Option`): **not verified**. Importers ignore the keys, so ignore them too. [unverified]
  - Serialized shape (inferred from importers):
    ```
    a:N:{ ["/old"] => a:4:{ s:6:"origin"; s:4:"/old"; s:3:"url"; s:4:"/new"; s:4:"type"; i:301; s:6:"format"; s:5:"plain"; } ... }
    ```
  - `wpseo-premium-redirects-export-plain` and `wpseo-premium-redirects-export-regex`: named in a wordpress.org forum answer as the other two options. Probably export caches for the Apache/Nginx file method (plain: origin to url/type; regex: same for regex). Structure **not verified**; no importer reads them. Do not import from them. [docs low, unverified]
  - When the "file" redirect method (`.htaccess`/Nginx) is chosen, no PHP option may be filled (a support thread reports "redirects don't appear in DB"). The importer must also tell the user to check `.htaccess`. [docs low]
- **Per redirect:**
  - Source: single, `origin`. Plain = exact path; regex = pattern without delimiters (Redirection's mapper passes `origin` through unchanged as regex; Rank Math adds its own delimiters). Match type: only `plain` / `regex`. No contains/start/end.
  - Target: `url`. Redirection's mapper runs `normalize_target` (adds a leading `/` if neither `http(s)://` nor `/`). Empty target allowed for 410/451 and other error codes.
  - Status code: `type`. Yoast supports 301, 302, 307, 410, 451, 404-like (Redirection's mapper treats 400-504 as "error" action). Default 301.
  - Flags (case, slash, query), enabled/status, hits, last access, groups, notes: **none stored**. Yoast has no disabled state, no counters, no categories. [importer: absent from every mapped field]
- **404 log:** none in Premium (Yoast removed its Search Console 404 import). Not verifiable here.
- **Detection:** `SELECT option_value FROM wp_options WHERE option_name = 'wpseo-premium-redirects-base'` or `get_option('wpseo-premium-redirects-base')` returning a non-empty array. Same check Redirection uses (`get_data()`). Also check plugin `wordpress-seo-premium/wp-seo-premium.php` is installed. [importer]
- **After deactivate/delete:** options are not removed by free `YO` (no code for them). Whether Premium's uninstall removes them: **not verified**. Assume they remain after deactivation. [unverified]
- **Quirks:** Origin in Yoast is stored without domain and (in my recollection) without leading slash for plain entries; Redirection prefixes `/` via `normalize_source`. Importer should normalize both ways. Query strings in `origin` are possible. Multisite: options are per site. Values are plain PHP serialization via `update_option`.
- **Files relied on:** `RM/includes/admin/importers/class-yoast.php` l.739-780; `RED/includes/import-export/importer/class-yoast-seo.php`; `RED/.../class-redirect-item-mapper.php` l.263-284.


### Rank Math SEO

- **Version:** 1.0.281 (`RM/rank-math.php`), 4,000,000+ active installs (API). **Redirections and 404 Monitor are in the free plugin**, as modules. Pro adds: CSV import/export of redirects (docs: https://rankmath.com/kb/how-to-manage-redirects-via-csv/ ; "Import via CSV is Pro" per support threads), possibly more; Pro tables are the same. Pro code not available. [docs medium]
- **Module toggles:** option `rank_math_modules` (array of slugs, e.g. `redirections`, `404-monitor`); tables are created only when the module is enabled (`RM/includes/class-installer.php` l.193-230, `create_tables()`). Default activation list l.~300-355. [code]

#### Redirect storage (tables)
`RM/includes/class-installer.php` l.206-230:
```
{prefix}rank_math_redirections
  id bigint(20) unsigned NOT NULL auto_increment,
  sources longtext CHARACTER SET {charset} COLLATE {charset}_bin NOT NULL,
  url_to text NOT NULL,
  header_code smallint(4) unsigned NOT NULL,
  hits bigint(20) unsigned NOT NULL default '0',
  status varchar(25) NOT NULL default 'active',
  created datetime NOT NULL default '0000-00-00 00:00:00',
  updated datetime NOT NULL default '0000-00-00 00:00:00',
  last_accessed datetime NOT NULL default '0000-00-00 00:00:00',
  PRIMARY KEY (id), KEY status (status), KEY idx_rm_status_updated (status, updated)

{prefix}rank_math_redirections_cache
  id bigint(20) unsigned NOT NULL auto_increment,
  from_url text (bin collation) NOT NULL,
  redirection_id bigint(20) unsigned NOT NULL,
  object_id bigint(20) unsigned NOT NULL default '0',
  object_type varchar(10) NOT NULL default 'post',
  is_redirected tinyint(1) NOT NULL default '0',
  PRIMARY KEY (id), KEY redirection_id (redirection_id)
```
`rank_math_redirections_cache` is a lookup cache (post/term-based redirects, matched URLs), **not** a source of truth; do not import it. [code]

- **`sources` serialized format** (`maybe_serialize` of a PHP list, `RM/includes/modules/redirections/class-db.php` `add()` ~l.371-407, `Redirection::add_source()` in `class-redirection.php`): array of arrays, each with exactly three keys `ignore`, `pattern`, `comparison`:
  ```
  a:2:{
    i:0;a:3:{s:6:"ignore";s:0:"";s:7:"pattern";s:7:"old/url";s:10:"comparison";s:5:"exact";}
    i:1;a:3:{s:6:"ignore";s:4:"case";s:7:"pattern";s:4:"^foo";s:10:"comparison";s:5:"regex";}
  }
  ```
  - `comparison` ∈ `exact`, `contains`, `start`, `end`, `regex` (`RM/includes/helpers/class-str.php` `comparison()` l.85-100 maps to preg_match / ends_with / starts_with / contains; default exact). [code]
  - `ignore` ∈ `''` or `'case'`. **Only honoured for `exact`** (`DB::compare_sources`, `class-db.php` ~l.208-235); for regex/contains/start/end the match is case-sensitive regardless. The regex is wrapped as `'@' . stripslashes($pattern) . '@'` with **no `i` flag** (`DB::get_clean_pattern` ~l.266-275). [code]
  - Several sources per redirect: yes, the list can hold any number (UI "Add another"). A redirect with an empty `sources` is not saved.
- **Per redirect columns:**
  - target = `url_to`. Stored absolute: `add_destination()` runs `home_url($url)` if `Url::is_relative()`. Empty for 410/451 (forced in `DB::add/update`). Regex redirects: `url_to` may contain `$1` backreferences; applied with `preg_replace($pattern, $url_to, $uri)` in `class-redirector.php` `set_redirect_to_regex()`. `Redirection` plugin's importer un-doubles backslashes in `url_to` (`str_replace('\\\\','\\',…)`). [code]
  - status code = `header_code` (smallint). Allowed 301, 302, 307, 410, 451 (AIOSEO importer whitelist; UI offers the same). Default setting `general.redirections_header_code` = `'301'`. [code]
  - enabled = `status` ∈ `active`, `inactive`, `trashed` (`DB::is_valid_status`, `get_counts`). Trashed rows are purged by `periodic_clean_trash()`; importer should skip `trashed`. [code]
  - hits = `hits`; last access = `last_accessed` (`'0000-00-00 00:00:00'` when never); `created`, `updated` datetimes in site-local time (`current_time('mysql')`). [code]
  - No categories/groups, no notes, no per-redirect query/slash flags. Trailing slash is handled by normalization (below). Query string: always stripped before matching and **appended** to the target if the filter `rank_math/redirection/add_query_string` is true (default) (`class-redirector.php` `redirect()`). [code]
- **Per-post redirect meta:** none. The post editor metabox (`class-metabox.php`) writes a normal row to `rank_math_redirections` and a row in the cache table (`object_type` post/term). Redirects created on trash/slug change (`general.redirections_post_redirect`) also become table rows. [code]
- **Global settings** (option `rank-math-options-general`, via `Helper::get_settings('general.*')`): `redirections_header_code`, `redirections_fallback` (`default`/`homepage`/`custom`), `redirections_custom_url`, `redirections_debug`, `redirections_post_redirect`, `404_monitor_mode` (`simple`/`advanced`), `404_monitor_limit`, `404_monitor_exclude` (array of `pattern`+`comparison`), `404_monitor_ignore_query_parameters`. The fallback is a "redirect all 404s" feature, not importable as a normal redirect. [code]

#### 404 log
`RM/includes/class-installer.php` l.194-203:
```
{prefix}rank_math_404_logs
  id bigint(20) unsigned NOT NULL auto_increment,
  uri varchar(255) NOT NULL,
  accessed datetime NOT NULL default '0000-00-00 00:00:00',
  times_accessed bigint(20) unsigned NOT NULL default 1,
  referer varchar(255) NOT NULL default '',
  user_agent varchar(255) NOT NULL default '',
  PRIMARY KEY (id), KEY uri (uri(191))
```
- `uri` has **no leading slash and no domain** (`class-monitor.php` `capture_404()` l.157-180: `untrailingslashit`, strips home URL), trailing slash removed, query string kept unless `404_monitor_ignore_query_parameters`. Simple mode: one row per URI with counter (`DB::update` -> `update_counter`); advanced mode: one row per hit (`times_accessed` = 1).
- Excluded for status 410/451. Log is auto-cleared when row count reaches `404_monitor_limit`. [code]

#### Detection and lifecycle
- Cheap detection: `SELECT COUNT(*) FROM {prefix}rank_math_redirections WHERE status <> 'trashed'` (table may not exist if the module was never enabled; check `SHOW TABLES LIKE '{prefix}rank_math_redirections'`). Alternative: `get_option('rank_math_modules')` contains `redirections`. [code]
- Deactivate: `deactivate()` only clears rewrite rules/cron; **data stays**. Uninstall (`RM/uninstall.php`): data is removed **only if** filter `rank_math_clear_data_on_uninstall` returns true (default false). Then drops `404_logs`, `redirections`, `redirections_cache`, etc. So tables normally survive plugin deletion. Multisite: per-site tables (`$wpdb->prefix`), `on_delete_blog` lists them. [code]

#### Mapping quirks
- Source pattern for `exact`: stored without leading slash and without domain, case preserved, **trailing slash kept only if the user typed one** (`sanitize_source_url`: URL path, `urldecode`d, subdirectory stripped, `''` and `'/'` rejected). Matching strips trailing slashes on both sides, so slash is effectively ignored for exact. Match uses the URI without query. Fragment-style sources starting with `#` are allowed.
- `contains/start/end` patterns are stored through `FILTER_SANITIZE_SPECIAL_CHARS` (HTML entity encoded: `&` becomes `&#38;`); read side uses `wp_specialchars_decode` in `DB::get_sources`. An importer must decode entities.
- Regex: stored **without delimiters**, delimiter at match time is `@`; a literal unescaped `@` in the pattern would break it. Regex is matched against the URI without leading slash (e.g. `^blog/(.*)$`), so users' `^/…` patterns do not match. Convert when mapping from engines that match with a leading slash.
- Redirects match top-down by `updated DESC`; first hit wins.
- Serialized text column: parse with `unserialize($s, ['allowed_classes'=>false])`. Redirection's importer also validates with `preg_match('/^a:\d+:\{.*\}$/s', …)` (`RED/includes/import-export/importer/class-rank-math.php`).
- Multi-source rows: split to one redirect per source (Redirection plugin does this), or keep multi-source.
- **Files relied on:** `RM/includes/class-installer.php` l.88-100, 193-230, 349-354; `RM/includes/modules/redirections/class-redirection.php`, `class-db.php` (`match_redirections`, `compare_sources`, `get_clean_pattern`, `add`, `update`, `update_iff`, `get_sources`), `class-redirector.php`, `class-metabox.php`; `RM/includes/modules/404-monitor/class-monitor.php`, `class-db.php`; `RM/includes/helpers/class-str.php` l.85-100; `RM/uninstall.php`; `RED/…/class-rank-math.php`.
- **Not verified:** exact Pro-only differences in code (not available); CSV export header names; whether Pro adds columns or tables (docs searched, no schema found).


### All in One SEO (AIOSEO)

- **Versions:** Lite 5.0.4 (`AIO/all_in_one_seo_pack.php`), 2,000,000+ active installs (API); Pro 4.4.5.1 (August 2023, ZIP from Chris, 2026-11-05). Redirects live in **AIOSEO Pro** ("Redirection Manager"). In 4.4.5.1 it is the addon `aioseo-redirects` (namespace `AIOSEO\Plugin\Addon\Redirects`), not in the Pro ZIP; Lite 5.0.4 lists it as merged into Pro (`app/Common/Utils/Addons.php` `$mergedSkus`). The Lite plugin contains **no redirect manager and no schema for the tables**. [code]
- **Tables:** `aioseo_redirects`, `aioseo_redirects_404`, `aioseo_redirects_404_logs`, `aioseo_redirects_hits`, `aioseo_redirects_logs` (`app/Common/Core/Core.php`, `app/Common/Utils/Database.php` in Lite and Pro). No CREATE TABLE in either ZIP. [code]
- **Redirect row, checked against the Pro 4.4.5.1 admin code** (`dist/Pro/assets/js/Redirects.*.js` edits a row with `id`, `source_url`, `regex`, `ignore_slash`, `ignore_case`, `target_url`, `type`, `query_param`, `custom_rules`, `post_id`; its table shows `hits`, `type`, `group`, `enabled`; constants in `dist/Pro/assets/js/constants.*.js`):
  - `source_url`: path relative to the home URL with leading slash (`app/Pro/ImportExport/SeoPress/PostMeta.php` writes `wp_make_link_relative()`), or with `regex = 1` a pattern without delimiters matched against that path; the editor tells users to anchor with `^/`. `ignore_slash`, `ignore_case` are flags.
  - `target_url`: relative (`/new`) or absolute; empty for codes without target.
  - `type`: 301, 302, 303, 304, 307, 308; without target 400, 401, 403, 404, 410, 418, 451, 500 to 505; `0` is "Pass through" (shows the target without a redirect).
  - `query_param`: `ignore` (default), `exact` (any order; not offered for regex), `pass` (ignore and pass on), `utm` (ignore all except UTM).
  - `group`: `manual`, `modified` (Modified Posts), `404` (404 Redirects).
  - `custom_rules`: JSON list of `{type, value, key?, regex?}`; types `login` (value `loggedin` or `loggedout`), `role` (list of roles), `referrer`, `agent` (list: `mobile`, `feeds`, `libraries` or own strings), `cookie` and `header` (key and value), `ip`, `server`, `wp_filter`, `locale`. The editor keeps an empty rule when the last one is removed.
  - `source_url_match`: Rank Math's importer reads it as the match type (`'regex'`), but the Pro admin code never uses that name; the regex flag is `regex`. Unless such a column exists, Rank Math imports AIOSEO regexes as exact redirects.
- **Mapping:** exact or regex (`^` without slash gets one); `ignore_slash`, `ignore_case`, `enabled` as they are; `query_param` `ignore`, `exact`, `pass` as they are, `utm` skipped (wpfair Redirect passes on all parameters or none); codes outside ours skipped, `0` skipped with its own reason; group `modified` and `404` become a group, `manual` none; a single `login` rule or a `role` rule with one role that exists on the site becomes a condition, any other rule or more than one rule skips the redirect (how several rules combine is in the addon, not checked). Hits are not taken over, as for every source.
- **404 log:** `aioseo_redirects_404` and `aioseo_redirects_404_logs`; columns **not verified** (the addon writes them). The importer reads `_404_logs` grouped by `url` only when it has the columns `url` and `created` (UTC), `referrer` when present.
- **Detection:** `SELECT COUNT(*) FROM {prefix}aioseo_redirects`, table checked first. Lite alone never creates it.
- **Lifecycle:** Tables are created by Pro. Deactivate keeps data. Uninstall (`app/Common/Main/Uninstall.php`): drops all tables from `getDbTables()` (including `aioseo_redirects*`) and deletes `aioseo_%` options **only if** AIOSEO option `advanced.uninstall` ("Delete data on uninstall") is set (stored JSON in option `aioseo_options`, `shouldDropData()`). Default: data stays. Multisite: tables per site prefix. [code]
- **Still open:** CREATE TABLE, the 404 columns, and whether later Pro versions (redirects merged into Pro) changed the row. A table export from a live site settles all three.


### SEOPress

- **Version:** free `wp-seopress` 10.4 (`SP/seopress.php`), 300,000+ active installs (API). Tiers: **Free** = per-post and per-term redirect meta; **Pro** = redirect manager and 404 monitor (menu "SEO > PRO > Redirections / 404"; https://www.seopress.org/support/guides/redirections/ [docs]). The free plugin ships the code that edits `seopress_404` posts (metabox in `SP/inc/admin/metaboxes/admin-metaboxes.php` l.377) but **does not register the CPT** (`grep register_post_type` finds none), so the CPT comes from Pro. [code]

#### Free: per-post and per-term redirects
Post meta (and term meta with the same keys) [code: `SP/inc/admin/metaboxes/admin-metaboxes.php` l.610-660; `SP/inc/functions/options-redirections.php`; `SP/inc/admin/metaboxes/admin-term-metaboxes.php`]:
| meta_key | values |
|---|---|
| `_seopress_redirections_enabled` | `'yes'` (key deleted when off) |
| `_seopress_redirections_type` | `'301'`, `'302'`, `'307'` (410/451 only for the CPT) |
| `_seopress_redirections_value` | target URL, `sanitize_url`'d (stored as typed, absolute or relative) |
| `_seopress_redirections_logged_status` | `both`, `only_logged_in`, `only_not_logged_in` (empty = both) |
- Source is implicit: the post's permalink (or term link). Redirect fires on `template_redirect`-style hook `seopress_redirections_hook()` via `wp_redirect( value, type )`, only when `enabled === 'yes'`, type and value both set, and the login status matches.
- Not stored: hits, last access, regex, query handling (the CPT-only field `_seopress_redirections_param`).
- Detection: `SELECT COUNT(*) FROM {prefix}postmeta WHERE meta_key='_seopress_redirections_enabled' AND meta_value='yes'` (and `termmeta`). Redirection's importer uses exactly this, restricted to `post_status='publish'` and `post_type != 'seopress_404'` (`RED/…/class-seopress.php` `get_redirect_posts()`). Include non-published statuses only if wanted.

#### Pro: redirect manager (CPT `seopress_404`)
Evidence: Rank Math's SEOPress importer (`RM/includes/admin/importers/class-seopress.php` `redirections()` l.267-300), Redirection's importer (`RED/…/class-seopress.php`, mapper `seopress_404()`), SEOPress's own SmartCrawl migrator (`SP/inc/admin/ajax/migrate/smart-crawl.php` l.700-780, which **creates** such posts), `SP/inc/admin/metaboxes/admin-metaboxes-form.php` l.680-840. [importer + code, high]
- One row = one `wp_posts` row, `post_type = 'seopress_404'`.
  - `post_title` = **source** (path as typed, e.g. `old-page` or `/old-page`; SmartCrawl migrator stores whatever source it had; SEOPress builds the test link as `home . '/' . ltrim(post_title,'/')`).
  - `post_name` = `sanitize_title(source)` (irrelevant).
  - `post_status`: `publish` = active; any other (`draft`) = inactive (Rank Math maps `publish` → active). Trash rows are deleted-pending; skip `trash`.
  - Post meta, same keys as above plus: `_seopress_redirections_enabled` = `'yes'` (needed for the rule to count; Redirection requires it), `_seopress_redirections_enabled_regex` = `'yes'` (source is a regex; **delimiters unknown**, not verified), `_seopress_redirections_param` ∈ `exact_match`, `without_param`, `with_ignored_param` (= ignore params and pass them on), `_seopress_redirections_type` ∈ `301,302,307,410,451` (SmartCrawl also uses 308), `_seopress_redirections_value` = target URL, `_seopress_redirections_logged_status`.
  - Hits, last access, categories, notes: **not seen in any importer**; Pro may store a counter (the 404 monitor "counts how many times a 404 was detected", https://www.seopress.org/support/guides/redirections/), key name **unverified**.
- **404 log = the same CPT.** A logged 404 is a `seopress_404` post **without** `_seopress_redirections_type` meta; converting it to a redirect sets that meta. SEOPress's own gist filters `seopress_export_404_query` with `meta_query key=_seopress_redirections_type compare=NOT EXISTS` to export only plain logs (https://gist.github.com/wp-seopress/87028df9ceb86d039e7c299b8a57b95b) [docs]. Hook `seopress_after_create_404( $post_id )` since 8.8 fires after a log post is inserted (https://www.seopress.org/support/hooks/run-action-after-a-404-error-is-inserted.md) [docs]. Hit count and referrer/user-agent meta keys: **not found**; Redirection's importer ignores logs.
  - Importer rule: only take `seopress_404` posts where `_seopress_redirections_type` AND `_seopress_redirections_value` (or type in 410/451) exist. Redirection additionally requires `_seopress_redirections_enabled = 'yes'` and `post_status = 'publish'`.
- **Settings (Pro):** options `seopress_pro_option_name` array with keys `seopress_404_enable`, `seopress_404_redirect_home` (`none`/`home`/`custom`), `seopress_404_redirect_custom_url`, `seopress_404_redirect_status_code`, `seopress_404_disable_automatic_redirects` (names from Rank Math's importer l.555-570 and SEOPress's `RankMath.php` importer l.224-245; which option holds them: `seopress_pro_option_name` is **recalled, not verified**). Toggle: option `seopress_toggle['toggle-404']`.
- **Detection:** `SELECT COUNT(*) FROM {prefix}posts p JOIN {prefix}postmeta m ON m.post_id=p.ID AND m.meta_key='_seopress_redirections_type' WHERE p.post_type='seopress_404'`. `post_type_exists('seopress_404')` only works while Pro is active; the posts remain in the DB otherwise.
- **Lifecycle:** deactivation keeps everything. `SP/uninstall.php` deletes `_seopress_%` postmeta, all `seopress_404` posts with their meta, `seopress_%` options, **only if** the constant `SEOPRESS_UNINSTALL` is defined true in wp-config. Default: data stays. [code]
- **Mapping quirks:**
  - Source: `post_title` may or may not have a leading slash; for non-regex Redirection prepends `/` (`seopress_404()`), Rank Math strips it. Normalize on import.
  - Regex: flag + raw pattern in `post_title`; capture groups in the target "since SEOPress PRO 5.5" [docs]. Delimiters/case flags unknown.
  - Target: absolute or relative as typed; 410/451 have an empty `_seopress_redirections_value`.
  - Query handling via `_seopress_redirections_param` (three options, see above). Default when meta missing: assume `exact_match` [unverified].
  - Post meta is plain strings; no serialization. Multisite: posts per site.
  - Free-tier per-post redirects have implicit source = permalink; use `get_permalink()` / `get_term_link()` and take only the path (as Redirection's `get_path()` and Rank Math's importer do). These break if the post is unpublished or the permalink changes.
- **Files relied on:** `SP/uninstall.php` l.55-80, 131-134; `SP/inc/admin/metaboxes/admin-metaboxes.php` l.377, 440-460, 610-660; `SP/inc/admin/metaboxes/admin-metaboxes-form.php` l.680-840; `SP/inc/functions/options-redirections.php`; `SP/inc/admin/ajax/migrate/smart-crawl.php` l.684-780; `SP/seopress-functions.php` l.1455-1530; `RM/includes/admin/importers/class-seopress.php` l.267-345, 555-570; `RED/…/class-seopress.php`, `class-redirect-item-mapper.php` (`seopress_content`, `seopress_404`).
- **Could not verify:** Pro CPT registration code (supports, capabilities, statuses), hit-count/referrer meta keys, regex delimiter, default for `_seopress_redirections_param`.


### Notes on the SEO suites
- Normalize sources to a path with a single leading slash, no domain, no query (unless the engine matches the query). Rank Math and often AIOSEO store without the slash.
- Regex flavours differ: Rank Math `@…@`, matching against the path **without** leading slash; Redirection matches with the leading slash; Yoast and SEOPress delimiters unknown. Test-compile each pattern; report non-convertible ones.
- Match types contains/start/end exist only in Rank Math (and probably AIOSEO); convert to regex like Redirection's Slim SEO mapper does (`^…`, `…$`, `.*…*`) or drop with a report.
- Only Rank Math carries hits and last-access data; AIOSEO carries a hits table (columns unknown); Yoast and SEOPress carry none.
- All four keep data after deactivation; deletion removes it only with an opt-in (Rank Math filter, AIOSEO "delete data" setting, SEOPress constant). Yoast Premium: unverified.
- Sources used: foreign plugin importers (Rank Math 1.0.281, Redirection 5.10.1), vendor docs (seopress.org, rankmath.com, yoast.com gists), no foreign code executed.

## Further plugins

Research date: 2026-11-03. Method: WordPress.org plugin API (`query_plugins` for `redirect`, `404`, `301`, `redirection`, `short link`, `url redirect`, `link cloaking`, `broken link`, 2 pages each; `plugin_information` per slug), `latest-stable.zip` per plugin unzipped into `~/Projekte/wpfair/plugin-research/wpfair-redirect/<slug>/`, read with grep/sed/cat only. Nothing was executed or installed. Everything below is read from source; no plugin was run, so no behaviour was observed at runtime. Install counts are the API's rounded buckets.

Redirection (5.10.1) importers, read from `redirection/redirection/includes/import-export/importer/class-plugin-registry.php` and the CLI help (`includes/plugin/class-cli.php:125`): `wp-simple-redirect`, `seo-redirection`, `safe-redirect-manager`, `wordpress-old-slugs`, `rank-math`, `quick-redirects`, `pretty-links`, `seopress`, `slim-seo`, `eps-301-redirects`, `yoast-seo`. Not covered by others and therefore researched here: SEO Redirection, Pretty Links, Slim SEO, WordPress old slugs (core).

Other importers found while reading (useful as a cross-check of what the market imports): 404 Solution imports from Rank Math, Yoast Premium, AIOSEO, Safe Redirect Manager, Redirection (`404-solution/includes/import/CrossPluginImporter.php`). 404 to 301 imports from Redirection, "WebFactory" (the `{prefix}redirects` table or option `eps_redirects`, i.e. EPS 301 Redirects) and CSV (`404-to-301/app/Main/Importer/Sources/`). URL Shortify imports from Pretty Links, ThirstyAffiliates, EPS 301, Simple 301, Redirection, LinkCentral, MTS Short Links, Shorten URL (`url-shortify/lite/includes/Admin/Controllers/Importers/`). BetterLinks imports from Pretty Links, Simple 301 Redirects, ThirstyAffiliates (`betterlinks/includes/Tools/Migration/`).

### Candidate table

Priority: A = real redirect manager or large base with its own data, worth an importer; B = niche or per-post only; C = tiny or special case.

| Slug | Installs | Decision | Priority | Reason |
|---|---|---|---|---|
| pretty-link | 200,000 | kept | A | Redirection imports it; table `prli_links`, slug to URL, 301/302/307 |
| 404-to-301 | 100,000 | kept | A | Own tables for redirects and 404 log (v4, owned by AIOSEO); legacy v3 table and option too |
| redirect-redirection | 100,000 | kept | A | "Redirection" by Socialdude (not John Godley's), own tables with rules and logs |
| permalink-manager | 100,000 | kept | A | Options `permalink-manager-redirects` and `-external-redirects` (old URIs per post/term) |
| all-404-redirect-to-homepage | 200,000 | kept | B | One global 404 target plus 404 log table; no per-URL rules |
| autodescription (The SEO Framework) | 200,000 | kept | B | Per-post, per-term, per-PTA and homepage redirect field, always 301 |
| siteseo | 400,000 | kept | B | SEOPress fork: per-post and per-term redirect meta; sitewide 404 redirect is not in the free code |
| page-links-to | 100,000 | kept | B | Post meta `_links_to`, always 301 |
| slim-seo | 70,000 | kept | A | Redirection imports it; option `ss_redirects` plus 404 log table |
| seo-redirection | 10,000 | kept | A | Redirection imports it; table `WP_SEO_Redirection`, 404 table, history table |
| 301-redirects (WebFactory) | 30,000 | kept | A | Table `ts_redirects`, 404 log in an option |
| betterlinks | 20,000 | kept | A | Link shortener plus redirects, table `betterlinks`, wildcards |
| thirstyaffiliates | 30,000 | kept | B | CPT `thirstylink`, post meta `_ta_*`, cloaked links |
| url-shortify | 10,000 | kept | B | Own shortener table `kc_us_links`; 5 importers show the same market |
| smartcrawl-seo | 10,000 | kept | B | Table `smartcrawl_redirects` |
| 404-solution | 10,000 | kept | B | Own redirect, condition and log tables, 404 capture |
| squirrly-seo | 30,000 | kept | C | Per-URL redirect inside a serialized blob in table `qss` |
| link-juice-keeper | 10,000 | kept | C | Global 404 target plus a 404 log table |
| simple-post-redirect | 10,000 | kept | C | One post meta key, 301 only |
| WordPress core old slugs | n/a | kept | B | Post meta `_wp_old_slug`; Redirection has an importer for it (see end) |
| redirection, safe-redirect-manager, simple-301-redirects, eps-301-redirects, quick-pagepost-redirect-plugin, wordpress-seo (Yoast Premium), seo-by-rank-math, all-in-one-seo-pack, wp-seopress | n/a | dropped | | Covered by other groups |
| surerank | 300,000 | dropped | | Redirects are Pro only. The free code only counts option `surerank_redirections` (`inc/analytics/analytics.php:595`). No code for its structure; cannot verify |
| seo-simple-pack | 100,000 | dropped | | Only redirects attachment, archive and taxonomy pages to home; stores no rules |
| 404-to-homepage | 60,000 | dropped | | No option, table or meta written (grep found none) |
| wp-404-auto-redirect-to-similar-post | 30,000 | dropped | | No option, table or meta written (grep found none) |
| redirect-404-error-page-to-homepage-or-custom-page | 10,000 | not examined | | Same pattern as All 404 Redirect to Homepage (global target plus log); not downloaded |
| shortcode-redirect | 10,000 | not examined | | Redirect is a shortcode in content; not downloaded |
| broken-link-checker, broken-link-checker-seo | 500,000 / 200,000 | dropped (by description only) | | Link checkers, no user redirects and no request 404 log; not downloaded |
| custom-permalinks | 100,000 | dropped (by description only) | | Stores custom permalinks, not redirects; not downloaded |
| wpcf7-redirect, cf7-redirection, contact-form-7-extras, wc-thanks-redirect, login redirect plugins, https-redirection, wp-force-ssl | various | dropped | | Redirect after form, login or to HTTPS; no URL map |
| linkcentral, mts short links, shorten-url | 400 / n/a / n/a | dropped | | Below the 10,000 threshold (only found through URL Shortify's importers) |

### pretty-link

- Version checked 4.0.18 (a 4.0 rewrite of v3), 200,000 installs, last updated 2026-10-21. Pro code is bundled in the zip but not examined.
- Storage: table `{prefix}prli_links` (`src/Database/Migrator.php:378-420`):
  `id`, `name`, `description`, `url` (target, TEXT), `slug` (VARCHAR 255, no leading slash, may contain `/`, e.g. `go/abcd`), `nofollow`, `sponsored`, `track_me`, `param_forwarding` (VARCHAR: `'on'`/`'off'`, `''`/`'0'` count as off, `Engine.php:1097`), `redirect_type` (VARCHAR, column default `'307'`, plugin setting default `'302'`, `Options/Store.php:35`), `created_at`, `updated_at`, `group_id` (legacy), `link_cpt_id` (legacy CPT id), `prettypay_link` (1 for Stripe pay links, not redirects), `new_window`, `clicks`, `uniques`, `deleted_at` (soft delete, NULL = live), `source` (`admin`, `user`, `public`).
- Related tables: `prli_clicks` (hit log, one row per click, `Migrator.php:422-447`: `id`, `ip`, `browser` (the full user agent, `ClickWriter.php` `writeRow()`), `btype`, `bversion`, `os`, `device_type` (only in "extended" tracking, parsed with Matomo DeviceDetector), `referer` (the full Referer header, query string included), `host` (reverse DNS, extended only), `uri` (request URI), `robot`, `first_click`, `created_at` (UTC, `current_time('mysql', true)`), `link_id`, `vuid` (visitor ID), `country` (two letters or `''`; geolocated in extended tracking, otherwise only from the cache of earlier lookups), `user_id`; indexes `link_id_created_at (link_id, created_at)`, `link_id_vuid`, `link_id_first_click`, `created_at`, `country`, `ip`, `vuid`). Bots are not written unless their IP is on the allow list; the mode "count" writes no rows, only the metas `static-clicks` and `static-uniques`. Imported (#207), all grouped in SQL with `created_at` from the first day the retention keeps: per day the clicks, flagged bots and clicks with a referrer; per day and `country`; the 1,000 busiest groups of day, user agent and `robot`; the 1,000 busiest groups of day and `referer`; the total and the latest `created_at` over all days for the counter. The tail is approximated: clicks beyond the 1,000 user agents count as an unknown device (bots by `robot`), beyond the 1,000 referrers as an "other" page, so the mobile share and bots by user agent can come out a little low on links with very many different visitors. `ip`, `vuid`, `user_id`, `uri` and `host` are not read.
- Further related tables: `prli_link_metas` (`link_id`, `meta_key`, `meta_value`; PrettyPay and Pro data), `prli_link_terms` (category/tag pivot, empty without Pro), `prli_geo_cache`, `prli_geo_pending`. Options: `prli_options` (settings blob), `prli_migration_state`.
- Per redirect:
  - Source: `/` + `slug`, matched against the request path with the home path and `index.php/` stripped, URL-decoded (`Engine.php:640-674`). Exact match; slug charset is restricted (`SLUG_CHAR_CLASS`). No regex, no wildcard. Case sensitivity not verified.
  - Target: `url`, absolute (or relative; not verified). Parameter forwarding via `param_forwarding`.
  - Status: allow list `301`, `302`, `307`; anything else falls back to 302 (`Engine.php:300-302`). Non-HTTP values such as `prettypay_link_stripe` go to a filter.
  - Enabled flag: none; trashed = `deleted_at IS NOT NULL`.
  - Hits: `clicks`, `uniques` columns (aggregates), raw rows in `prli_clicks`. The import counts the rows of `prli_clicks`, not `clicks`, so the counter matches the history it brings. Groups: `group_id` (v3 groups table not verified in v4), categories only via Pro. Notes: `description`, title: `name`.
- 404 log: none.
- Detection: `SELECT COUNT(*) FROM {prefix}prli_links WHERE deleted_at IS NULL AND prettypay_link = 0` after checking the table exists (`SHOW TABLES LIKE`). Redirection's detection uses `get_option('prli_db_version')` (`class-pretty-links.php:56`); that option name does not occur anywhere in the 4.0.18 source, so it can only be present on sites that upgraded from v3 and kept it. Do not rely on it.
- Survives uninstall: yes. `uninstall.php` -> `src/Install/Uninstaller.php` only clears cron events and three transients; tables and options stay by design.
- Quirks:
  - Redirection's importer selects `SELECT * FROM prli_links` without filtering `deleted_at` or `prettypay_link`, so trashed links and pay links would be imported (`class-pretty-links.php:19`). Filter them.
  - Slug has no leading slash; Redirection prefixes `/`. A site installed in a subdirectory strips the home path first.
  - Soft-deleted rows keep their slug; the same slug can exist again as a live row (uniqueness is checked against live rows, not verified further).
  - Pretty Links links are also served for alternative domains (`stripAltDomainPath`); ignore for import.

### 404-to-301

- Version 4.0.5, 100,000 installs, last updated 2026-09-30. Since v4 the code lives in an AIOSEO namespace (`AIOSEO\FourNotFour`). File `app/Db/Schema.php`.
- Storage v4: three tables, created with dbDelta:
  - `{prefix}404_to_301_redirects` (`Schema.php:45`): `id`, `source` varchar 2048, `source_hash` char(40) UNIQUE, `match_type` (`exact`, `prefix`, `regex`), `target_type` (`link`, `page`, `none`), `target_url`, `target_page_id`, `redirect_type` smallint (default 301; allowed 301, 302, 303, 307, 308, 410, 451, `Traits/Helpers/Redirects.php:25-66`), `is_active`, `hits`, `last_hit_at`, `notes`, `modified_by`, `query_handling` (`ignore`, `preserve`, `require`), `created_at`, `updated_at`.
  - `{prefix}404_to_301_logs` (`Schema.php:112`): `url`, `url_hash` UNIQUE, `ref`, `ip` varbinary(16) (packed), `ua`, `method`, `hits`, `redirect_id`, `status` (0 open, 1 ignored, 2 fixed, `Models/Log.php:40-42`), `override_redirect`, `override_email`, timestamps. One row per distinct URL with a hit counter.
  - `{prefix}aioseo_404_to_301_cache` (internal).
- Options: `aioseo_404_to_301_options` (nested settings; global fallback under `redirects`: `enabled`, `statusCode`, `target`, `link`, `pageId`; `Options/Options.php:42-49`), `aioseo_404_to_301_options_internal`.
- Legacy v3 data (still read by the plugin's own migrator): table `{prefix}404_to_301` with at least `id`, `url`, `ref`, `ip`, `ua`, `date`, `redirect`, `options` (serialized, key `type` = status code); option `i4t3_gnrl_options`; `options` is read via `unserializeSafely` (`app/Main/Migration/Migrator.php:214, 370`). The v3 CREATE TABLE is not in the v4 code, so column types are unverified.
- Matching: order exact (sha1 of normalized path), then prefix (longest first), then regex (`Models/Redirect.php:189-205`). Normalization: strip scheme and host, drop query, `rawurldecode`, strip trailing slash, lowercase, force leading slash, strip home path (`Traits/Helpers/Urls.php:23-53`). Regex: bare or delimited PCRE (`/` or `#` as first char means delimited, otherwise wrapped in `#...#`); target placeholders `$1` and `${1}` (`Models/Redirect.php:391-405, 764`). Source with query is only distinguished from the same path when `query_handling = require` (hash then includes the query).
- Detection: `SELECT COUNT(*) FROM {prefix}404_to_301_redirects` and `SELECT COUNT(*) FROM {prefix}404_to_301_logs`; legacy: `{prefix}404_to_301` exists (`SELECT 1 ... LIMIT 1`, the plugin itself uses a probing SELECT because `SHOW TABLES LIKE` failed in its CI, `Migrator.php:496-520`).
- Survives uninstall: no. `uninstall.php` drops all tables and deletes all options, always, no "keep data" switch. An importer must run before the plugin is deleted.
- Quirks:
  - `target_type = none` with 410/451 are terminal statuses, not redirects.
  - `target_type = page` stores a post ID; resolve with `get_permalink` at import time.
  - Hash collision on `source_hash`: the same source twice with different `query_handling` is possible only for `require`.
  - Redirection's importer does not support this plugin.

### redirect-redirection

- Plugin "Redirection" by Socialdude, slug `redirect-redirection`, version 1.4.0, 100,000 installs, last updated 2026-10-12. Not the same as John Godley's `redirection`.
- Storage (`includes/irrp-db-manager.php:89-151`, constants in `includes/irrp-constants.php:24-37`):
  - `{prefix}irrp_redirections`: `id`, `from` varchar 250 (full URL, with `home_url()` prepended when the user typed a path), `match` varchar 250 (path part of `from`, used as lookup key), `to` varchar 250, `status` tinyint (1 = on), `timestamp` bigint, `type` (`redirection` simple redirect, `redirection_rule` rule-based).
  - `{prefix}irrp_redirectionmeta`: `redirect_id`, `meta_key`, `meta_value`. Per-redirect settings as meta (defaults in `includes/settings/irrp-settings.php:50-65`): `ignore_trailing_slashes`, `ignore_parameters`, `ignore_case`, `pass_on_parameters`, `redirect_code` (default 301), `redirect_options`, rule groups (login state, role, referrer, agent, cookie, IP, server, language, each with an `enabled` flag). For `redirection_rule` rows, meta keys `criterias` and `action`, both `maybe_serialize`d arrays; the criteria values can be `regex-match` (`irrp-helper.php:412`).
  - `{prefix}irrp_redirection_logs`: `redirect_id`, `request_url`, `response_url`, `request_date`, `request_timestamp`, `request_code`, `response_code`, `log_code` (`is_404_no_redirect`, `is_404_redirect_fixed`, `is_404_redirect`, `is_not_404_redirect`), `extras`, `count`. This doubles as the 404 log (rows with `is_404_no_redirect`).
  - `{prefix}irrp_referer_urls` (admin UI state). Options: `irrp_redirection` (main), `irrp_cron_log_delete`, `irrp_logs_status`, `irrp_auto_redirects`.
- Per simple redirect: source `match` (path; query is handled via `ignore_parameters`), target `to`, status code from meta `redirect_code`, enabled via `status`, hits only through log rows, no groups, no notes column.
- Detection: `SELECT COUNT(*) FROM {prefix}irrp_redirections WHERE type = 'redirection'` (and `'redirection_rule'` for rules).
- Survives uninstall: no. `uninstall.php` deletes option `irrp_redirection` and calls `dropTables()`.
- Quirks: `from` and `to` are absolute URLs for site-local paths (`home_url()` prepended, `irrp-helper-ajax.php:96-97`); external `to` is forced to `https://`. Rule-type rows have empty `from`/`match` and keep everything in serialized meta, so they need a separate mapper (or are skipped). The disallowed-character check rejects `* ( ) [ ] { } ^ $ ! |` in the simple form, so simple rows contain no wildcard syntax; regex only exists in rules. Not verified: the exact structure of the `criterias` array beyond the `criteria`/`value` keys.

### permalink-manager

- Permalink Manager Lite 2.6.1, 100,000 installs, last updated 2026-10-13. Not a redirect manager, but its "custom redirects" are real user data and old permalinks.
- Storage, all autoloaded options (`permalink-manager.php:152-155, 303-305`):
  - `permalink-manager-redirects`: array keyed by element id; posts by numeric ID, terms as `tax-{term_id}`; each value is a list of old URIs (no leading or trailing slash, sanitized, lowercase). Redirect goes to the current permalink of the element (`includes/core/permalink-manager-core-functions.php:726-757`).
  - `permalink-manager-external-redirects`: element id (same key scheme) => absolute external URL (`esc_url_raw`), always 301 (`...core-functions.php:708-718`).
  - `permalink-manager-uris`: custom permalinks per element (not a redirect, but the target of the redirects above). Settings: `permalink-manager` (`general.redirect` = status code for canonical redirects, `general.extra_redirects` = on/off for the custom redirects).
- Per redirect: source = old URI string (matched on `$wp->request`, lowercase, URL-decoded variant, plus `uri/endpoint` variant), target = permalink of the post/term at request time (not stored), status = `general.redirect` setting for old-URI redirects (the code at `...core-functions.php:908` passes `$redirect_mode`); external = 301. No regex, no enabled flag, no hits, no groups, no notes.
- 404 log: none.
- Detection: `get_option('permalink-manager-redirects')` non-empty array, or `permalink-manager-external-redirects`. Count = sum of list lengths + external count.
- Survives uninstall: yes. The plugin has no `uninstall.php` in the zip (`ls`); options stay.
- Quirks: the source is a path without leading slash; the target is dynamic (renaming the post changes it), so an import must resolve `get_permalink()` at import time and will freeze it. The extra-redirects feature can be switched off while data exists, so the importer should offer the data regardless of `general.extra_redirects`. A multisite uses `get_blog_option` per blog.

### all-404-redirect-to-homepage

- Version 5.8, 200,000 installs, last updated 2026-10-24. Publisher Clogica (same as SEO Redirection).
- Storage: no per-URL rules. Option `options-404-redirect-group` (`OPTIONS404`, `all-404-redirect-to-homepage.php:16`): `p404_redirect_to` (target URL, default `site_url()`), `p404_status` ('1' on), `p404_redirect_type` ('301' or '302' only, `:589-593`), `p404_execlude_media`, `p404_logging_status`, `p404_logging_expiration_date`, `img_p404_status`, `image_id_p404_redirect_to`, `links` (counter).
- 404 log: table `{prefix}redirects_404` (`functions.php:82-99`): `id`, `url` TEXT, `ip_address` varchar(45), `referrer` TEXT, `count`, `last_redirected`, `created_at`. One row per URL with a counter; written only when the plugin redirects a 404.
- Mapping: one global fallback rule "any unmatched request -> `p404_redirect_to`". wpfair Redirect can only import this if it has a global 404 fallback setting; otherwise only the log is useful. The log rows are 404 URLs, not redirects.
- Detection: `get_option('options-404-redirect-group')`, and `SELECT COUNT(*) FROM {prefix}redirects_404`.
- Survives uninstall: yes. `uninstall.php` only clears an htaccess marker for images in uploads.

### autodescription (The SEO Framework)

- Version 5.2.0, 200,000 installs, last updated 2026-10-14. Redirect is a per-object field, not a redirect manager.
- Storage (constants in `bootstrap/define.php:89-112`; defaults in `inc/classes/data/plugin/*.php`):
  - Posts and pages: plain post meta key `redirect` (no underscore prefix, `data/plugin/post.class.php:200`; it is a visible custom field), one value per post, an absolute or relative URL, sanitized with `sanitize_url` (http/https only).
  - Terms: term meta `autodescription-term-settings`, an array with key `redirect` (`term.class.php:127`).
  - Post type archives: nested in the site option `autodescription-site-settings` under `pta` => `{post_type}` => `redirect` (`pta.class.php:118`).
  - Homepage: key `homepage_redirect` in `autodescription-site-settings` (`setup.class.php:246`).
  - Author archives: user meta `autodescription-user-settings`, array key `redirect`.
- Status code: always 301 (filter `the_seo_framework_redirect_status_code`, `front/redirect.class.php:73`). No regex, no flags, no hits, no log. Source is the URL of the object itself (derive from the post permalink, term link, archive link). External targets allowed by default (`allow_external_redirect` filter, default true).
- Detection: `SELECT COUNT(*) FROM {prefix}postmeta WHERE meta_key = 'redirect' AND meta_value <> ''` (note the key is ambiguous with other plugins; SureRank's importer comments on this, `surerank/inc/importers/seo-framework/constants.php:69`); `SELECT COUNT(*) FROM {prefix}termmeta WHERE meta_key = 'autodescription-term-settings' AND meta_value LIKE '%redirect%'` as a coarse check, then unserialize.
- Survives uninstall: yes. No `uninstall.php` and no `register_uninstall_hook` in the zip (grep).
- Quirks: a stored redirect on an unpublished post does nothing until publish (`seobar/builder/page.class.php:1122`); import only published objects. The post meta key `redirect` may also be written by other tools.

### siteseo

- SiteSEO 1.4.2, 400,000 installs, last updated 2026-09-24. A SEOPress fork (the importer reads `_seopress_redirections_*`, `main/import.php:404-409`), so data layout equals SEOPress with `_siteseo_` prefix.
- Storage: post meta and term meta, same keys for both (`main/metaboxes/settings.php:80-85, 161-164`; front end at `main/googleanalytics.php:600-715`):
  - `_siteseo_redirections_enabled` ('1' / 'yes' checkbox; for the global 404 post the code compares to `'yes'`),
  - `_siteseo_redirections_value` (target URL),
  - `_siteseo_redirections_type` (301, 302, 307; 410 and 451 shown for 404 context),
  - `_siteseo_redirections_param` (`exact_match`, `without_param`, `with_ignored_param`),
  - `_siteseo_redirections_logged_status` (`both`, `only_logged_in`, `only_not_logged_in`),
  - `_siteseo_redirections_enabled_regex` (read by the importer; not used in the free front end that I read).
- Sitewide 404 redirect: the front end queries a post type `siteseo_404` (`googleanalytics.php:626`), but the free zip never registers that post type (grep for `register_post_type` finds nothing). I could not verify where those posts come from; likely the Pro add-on. No table and no log in the free zip.
- Detection: `SELECT COUNT(*) FROM {prefix}postmeta WHERE meta_key = '_siteseo_redirections_enabled' AND meta_value <> ''`, same for `termmeta`.
- Survives uninstall: yes. `Install::uninstall` (`main/install.php:25`) deletes options only; post and term meta remain.
- Quirks: source is the object's own URL, so the importer must resolve post/term permalinks. If SEOPress is covered by another group, reuse that mapper with the `_siteseo_` prefix.

### page-links-to

- Version 3.4.1, 100,000 installs, last updated 2026-04-04.
- Storage: post meta on any post type (`classes/plugin.php:28-29`): `_links_to` (target URL, absolute, server-relative `/...` or protocol-relative `//...`; `www.` is auto-prefixed with `http://`), `_links_to_target` (`_blank` or absent). The old `_links_to_type` is deleted on the fly.
- Redirect: only on a singular view of the post, always `wp_redirect($link, 301)` (`plugin.php:780`); also rewrites the permalink output everywhere (menus, lists) to the target. Relative targets are made absolute via `HTTP_HOST` (`absolute_url`, `plugin.php:843`).
- Per redirect: source = the post's own permalink; target = `_links_to`; status 301 fixed; new tab flag; no regex, no enabled flag, no hits, no log.
- Detection: `SELECT COUNT(*) FROM {prefix}postmeta WHERE meta_key = '_links_to' AND meta_value <> ''`.
- Survives uninstall: yes (no uninstall code).
- Quirk: the post is meant to stay as a "stub" for the old URL; importing it as a redirect requires a published post.

### slim-seo

- Version 4.11.4, 70,000 installs, last updated 2026-10-20. File `src/Redirection/`.
- Storage:
  - Redirects: option `ss_redirects` (constant `SLIM_SEO_REDIRECTS`, `slim-seo.php:33`; `src/Redirection/Database/Redirects.php`). Associative array keyed by `uniqid()`; new rows are prepended; order is evaluation order. Row keys: `from`, `to`, `type` (301, 302, 307, 410; `Helper.php:6-11`), `condition` (`exact-match`, `contain`, `start-with`, `end-with`, `regex`), `enable` (bool), `ignoreParameters` (bool), `note`.
  - Settings: keys in option `slim_seo` (`Settings.php:69-97`): `case_sensitive` (default 0), `force_trailing_slash`, `redirect_www`, `enable_404_logs`.
  - Per-post old permalinks: post meta `_ss_old_permalink` (multiple rows per post, `Helper.php:87-94`); a request that is a 404 and equals an old permalink gets a 301 to `get_permalink($post_id)` (`Redirection.php:195-220`). This is auto-generated data (hierarchical slug changes).
  - 404 log: table `{prefix}slim_seo_404` (`Database/Log404.php`): `id`, `url` varchar 255, `hit`, `created_at`, `updated_at`; created lazily on the settings screen when `enable_404_logs` is on, marker option `ss_redirection_db_version`.
- Normalization: `Helper::normalize_url` strips `home_url()`, trims slashes (leading and trailing), `/` for empty, decodes entities (`Helper.php:67`). Source is stored without leading slash. Matching `contain`/`start-with`/`end-with` is on the full normalized URL, case-insensitively unless `case_sensitive`. Regex: `from` is wrapped as `/{from}/i` after escaping `/`, matched with `preg_match` against the normalized URL, target uses `preg_replace` (so `$1` works) (`Redirection.php:54-66`). With `ignoreParameters` the query is cut before matching.
- Redirection's mapper (`class-redirect-item-mapper.php:42-72`) skips disabled rows, turns `start-with`, `end-with`, `contain` into regexes, and ignores `ignoreParameters`, `note` and `410` handling beyond `action_code`. A 410 row has no `to` in some cases; the mapper drops rows with empty `to`, so 410 rows are lost there.
- Detection: `get_option('ss_redirects')` is a non-empty array; `SELECT COUNT(*) FROM {prefix}slim_seo_404` if `get_option('ss_redirection_db_version')`.
- Survives uninstall: only if `SLIM_SEO_DELETE_DATA` is not defined as true. `uninstall.php` returns early unless that constant is true, then deletes `slim_seo`, `slim_seo_db_version`, `ss_redirects`, `ss_redirection_db_version` and drops `slim_seo_404`.

### seo-redirection

- Version 9.19, 10,000 installs, last updated 2026-07-26. Single file `seo-redirection.php` (publisher Clogica).
- Storage (`seo-redirection.php:1277-1440`; all tables MyISAM, the code converts InnoDB back to MyISAM):
  - `{prefix}WP_SEO_Redirection` (note the mixed case): `ID`, `enabled` (1/0), `redirect_from` varchar(191) UNIQUE (relative path), `redirect_from_type` (`Page`, `Folder`, `Regex`), `redirect_from_folder_settings` (1 only folder, 2 folder and content, 3 only content), `redirect_from_subfolders` (0 include, 1 exclude), `redirect_to` varchar(255), `redirect_to_type` (`Page`, `Folder`), `redirect_to_folder_settings` (1 normal, 2 wildcard: append the remaining path), `regex` (the compiled matching pattern, empty for plain pages), `redirect_type` ('301', '302', '307' as string), `url_type` (1 = custom rule, 2 = created from a post), `postID`, `import_flag`, `hits`, `access_date`.
  - `{prefix}WP_SEO_404_links` (404 log): `ID`, `ctime`, `link` UNIQUE, `referrer`, `ip`, `country`, `os`, `browser`.
  - `{prefix}WP_SEO_Redirection_LOG` (redirect history): `rID`, `postID`, `ctime`, `rfrom`, `rto`, `rtype`, `rsrc` (`Custom`, `Post`, `404`), `referrer`, `ip`, `country`, `os`, `browser`.
  - `{prefix}WP_SEO_Cache` (internal cache). Option `wp-seo-redirection-group` (`WP_SEO_REDIRECTION_OPTIONS`): settings incl. `keep_data`, `history_status`, `p404_status`, `redirect_control_panel`.
- Matching: first plain rows (`enabled = 1 AND regex = '' AND redirect_from IN (path, path with/without trailing slash)`), then `regex <> ''` rows with MySQL `REGEXP` (not PCRE!), longest regex first (`seo-redirection.php:806-811`). Folder rules are compiled into regexes in PHP using `regex_prepare` (`common/util.php:634`), e.g. `^/old/.*`, `^/old/[^/]*$`. For a `Regex` row, `redirect_from` stores the user's regex and `regex` the same string. Tracking parameters are stripped before matching (`WPSR_strip_tracking_params`). Wildcard targets (`redirect_to_folder_settings = 2`) append the remainder of the path (no capture groups).
- Redirection's importer (`class-seo-redirection.php:42-47`) uses `regex` if set else `redirect_from`, skips `enabled = 0`, and passes `regex` as-is although it is a MySQL regex; it ignores wildcard targets and `redirect_to_type`.
- Detection: Redirection's check needs the plugin active (`active_plugins` contains `seo-redirection.php`). Better: `SELECT COUNT(*) FROM {prefix}WP_SEO_Redirection` after `SHOW TABLES LIKE`; table names are case-sensitive on Linux.
- Survives uninstall: yes by default. `WPSR_uninstall` only drops when `keep_data != '1'`, default is `'1'` (`seo-redirection.php:1268`). Also the drop code uses `$wpdb->prepare("DROP TABLE %s", $table)`, which quotes the identifier; I did not run it, but a quoted table name is invalid SQL in MySQL, so tables probably survive even with `keep_data = 0` (unverified).
- Quirks: relative paths (`make_relative_url` strips `site_url()`); `urldecode` applied on save; `url_type = 2` rows are auto-created per-post redirects with `postID`, importer may want to skip or flag them; unique key on `redirect_from` means no duplicate sources.

### 301-redirects (WebFactory)

- "301 Redirects & 404 Error Log", slug `301-redirects`, version 1.05, 30,000 installs, last updated 2026-08-15. Different plugin from `eps-301-redirects`. (404 to 301's "WebFactory" source targets EPS, not this.)
- Storage:
  - Table `{prefix}ts_redirects` (`controllers.php:45`): `id`, `title` TEXT (the readme calls it a "section"/label), `section` TEXT, `new_link` TEXT, `old_link` TEXT. Nothing else: no status code column, no enabled flag, no hits.
  - 404 log: option `301_redirects_404_log`, array of `['timestamp','url','user_agent']`, newest first, capped at 50 (filter `301_redirects_max_404_logs`, `301-redirects.php:141-161`).
- Matching: exact full-URL comparison after removing the site URL (`$actual_link == $siteurl . $la_old_link`, `301-redirects.php:170-180`); always status 301 with `Location: new_link`. No regex, no wildcard. Old links may be absolute or relative.
- Detection: `SELECT COUNT(*) FROM {prefix}ts_redirects`. The plugin also migrates a table without prefix named `ts_redirects` (`controllers.php:53-56`), so older installs can have the bare name `ts_redirects`.
- Survives uninstall: no. `uninstall.php` drops `ts_redirects` and deletes `301_redirects_404_log`. The deactivation hook does not delete data.
- Quirk: link fields are stored through `sanitize_url`, which may alter exotic characters; there are no hits to carry over.

### smartcrawl-seo

- Version 3.17.1 (main file `wpmu-dev-seo.php`), 10,000 installs, last updated 2026-10-15.
- Storage: table `{prefix}smartcrawl_redirects` (`includes/modules/advanced/redirects/class-database-table.php:38-47`): `id`, `title` varchar 200 (label), `source` varchar 500, `path` varchar 500 (normalized path, or the literal string `regex`), `destination` varchar 200 (plain URL, or a JSON object `{"id": <post id>, "type": "<post type>"}` for internal targets; the code `json_decode`s it), `type` smallint (default 0; default type setting 302; 410 and 451 are "non-redirect" types with empty destination), `options` varchar 500 (pipe-separated flags; only `regex` is seen), `rules` varchar 500 (JSON; geo rules, only read when a MaxMind licence is present, `class-database-table.php:481`). Table version option `{prefix}smartcrawl_redirects_version`; defaults in option `wds_advanced_modules` (key `default_type`, `class-utils.php:21-33`).
- Matching: exact via `path` (normalized: scheme and `www.` removed, home path replaced by `/`, no trailing slash; `class-utils.php:154-180`), regex rows via MySQL `%s RLIKE source` where `path = 'regex'` (`class-database-table.php:179`). No enabled flag, no hits, no groups, no notes.
- 404 log: none in the redirects module.
- Detection: `SELECT COUNT(*) FROM {prefix}smartcrawl_redirects`.
- Survives uninstall: depends on settings. `Data::uninstall()` (`includes/core/controllers/class-data.php:154-165`) calls `reset_data()` unless option `keep_data_on_uninstall` is set; the doc comment of the reset says it covers redirects. Default of the keep flag not verified.
- Quirks: regex is MySQL regex (RLIKE); destination is JSON for internal pages; `source` can be an absolute URL when entered that way (`prepare_url` keeps `http(s)://`).

### 404-solution

- Version 4.3.6, 10,000 installs, last updated 2026-10-02. Table names built from `{wp_abj404_...}` placeholders, so real names are `{prefix}abj404_redirects`, etc.
- Storage (SQL files in `includes/sql/`):
  - `{prefix}abj404_redirects` (`createRedirectsTable.sql`): `id`, `url` varchar 2048 (source; ordinary rows are site-relative paths, regex rows are the pattern), `status` (1 manual, 2 auto, 3 captured, 4 ignored, 5 later, 6 regex; `Loader.php:34-39`; trash is `disabled`), `type` (0 = 404 displayed, 1 post, 2 category, 3 tag, 4 external, 5 home; `Loader.php:45-50`), `final_dest` varchar 2048 (post or term ID as string for types 1-3, URL for 4, `'0'` for none), `code` (301/302/...), `disabled`, `timestamp`, `engine`, `score` (auto-match confidence), `start_ts`, `end_ts` (scheduling), plus denormalized view/cache columns (`canonical_url`, `logshits`, `last_used`, `dest_for_view`, ...).
  - `{prefix}abj404_redirect_conditions`: conditions per redirect (`logic`, `condition_type` login_status, user_role, referrer, user_agent, ip_range, http_header; `operator`; `value`).
  - `{prefix}abj404_logsv2` (404 log, `createLogTable.sql`): `timestamp`, `user_ip`, `referrer`, `requested_url`, `requested_url_detail`, `username`, `dest_url`, `engine`, `pipeline_trace`, `canonical_url`. Also `abj404_logs_hits` (rollup), lookup, permalink and spelling cache tables.
  - Option `abj404_uninstall_preferences` and a settings option (name not verified).
- Rows with status 3 to 5 are captured 404s, not redirects: exclude them when importing redirects (`$GLOBALS['abj404_redirect_types']` = statuses 1, 2, 6, `Loader.php:52`). Status 2 (auto) rows are machine-guessed and should be offered separately.
- Regex rows: status 6; the destination supports `$N` captures with strict origin checks (`redirects/RegexDestinationSubstitutor.php`). I did not find where the regex is matched, so delimiters and flags are unverified.
- Detection: `SELECT status, COUNT(*) FROM {prefix}abj404_redirects WHERE disabled = 0 GROUP BY status`; 404 log: `SELECT COUNT(*) FROM {prefix}abj404_logsv2`.
- Survives uninstall: by default yes. `uninstall.php` reads `abj404_uninstall_preferences`; without saved preferences redirects and logs are kept, cache is deleted (`delete_redirects` false, `delete_logs` false).
- Quirks: post/term targets are IDs in `final_dest` and need `get_permalink`/`get_term_link`; `url` has no leading-slash guarantee for old rows; `disabled = 1` means trash.

### betterlinks

- Version 3.1.6, 20,000 installs, last updated 2026-11-01 (Pro features exist; free code only examined).
- Storage: table `{prefix}betterlinks` (`includes/Traits/DBTables.php:11-43`): `ID`, `link_author`, `link_date`, `link_date_gmt`, `link_title`, `link_slug`, `link_note`, `link_status` (default `publish`), `nofollow`, `sponsored`, `track_me`, `param_forwarding` (all varchar(10), values `true`/`false`-like strings, not verified), `param_struct`, `redirect_type` (varchar, default '307'), `target_url`, `short_url` (the slug, e.g. `go/abc`; wildcard form `prefix/*`), `link_order`, `link_modified(_gmt)`, `wildcards` (boolean), `expire` (text, serialized/JSON), `dynamic_redirect` (text, Pro), `favorite`.
- Related: `betterlinks_terms`, `betterlinks_terms_relationships` (categories/tags), `betterlinks_clicks` (full click log), `betterlinkmeta`. Option `betterlinks_links` (JSON string; settings plus the cached `wildcards` map; constant `BETTERLINKS_LINKS_OPTION_NAME`, `betterlinks.php:128`); settings keys include `wildcards`, `is_case_sensitive`, `force_https`. A cache file `links.json` lives in `wp-content/uploads/betterlinks_uploads/` (`betterlinks.php:124`).
- Matching: request path (home path removed, URL-decoded, trailing slash trimmed) compared to `short_url`, lowercased unless `is_case_sensitive`. Wildcard: if the setting is on, `short_url` containing `/*` matches by prefix, and `/*` in `target_url` is replaced by the remaining path (`includes/Link/Utils.php:19-56`). No regex. Status 301, 302, 307 (others not verified).
- Detection: `SELECT COUNT(*) FROM {prefix}betterlinks WHERE link_status = 'publish'` after `SHOW TABLES`.
- Survives uninstall: yes. `includes/Uninstall.php` only clears two cron hooks and the query cache.
- Quirks: this is a shortener with the same lineage as Pretty Links (similar columns, same CSV concepts); `short_url` has no leading slash; links in `trash` status have `link_status = 'trash'` (value list not verified). BetterLinks also publishes Simple 301 Redirects, which is covered elsewhere.

### thirstyaffiliates

- Version 3.12.2, 30,000 installs, last updated 2026-10-29.
- Storage: custom post type `thirstylink` (`Helpers/Plugin_Constants.php:49`), taxonomy `thirstylink-category`. Link data is post meta with prefix `_ta_` (`Plugin_Constants.php:46`, `Models/Affiliate_Link.php:80-100`): `_ta_destination_url`, `_ta_redirect_type` (`global` or a status code; `global` resolves to option `ta_link_redirect_type`, default 302, `Bootstrap.php:244`), `_ta_no_follow`, `_ta_new_window`, `_ta_uncloak_link`, `_ta_pass_query_str` (each `global`, `yes` or `no`), `_ta_rel_tags`, `_ta_css_classes`, `_ta_thirstypay_link`. The slug is the post name (`post_name`), the visible URL is `{home}/{prefix}/{slug}/` with `{prefix}` from option `ta_link_prefix` (default `recommends`, or `ta_link_prefix_custom` when it is `custom`; `Helper_Functions.php:264-272`). Categories can be part of the URL.
- Click tables: `{prefix}ta_link_clicks` (`id`, `link_id`, `date_clicked`) and `{prefix}ta_link_clicks_meta` (`click_id`, `meta_key`, `meta_value`), `Bootstrap.php:357-375`.
- Redirect: `template_redirect` -> `wp_redirect(destination, redirect_type)` (`Models/Rewrites_Redirection.php:219-262`). Source = `/{ta_link_prefix}/{post_name}/` (plus optional category segment). No regex.
- Detection: `SELECT COUNT(*) FROM {prefix}posts WHERE post_type = 'thirstylink' AND post_status = 'publish'`.
- Survives uninstall: yes. `uninstall.php` deletes only the option `ta_clean_up_plugin_options` and only when it is `'yes'`; links and clicks stay.
- Quirks: link prefix must be read from options to build the source path; the post type is registered by the plugin, so a SQL read is needed when the plugin is inactive (do not rely on `get_posts` with the CPT unregistered, use `post_type` in SQL or `WP_Query` with the explicit type, which works without registration).

### url-shortify

- Version 2.7.2, 10,000 installs, last updated 2026-10-12. Lite code under `lite/includes/`.
- Storage: table `{prefix}kc_us_links` (`lite/includes/Install.php:655-695`): `id`, `slug`, `name`, `url`, `description`, `nofollow`, `track_me`, `sponsored`, `params_forwarding`, `params_structure`, `redirect_type` (varchar, default '307'), `status` (1 active), `type` (`direct` default), `type_id`, `password`, `expires_at`, `total_clicks`, `unique_clicks`, `cpt_id`, `cpt_type`, `broken_link_status`, `rules` (text, Pro), timestamps, Open Graph fields. Related: `kc_us_clicks` (click log), `kc_us_groups` (groups) plus a link-to-group relation (not read), settings option `kc_us_settings`.
- Matching: `Helper::is_us_link($request_uri)` on the decoded request URI (`Frontend/Redirect.php:43-55`); details of slug normalization not read.
- Detection: `SELECT COUNT(*) FROM {prefix}kc_us_links WHERE status = 1`.
- Survives uninstall: probably yes; I found no `uninstall.php` and no uninstall hook in the main files (grep on the top-level files only), so unverified.
- Value as an import source is low; it mainly shows that the same shortener model (slug, url, type 301/302/307, status, clicks) repeats across Pretty Links, BetterLinks and URL Shortify.

### squirrly-seo

- Version 14.2.9, 30,000 installs, last updated 2026-11-02.
- Storage: table `{prefix}qss` (`_SQ_DB_ = 'qss'`, `config/config.php:28`; `models/Qss.php:283-296`): `id`, `blog_id`, `post` (serialized post descriptor), `URL` varchar 255, `url_hash` varchar 32 UNIQUE, `seo` text (serialized array from `SQ_Models_Domain_Sq::toArray()`, which contains `redirect` and `redirect_type`, `models/domain/Sq.php:299-300`), `date_time`. The URL hash function was not located (probably md5 of the URL; unverified).
- Redirect: only when the object's SEO record is active (`doseo`) and `redirect_type` is 301, 302 or 307 (`models/services/Redirects.php:34-53`); default 301 (`Sq.php:278`). The source is the URL the record belongs to (`URL` column). A feature menu "Redirects" with a "Rules" tab exists (`models/Menu.php:288, 916`), but I found no controller for rules in the free package; it is probably Pro or removed. Squirrly can also copy SEO fields from other plugins (`models/ImportExport.php:45-176`), including SEOPress and Yoast redirect keys, which shows these keys are common.
- Detection: `SELECT COUNT(*) FROM {prefix}qss WHERE seo LIKE '%"redirect";s:%' AND seo NOT LIKE '%"redirect";s:0:%'` as a coarse filter, then unserialize each row. Cheaper first check: `SHOW TABLES LIKE '{prefix}qss'`.
- Survives uninstall: yes unless the option `sq_complete_uninstall` is on (default 0, `classes/helpers/Tools.php:178`; `uninstall.php:19`).
- Quirk: serialized PHP in a text column; use `unserialize` with `allowed_classes => false`.

### link-juice-keeper

- Version 2.1.4, 10,000 installs, last updated 2026-08-24.
- Storage: option `ljk_main_settings` (`redirect_type` default '301', `redirect_link` default `home_url()`, `redirect_log`, `redirect_to` (`link`, page, post), `redirect_page`, `redirect_post`, `email_notify`, `notify_to`); log table `{prefix}link_juice_keeper` (`id`, `date`, `url`, `ref`, `ip`, `ua`, `status` default 1; `includes/class-link-juice-keeper-activator.php:91-100`). DB version in `ljk_db_version`. Meaning of `status` values not verified.
- Mapping: one global 404 target, like All 404 Redirect to Homepage. The log is the only per-URL data.
- Detection: `SELECT COUNT(*) FROM {prefix}link_juice_keeper`, `get_option('ljk_main_settings')`.
- Survives uninstall: no. `uninstall.php` deletes the options and the table (`link_juice_keeper_cleanup`).

### simple-post-redirect

- "Simple Page Redirect", slug `simple-post-redirect`, version 1.8.1, 10,000 installs, last updated 2026-10-06.
- Storage: post meta `me_spr_post_redirect` (no underscore, visible custom field) holding the target URL (`simple-post-redirect.php:337-348`). Redirect: `wp_redirect($url, 301)` on the post (`:396`). Fixed 301; no flags, no log.
- Detection: `SELECT COUNT(*) FROM {prefix}postmeta WHERE meta_key = 'me_spr_post_redirect' AND meta_value <> ''`.
- Survives uninstall: yes (no `uninstall.php` in the zip).

### WordPress core: old slugs (`_wp_old_slug`)

- Not a plugin; Redirection has an importer for it, so it is on the market's list. Post meta `_wp_old_slug`, one row per previous slug, written by core `wp_check_for_changed_slugs`. The importer joins published posts of public post types except attachments (`class-wordpress-old-slugs.php:70-90`) and maps old slug -> `get_permalink()`. Core already redirects these at runtime on a 404, so importing is only useful when wpfair Redirect should own them. It also offers `delete_source` to remove the meta.
- Detection: `SELECT COUNT(*) FROM {prefix}postmeta pm JOIN {prefix}posts p ON p.ID = pm.post_id WHERE pm.meta_key = '_wp_old_slug' AND pm.meta_value <> '' AND p.post_status = 'publish'`.

### Not verified (further plugins)

- Nothing ran. Runtime behaviour (what gets stored after saving a redirect in the UI) was inferred from the save code only.
- Pro versions of Pretty Links, BetterLinks, SiteSEO, SureRank, SmartCrawl, Squirrly were not examined; their Pro tables or options may add data.
- Pretty Links v3 group table, BetterLinks `link_status` value list and boolean encoding of its flag columns, 404 Solution regex delimiters and settings option name, Squirrly `url_hash` formula, SmartCrawl `keep_data_on_uninstall` default, URL Shortify uninstall behaviour, Link Juice Keeper `status` meaning, case sensitivity of Pretty Links slug matching.
- Dropped by description only (not downloaded): broken-link-checker, broken-link-checker-seo, custom-permalinks, redirect-404-error-page-to-homepage-or-custom-page, shortcode-redirect.
- Install counts come from the API in buckets (10,000, 20,000, 30,000, ...), not exact numbers.
