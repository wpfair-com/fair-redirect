# Development

How to build, run and test Fair Redirect locally, translate it and release it. How the plugin works inside: [ARCHITECTURE.md](ARCHITECTURE.md); how the admin UI looks: [DESIGN.md](DESIGN.md).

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

WordPress 7.1 on PHP 8.2 with MariaDB in Docker, with this folder mounted read-only as the plugin.

1. Build the plugin first: `pnpm build`.
2. `cp .env.example .env` and set the two database passwords, `WP_USER` and `WP_PASS`.
3. `docker compose up -d`. The first start installs WordPress and activates the plugin.
4. Log in at [localhost:8480/wp-admin](http://localhost:8480/wp-admin/) with `WP_USER` and `WP_PASS`.

- Demo data for screenshots: `docker compose run --rm cli wp eval-file wp-content/plugins/fair-redirect/bin/demo-seed.php`. It deletes every post, page, redirect, 404 entry and statistic of the local site first and runs only when `WP_ENVIRONMENT_TYPE` is `local`.
- Fair Redirect › Development shows the design tokens, components and patterns; the page exists only on a local site and never ships.
- WP-CLI: `docker compose run --rm cli wp <command>`, for example `docker compose run --rm cli wp fair-redirect list`.
- Watch mode: `pnpm dev` rebuilds on every change; reload the page to see it. It skips the PHP patch of the build, so run `pnpm build` before Plugin Check.
- Debug log: `docker compose exec wordpress tail -f wp-content/debug.log`.
- Stop: `docker compose down`. Start from scratch (deletes the database): `docker compose down -v`.
- Ports 8480 and 8481 are fixed, so only one stack of this kind runs at a time.
- Another WordPress version: `docker compose run --rm cli wp core update --version=7.0.4 --force`, back with `docker compose run --rm cli wp core update --force`. Open the admin page on 7.0 after every `@wordpress/*` major: most of those packages come from WordPress itself, and 7.0 ships older versions.

## Build

`pnpm build` runs `@wordpress/build` and then `bin/patch-build.mts`, which gives the generated PHP the `ABSPATH` guard, the text domain and prefixed variables, so Plugin Check passes. The admin page is a route in `routes/main/`; `src/patterns/` holds the shared admin UI patterns of the wpfair boilerplate.

## Tests

- JavaScript: Vitest, `tests/*.test.ts[x]`, run with `pnpm test`.
- PHP: PHPUnit with the WordPress test suite in Docker, in its own database `wordpress_tests`, `tests/php/test-*.php`, run with `pnpm test:php`.
- Coding standards: `composer lint` (WordPress Coding Standards), `pnpm lint` (ESLint with the WordPress rules and Prettier), `pnpm typecheck`.

CI runs all of them and Plugin Check on every pull request, on PHP 8.2 with the latest WordPress. The full matrix (PHP 8.2 to 8.4, WordPress 7.0, latest and beta) runs weekly, by hand under Actions › CI › "Run workflow", and on every release tag.

## Benchmark

`docker compose run --rm cli wp eval-file wp-content/plugins/fair-redirect/bin/bench.php` measures the lookup with 0 to 100,000 exact and 0 to 10,000 pattern redirects (other counts as arguments: `bench.php 0,1000 0,100`). It writes every row inside one transaction and rolls it back, so the site stays as it was. Results and what they mean: [ARCHITECTURE.md](ARCHITECTURE.md#speed).

## Server export check

`tests/server/check.sh` creates the redirects of `tests/server/cases.php` on the local site, exports them for Apache and Nginx, serves the rules from `httpd:2.4` and `nginx:1.27-alpine` in Docker and compares every URL of `tests/server/urls.json` with what Fair Redirect answers. `tests/server/check.sh /sub` does the same as for a site in the folder `/sub` (expected answers from the matcher). It removes the redirects and containers afterwards; ports 8491 and 8492 must be free. Run it after every change to `src/import/class-exporter.php` or the matcher.

## Translations

English is the source. Ten languages ship in `languages/`, machine-translated by Claude (`.wpfair/.claude/rules/core.md`): `de_DE` (du), `de_DE_formal` (Sie), `es_ES`, `fr_FR`, `it_IT`, `nl_NL`, `pt_BR`, `ja`, `pl_PL`, `ru_RU`.

1. `pnpm i18n` builds the plugin, writes `languages/fair-redirect.pot` from the PHP and the built route, adds new strings to every PO file and compiles the MO, PHP and JSON files. It runs WP-CLI in Docker (`bin/i18n.sh`, with 1 GB of PHP memory, because make-pot parses the built bundles) and needs neither a WordPress install nor a `.env`.
2. An agent translates the new or changed strings in all ten PO files, only those: placeholders (`%s`, `%1$d`) and inline tags stay, every plural form of the language is filled (its `Plural-Forms` header says how many: 1 for `ja`, 3 for `pl_PL` and `ru_RU`), product names stay English, WordPress's own terms follow the WordPress translation of that language (French "extension" for plugin). Words the user types to confirm (translator comment) are short, in the same case as the English source (lowercase). Then `pnpm i18n` again to compile. `pnpm test` fails while a string is missing in one of the ten.
3. A human spot-checks one language before the first release.
4. Check it: `docker compose run --rm cli wp user meta update 1 locale ja` shows the plugin in Japanese for that user, menu (PHP) and pages (JSON) alike, without a WordPress language pack (back with `locale ""`).

- Git holds the POT and PO files; the compiled files are generated, and the release build compiles them again.
- Strings of the Development page stay out of the POT.
- `load_plugin_textdomain()` stays, although Plugin Check warns that it is discouraged: it loads the bundled translations before WordPress.org language packs exist.
- WordPress.org language packs replace the bundled PHP translations. For the admin page the bundled JSON files win, because WordPress looks in the path the plugin passes first. A half-finished community pack can therefore mix languages between menu and pages. Whether community corrections run through translate.wordpress.org is decided at the first WordPress.org upload (`core.md`).
- A new language: copy one PO file to `fair-redirect-<locale>.po`, set `Language` and `Plural-Forms` in its header, translate, add it to `tests/translations.test.ts`.

## Release

1. Pull request "release x.y.z": `pnpm version:set x.y.z` (plugin header, `readme.txt` Stable tag, `package.json`), `pnpm changelog` (writes `CHANGELOG.md` from the `feat` and `fix` commits), then the `readme.txt` changelog entry in user language, and `Tested up to` when WordPress has a new version.
2. After the merge, tag `main`: `git tag vx.y.z && git push origin vx.y.z`. `.github/workflows/release.yml` runs the full CI matrix and Plugin Check, creates the GitHub release with the ZIP and deploys to WordPress.org.
3. Beta: tag `vx.y.z-beta.n`. It makes a pre-release with a WordPress Playground link and never reaches WordPress.org.
4. The deploy to WordPress.org needs the secrets `SVN_USERNAME` and `SVN_PASSWORD` and the repository variable `WPORG_DEPLOY` set to `true`. Assets (icon, banners, screenshots) come from `.wordpress-org/`; their sources are in `bin/wordpress-org/`, built and checked with the skill `wordpress-org-listing` (`bin/wordpress-org/README.md`).

`pnpm dist` builds the same ZIP locally in `dist/` (needs Docker for WP-CLI). It leaves out everything in `.distignore` and the Development page, and stops if source, tests or agent files would ship.

Plugin Check reports 19 warnings and no errors; they are explained in [ARCHITECTURE.md](ARCHITECTURE.md), Known limits.

## Dependencies

Dependabot opens one pull request a week for minor and patch updates and a separate one for majors. Held back on purpose: `@wordpress/theme` stays below 3 (required by `@wordpress/build`), TypeScript stays on 6 until typescript-eslint supports 7, `@types/node` follows the Node version in `mise.toml`.

## Agent rules

The team works with coding agents. `CLAUDE.md` and `AGENTS.md` point to the shared wpfair rules in the submodule `.wpfair/` (a private repository) and to `docs/ARCHITECTURE.md`. Without access to the submodule the plugin builds and tests the same; `.distignore` keeps all of it out of the release ZIP.

`.wpfair/` follows conventions `main`, it is not pinned to a tag. `pnpm install`, `pnpm build` and `pnpm dev` move it to the newest `main` (script `rules`; quiet without access, as in CI). `pnpm install` alone is not enough: pnpm skips `postinstall` when there is nothing to install. Change rules in the `conventions` clone, not in `.wpfair/`: the next build puts `.wpfair/` back on `main`. The recorded pointer moves with the next commit that touches it, at the latest in the release pull request; no pull requests just to move it.
