# Design

How a wpfair plugin page looks and why. This is the plugin-level counterpart of `.wpfair/.claude/rules/design.md`; the rule says what to use, this file says how it is set up here. Status: iteration 2 of 03.11.2026 (re-measured after the package update in #57), open for review by Chris.

## The mix

The look is WordPress 7 with a little wpfair on top:

- **About 70 % WordPress 7 (Theme 1 of the prototypes).** Every component comes from the `@wordpress/*` packages and keeps its native look: buttons, fields, switches, notices, badges, tabs, cards, DataViews. Signal colors (success, info, warning, error) are the package defaults. The primary color is WordPress 7 blue `#3858e9`, the `@wordpress/theme` default and the color of the admin menu (decided 02.11.2026; replaces the classic `#2271b1` from 01.11.).
- **About 20 % Theme 2, for contrast.** A dark page header, a white tab band with a stronger active line, a light grey canvas under the content, darker secondary text. Large settings pages stay easy to scan because cards stand out from the canvas.
- **About 10 % Theme 3, for a modern touch.** Cards have no border, a small radius and a soft shadow.

Prototypes and their notes: `boilerplate-test-ak`, `docs/themes/theme-2/` and `routes/theme-3/`.

## Page anatomy

1. **Header**, dark (`--fair-head-bg`): title = product name, subtitle = one sentence of benefit, at most 2 state badges, at most 1 primary and 1 secondary action. Title and subtitle get light colors; outline and minimal buttons get light text and borders through redefined interactive tokens; the filled primary button and the badges keep their native colors.
2. **Tab band**, white: 2 to 7 tabs, nouns, one per main function, settings last. Inactive tabs in secondary grey, the active tab semibold with a 3 px line in the primary color. The active tab is in the URL (`&tab=`).
3. **Canvas**, light grey (`--fair-canvas`): the scrolling content. Each block of content is a card.
4. **Cards**, white, no border, `--fair-radius`, `--fair-shadow`. A `Panel` is a card with a classic head: light grey band (`--wpds-color-background-surface-neutral-weak`) with title, one sentence and at most one action, a line below, then the white body. `SettingsGroup` is a Panel with setting rows.
5. **Notices** keep their native colors but have no border and the card radius. **Links** are native WordPress links: primary blue, underlined, native hover; also the Documentation and Support links in the tab bar.
6. **Contents list** on long tabs: from 5 `SettingsGroup`s on one tab, `PluginPage` shows a sticky list of the groups to the left of them, jumps to a group on click and marks the one in view. Left of the groups on wide screens, compact above them below 1280 px; plugins need nothing but `SettingsGroup`. Each item carries its title in `data-label`, and an invisible bold copy (`::after`) reserves the width of the marked state, so the column never widens and the groups never move while scrolling (boilerplate#140).
7. **Footer**, white, only on tabs with settings: the save bar with the unsaved-changes count, "Discard changes" and "Save changes".

Live reference in a local environment: Fair Redirect → Development (Foundation, Icons, Components, Patterns). Code: `src/patterns/core.tsx` (`PluginPage`, `useGoToTab`, `Panel`, `SaveBar`, `StatGrid`, `Stat`, `SettingsGroup`, `SettingRow`, `ToggleRow`, `CopyField` (with `rows` a read-only text area), `FactList`), `src/patterns/states.tsx` (`ViewState`, `SkeletonBlock`, `ErrorNotice`, `ModeBadge`, `ModeBanner`), `src/patterns/confirm.tsx` (`ConfirmDialog`, `useConfirmAction`, `DangerZone`, `DangerAction`), `src/patterns/list-view.tsx` (`ListView` over DataViews; with `selection` and `onChangeSelection` the checked rows stay checked across pages, for an action outside the list such as "Import 12 chosen"; DataViews' own bulk actions see the visible page only), `src/patterns/row-title.tsx` (`RowTitle`: the row's main action, an external-link icon and one further icon), `src/patterns/pick-list.tsx` (`PickList` and `usePostSearch`: choose a post or page, suggestions without a search, entity-decoded titles, an error with retry), `src/patterns/hierarchy.tsx` (`HierarchyList`, two levels, with the WordPress-free model in `hierarchy-model.ts`), `src/patterns/wizard.tsx` (`Steps`, `WizardFooter`, `DropArea`, with CSV parsing and the dry run in `import-model.ts`), `src/patterns/tour.tsx` (`Tour`, `useTour`: a short tour for onboarding, its state per user in `@wordpress/preferences`), `src/patterns/edit-drawer.tsx` (`EditDrawer`: one item's form next to a list, Cancel and Save, a failed save stays with its message, which scrolls into view and takes focus, so a long form scrolled down still shows it, and goes away with the next change: typing clears it, and `values` (the form's state) also covers selects, radios and checkboxes, which fire no change event (boilerplate #193)), `src/patterns/select.tsx` (`Select` with a string value), `src/patterns/cache.ts` (`useCached`: a tab's data survives switching tabs, refreshed quietly), `src/patterns/rest.ts` (`loadAll` every row of a list route, `runBatches` a long job with progress, `download` a file from the browser), `src/patterns/format.ts` (`errorMessage` for a failed REST request, with the field message WordPress puts in `data.params`; `formatNumber` in the page language, which `Stat` uses for numbers; `formatDate` in the site's time zone and date format, like DataViews) and `src/patterns/patterns.scss`. Utility classes there: `fair-muted` (secondary text), `fair-truncate` (one line with an ellipsis, for long URLs in a list cell), `fair-nowrap` (no break inside a label or date) and `fair-code` (monospace for paths and rules).

## Tokens

Everything comes from `--wpds-*` tokens of `@wordpress/theme`, generated by the `ThemeProvider` that `PluginPage` puts around every page (`primary: #3858e9`, the package default, set explicitly so one value controls hover, active, focus and selection). The values below are the only ones the packages do not provide. They live in one place, the top of `src/patterns/patterns.scss`, scoped to `.fair-plugin`. WordPress 7.0 has no public `ThemeProvider` yet; there `PluginPage` renders without it and the page keeps the same default blue.

| Token | Value | Use |
|---|---|---|
| `--fair-canvas` | `#f0f0f1` (wp-admin background) | content area under the tab band; tab hover |
| `--fair-line` | `--wpds-color-stroke-surface-neutral` | tab band line, card head line, footer line |
| `--fair-radius` | `--wpds-border-radius-md` (4 px) | cards |
| `--fair-shadow` | `0 1px 2px rgb(16 24 40 / 6%), 0 2px 6px rgb(16 24 40 / 8%)` | cards (from Theme 3) |
| `--fair-text-muted` | `#50575e` (wp-admin grey) | descriptions, stat labels, inactive tabs; the package grey `#717171` reaches only about 4.3:1 on the canvas |
| `--fair-head-bg` | `#2c3338` | header, one step lighter than the admin menu |
| `--fair-head-text` | `#f0f0f1` | header title, outline button text, focus ring in the header |
| `--fair-head-muted` | `#c3c4c7` | header subtitle |
| `--fair-head-line` | `#8c8f94` | outline button border in the header |
| `--fair-head-hover` | `rgb(255 255 255 / 8%)` | button hover in the header |

## Contrast

Measured on the skeleton from computed colors: WordPress 7.1.3, Chrome, 02.11.2026; again with the packages of #57 (`components` 43, `ui` 0.25, `theme` 2.3), Safari, 03.11.2026, with the same values. Text needs 4.5:1, non-text elements 3:1.

| Pair | Foreground | Background | Ratio |
|---|---|---|---|
| Header title | `#f0f0f1` | `#2c3338` | 11.3:1 |
| Header subtitle | `#c3c4c7` | `#2c3338` | 7.4:1 |
| Outline button in the header | `#f0f0f1` | `#2c3338` | 11.3:1 |
| Badges in the header (default, stable, medium) | native | native | 13.3:1 to 16.7:1 |
| Active tab | `#1e1e1e` | `#ffffff` | 16.7:1 |
| Inactive tab | `#50575e` | `#ffffff` | 7.3:1 |
| Tab indicator (non-text) | `#3858e9` | `#ffffff` | 5.6:1 |
| Card head title | `#1e1e1e` | `#f7f7f7` | 15.6:1 |
| Setting label | `#1e1e1e` | `#ffffff` | 16.7:1 |
| Description on card | `#50575e` | `#ffffff` | 7.3:1 |
| Secondary text on canvas | `#50575e` | `#f0f0f1` | 6.4:1 |
| Body text on canvas | `#1e1e1e` | `#f0f0f1` | 14.6:1 |
| Primary button text | `#eff0f2` | `#3858e9` | 4.9:1 |
| Primary color on white (non-text), links | `#3858e9` | `#ffffff` | 5.6:1 |
| Field border (non-text) | `#8f8f8f` | `#ffffff` | 3.2:1 |
| Card on canvas | `#ffffff` | `#f0f0f1` | 1.1:1; the shadow carries the edge, not the color |

## What we did not take

From Theme 3: the teal accent `#0f6e73` (we keep WordPress blue), 10 px card and 6 px control radius, the custom focus halo, the bluish canvas `#eef1f4`, hairline borders, the save bar shadow.

From Theme 2, for now: flat cards with 1 px borders and 3 px radius (replaced by Theme 3 cards), its own table styling (lists are DataViews with their native look, flush in their card), sidebar cards, the darker success tone for trend numbers.

## Responsive

- **Stats:** four columns on wide screens, two up to 1280 px, one up to 480 px (`StatGrid`).
- **Tab band:** when tabs and help links do not fit in one line, the links move to a second line below the tabs; tab labels are never cut.
- **Lists:** DataViews keeps its own behaviour on small screens: the table scrolls sideways inside its card, the page does not.
- **Save bar:** the count above, the two buttons below on phones.

## Accessibility modes

- **Forced colors** (Windows high contrast) remove shadows; cards and panels get a `CanvasText` border there, so their edge stays visible.
- **Reduced motion:** the boilerplate adds no animation of its own; the packages turn theirs off.

## Known limits

- Popovers, tooltips, dropdowns and dialogs render outside the page and outside the `ThemeProvider`, so they use the root tokens of WordPress; with the primary at the package default they look the same.
- `@wordpress/admin-ui` `Page` has no hook for its header; the dark header uses the structural selector `.fair-plugin > :first-child`. If a package update changes that structure, the header turns white again.
- `Notice` from `@wordpress/ui` sets its border color on itself and has no hook; the borderless notice uses the CSS module class (`…__notice`) as selector. A package update that renames it brings the border back.
- `HierarchyList` drops by HTML5 drag and drop on thin gaps between rows, so a drop needs a precise aim and sometimes misses. The arrow buttons and the move menu always work; use them for keyboard, touch and as the reliable path.
- The white boot panel of WordPress 7 has rounded corners; a dark 24 px strip at its top keeps them from showing a light seam behind the header.

## Decisions

- 2026-11-02: Type-to-confirm only for page-level actions in the Danger Zone that wipe data (reset settings, clear a log). Deleting rows, one or a selection, asks in a confirm dialog without typing. A plugin with sensitive content can add typing for its rows. Decided by André in #7.
- 2026-11-02: `HierarchyList` stays at two levels (groups and their items) as a base. Free nesting, a page tree, is not part of the boilerplate; Nested Pages builds its own and backports it if a second plugin needs one. Decided by André in #8.
- 2026-11-10 (Fair Redirect, visual review by André): the Overview has one card per main function in the order of the tabs (Redirects, Open 404 errors, Broken links, Short links), each card a link to its tab (`Stat` with `tab`, since boilerplate#175). "Hits per day" and "Most used in 30 days" sit side by side on wide screens and stack up to 1280 px.
- 2026-11-10 (Fair Redirect, visual review by André): list rows have no inline hover actions. A click on the row title runs the main action (Redirects and Short links: edit; 404 errors: redirect, where possible; Broken links: open the editor of the post or menu in a new tab, see below); Redirects and Short links show a small `external` icon after the source that opens it in a new tab, Broken links after the link, which opens the link itself (#183); every other action is in the "…" menu. `RowTitle` of the patterns (boilerplate#181; its `icon` carries the QR code of a short link) renders title and icon as two controls side by side instead of the clickable title of DataViews, which is a `role="button"` and would hide a link inside it from screen readers.
- 2026-11-10 (Fair Redirect, visual review by André, #110): Broken links has one scan entry point, the primary header button "Scan links", no second scan button; whether it checks links to other sites is the setting "Also check links to other sites" under Settings, Weekly checks (no checkbox on the tab), linked from the tab by "Change in settings" while such links wait. The link and the "Found in" title both open the editor in a new tab (`Link` with `openInNewTab`, so the new-tab notice comes with it; the link's accessible name adds "Edit <title>"), because broken links are fixed one post after another; jumping to the link inside the editor is out of scope (block editor, classic editor, ACF, page builders). "Redirect" stays in the "…" menu. The loopback notice is info, not warning, in plain words. "Leads to" says Internal / External.
- 2026-11-10 (Fair Redirect, #110): a link from elsewhere to a settings group (`useGoToTab()( 'settings', 'weekly-checks' )`) marks the group for 2 seconds with a 2 px ring in the primary colour (`highlight()` in `src/patterns/core.tsx`, class `is-highlighted` in `patterns.scss`); it fades out unless the user asked for reduced motion, and the contents list's own jumps do not mark. Pattern for every plugin: backport with boilerplate#142.
- 2026-11-10 (Fair Redirect, visual review by André): quick add fields have stable widths (`--wpds-dimension-surface-width-xs` for Match and Status code, three quarters of it as the minimum of Source and Target URL); "Default (301)" is an option of its own, so it stays selectable; the code is called "Status code" everywhere; Match in the drawer is a select like in quick add.
