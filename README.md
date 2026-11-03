# wpfair boilerplate

The template every wpfair plugin starts from: admin UI on WordPress 7 packages, build, CI, release workflow and the agent rules wired in. Status: V1 candidate (03.11.2026), in review by Chris; version 0.1.0 until the first two plugins run on it. How it works inside: `docs/ARCHITECTURE.md`; how it looks: `docs/DESIGN.md`.

## Start a new plugin

1. On GitHub: "Use this template" → `wpfair-com/<slug>` (slug = `fair-<name>`: WordPress.org does not allow "wp" in a slug).
2. `git clone --recurse-submodules git@github.com:wpfair-com/<slug>.git`
3. Install the tools and build: `mise install && pnpm install --frozen-lockfile && pnpm build`. Check before a pull request: `pnpm lint && pnpm typecheck && pnpm test && pnpm build`; PHP changes also `composer lint` and `pnpm test:php` (Docker, see Local WordPress).
4. Rename: `pnpm rename <slug> "<Display Name>"`, for example `pnpm rename fair-redirect "Fair Redirect"`. It replaces slug, text domain, prefixes, namespace `Fair\<Name>` and display name in every tracked file, renames the main file and the translation files and prints what it changed. It runs once; commit the result as the first commit.
5. Fill in `docs/ARCHITECTURE.md`. This is the first task of every new plugin; agents read it right after the rules.
6. Create the standard labels: run `labels.sh wpfair-com/<slug>` from the `.github` repo.
7. Set the merge settings (squash only, the commit is the pull request title, branches deleted after merge; `.wpfair/.claude/rules/branches-prs.md`):
   `gh api -X PATCH repos/wpfair-com/<slug> -f squash_merge_commit_title=PR_TITLE -f squash_merge_commit_message=BLANK -F allow_merge_commit=false -F allow_rebase_merge=false -F delete_branch_on_merge=true`
8. First commit per `.wpfair/.claude/rules/commits.md`, first issue per `issues.md`.

## Local WordPress

WordPress 7.1 on PHP 8.2 with MariaDB in Docker, with this folder mounted read-only as the plugin.

