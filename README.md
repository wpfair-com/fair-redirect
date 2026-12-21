<!-- Generated from readme.txt (skill plugin-listing-build, scripts/readme.mjs). Edit readme.txt and run the script again; only the part below "GitHub only" is edited here. -->

# wpfair Redirect

Redirects old URLs to new ones, logs 404 errors, finds broken links in your content and makes short links with click counts.

![The Redirects tab lists every redirect with target, status code and hits, and adds one in a row](.wordpress-org/screenshot-1.png)

**wpfair Redirect redirects old URLs to new ones, logs the URLs that end in a 404 error, finds broken links in your content and makes short links. It is for site owners and agencies who move, rename or clean up content.**

## Redirects

* Exact, wildcard (`/blog/*` to `/news/*`) and regular expressions with `$1`.
* 301, 302, 303, 307, 308, and 410 or 451 for pages that are gone.
* A URL, or a post or page that keeps working when its URL changes, as the target.
* Conditions: login, role, device, browser language, country (from your host or CDN, no IP lookup), time of day, weekday, referrer, cookie, user agent, and "only when the page does not exist".
* Start and end date, an end after a number of hits, a URL for visitors after the end, groups and notes.
* When the URL of a published post, page or term changes, the old URL leads to the content.
* Trashing a published post or page offers a redirect or a 410.

## 404 errors

One entry per URL with a counter, so a scan cannot fill your database. Bots and typical attack scans are left out. Suggested targets from your posts, a redirect in one click, many URLs handled at once.

## Broken links

A scan reads your posts, pages and menus, including ACF fields, ACF blocks and options pages, now or every week. It lists the links and images that end in an error with their link text or alt text, and the links within your site that pass a redirect. Fix a link with a redirect, or open the post: the block editor, the Classic Editor and Elementor mark the link.

## Short links and statistics

Links like `example.com/go/partner` with a prefix of your choice, nofollow and `rel="sponsored"`. Copy a new link right after creating it, download its QR code as PNG, JPEG or SVG, or let it rotate between up to 10 targets, by weight or in turn. The Short link button in the block editor finds or creates one. The Statistics tab shows hits and clicks per day with devices, browsers, countries, referring sites and pages, as counts.

## Tools

* Trace redirects: for 15 to 60 minutes, records every redirect of the site with the plugin, theme or WordPress function that sent it.
* Test URL: which rule applies and where a visitor ends up.
* Check: loops, chains (fixed with one click), missing targets, ended schedules, rules that hide a page, and on request external targets that fail.
* Import from 28 redirect, SEO and link plugins, CSV and JSON: read only, every entry shown first; imported redirects can be undone in one step (imported 404 entries stay).
* Export as CSV, JSON, Apache (.htaccess) or Nginx rules that answer like the plugin.
* WP-CLI `wp wpfair-redirect`, a REST API under `wpfair-redirect/v1` and hooks.

## Limits

No email alerts. wpfair Redirect does not change links in your content; you fix them in the editor or with a redirect. Requests a web server or page cache answers never reach WordPress, so wpfair Redirect cannot count them.

Free. No paid version. No ads. No tracking. No account needed. No review requests.

## Installation

Requires WordPress 7.0 and PHP 8.2 or later.

### Automatic installation

Go to Plugins, Add New Plugin, search for "wpfair Redirect", click Install Now, then Activate.

### First steps

1. Open wpfair Redirect in the admin menu. On the first visit, a short tour shows the main tabs.
2. If another redirect plugin has data on your site, the Plugins screen offers to import it.
3. Under Redirects, add the old URL and the new one.
4. Under Broken links, start a scan.
5. After a few days, open 404 errors and redirect what visitors did not find.

## Frequently asked questions

### Is wpfair Redirect free?

Yes. Every feature is in this plugin; there is no paid version, no account, no credit card and no limit on redirects or short links.

### Does it slow down my site?

No. Exact redirects are checked against a cached filter first: with up to 10,000 of them, a page view that matches none usually costs no redirect query, and one indexed query above. Wildcard and regex redirects come from a compiled cache. Nothing is loaded on the front end.

### Which plugins can it import from?

28 redirect, SEO and link plugins, among them Redirection, 404 to 301 and Pretty Links, plus CSV and JSON files. Import before you delete the old plugin: some, Redirection and 404 to 301 among them, delete their data with it. The full list: https://github.com/wpfair-com/fair-redirect/blob/main/docs/IMPORT-SOURCES.md

### Why is a working link listed as broken?

A link to another site counts as broken only after 3 failed checks 24 hours apart (2 for 404, 410 and 451). Each host is asked at most every 10 seconds, because hosts that are asked too often answer with errors. Under Broken links you can check a link again or ignore it.

### What happens to the query string of a URL?

By default the visitor's arguments, such as `utm_source` or `fbclid`, go on to the target, and a redirect still matches with them. Arguments in the redirect's own source are not passed on. Per redirect, you can drop the visitor's arguments instead, or match only the exact arguments of the source.

### What happens when I deactivate or delete the plugin?

