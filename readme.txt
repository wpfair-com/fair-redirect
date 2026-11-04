=== Fair Redirect ===
Contributors: wpfair
Tags: redirect, 301, 404, short links, redirection
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Redirects old URLs to new ones, shortens links and shows which URLs of your site end in a 404 error.

== Description ==

Fair Redirect sends visitors and search engines from old URLs to new ones and shows which URLs of your site end in a 404 error. It creates redirects by itself when a permalink changes, counts clicks without storing personal data, and imports the redirects of the plugin you used before.

Free, no Pro version, no limits, no tracking.

= How to start =

1. Activate Fair Redirect. If another redirect plugin has data on your site, the Plugins screen offers to import it.
2. Open Fair Redirect in the admin menu and add a redirect: paste the old URL, the new URL, done.
3. Check the 404 errors tab after a few days and redirect what visitors did not find.

= Redirects =

* Exact, wildcard (`/blog/*` to `/news/*`) and regular expressions with `$1`.
* 301, 302, 303, 307, 308, and 410 or 451 for pages that are gone.
* Target a URL, or a post or page that keeps working when its URL changes.
* Ignore upper and lower case, a trailing slash, or the query string; or pass the query string on.
* Conditions: logged in or out, user role, device, browser language, country, time of day, weekday, referrer, cookie, user agent, and "only when the page does not exist". The country comes from your host or CDN, such as Cloudflare, chosen in the settings; Fair Redirect looks up no IP address.
* Start and end date per redirect, an end after a number of hits or clicks, and a URL for visitors after the end. Groups and notes.
* Paste a full URL as source: the domain is removed for you.

= Automatic redirects =

When the URL of a published post, page, child page, category or tag changes, Fair Redirect redirects the old URL to the content. Changing the URL back removes the redirect, so it never hides a page. When published content goes to the trash, a notice offers to redirect its URL or mark it as gone.

= Short links =

Links like `example.com/go/partner` with a prefix of your choice, nofollow for sponsored links, and a chart of clicks per day with the referring domains. Statistics show hits per day, devices, browsers, countries and referring sites, all as counts. Each short link has a QR code to download as SVG or PNG, made in your browser. A short link can rotate between up to 10 targets, at random by weight or in turn, and shows the clicks of each target; no cookie is set. In the block editor, the Short link button finds or creates a short link without leaving the post and inserts it with rel="sponsored"; New › Short link in the admin bar opens the form from anywhere.

= 404 log =

One entry per URL with a counter, so a scan cannot fill your database. Bots and typical attack scans are left out. Suggested targets from your posts, and many URLs redirected at once.

= Tools =

* Redirect trace: for 15 to 60 minutes, records every redirect of your site with the plugin, theme or WordPress function that sent it. For redirects nobody can explain. Stored only in your database, secrets in URLs masked.
* URL tester: which redirect of Fair Redirect applies and where a visitor ends up, without any external service.
* Check: loops, chains (fixed with one click), missing targets, ended schedules, redirects that hide a page, and on request or once a week external targets that answer with an error or not at all.
* Import and export as CSV and JSON. Export all or chosen redirects as Apache (.htaccess) or Nginx rules that answer like the plugin; redirects a web server cannot answer the same way are left out with the reason.
* WP-CLI: `wp fair-redirect` and a REST API under `fair-redirect/v1`.

= Import from other plugins =

Redirection, Rank Math, Yoast SEO Premium, All in One SEO Pro, SEOPress, SiteSEO, Slim SEO, Safe Redirect Manager, Simple 301 Redirects, 301 Redirects (WebFactory), Quick Page/Post Redirect, Pretty Links, BetterLinks, ThirstyAffiliates, URL Shortify, Permalink Manager, 404 to 301, Redirect Redirection, SEO Redirection, The SEO Framework, Page Links To, Simple Post Redirect, SmartCrawl, 404 Solution, Squirrly SEO, All 404 Redirect to Homepage and Link Juice Keeper.

The import only reads. The other plugin's data stays as it is, you see every redirect before it comes in, and one import can be undone as a whole.

All in One SEO Pro does not document its format. Its importer follows what other plugins read from it and is not yet checked against real data. Check the preview before you import.

= Speed =

A page view without a redirect costs no database query on sites with up to 10,000 redirects, and one indexed query above. Wildcard and regex redirects come from a compiled cache.

= Source code =

The plugin ships its admin page built. The source code (TypeScript, styles, build tools and tests) is public at https://github.com/wpfair-com/fair-redirects; `pnpm install && pnpm build` builds it.

== Frequently Asked Questions ==

= Do I have to delete my old redirect plugin first? =

No. Import first, compare, then deactivate the old plugin. Redirection, both 301 Redirects plugins by WebFactory, 404 to 301, Redirect Redirection and Link Juice Keeper delete their data when you delete them, so import before you delete them.

= Does Fair Redirect store personal data? =

No IP addresses and no cookies. Clicks are counted per day; only the domain of the referring page is kept. The 404 log keeps the last referring page and, if you turn it on, the browser name. The privacy policy guide of WordPress gets a text you can use.

= What happens to my redirects when I delete the plugin? =

They are deleted with the 404 log and the statistics. Turn on "Keep redirects when the plugin is deleted" in the settings to keep them.

= My redirect does not work. =

Open the Tools tab and test the URL. If the tester shows the redirect but the browser does not, a page cache or the web server answers first; clear the cache. If the browser is redirected somewhere else, start a redirect trace on the same tab: it shows which plugin, theme or WordPress function sent the redirect.

= Can editors manage redirects? =

Yes. Choose the roles in the settings. Administrators always can. The settings and the redirect trace stay with administrators.

= Does it work on multisite? =

Yes. Each site has its own redirects, 404 log and settings. Network activation sets up every site, and new sites get their tables when they are created.

= Where do I report a bug or a security issue? =

Bugs in the support forum of the plugin or on GitHub. Security issues only by email to security@wpfair.com, please.

== Privacy ==

Fair Redirect does not send any data anywhere, loads nothing from other servers and sets no cookies. The one exception is the target check, and only when you start it or turn on the weekly check: then your server sends one request to each external target URL of your redirects, without any data about visitors. It stores:

* per redirect: hits per day, with the share of mobile and bot visits, counts per day by device type, browser family and (when you choose a country source) country, and the domains of referring pages;
* per URL that ended in a 404 error: a counter, first and last visit, the last referring page without its query string, and the browser name only if you turn that on;
* while a redirect trace runs: the redirects of the site with the code that sent them, secrets in URLs masked, removed after 7 days.

No IP addresses are stored. Nothing identifies a visitor.

== Screenshots ==

1. Overview: numbers, hits per day and the most used redirects.
2. Redirects: add one in a single row, or edit everything in the drawer, with conditions and statistics.
3. Short links with clicks per day and the sites visitors came from.
4. 404 errors with suggested targets from your posts.
5. Redirect trace: which plugin, theme or WordPress function sent a redirect, with file, line and call stack.
6. Import from another plugin: check every redirect first and choose what comes in.
7. Settings: defaults, automatic redirects, short links, 404 log, statistics and access.

== Changelog ==

= 0.1.0 =
* First version: redirects with wildcards, regular expressions, conditions and schedules.
* Automatic redirects when a permalink changes.
* Short links with click statistics.
* 404 log with suggestions.
* URL tester, check for loops and chains, and a redirect trace that finds where any redirect comes from.
* Import from 27 plugins, CSV and JSON; export to CSV, JSON, Apache and Nginx.
* WP-CLI commands and REST API.
