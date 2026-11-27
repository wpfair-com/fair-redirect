# Agents

Read first, in this order:

1. `.wpfair/AGENTS.md` and the rules it lists under `.wpfair/.claude/rules/` (shared by every wpfair repository; do not edit here).
2. `docs/ARCHITECTURE.md` and the rest of `docs/` (this plugin); `docs/DESIGN.md` before any admin UI change.
3. `docs/DEVELOPMENT.md` for setup, local WordPress, tests, translations and releases.

If `.wpfair/` is missing or empty, run `pnpm rules` first.

Commands, all from the repository root:

- Before a pull request: `pnpm lint && pnpm typecheck && pnpm test && pnpm build`; PHP changes also `composer lint` and `pnpm test:php` (Docker).
- New or changed UI strings: `pnpm i18n`, then translate every PO file in `languages/`.
- Release ZIP and Plugin Check locally: `pnpm dist` (Docker); only release pull requests run `pnpm version:set` and `pnpm changelog`.

Issue and pull request templates live in the organisation repository `wpfair-com/.github`. GitHub applies them only while that repository is public; it is private today, so take the text with `gh api repos/wpfair-com/.github/contents/.github/PULL_REQUEST_TEMPLATE.md --jq .content | base64 -d` (`.wpfair/.claude/rules/branches-prs.md`).