1. Build the plugin first: `pnpm install --frozen-lockfile && pnpm build`.
2. `cp .env.example .env` and set the two database passwords and `WP_PASS`.
3. `docker compose up -d`. The first start installs WordPress and activates the plugin.
4. Log in at [localhost:8480/wp-admin](http://localhost:8480/wp-admin/) with `WP_USER` and `WP_PASS` from `.env`.

- Fair Boilerplate → Development shows the tokens, components and patterns this boilerplate ships; the entry exists only while `WP_ENVIRONMENT_TYPE` is `local`.
- WP-CLI: `docker compose run --rm cli wp <command>`, for example `docker compose run --rm cli wp plugin list`.
- `pnpm build` runs `@wordpress/build` and then `bin/patch-build.mts`, which gives the generated PHP the `ABSPATH` guard, the text domain and prefixed variables, so Plugin Check passes (#24).
- Watch mode: `pnpm dev` rebuilds on every change; reload the page to see it. It skips the PHP patch, so run `pnpm build` before Plugin Check.
- PHP checks: `composer install` once, then `composer lint` (WordPress Coding Standards) and `pnpm test:php` (PHPUnit with the WordPress test suite in Docker, in its own database `wordpress_tests`; tests live in `tests/php/test-*.php`). CI runs these and the JS checks on every pull request, on PHP 8.2 with the latest WordPress; the full matrix (PHP 8.2 to 8.4, WordPress 7.0, latest and beta) runs weekly, by hand under Actions → CI → "Run workflow", and before a release.
- Debug log: `docker compose exec wordpress tail -f wp-content/debug.log`.
- Stop: `docker compose down`. Start from scratch (deletes the database): `docker compose down -v`.
- Ports 8480 and 8481 are fixed, so only one plugin's stack runs at a time.

## Settings

The plugin stores its settings in one option, `fair_boilerplate_settings`, registered in `src/settings.php` with a schema, defaults and a sanitize callback. There is no own REST route: WordPress serves the option through `/wp/v2/settings`, which requires `manage_options`, and `apiFetch` sends the nonce. The page preloads the value, so the Settings tab opens without a loading state. `uninstall.php` deletes the option.

Add a setting:

1. `src/settings.php`: default, schema property and sanitizing.
2. `routes/main/settings.ts`: the field in `Settings`, `StoredSettings`, `DEFAULTS`, `fromStored` and `toStored`.
3. `routes/main/stage.tsx`: one `SettingRow`.
4. Tests in `tests/php/test-settings.php` and `tests/main-route.test.tsx`.

## Translations

English is the source. German ships in both forms, `de_DE` (du) and `de_DE_formal` (Sie), in `languages/`.

1. `pnpm i18n` builds the plugin, writes `languages/fair-boilerplate.pot` from the PHP and the built routes, adds new strings to both PO files and compiles the MO, PHP and JSON files. It runs WP-CLI in Docker (`bin/i18n.sh`) and needs neither a WordPress install nor a `.env`.
2. Translate the new strings in both PO files. `pnpm test` fails while a string is missing in one of them.
3. Check it: `docker compose run --rm cli wp language core install de_DE`, then `docker compose run --rm cli wp site switch-language de_DE` (back with `en_US`).

- Git holds the POT and PO files; the compiled files are generated and the release build compiles them again.
- Strings of the Development page stay out of the POT; that page never ships.
- Every route module gets the plugin's text domain automatically (`fair-boilerplate.php`). ESLint rejects a string with another text domain.
- `load_plugin_textdomain()` stays, although Plugin Check warns that it is discouraged: paid plugins get no WordPress.org language packs, and this call is what loads their bundled translations.
- WordPress.org language packs replace the bundled PHP translations. For the routes the bundled JSON files win, because WordPress looks in the path the plugin passes first.

## Release

Versions, changelog and the flow are set in `.wpfair/.claude/rules/releases.md`; this is how the boilerplate does it.

1. Release pull request "release x.y.z": `pnpm version:set x.y.z` (plugin header, `readme.txt` Stable tag, `package.json`), `pnpm changelog` (writes `CHANGELOG.md` from the `feat` and `fix` commits), then the `readme.txt` changelog entry `= x.y.z =` in user language and `Tested up to` if WordPress has a new version.
2. After the merge a human tags `main`: `git tag vx.y.z && git push origin vx.y.z`. `.github/workflows/release.yml` runs the full CI matrix and Plugin Check, then creates the GitHub release with the ZIP and the `readme.txt` entry as notes.
3. Beta: tag `vx.y.z-beta.n`. It makes a pre-release with a WordPress Playground link (works once the repository is public) and never reaches WordPress.org.
4. WordPress.org: once the plugin has its slug there, add the secrets `SVN_USERNAME` and `SVN_PASSWORD` and set the repository variable `WPORG_DEPLOY` to `true`. Every non-beta tag then deploys trunk and the tag; assets come from `.wordpress-org/`.

- `pnpm dist` builds the same ZIP locally in `dist/` (needs Docker for WP-CLI). It leaves out everything in `.distignore` and pages whose ID ends in `-dev`, such as the Development page, and stops if source, tests or the agent rules would ship.
- Every pull request builds the ZIP and runs Plugin Check on it. Known warnings, none of them errors: hook names with a hyphen and one variable in the code `@wordpress/build` generates (#24), and `load_plugin_textdomain()` (Translations).

## Agent rules

The rules live in `wpfair-com/conventions`, mounted as the submodule `.wpfair/` and pinned to a tag.

- `CLAUDE.md` imports `.wpfair/AGENTS.md` and `docs/ARCHITECTURE.md` (Claude Code).
- `AGENTS.md` points to the same files (Codex, Hermes).
- `.claude` is a symlink to `.wpfair/.claude`, so Claude Code loads the rules automatically.
- Update the rules: `git -C .wpfair fetch --tags && git -C .wpfair checkout v0.x.y`, commit the pointer.

`.distignore` keeps all of this out of the release ZIP. Collaborators without access to the private conventions repo get no `.wpfair/`; the plugin builds without it.

## Layout

```
<slug>.php            plugin header, bootstrap, admin menu
uninstall.php         removes the plugin's options when it is deleted
readme.txt            the WordPress.org readme: description, changelog, Stable tag
routes/               admin pages as @wordpress/build routes (TypeScript), built to build/
src/                  PHP (settings.php) and src/patterns/, the shared admin UI patterns
languages/            POT and PO files; MO, PHP and JSON are generated
bin/                  build patch, rename, version, release ZIP, translations
docs/                 ARCHITECTURE.md, DESIGN.md and everything specific to this plugin
tests/                Vitest (*.test.ts[x]) and PHPUnit (tests/php/)
.wordpress-org/       assets for the directory, added with the first plugin: banner, icon, screenshots
.github/workflows/    ci.yml (JS, PHPCS, Plugin Check, PHPUnit), release.yml (tag → ZIP → GitHub, SVN)
```

The full map, how a route becomes a menu page and what the plugin stores: `docs/ARCHITECTURE.md`.

Minimum versions: PHP 8.2, WordPress 7.0. Everything else: `.wpfair/.claude/rules/core.md`.

## Package manager

pnpm only (pinned in `mise.toml`, npm blocked in `package.json`): one content-addressable store for all plugins instead of a `node_modules` copy per repo. Work items for V1: the pinned overview issue #16.

## Dependencies

Dependabot opens one pull request a week for minor and patch updates and a separate one for majors.

- Most `@wordpress/*` packages are not bundled: the admin pages use the copy inside WordPress (`api-fetch`, `components`, `data`, `element`, `i18n`, `notices`, `theme`). The version in `package.json` only provides types and tests. WordPress 7.0 ships older versions (`components` 32 against 43 here), so an export that is new in the package can be missing at runtime (#54).
- Before merging a major, open the admin pages on WordPress 7.0 and on the latest version: `docker compose run --rm cli wp core update --version=7.0.4 --force`, check, then `docker compose run --rm cli wp core update --force` back to the latest.
- Held back on purpose: `@wordpress/theme` stays below 3 (required by `@wordpress/build` 0.26), TypeScript stays on 6 (typescript-eslint does not support 7 yet), `@types/node` follows the Node version in `mise.toml`.

## Archive

`wpfair-com/boilerplate-test-ak` keeps what V1 did not take over: 21 plugin prototypes (analytics, booking, cache, consent, directory, forms, import, inbox, LMS, media, membership, multilingual, newsletter, page builder, payments, redirects, reset, security, SEO, SMTP, snippets), the three theme sample pages, the patterns `builder`, `conditions`, `data-quality`, `field-hint`, `matrix`, `status` and `template`, and the research on the plugins ours replace (`docs/research/`).

Bring one back when a plugin needs it, not before: open an issue in this repository with the label `backport`, port the minimum onto the current patterns and tokens, add it to the Development page, and link the issue from the plugin that needed it (`.wpfair/.claude/rules/issues.md`).
