Closes #

## What

<!-- One or two sentences. What changes for the user or the code. -->

## Why

<!-- The problem, the decision behind it, links to issue or Notion. -->

## How tested

<!-- Steps you ran, WordPress and PHP versions, what you did not test. Then the review, one line per pass (codex-review.md). Without a review: "- Review: none, docs only" or "- Review: none, release PR". -->

- Review: Codex, <n> passes.
  - Pass 1: <APPROVE | APPROVE WITH FIXES | REQUEST CHANGES> – <findings; fixed in <sha>>

## Checks

<!-- CI shows coding standards, Plugin Check, tests and the version matrix; no checkbox for them. Tick what is done before the merge; what stays open gets its own issue or a line in the follow-up issue, named here. -->

- [ ] New strings translatable and translated in every bundled language
- [ ] `readme.txt` changelog updated if users would notice
- [ ] `docs/` updated if behaviour or structure changed
- [ ] UI changes: screenshots attached or a live check described above (WordPress version, widths)

<!-- Release pull requests: paste the Plugin Check summary of the CI run here. -->
