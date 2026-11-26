=== Fair Redirect ===
Contributors: wpfair
Tags: redirect, 301, 404, short links, htaccess
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Redirects old URLs to new ones, shortens links and shows which URLs of your site end in a 404 error.

== Description ==

Fair Redirect sends visitors and search engines from old URLs to new ones and shows which URLs of your site end in a 404 error. It acts by itself when a permalink changes, counts clicks without personal data and takes over the data of the plugin you used before.

= How to start =

1. Activate Fair Redirect. If another plugin of this kind has data on your site, the Plugins screen offers to import it.
2. Open Fair Redirect in the admin menu, go to Redirects and enter the old URL and the new one.
3. After a few days, open the 404 errors tab and send what visitors did not find to the right page.

= Redirects =

* Exact, wildcard (`/blog/*` to `/news/*`) and regular expressions with `$1`.
* 301, 302, 303, 307, 308, and 410 or 451 for pages that are gone.
* A URL, or a post or page that keeps working when its URL changes, as the target.
* Conditions: login, role, device, browser language, country (from your host or CDN, no IP lookup), time of day, weekday, referrer, cookie, user agent, and "only when the page does not exist".
* Start and end date, an end after a number of hits, a URL for visitors after the end, groups and notes.
* When the URL of a published post, page or term changes, the old URL leads to the content.

= Short links =

Links like `example.com/go/partner` with a prefix of your choice and nofollow for sponsored links. Each one shows clicks per day, devices, browsers, countries, referring sites and pages as counts, has a QR code as SVG or PNG, and can rotate between up to 10 targets. In the block editor, the Short link button finds or creates one and inserts it with rel="sponsored".

= 404 log and broken links =

One entry per URL with a counter, so a scan cannot fill your database. Bots and typical attack scans are left out. Suggested targets from your posts, and many URLs handled at once.

On its own tab, a scan reads your posts, pages and menus, including ACF fields, ACF blocks and options pages, and lists the links and images that end in an error, and the links within your site that pass a redirect. It finds them before a visitor clicks. Fix a link with a redirect or in the editor. Links to other sites are checked only if you turn that on in the settings.

= Tools =

* Trace redirects: for 15 to 60 minutes, records every forwarding of the site with the plugin, theme or WordPress function that sent it.
* Test URL: which rule applies and where a visitor ends up.
* Health check: loops, chains (fixed with one click), missing targets, ended schedules, rules that hide a page, and on request external targets that fail.
* Export as CSV, JSON, Apache (.htaccess) or Nginx rules that answer like the plugin.
* WP-CLI `wp fair-redirect`, a REST API under `fair-redirect/v1` and hooks, listed on GitHub.

= Import =

Takes over the data of 27 redirect, SEO and link plugins; the FAQ names them. The import only reads: the other plugin's data stays, you see every entry first, and an import can be undone as a whole.

= Limits =

The import from All in One SEO Pro is checked against version 4.4.5.1; its 404 log has no public format and comes in only when it has the columns Fair Redirect expects. Requests a web server or page cache answers never reach WordPress, so Fair Redirect cannot count them.

Free. No paid version. No ads. No tracking. No account needed.

= Source code =

The plugin ships its admin page built. The source code (TypeScript, styles, build tools and tests) is public at https://github.com/wpfair-com/fair-redirect; `pnpm install && pnpm build` builds it. Bugs and translations are welcome there.

== Frequently Asked Questions ==

= Is Fair Redirect free? =

Yes. Every feature is in this plugin; there is no paid version, no account and no limit on redirects or short links.

= Does it slow down my site? =

No. A page view without a redirect costs no database query on sites with up to 10,000 redirects, and one indexed query above. Wildcard and regex redirects come from a compiled cache. Nothing is loaded on the front end.

= Which plugins can it import from? =

Redirection, Rank Math, Yoast SEO Premium, All in One SEO Pro, SEOPress, SiteSEO, Slim SEO, Safe Redirect Manager, Simple 301 Redirects, 301 Redirects (WebFactory), Quick Page/Post Redirect, Pretty Links, BetterLinks, ThirstyAffiliates, URL Shortify, Permalink Manager, 404 to 301, Redirect Redirection, SEO Redirection, The SEO Framework, Page Links To, Simple Post Redirect, SmartCrawl, 404 Solution, Squirrly SEO, All 404 Redirect to Homepage and Link Juice Keeper, plus CSV and JSON files.

= Do I have to delete my old redirect plugin first? =

No. Import first, compare, then deactivate the old plugin. Redirection, both 301 Redirects plugins by WebFactory, 404 to 301, Redirect Redirection and Link Juice Keeper delete their data when you delete them, so import before.

= What happens when I deactivate or delete the plugin? =

