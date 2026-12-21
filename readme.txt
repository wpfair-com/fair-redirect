=== wpfair Redirect – 404 Errors, Broken Link Checker, URL Shortener ===
Contributors: wpfair
Tags: redirect, 404, broken links, url shortener, 301
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.1.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Redirects old URLs to new ones, logs 404 errors, finds broken links in your content and makes short links with click counts.

== Description ==

**wpfair Redirect redirects old URLs to new ones, logs the URLs that end in a 404 error, finds broken links in your content and makes short links. It is for site owners and agencies who move, rename or clean up content.**

= Redirects =

* Exact, wildcard (`/blog/*` to `/news/*`) and regular expressions with `$1`.
* 301, 302, 303, 307, 308, and 410 or 451 for pages that are gone.
* A URL, or a post or page that keeps working when its URL changes, as the target.
* Conditions: login, role, device, browser language, country (from your host or CDN, no IP lookup), time of day, weekday, referrer, cookie, user agent, and "only when the page does not exist".
* Start and end date, an end after a number of hits, a URL for visitors after the end, groups and notes.
* When the URL of a published post, page or term changes, the old URL leads to the content.
* Trashing a published post or page offers a redirect or a 410.

= 404 errors =

One entry per URL with a counter, so a scan cannot fill your database. Bots and typical attack scans are left out. Suggested targets from your posts, a redirect in one click, many URLs handled at once.

= Broken links =

A scan reads your posts, pages and menus, including ACF fields, ACF blocks and options pages, now or every week. It lists the links and images that end in an error with their link text or alt text, and the links within your site that pass a redirect. Fix a link with a redirect, or open the post: the block editor, the Classic Editor and Elementor mark the link.

= Short links and statistics =

Links like `example.com/go/partner` with a prefix of your choice, nofollow and `rel="sponsored"`. Copy a new link right after creating it, download its QR code as PNG, JPEG or SVG, or let it rotate between up to 10 targets, by weight or in turn. The Short link button in the block editor finds or creates one. The Statistics tab shows hits and clicks per day with devices, browsers, countries, referring sites and pages, as counts.

= Tools =

* Trace redirects: for 15 to 60 minutes, records every redirect of the site with the plugin, theme or WordPress function that sent it.
* Test URL: which rule applies and where a visitor ends up.
* Check: loops, chains (fixed with one click), missing targets, ended schedules, rules that hide a page, and on request external targets that fail.
* Import from 28 redirect, SEO and link plugins, CSV and JSON: read only, every entry shown first; imported redirects can be undone in one step (imported 404 entries stay).
* Export as CSV, JSON, Apache (.htaccess) or Nginx rules that answer like the plugin.
* WP-CLI `wp wpfair-redirect`, a REST API under `wpfair-redirect/v1` and hooks.

= Limits =

No email alerts. wpfair Redirect does not change links in your content; you fix them in the editor or with a redirect. Requests a web server or page cache answers never reach WordPress, so wpfair Redirect cannot count them.

Free. No paid version. No ads. No tracking. No account needed. No review requests.

= Docs and support =

First steps are in the Installation tab. Ask questions in the support forum: https://wordpress.org/support/plugin/wpfair-redirect/

= Contribute =

Development happens on GitHub: https://github.com/wpfair-com/fair-redirect. Pull requests are welcome. The plugin ships its admin page built; `pnpm install && pnpm build` builds it from the source code.

== Installation ==

= Automatic installation =

Go to Plugins, Add New Plugin, search for "wpfair Redirect", click Install Now, then Activate.

= Manual installation =

Download the ZIP from this page, upload it under Plugins, Add New Plugin, Upload Plugin, then activate it.

= First steps =

1. Open wpfair Redirect in the admin menu. On the first visit, a short tour shows the main tabs.
2. If another redirect plugin has data on your site, the Plugins screen offers to import it.
3. Under Redirects, add the old URL and the new one.
4. Under Broken links, start a scan.
5. After a few days, open 404 errors and redirect what visitors did not find.

== Frequently Asked Questions ==

= Is wpfair Redirect free? =

Yes. Every feature is in this plugin; there is no paid version, no account, no credit card and no limit on redirects or short links.

= Does it slow down my site? =

No. Exact redirects are checked against a cached filter first: with up to 10,000 of them, a page view that matches none usually costs no redirect query, and one indexed query above. Wildcard and regex redirects come from a compiled cache. Nothing is loaded on the front end.

= Which plugins can it import from? =

