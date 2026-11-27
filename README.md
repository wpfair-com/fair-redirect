# Fair Redirect

Fair Redirect is a WordPress plugin that redirects old URLs to new ones, shows which URLs of your site end in a 404 error, finds broken links in your content and shortens links. It is free, has no Pro version and no limits, and stores nothing that identifies a visitor.

![The Redirects tab with every redirect, its target, status code and hits](.wordpress-org/screenshot-1.png)

## Get started

1. Install Fair Redirect: in WordPress under Plugins › Add New, or upload the ZIP of a [release](https://github.com/wpfair-com/fair-redirect/releases).
2. Activate it. If another redirect plugin has data on your site, the Plugins screen offers to import it.
3. Open Fair Redirect in the admin menu and add a redirect: the old URL, the new URL, done.
4. After a few days, open the 404 errors tab and redirect what visitors did not find.

Requires WordPress 7.0 and PHP 8.2 or later.

## What it does

- **Redirects:** exact, wildcard (`/blog/*` to `/news/*`) and regular expressions with `$1`. Status codes 301, 302, 303, 307 and 308, or 410 and 451 for pages that are gone. The target can be a URL or a post, page or term, which keeps working when its URL changes.
- **Matching:** ignore upper and lower case, a trailing slash or the query string, or pass the query string on.
- **Conditions and schedules:** logged in or out, user role, device, browser language, country (from your host or CDN, chosen in the settings; no IP lookup), time of day, weekday, referrer, cookie, user agent, and "only when the page does not exist". Start and end date per redirect, an end after a number of hits, and a URL for visitors after the end. Groups and notes.
- **Automatic redirects:** when the URL of a published post, page or term changes, the old URL redirects to the content. Changing it back removes the redirect. Trashing published content offers to redirect its URL or mark it as gone.
- **Short links:** links like `example.com/go/partner` with a prefix of your choice, nofollow for sponsored links, clicks per day and the referring domains, a QR code to download as SVG or PNG, several targets chosen at random by weight or in turn with the clicks of each, and a Short link button in the block editor that searches or creates a short link and inserts it with `rel="sponsored"`.
- **404 log:** one entry per URL with a counter, so a scan cannot fill the database. Bots and typical attack scans are left out. Suggested targets from your posts, and many URLs redirected at once.
- **Broken links:** on its own tab, a scan of posts, pages, custom menu links and ACF fields (Flexible Content and Repeater included, ACF blocks, options pages) lists the links and images that end in an error and the links within the site that pass a redirect, with the post they sit in. Fix one with a redirect (the same drawer as the 404 log) or in the editor. Links within the site are checked on the site; links to other sites only when you ask, or once a week if you turn it on.
- **Troubleshooting:** a redirect trace that records, for 15 to 60 minutes, every redirect of the site with the plugin, theme or WordPress function that sent it. A URL tester, and a check for loops, chains, missing targets, ended schedules and redirects that hide a page; on request or once a week it also asks external targets whether they still answer.
- **Import and export:** from 28 redirect, SEO and link plugins (list below), and as CSV or JSON. Export as CSV or JSON, or all or chosen redirects as Apache (`.htaccess`) or Nginx rules that answer exactly like the plugin; what a web server cannot do the same way is left out with the reason.
- **For developers:** WP-CLI commands, a REST API and hooks (see below).
- **Languages:** English, German (informal and formal), Spanish, French, Italian, Dutch, Brazilian Portuguese, Japanese, Polish and Russian, inside the plugin.

| Overview | Short links | 404 errors |
|---|---|---|
| ![Overview with hits per day](.wordpress-org/screenshot-2.png) | ![Short links with their clicks](.wordpress-org/screenshot-3.png) | ![404 log with counters](.wordpress-org/screenshot-4.png) |

## Privacy

Fair Redirect sends no data anywhere, loads nothing from other servers and sets no cookies. The exceptions are the target check and the check of links to other sites, only when you start them or turn on the weekly check: your server then sends one request to each external URL, without any data about visitors. It stores:

- per redirect: hits per day (with the share of mobile and bot visits), counts per day by device type, browser family and, when you choose a country source, country, and the domains of referring pages, never the full page or the visitor;
- per URL that ended in a 404 error: a counter, first and last visit, the last referring page without its query string, and the browser name only if you turn that on;
- while a redirect trace runs: the redirects of the site with the code that sent them, with secrets in URLs masked, removed after 7 days.

No IP addresses are stored. The privacy policy guide of WordPress gets a text you can use.

## Speed

A page view without a redirect costs no database query (up to 10,000 exact redirects; above that one indexed query) and a few microseconds. A redirect costs one or two queries, plus the statistics writes. Wildcard and regex redirects come from a compiled cache, indexed by the first path segment. Numbers for 0 to 100,000 redirects: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md#speed).

## Import from other plugins

Redirection, Rank Math, Yoast SEO Premium, All in One SEO Pro, SEOPress, SiteSEO, Slim SEO, Safe Redirect Manager, Simple 301 Redirects, 301 Redirects – Redirect Manager, 301 Redirects & 404 Error Log, Quick Page/Post Redirect, Pretty Links, BetterLinks, ThirstyAffiliates, URL Shortify, Permalink Manager, 404 to 301, Redirect Redirection, SEO Redirection, The SEO Framework, Page Links To, Simple Post Redirect, SmartCrawl, 404 Solution, Squirrly SEO, All 404 Redirect to Homepage and Link Juice Keeper.

The import only reads: the other plugin's data stays as it is, you see every redirect before it comes in, and an import can be undone as a whole. Where each plugin stores its data: [docs/IMPORT-SOURCES.md](docs/IMPORT-SOURCES.md).

The All in One SEO Pro importer is checked against the admin code of version 4.4.5.1. Its 404 log is stored by a separate addon whose format is not public, so it is read only when it has the columns Fair Redirect expects ([#21](https://github.com/wpfair-com/fair-redirect/issues/21)). If you use it, an export of that table helps.

## For developers

**WP-CLI:** `wp fair-redirect` with the subcommands `list`, `get`, `add`, `update`, `delete`, `enable`, `disable`, `test`, `check`, `import`, `export`, `404` and `flush-cache`. Like the admin page, each needs a user who may manage redirects, so add `--user=<login>`. For example:

```sh
wp fair-redirect add /old-page /new-page/ --code=301 --user=admin
wp fair-redirect test /old-page --user=admin
wp fair-redirect import redirection --dry-run --user=admin
```

`wp help fair-redirect <subcommand>` lists the options.

**REST API:** routes under `fair-redirect/v1` for redirects, statistics, the 404 log, the URL tester and check, import, export and the trace. Every route needs the capability `fair_redirect_manage`; the trace needs `manage_options`.

**Hooks:**

| Hook | Type | Use |
|---|---|---|
| `fair_redirect_matched` | filter | change a redirect before it is sent, or return `null` to cancel it |
| `fair_redirect_hit` | action | a redirect fired |
| `fair_redirect_404` | action | a request ended in a 404 and no redirect applied |
| `fair_redirect_redirects_changed` | action | redirects were added, changed or deleted, for example to clear a page cache |
| `fair_redirect_protected_paths` | filter | paths that are never redirected |
| `fair_redirect_country_header` | filter | the server variable that holds the visitor's country, for hosts with their own header |
| `fair_redirect_import_sources` | filter | add an import source |
| `fair_redirect_migration_failed` | action | a database migration failed |

How the plugin works inside, what it stores and why: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Build from source

The release ZIP contains the built admin page. To build it yourself you need Node.js and pnpm (versions in `mise.toml`):

```sh
pnpm install --frozen-lockfile
pnpm build
```

Local WordPress in Docker, tests, translations and releases: [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md).

## Contributing

Bug reports and ideas are welcome as [issues](https://github.com/wpfair-com/fair-redirect/issues). For a pull request, open an issue first, so we can agree on the approach. Commits follow [Conventional Commits](https://www.conventionalcommits.org/); a pull request needs green CI (coding standards, tests, Plugin Check).

Ask questions about using the plugin in its support forum on WordPress.org.

## Security

Please do not report security issues in public issues. Write to security@wpfair.com; details in [SECURITY.md](SECURITY.md).

## License

GPL-2.0-or-later, like WordPress. Made by [wpfair](https://wpfair.com), a project of endcore GmbH.
