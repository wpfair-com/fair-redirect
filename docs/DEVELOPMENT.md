# Development

How to build, run and test wpfair Redirect locally, translate it and release it. How the plugin works inside: [ARCHITECTURE.md](ARCHITECTURE.md); how the admin UI looks: [DESIGN.md](DESIGN.md).

## Tools

Node.js and pnpm in the versions of `mise.toml` (`mise install` sets them up), Composer for the PHP checks, Docker for WordPress, PHPUnit, WP-CLI and Plugin Check. pnpm only: npm is blocked in `package.json`.

```sh
pnpm install --frozen-lockfile
composer install
pnpm build
```

Before a pull request:

```sh
pnpm lint && pnpm typecheck && pnpm test && pnpm build
composer lint && pnpm test:php
```

## Local WordPress

WordPress 7.2 on PHP 8.2 with MariaDB in Docker, with this folder mounted read-only as the plugin.

1. Build the plugin first: `pnpm build`.
2. `cp .env.example .env` and set the two database passwords, `WP_USER` and `WP_PASS`.
3. `docker compose up -d`. The first start installs WordPress and activates the plugin.
4. Log in at [localhost:8480/wp-admin](http://localhost:8480/wp-admin/) with `WP_USER` and `WP_PASS`.

- Demo data for a fresh install and for screenshots: `docker compose run --rm cli wp eval-file wp-content/plugins/wpfair-redirect/bin/demo-seed.php`. It empties every table of `wpfair_redirect_tables()` and deletes every post and page of the local site first (and stops before adding anything when a table cannot be emptied), then fills every tab: redirects of each match type, status code and state (one with a condition, one switched off), short links, 30 days of statistics with referring pages, device, browser and country, 404 entries open, ignored and fixed, broken links of every kind with a finished scan (with link text, an image with alt text and an ACF Link field), and another plugin's redirects to import. Every run gives the same state; it runs only when `WP_ENVIRONMENT_TYPE` is `local`. A pull request that adds or changes a function extends it (`core.md`).
- wpfair Redirect › Development shows the design tokens, components and patterns; the page exists only on a local site and never ships.
- WP-CLI: `docker compose run --rm cli wp <command>`, for example `docker compose run --rm cli wp wpfair-redirect list --user=admin` (every `wpfair-redirect` subcommand needs a user who may manage redirects).
- Watch mode: `pnpm dev` rebuilds on every change; reload the page to see it. It skips the PHP patch of the build, so run `pnpm build` before Plugin Check.
- Debug log: `docker compose exec wordpress tail -f wp-content/debug.log`.
- Stop: `docker compose down`. Start from scratch (deletes the database): `docker compose down -v`.
- Ports 8480 and 8481 are fixed, so only one stack of this kind runs at a time.
- Another WordPress version: `docker compose run --rm cli wp core update --version=7.0.4 --force`, back with `docker compose run --rm cli wp core update --force`. Open the admin page on 7.0 after every `@wordpress/*` major: most of those packages come from WordPress itself, and 7.0 ships older versions.

## Build

`pnpm build` runs `@wordpress/build` and then `bin/patch-build.mts`, which gives the generated PHP the `ABSPATH` guard, the text domain and prefixed variables, so Plugin Check passes. The admin page is a route in `routes/main/`; `src/patterns/` holds the shared admin UI patterns of the wpfair boilerplate.

## Tests

- JavaScript: Vitest, `tests/*.test.ts[x]`, run with `pnpm test`.
- PHP: PHPUnit with the WordPress test suite in Docker, in its own database `wordpress_tests`, `tests/php/test-*.php`, run with `pnpm test:php`. CI runs it as a single site; the multisite tests (`tests/php/test-multisite.php` and a few more) are skipped there. Run them as a network: `docker compose run --rm -T -e WP_MULTISITE=1 phpunit`.
- Coding standards: `composer lint` (WordPress Coding Standards), `pnpm lint` (ESLint with the WordPress rules and Prettier), `pnpm typecheck`.

CI runs all of them and Plugin Check on every pull request, on PHP 8.2 with the latest WordPress. The full matrix (PHP 8.2 to 8.4, WordPress 7.0, latest and beta) runs weekly, by hand under Actions › CI › "Run workflow", and on every release tag.

## Benchmark

`docker compose run --rm cli wp eval-file wp-content/plugins/wpfair-redirect/bin/bench.php` measures the lookup with 0 to 100,000 exact and 0 to 10,000 pattern redirects (other counts as arguments: `bench.php 0,1000 0,100`). It writes every row inside one transaction and rolls it back, so the site stays as it was. Results and what they mean: [ARCHITECTURE.md](ARCHITECTURE.md#speed).

## Server export check

`tests/server/check.sh` creates the redirects of `tests/server/cases.php` on the local site, exports them for Apache and Nginx, serves the rules from `httpd:2.4` and `nginx:1.27-alpine` in Docker and compares every URL of `tests/server/urls.json` with what wpfair Redirect answers. `tests/server/check.sh /sub` does the same as for a site in the folder `/sub` (expected answers from the matcher). It removes the redirects and containers afterwards; ports 8491 and 8492 must be free. Run it after every change to `src/import/class-exporter.php` or the matcher.

## Translations

English is the source. Ten languages ship in `languages/`, machine-translated by Claude (`.wpfair/.claude/rules/core.md`): `de_DE` (du), `de_DE_formal` (Sie), `es_ES`, `fr_FR`, `it_IT`, `nl_NL`, `pt_BR`, `ja`, `pl_PL`, `ru_RU`.

1. `pnpm i18n` builds the plugin, writes `languages/wpfair-redirect.pot` from the PHP and the built route, adds new strings to every PO file and compiles the MO, PHP and JSON files. It runs WP-CLI in Docker (`bin/i18n.sh`, with 1 GB of PHP memory, because make-pot parses the built bundles) and needs neither a WordPress install nor a `.env`.
2. For translating the new or changed strings into all ten languages there is the skill `plugin-strings-translate` (`.wpfair/.claude/skills/`); use it. `pnpm test` fails while a string is missing in one of the ten.
3. A human spot-checks one language before the first release.
4. Check it: `docker compose run --rm cli wp user meta update 1 locale ja` shows the plugin in Japanese for that user, menu (PHP) and pages (JSON) alike, without a WordPress language pack (back with `locale ""`).

- Git holds the POT and PO files; the compiled files are generated, and the release build compiles them again.
- The POT and PO files carry no `#:` source references, so a new string changes one entry per file instead of shifting every line number (wpfair-com/boilerplate#143). The JSON files need those references to map strings to their scripts; `bin/i18n.sh` builds them from a temporary POT that keeps them.
- Strings of the Development page stay out of the POT.
- The bundled packages (`dataviews`, `ui`, `admin-ui`; ARCHITECTURE.md) call `__()` without a text domain, so they read WordPress' `default` domain, which on our pages only holds the translations of the scripts WordPress loads itself ("12 Items" stayed English, wpfair-com/boilerplate#134). `bin/i18n.sh` therefore extracts every string of the built routes whatever its domain (`--ignore-domain`), and `wpfair_redirect_share_translations()` in `wpfair-redirect.php` prints `src/share-translations.js` on the plugin's pages as a classic script by URL (no file read, so it works on hosts where `WP_Filesystem()` would need FTP credentials, wpfair-com/boilerplate#176; it runs before the deferred route modules), which copies the plugin's translations into `default` where WordPress has none. The plural rule goes along only when no WordPress language pack set one (wp-i18n always gives `default` an English rule). The copied entries count for the whole page, which is fine on the plugin's own pages. A package update can bring new strings; `pnpm i18n` and the translation test catch them like our own.
- PHP strings: `wpfair_redirect_lang_dir()` on the filter `lang_dir_for_domain` points WordPress' just-in-time loading to `languages/` when no language pack in `wp-content/languages/plugins` has the locale (wpfair-com/boilerplate#244, #244), so the bundled translations load until WordPress.org ships the packs. No `load_plugin_textdomain()`, which Plugin Check reports as discouraged.
- WordPress.org language packs replace the bundled PHP translations. For the admin page the bundled JSON files win, because WordPress looks in the path the plugin passes first. A half-finished community pack can therefore mix languages between menu and pages. Whether community corrections run through translate.wordpress.org is decided at the first WordPress.org upload (`core.md`).
- A new language: copy one PO file to `wpfair-redirect-<locale>.po`, set `Language` and `Plural-Forms` in its header, translate, add it with its number of plural forms to `tests/translations.test.ts` (the test checks the header against it and counts fuzzy entries as missing).

## Release

For a release (release pull request, version, changelog, ZIP check, tag by the plugin's owner, beta, WordPress.org deploy) there is the skill `plugin-version-release` (`.wpfair/.claude/skills/`); use it. The release workflow (`.github/workflows/release.yml`) runs on a tag `vx.y.z`: full CI matrix, Plugin Check, GitHub release with the ZIP; it stops when the tagged commit is not on `main`, when the version differs in the plugin header, `readme.txt` or `package.json`, or when the `readme.txt` changelog entry still holds a template placeholder such as `<YYYY-MM-DD>` (`bin/release-notes.mts`); a tag `vx.y.z-beta.n` makes a pre-release with a WordPress Playground link only. The WordPress.org deploy runs only with the secrets `SVN_USERNAME`, `SVN_PASSWORD` and the repository variable `WPORG_DEPLOY` set to `true`; assets come from `.wordpress-org/`.

`pnpm dist` builds the same ZIP locally in `dist/` (needs Docker for WP-CLI). It leaves out everything in `.distignore` and the Development page, and stops if source, tests, agent files or any hidden file would ship.

Plugin Check reports no warnings, and no errors while `Tested up to` names the current WordPress ([ARCHITECTURE.md](ARCHITECTURE.md), Known limits).

## Dependencies

Dependabot opens one pull request a week for minor and patch updates and a separate one for majors. Held back on purpose: `@wordpress/theme` stays below 3 (required by `@wordpress/build`), TypeScript stays on 6 until typescript-eslint supports 7, `@types/node` follows the Node version in `mise.toml`.

## Agent rules

The team works with coding agents. `CLAUDE.md` and `AGENTS.md` point to the shared wpfair rules in the submodule `.wpfair/` (a private repository) and to `docs/ARCHITECTURE.md`. Without access to the submodule the plugin builds and tests the same; `.distignore` keeps all of it out of the release ZIP.

`.wpfair/` follows conventions `main`, it is not pinned to a tag. `pnpm install`, `pnpm build` and `pnpm dev` move it to the newest `main` (script `rules`; quiet without access, as in CI). `pnpm install` alone is not enough: pnpm skips `postinstall` when there is nothing to install. Change rules in the `conventions` clone, not in `.wpfair/`: the next build puts `.wpfair/` back on `main`. The recorded pointer moves with the next commit that touches it, at the latest in the release pull request; no pull requests just to move it.

`rules` then runs `bin/community.mts`: it writes `CONTRIBUTING.md`, `SECURITY.md`, `.github/ISSUE_TEMPLATE/` and `.github/PULL_REQUEST_TEMPLATE.md` from conventions `community/` with the plugin's slug, name and support link (the WordPress.org forum; the `Plugin URI` once the header has an `Update URI`). They are committed like any file; change their text in conventions, never here: `tests/community.test.ts` fails when a copy differs. Without `.wpfair/` they stay as they are; `.distignore` keeps them out of the release ZIP.