28 redirect, SEO and link plugins, among them Redirection, 404 to 301 and Pretty Links, plus CSV and JSON files. Import before you delete the old plugin: some, Redirection and 404 to 301 among them, delete their data with it. The full list: https://github.com/wpfair-com/fair-redirect/blob/main/docs/IMPORT-SOURCES.md

= Why is a working link listed as broken? =

A link to another site counts as broken only after 3 failed checks 24 hours apart (2 for 404, 410 and 451). Each host is asked at most every 10 seconds, because hosts that are asked too often answer with errors. Under Broken links you can check a link again or ignore it.

= What happens to the query string of a URL? =

By default the visitor's arguments, such as `utm_source` or `fbclid`, go on to the target, and a redirect still matches with them. Arguments in the redirect's own source are not passed on. Per redirect, you can drop the visitor's arguments instead, or match only the exact arguments of the source.

= What happens when I deactivate or delete the plugin? =

Deactivating stops the redirects and keeps everything. Deleting keeps them too, so a reinstall finds them. To remove redirects, the 404 log and the statistics with the plugin, turn on "Delete data when the plugin is deleted" in the settings first.

= Which data does it store? =

No IP addresses and no cookies. Clicks are counted per day, with the referring page without its query string. The 404 log keeps one row per URL, cut back daily to its limit (10,000 by default), with the last referring page and, if you turn it on, the user agent. All of it stays in your database; the statistics for 365 days, the 404 log for 30, both adjustable.

= My redirect does not work. =

Open the Tools tab and test the URL. If the tester shows the redirect but the browser does not, a page cache or the web server answers first; clear the cache. If the browser goes somewhere else, start a redirect trace: it shows which plugin, theme or WordPress function sent the redirect.

= Does it work on multisite? =

Yes. Each site has its own redirects, 404 log and settings. Network activation sets up every site, and new sites get their tables when they are created.

= Where do I report a bug or a security issue? =

Bugs in the support forum or as an issue on GitHub. Security issues only by email to security@wpfair.com, as described in SECURITY.md on GitHub.

== Privacy ==

wpfair Redirect sends no data anywhere, loads nothing from other servers and sets no cookies. Only the target check and the check of links to other sites, when you start or turn them on, send one request to each external URL, without data about visitors. It stores:

* per redirect and day: hits, the share of mobile and bot visits, counts by device type, browser family and (with a country source) country, and up to 200 referring pages without query string;
* per 404 URL: a counter, first and last visit, the last referring page without query string, the user agent string (up to 255 characters) only if you turn that on;
* during a redirect trace: the redirects with the code that sent them, secrets in URLs masked, removed after 7 days.

No IP addresses are stored. Nothing identifies a visitor. It also adds a text to the Privacy Policy Guide.

== Screenshots ==

1. The Redirects tab lists every redirect with target, status code and hits, and adds one in a row.
2. The overview shows hits per day, the most used redirects and what needs attention.
3. The 404 log counts every missing URL and redirects it to a suggested post in one step.
4. Broken links lists each link with its text, its error and the post it is in.
5. Short links list their clicks; each one has statistics, a QR code and rotating targets.
6. Tools trace any redirect to the code that sent it, test URLs and check all redirects.
7. Settings hold the defaults for new redirects, automatic redirects, short links, the 404 log and access.

== Changelog ==

= 0.1.2 – 2026-12-15 =
* Changed: tested with WordPress 7.2; the Plugins screen shows the full plugin name.

= 0.1.1 – 2026-12-07 =
* Fixed: Broken links no longer lists existing files as missing on sites with a moved uploads, plugins or themes folder.
* Fixed: request values are cleaned before use.

= 0.1.0 – 2026-12-01 =
* Added: redirects with wildcards, regular expressions, conditions, schedules and hit limits, with a post or page as target.
* Added: automatic redirects when a permalink changes.
* Added: short links with click statistics, QR codes, rotation, a checked prefix and a button in the block editor.
* Added: 404 log with suggested targets, also for missing files in the uploads folder.
* Added: a scan for broken links and images in posts, pages, menus and ACF fields; the editors mark the link.
* Added: URL tester, a check for loops, chains and failing targets, and a redirect trace.
* Added: import from 28 plugins (Pretty Links with its click history), CSV and JSON; export to CSV, JSON, Apache and Nginx; WP-CLI and REST API.
* Added: a short tour on the first visit and system information for support.
* Added: the admin screens in 10 languages, German (informal and formal) included.

Full history: https://github.com/wpfair-com/fair-redirect/releases
