#!/bin/sh
# Translation files in languages/ from the built plugin (`pnpm i18n`), with WP-CLI and no WordPress install:
# the POT file, new strings added to every PO file, then MO, PHP and JSON files compiled from them.
# The Development page never ships, so its strings stay out.
# `sh bin/i18n.sh compile` only compiles, for the release build (`pnpm dist`).
set -e
# The built route bundles are large; the default 128 MB of WP-CLI is not enough to parse them.
WP_BIN="$(command -v wp)"
wp() { php -d memory_limit=1024M "$WP_BIN" "$@"; }
if [ "$1" != compile ]; then
	wp i18n make-pot . languages/fair-redirect.pot --slug=fair-redirect --domain=fair-redirect --exclude=bin,tests,languages,dist,build/routes/dev
	wp i18n update-po languages/fair-redirect.pot languages/
fi
wp i18n make-mo languages/
wp i18n make-php languages/
wp i18n make-json languages/ --no-purge --pretty-print
