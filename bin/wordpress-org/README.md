# WordPress.org assets

Inputs for the banners and icons of the plugin's WordPress.org page. The skill `wordpress-org-assets` (`.wpfair/.claude/skills/wordpress-org-assets/SKILL.md`) renders them into `.wordpress-org/`:

```sh
node .wpfair/.claude/skills/wordpress-org-assets/render.mjs
```

| File in `.wordpress-org/` | Size | Source |
|---|---|---|
| `banner-1544x500.png`, `banner-772x250.png` | 1544 x 500, 772 x 250 | `banner.json`, English |
| `banner-1544x500-de_DE.png`, `banner-772x250-de_DE.png` | same | `banner.json`, `de_DE` |
| `icon.svg`, `icon-128x128.png`, `icon-256x256.png` | vector, 128, 256 | `icon.svg` |
| `screenshot-1.png` … `screenshot-N.png` | 1440 x 900 | the real UI with demo data (`bin/demo-seed.php`), captions in `readme.txt` |

Take the screenshots first: the banner shows the region `crop` (x, y, width, height) of `screenshot-1.png`.

`.wordpress-org/` holds only the rendered files, because the release deploy copies it to WordPress.org as it is; both folders stay out of the ZIP.