Deactivating stops the redirects and keeps everything. Deleting keeps them too, so a reinstall finds them. To remove redirects, the 404 log and the statistics with the plugin, turn on "Delete data when the plugin is deleted" in the settings first.

= Which data does it store? =

No IP addresses and no cookies. Clicks are counted per day, with the address of the referring page without its query string. The 404 log keeps the last referring page and, if you turn it on, the browser name. All of it stays in your database; the statistics for 365 days, the 404 log for 30, both adjustable.

= My redirect does not work. =

Open the Tools tab and test the URL. If the tester shows the redirect but the browser does not, a page cache or the web server answers first; clear the cache. If the browser goes somewhere else, start a redirect trace: it shows which plugin, theme or WordPress function sent the redirect.

= Can editors manage redirects? =

Yes. Choose the roles in the settings. Administrators always can; the settings and the redirect trace stay with them.

= Does it work on multisite? =

Yes. Each site has its own redirects, 404 log and settings. Network activation sets up every site, and new sites get their tables when they are created.

= Where do I report a bug or a security issue? =

Bugs in the support forum of the plugin. Security issues only by email to security@wpfair.com, as described in SECURITY.md on GitHub.

== Privacy ==

Fair Redirect sends no data anywhere, loads nothing from other servers and sets no cookies. The exceptions are the target check and the check of links to other sites, only when you start the target check or turn either of them on in the settings: your server then sends one request to each external URL, without any data about visitors. It stores:

* per redirect: hits per day, with the share of mobile and bot visits, counts per day by device type, browser family and (when you choose a country source) country, and per day the referring pages without their query string (at most 200 per redirect);
* per URL that ended in a 404 error: a counter, first and last visit, the last referring page without its query string, and the browser name only if you turn that on;
* while a redirect trace runs: the redirects of the site with the code that sent them, secrets in URLs masked, removed after 7 days.

No IP addresses are stored. Nothing identifies a visitor.

== Screenshots ==

1. The Redirects tab lists every redirect with target, status code and hits, and adds one in a row.
2. The overview shows hits per day, the most used redirects and what needs attention.
3. Short links list their clicks; each one has statistics, a QR code and rotating targets.
4. The 404 log counts every missing URL and redirects it to a suggested post in one step.
5. Tools trace any redirect to the code that sent it, test URLs and check all redirects.
6. Settings hold the defaults for new redirects, automatic redirects, short links, the 404 log and access.

== Changelog ==

= 0.1.0 – 2026-11-04 =
* Added: redirects with wildcards, regular expressions, conditions, schedules and hit limits.
* Added: automatic redirects when a permalink changes.
* Added: short links with click statistics, QR codes, rotation and a button in the block editor.
* Added: 404 log with suggested targets.
* Added: a scan for broken links and images in posts, pages, menus and ACF fields, on its own tab.
* Added: URL tester, a check for loops, chains and failing targets, and a redirect trace.
* Added: import from 27 plugins, CSV and JSON; export to CSV, JSON, Apache and Nginx.
* Added: WP-CLI commands and REST API.
* Added: system information for support on the Settings tab and in Site Health.
* Added: Copy in the message after creating a short link.
* Added: opening a post from Broken links shows the link in the block editor, the Classic Editor and Elementor; in the block editor it stays outlined until the next click and the message names it by its text.
* Added: links to a Settings group jump to it on every screen width; the post search in the redirect drawer shows titles with special characters and offers a retry when it fails.
* Fixed: a failed save in a drawer scrolls into view, takes focus and goes away with the next change.
* Added: links to the overview and the settings in the plugin's row on the Plugins screen.
* Added: Broken links show the link text or image alt text of each link.
* Added: a new short link prefix is checked before any short link moves; a page's URL or a path WordPress uses itself, such as wp-admin, is refused at the field.
* Added: redirects and 404 log entries for missing files in the uploads folder, where the web server passes them to WordPress.
* Added: the 404 and Broken links drawers say before saving when a target does not exist; Ignore in the 404 log can be undone.
* Added: a post or page as target is chosen from a list; a failed quick add says why at its row and offers to edit the existing redirect; new redirects stay on top, marked New.
* Fixed: a plain redirect from a URL that does not exist can be cached again; WordPress' no-cache headers of the 404 no longer go out with it.
* Fixed: no false "does not exist" warning for feeds, searches, author and date archives when the site cannot reach itself.
* Fixed: "Remove redirect" leaves the redirect of a post the user may not edit alone.
* Fixed: in Broken links the icon after a link opens the link itself; the link text still opens the editor.
* Fixed: wording of the group help for short links and of the delete dialogs for a single item.
* Translations: German (informal and formal), Spanish, French, Italian, Dutch, Brazilian Portuguese, Japanese, Polish and Russian, inside the plugin, including the table controls, filters and dialogs of the admin screens.

Full history: https://github.com/wpfair-com/fair-redirect/releases
