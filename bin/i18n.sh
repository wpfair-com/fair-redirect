#!/bin/sh
# Translation files in languages/ from the built plugin (`pnpm i18n`), with WP-CLI and no WordPress install:
# the POT file, new strings added to every PO file, then MO, PHP and JSON files compiled from them.
# The Development page never ships, so its strings stay out.
# `sh bin/i18n.sh compile` only compiles, for the release build (`pnpm dist`).
set -e
if [ "$1" != compile ]; then
	wp i18n make-pot . languages/fair-boilerplate.pot --slug=fair-boilerplate --domain=fair-boilerplate --exclude=bin,tests,languages,build/routes/dev
	wp i18n update-po languages/fair-boilerplate.pot languages/
fi
wp i18n make-mo languages/
wp i18n make-php languages/
wp i18n make-json languages/ --no-purge --pretty-print
