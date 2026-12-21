#!/bin/sh
# Translation files in languages/ from the built plugin (`pnpm i18n`), with WP-CLI and no WordPress install:
# the POT file, new strings added to every PO file, then MO, PHP and JSON files compiled from them.
# The Development page never ships, so its strings stay out.
# `sh bin/i18n.sh compile` only compiles, for the release build (`pnpm dist`).
set -e
# The built route bundles are large; the default 128 MB of WP-CLI is not enough to parse them.
WP_BIN="$(command -v wp)"
wp() { php -d memory_limit=1024M "$WP_BIN" "$@"; }
# make-json needs the `#:` source references to map strings to scripts, but in Git they only shift line
# numbers on every build (#143). So the POT with references lives in a temporary folder, and Git gets it without.
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
# --ignore-domain: the bundled @wordpress/* packages (dataviews, ui, admin-ui) call __() without a text domain.
# Their strings join the POT, and wpfair-redirect.php hands the translations to them (#134). The POT loses
# its X-Domain header with the flag; the PO files keep theirs, and only they are compiled.
wp i18n make-pot . "$tmp/wpfair-redirect.pot" --slug=wpfair-redirect --ignore-domain --exclude=bin,tests,languages,dist,build/routes/dev
if [ "$1" != compile ]; then
	sed '/^#:/d' "$tmp/wpfair-redirect.pot" > languages/wpfair-redirect.pot
	wp i18n update-po languages/wpfair-redirect.pot languages/
fi
wp i18n make-mo languages/
wp i18n make-php languages/
cp languages/*.po "$tmp/"
wp i18n update-po "$tmp/wpfair-redirect.pot" "$tmp/"
mkdir "$tmp/json"
# Copies only: make-json of WP-CLI 2.x removes the JS strings from the PO files it reads; 3.x keeps them and dropped --no-purge.
wp i18n make-json "$tmp/" "$tmp/json" --pretty-print
# make-json reports success even when it maps nothing (no `#:` references): every language needs its JSON.
for po in "$tmp"/*.po; do
	locale="$(basename "$po" .po)"
	if ! ls "$tmp/json/$locale"-*.json > /dev/null 2>&1; then
		echo "i18n: make-json wrote no JSON for $locale" >&2
		exit 1
	fi
done
cp "$tmp/json"/*.json languages/
