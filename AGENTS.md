# Agents

Read first, in this order:

1. `.wpfair/AGENTS.md` and the rules it lists under `.wpfair/.claude/rules/` (shared by every wpfair repository; do not edit here).
2. `docs/ARCHITECTURE.md` and the rest of `docs/` (this plugin); `docs/DESIGN.md` before any admin UI change.
3. `README.md` for setup, local WordPress, settings, translations and releases.

If `.wpfair/` is missing, run `git submodule update --init` first.

Commands, all from the repository root:

- Before a pull request: `pnpm lint && pnpm typecheck && pnpm test && pnpm build`; PHP changes also `composer lint` and `pnpm test:php` (Docker).
- New or changed UI strings: `pnpm i18n`, then translate both German PO files.
- Release ZIP and Plugin Check locally: `pnpm dist` (Docker); only release pull requests run `pnpm version:set` and `pnpm changelog`.

Issue and pull request templates come from the organisation repository `wpfair-com/.github` and apply here automatically.
