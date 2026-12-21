<!-- Copied from wpfair-com/conventions community/ by `pnpm rules`; edit it there, never here. -->
# Contributing

Thanks for helping with wpfair Redirect. We are two developers, André and Chris, so a short and clear report helps us most.

## Ask a question

Ask at https://wordpress.org/support/plugin/wpfair-redirect/: for a free plugin that is its support forum on WordPress.org, for a paid plugin its page on wpfair.com. Customers of a paid plugin open a support ticket in their customer area on wpfair.com; paid plugins have no forum. Both links are shown when you open a new issue here.

## Report a bug

1. Check the open issues first; maybe someone reported it already.
2. Open a new issue with the "Bug" template and fill in every field: what happens, the steps, the versions of the plugin, WordPress and PHP.

Security issues never go into a public issue. Write to security@wpfair.com as described in `SECURITY.md`.

## Suggest a change

Describe what you need and why in the support forum or in an issue first. We tell you whether it fits the plugin before you spend time on code.

## Send a pull request

- One change per pull request, based on `main`, with a short description of what and why. Link the issue.
- Follow the WordPress Coding Standards. `composer lint`, `pnpm lint`, `pnpm typecheck` and the tests must pass; `docs/DEVELOPMENT.md` shows how to run them.
- New behaviour gets a test.
- Every string in the UI is translatable with the text domain `wpfair-redirect`.
- Your code is licensed under GPL-2.0-or-later, like the plugin. There is no contributor license agreement.

## Who decides

The owner of the plugin reviews and decides whether a pull request is merged. AI agents help us review; a person decides and merges.
