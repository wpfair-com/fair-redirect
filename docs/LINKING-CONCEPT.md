# Concept: link rewriting and keyword auto-linking

Status: proposal of 2026-11-04 for #66, not built. André and Chris decide; then this file becomes the plan for task issues, and `ARCHITECTURE.md` gets the parts that were built.

Two features of Pretty Links Pro that affiliate sites buy it for, read from its code (Developer Edition 4.0.11, `pro/src/Replacements/`):

1. **Link rewriting:** a link in a post whose target is the target of a short link becomes a link to that short link, so its clicks are counted.
2. **Keyword auto-linking:** a word or phrase in content becomes a link to a short link, for example every "grinder" to `/go/grinder`, with limits per post.

Both change the HTML of every post on every page view. That is why this is a concept first.

## What Pretty Links does, and what we do differently

| | Pretty Links Pro | wpfair Redirect, proposed |
|---|---|---|
| Where it runs | `the_content`, comments and feeds by choice, bbPress, WooCommerce short descriptions | `the_content` only, front end only; feeds and comments not in version 1 |
| Parsing | regex over masked HTML (shortcodes, tags and skip zones masked first) | the WordPress HTML API (`WP_HTML_Tag_Processor`), which knows the HTML structure; text outside skip zones is replaced by offsets |
| Unknown outbound links | "Replace all": creates a new short link for every unknown URL while the page renders | never creates anything while a page renders; only links to targets that already have a short link are rewritten |
| Index | table `prli_post_keywords` of which keyword is in which post, built on save or first view | no index table; the rendered result is cached per post |
| Disclosure | per-link suffix such as "(aff)", optional page link at the top or bottom | per-link suffix and a default text from the settings; German sites need a clear "Anzeige" for paid links, so the default is on when a link is sponsored |
| Data about visitors | none here, but its click log stores IPs | none |

## 1. Link rewriting

- **Map:** target URL → short link URL, from active short links with a URL target (no rotation, no conditions, not ended). Targets are compared normalised: scheme and host in lower case, without a trailing slash, the query as a set of arguments. Built when short links change (`wpfair_redirect_redirects_changed`) and stored in an option, autoloaded below 100 KB like `wpfair_redirect_patterns`.
- **What is rewritten:** `href` of `<a>` in post content when it matches a target exactly. Links to the own site are never rewritten. `rel` is completed with `nofollow sponsored` when the short link sets them; `class`, `target` and other attributes stay.
- **What is not:** links in navigation, widgets, comments, excerpts and feeds; links that already point to a short link; links with `data-wpfair-redirect="skip"`.
- **Why the map and not auto-creation:** creating short links while a page renders writes to the database on a GET request, can be triggered by anyone who gets a link into content (comments, user profiles), and fills the list with links nobody chose.

## 2. Keyword auto-linking

- **Data:** keywords per short link in a new table `{prefix}wpfair_redirect_keywords` (`redirect_id`, `keyword`, `max_per_post`), edited in the short link drawer (one keyword per line). A keyword is a word or phrase of at least 3 characters; matching is whole words, Unicode-aware, case-insensitive unless the keyword has capitals and the setting says so.
- **Where:** post types chosen in the settings (default: posts only), per post a switch "No automatic links" in the editor sidebar. Only in text outside skip zones: `a`, `h1` to `h6`, `pre`, `code`, `kbd`, `script`, `style`, `button`, `textarea`, `select`, `figcaption`, `table` headers, and any element with `data-wpfair-redirect="skip"`.
- **Limits:** per keyword per post (default 1, Pretty Links: 2), keywords per post (default 3), links per post in total (default 5), and never two links in the same paragraph by default. Longer keywords first, so "coffee grinder" wins over "grinder".
- **Link:** `<a href="/go/grinder" rel="nofollow sponsored" class="fair-keyword-link">grinder</a>`, plus the disclosure suffix when set (`voice.md`: "(ad)", German "(Anzeige)").

## Cost per page view

Target: no measurable cost for posts without keywords or matching links, and below 2 ms for a long post with 500 keywords when the cache is cold.

1. Early exits, before any parsing: feature off; not the main query's singular content; post type not chosen; post opted out; no keyword and no target occurs in the plain text (one `stripos` pass over a lower-cased copy against a list of first words, or an Aho-Corasick automaton when there are many keywords).
2. Cache: the rewritten content is cached in the object cache (and as a transient on sites without one) under a key of the post ID, a hash of the rendered content and the version of the keyword and target maps. A change of a short link or keyword bumps the version, so no cache needs to be found and deleted.
3. Measured with `bin/bench.php` like the redirect lookup, with 0, 50, 500 and 5,000 keywords and a 3,000-word post; the numbers go into `ARCHITECTURE.md`.

Page caches store the result as any other HTML; when a short link changes, `wpfair_redirect_redirects_changed` already lets them purge.

## Settings and screens

- Settings tab, a new group **Links in content**: rewrite links to short link targets (off by default), automatic keyword links (off by default), post types, the three limits, disclosure text, case sensitivity.
- Short link drawer: keywords, one per line, with the count of posts they would link in (computed on demand, not stored).
- Editor sidebar: "No automatic links in this post".
- Check: keywords used by more than one short link (Pretty Links has a "duplicate keywords" tool for this).

## Import

Pretty Links keywords (`prli_keywords`: `link_id`, `text`, `replace_limit`) and URL replacements (meta `prli-url-replacements`) are read by the existing importer; its per-post opt-out (post meta `_prlipro-post-options`) maps to ours.

## Left out on purpose

- Creating short links while a page renders (see above).
- Rewriting in comments, feeds, excerpts and widgets in version 1: each is a separate surface with its own risks (spam, feed readers); can follow when someone asks.
- Cloaked or framed links; tracking pixels; per-visitor conversion tracking.
- A per-post keyword index table: the render cache does its job without one more write on every save.

## Open questions

1. Defaults of the limits: 1 per keyword, 3 keywords, 5 links per post, or Pretty Links' 2 per keyword without a total?
2. Disclosure default: on for sponsored links with "(ad)" / "(Anzeige)", or off and only a hint in the settings?
3. Is version 1 link rewriting only, with keywords as version 2, or both at once?
4. Feeds: many affiliate sites want their links in feeds too. Version 1 or later?

## Tests to write with the code

PHPUnit for the matcher of keywords (whole words, Unicode, longest first, limits, skip zones, nested markup, malformed HTML), for the target map (normalising, own site, conditions and rotation left out), for the cache key and its version, and for the import. A fixture corpus of real post HTML (Gutenberg blocks, classic content, page builders) with expected output. Browser check of the drawer and the sidebar switch, and the benchmark.
