# WordPress.org listing

Inputs for the plugin's WordPress.org page. The skill `plugin-listing-build` (`.wpfair/.claude/skills/plugin-listing-build/SKILL.md`) holds the rules, the flow from "plugin done" to "submitted" and the tools; this folder holds only what makes the listing this plugin's.

| File | What |
|---|---|
| `listing.json` | the main search term (keyword research in wpfair-com/research, `5-concepts/<slug>/`), banner texts and colours, screenshot plan, the plugins this one replaces, product names the readme mentions, FAQ sources |
| `icon.svg` | the icon: one symbol, no text |
| `hero.jpg`, `illustration-license.txt` | the hero illustration the banner shows on its right half, and its licence note: not under the GPL, only for WordPress.org assets, never in the ZIP |

`readme.txt` is the source of every text WordPress.org shows. The tools write into `.wordpress-org/`: banners and icons (`render.mjs`), screenshots at 1440 x 900 at 2x from the seeded local site (`shots.mjs`, demo data from `bin/demo-seed.php`). The Live Preview blueprint `.wordpress-org/blueprints/blueprint.json` is written by hand.

Before a release that changes the UI or the readme, run:

```sh
node .wpfair/.claude/skills/plugin-listing-build/scripts/validate.mjs --online
```

It reports every rule that is not met, with its ID from `SKILL.md`. Both folders stay out of the ZIP; the release deploy copies `.wordpress-org/` to WordPress.org as it is.