Deactivating stops the redirects and keeps everything. Deleting keeps them too, so a reinstall finds them. To remove redirects, the 404 log and the statistics with the plugin, turn on "Delete data when the plugin is deleted" in the settings first.

### Which data does it store?

No IP addresses and no cookies. Clicks are counted per day, with the referring page without its query string. The 404 log keeps one row per URL, cut back daily to its limit (10,000 by default), with the last referring page and, if you turn it on, the user agent. All of it stays in your database; the statistics for 365 days, the 404 log for 30, both adjustable.

### My redirect does not work.

Open the Tools tab and test the URL. If the tester shows the redirect but the browser does not, a page cache or the web server answers first; clear the cache. If the browser goes somewhere else, start a redirect trace: it shows which plugin, theme or WordPress function sent the redirect.

### Does it work on multisite?

Yes. Each site has its own redirects, 404 log and settings. Network activation sets up every site, and new sites get their tables when they are created.

### Where do I report a bug or a security issue?

Bugs in the support forum or as an issue on GitHub. Security issues only by email to security@wpfair.com, as described in SECURITY.md on GitHub.

## Privacy

wpfair Redirect sends no data anywhere, loads nothing from other servers and sets no cookies. Only the target check and the check of links to other sites, when you start or turn them on, send one request to each external URL, without data about visitors. It stores:

* per redirect and day: hits, the share of mobile and bot visits, counts by device type, browser family and (with a country source) country, and up to 200 referring pages without query string;
* per 404 URL: a counter, first and last visit, the last referring page without query string, the user agent string (up to 255 characters) only if you turn that on;
* during a redirect trace: the redirects with the code that sent them, secrets in URLs masked, removed after 7 days.

No IP addresses are stored. Nothing identifies a visitor. It also adds a text to the Privacy Policy Guide.

## Changelog

Full history: https://github.com/wpfair-com/fair-redirect/releases

<!-- GitHub only: written by hand, kept as it is when this file is generated. -->

## For developers

**WP-CLI:** `wp wpfair-redirect` with the subcommands `list`, `get`, `add`, `update`, `delete`, `enable`, `disable`, `test`, `check`, `import`, `export`, `404` and `flush-cache`. Like the admin page, each needs a user who may manage redirects, so add `--user=<login>`. For example:

```sh
wp wpfair-redirect add /old-page /new-page/ --code=301 --user=admin
wp wpfair-redirect test /old-page --user=admin
wp wpfair-redirect import redirection --dry-run --user=admin
```

`wp help wpfair-redirect <subcommand>` lists the options.

**REST API:** routes under `wpfair-redirect/v1` for redirects, statistics, the 404 log, the URL tester and check, import, export and the trace. Every route needs the capability `wpfair_redirect_manage`; the trace needs `manage_options`.

**Hooks:**

| Hook | Type | Use |
|---|---|---|
| `wpfair_redirect_matched` | filter | change a redirect before it is sent, or return `null` to cancel it |
| `wpfair_redirect_hit` | action | a redirect fired |
| `wpfair_redirect_404` | action | a request ended in a 404 and no redirect applied |
| `wpfair_redirect_redirects_changed` | action | redirects were added, changed or deleted, for example to clear a page cache |
| `wpfair_redirect_protected_paths` | filter | paths that are never redirected |
| `wpfair_redirect_country_header` | filter | the server variable that holds the visitor's country, for hosts with their own header |
| `wpfair_redirect_import_sources` | filter | add an import source |
| `wpfair_redirect_migration_failed` | action | a database migration failed |

**Speed:** lookup times measured for 0 to 100,000 redirects: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md#speed).

**Import sources:** where each of the 28 plugins stores its data, what the importer reads and what is still unverified (All in One SEO Pro): [docs/IMPORT-SOURCES.md](docs/IMPORT-SOURCES.md).

**Translations:** ten languages ship inside the plugin in `languages/`; how to add or fix one: [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md#translations).

How the plugin works inside, what it stores and why: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Build from source

To install before WordPress.org lists the plugin, download the ZIP of the [latest release](https://github.com/wpfair-com/fair-redirect/releases/latest) and upload it under Plugins, Add New Plugin, Upload Plugin.

The release ZIP contains the built admin page. To build it yourself you need Node.js and pnpm (versions in `mise.toml`):

```sh
pnpm install --frozen-lockfile
pnpm build
```

Local WordPress in Docker, tests, translations and releases: [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md).

## Contributing

Bug reports and ideas are welcome as [issues](https://github.com/wpfair-com/fair-redirect/issues). For a pull request, open an issue first, so we can agree on the approach. Commits follow [Conventional Commits](https://www.conventionalcommits.org/); a pull request needs green CI (coding standards, tests, Plugin Check). Details in [CONTRIBUTING.md](CONTRIBUTING.md).

Ask questions about using the plugin in its [support forum on WordPress.org](https://wordpress.org/support/plugin/wpfair-redirect/).

## Security

Please do not report security issues in public issues. Write to security@wpfair.com; details in [SECURITY.md](SECURITY.md).

## License

GPL-2.0-or-later, like WordPress. Made by [wpfair](https://wpfair.com), a project of endcore GmbH.
