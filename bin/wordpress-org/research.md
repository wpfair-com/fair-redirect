# wpfair Redirect: WordPress.org listing research

The research behind `readme.txt` and `listing.json`, kept so the next update starts from it instead of from zero. Internal: `bin/` is not in the release ZIP. Each section says when it was done and from where; an update adds a dated entry, it does not overwrite the old one.

## Replaced plugins

From the research concept, the `reference` rows of `research/5-concepts/wpfair-redirect/plugins.csv` (wpfair-com/research `cb70080`), 2026-11-26; installs and rating from `research/1-inventory/wordpress-org.csv`. The slugs go into `listing.json` `replaces`, in the concept's order (per main function, most important first).

| Slug | Name | Active installs | Rating | Why we replace it |
|---|---|---|---|---|
| redirection | Redirection | 2,000,000 | 4.4 (704) | Redirects with conditions and a 404 log; we add the broken link scan and short links, and import its redirects and 404 log. |
| eps-301-redirects | 301 Redirects – Redirect Manager | 300,000 | 4.7 (579) | Wildcards, regex and permalink watching are paid there; here they are in the free plugin. Imported. |
| 404-to-301 | 404 to 301 | 100,000 | 4.7 (321) | 404 log with redirects; ours keeps one row per URL with limits. Imported. |
| broken-link-checker | Broken Link Checker | 500,000 | 3.8 (605) | Broken link scan in the site; ours runs in the site without a cloud service and turns a broken link into a redirect. No import (nothing to take over). |
| broken-link-checker-seo | Broken Link Checker by AIOSEO | 200,000 | 3.8 (87) | Needs an account and a card for the scan; ours needs neither. |
| pretty-link | PrettyLinks | 200,000 | 4.8 (1,321) | Short links with click counts; ours counts per day without IP addresses. Imported. |
| betterlinks | BetterLinks | 20,000 | 4.8 (85) | Short links; imported. |

## Search term

From the research concept `research/5-concepts/wpfair-redirect/` at commit `cb70080` (2026-11-26): directory title as decided in its README, keywords from its `keywords.csv` (KWFinder, 2026-11-09). Numbers stay in the concept; the choice below cites them.

Directory title: `wpfair Redirect – 404 Errors, Broken Link Checker, URL Shortener` (decided by André, 2026-11-26, agreed with Chris; wpfair-redirect#96). Search term: `redirect`, the strongest specific term of main function 1 (`wordpress redirect plugin`) without WordPress and plugin; into `listing.json` `term`.

Tags (decided by André, 2026-11-26, wpfair-redirect#96): `redirect, 404, broken links, url shortener, 301`.

- `redirect`: the search term (SE3); function 1.
- `404`: function 2 (`404 errors wordpress`); `404 errors` as a tag is used by 2 plugins only, `404` by 195.
- `broken links`: function 3 (`broken link checker wordpress`); used by 172 plugins, `broken link checker` by 36 and it equals the slug of a replaced plugin (T3 warning). The words are in the title already.
- `url shortener`: function 4 (`url shortener wordpress`, also `shorten url wordpress`); used by 71 plugins, `short links` by 29, `link shortener` by 31.
- `301`: function 1 again (`301 redirect wordpress`, `wordpress 301 redirect plugin`); used by 89 plugins.

Alternatives: `broken link checker` for `broken links` (matches the keyword and the title word for word, smaller tag page); `short links` for `url shortener` (the name of the admin tab). Tag counts: `query_plugins` of the WordPress.org API, 2026-11-26; `validate.mjs --online` checked the chosen tags (T4).

## Review study

No new requests: the 1- and 2-star reviews of the replaced plugins were already collected by the research pipeline (`research/3-details/reviews/` (one JSON file per slug), checked 2026-11-05, up to 5 per star), 47 reviews of 6 plugins; `betterlinks` has no file (not on the shortlist) and was not fetched. Reviews older than 3 years (before 2023-11-26) count only when the same complaint is also recent.

| Cluster | Plugins (count of titles) | Cause from the review texts | Decision | Where it went |
|---|---|---|---|---|
| Not really free | broken-link-checker-seo (5 of 7), pretty-link (1) | The scan needs an account and a credit card; a charge after 250 links. | FAQ | "Is wpfair Redirect free?"; `= Limits =` "No account needed." |
| False positives | broken-link-checker (2 of 10), broken-link-checker-seo (1) | Working links listed as broken, also after a recheck. | FAQ (the cause is built in: #143) | "Why is a working link listed as broken?" |
| Database fills | 404-to-301 (4 of 8, all before 2023-11) | The 404 log table grows without limit; clearing it stalls the server or fails. | Old only, not a top cluster; the limits are a plain fact anyway | `= 404 errors =`, "Which data does it store?" |
| Redirects do not work or stop | redirection (1 recent), eps-301-redirects (3 recent) | Redirects stop after an update or work at random; caches answer first; loops. | FAQ | "My redirect does not work." |
| Query string | eps-301-redirects (2 of 10) | The source's query is carried to the target; Facebook's `fbclid` breaks the match. | FAQ | "What happens to the query string of a URL?" |
| Update broke the site or lost data | redirection (2), broken-link-checker (3, 2026), pretty-link (1, old) | Table upgrades failed or removed data. | Not an FAQ answer (it would be a promise). Product practice: a migration step that fails keeps the previous version and runs again (`docs/ARCHITECTURE.md` › Migrations). | none |
| Nagging and review requests | pretty-link (4 of 10, all before 2023-11, so not a top cluster) | Review notices that come back after dismissal. | "No review requests" in `= Limits =` (André, 2026-11-26). | `= Limits =` |
| Missing feature: email alerts | broken-link-checker (1) | No email when links break. | Plain fact in `= Limits =` (concept: Should, not built). | `= Limits =` |
| Support does not answer | redirection (1), 404-to-301 (1) | Bugs reported, no answer. | Not us (support process: forum and GitHub, `= Docs and support =`). | none |

Sources (read in full): https://wordpress.org/support/topic/does-not-function-without-account-credit-card/, https://wordpress.org/support/topic/credit-card-required-to-try-free/, https://wordpress.org/support/topic/false-positives-and-bad-ui/, https://wordpress.org/support/topic/many-reported-broken-links-are-not-broken/, https://wordpress.org/support/topic/updates-break-existing-redirects/, https://wordpress.org/support/topic/constantly-stops-working/, https://wordpress.org/support/topic/attaches-old-url-to-new-url/, https://wordpress.org/support/topic/not-useable-for-social-media/.

## Decisions

- 2026-11-26: Directory title `wpfair Redirect – 404 Errors, Broken Link Checker, URL Shortener` (André, agreed with Chris; research#12).
- 2026-11-26: Search term `redirect` (rule of the skill: strongest specific term of function 1). Tags `redirect, 404, broken links, url shortener, 301` (André, wpfair-redirect#96).
- 2026-11-26: The import count is 28 plugins (one importer class per plugin in `src/import/sources/`); earlier texts said 27.
- 2026-11-26 (André, wpfair-redirect#96): community translations: only the ten bundled languages for now, decided again after the first upload. Contributors: only `wpfair` (H4). `= Limits =` says "No review requests". Banner and icon: the skill's template for now, brought in line with the brand once the design system stands.
