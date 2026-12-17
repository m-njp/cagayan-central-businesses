---
title: "Calmer Finance Tables and Paged Businesses"
created: "26-12-07"
updated: "26-12-07"
status: in-progress
branch: feat/finance-5y-paged-businesses
base: staging
predecessor: ../archive/26-11-03-finance-report-redesign.md
---

# Calmer Finance Tables and Paged Businesses

## Objective

The owner asked for a UI that does not show too much on one page ("26-12-07"). The Government Finances table with All lists every fiscal year since 2014 as columns, and Economy and Analytics opened on All. The Capitol Businesses list showed 25 rows and the page scrolled.

## Scope and Acceptance

- [x] Economy and Capitol Analytics open on 5Y (`AnalyticsFiltersRequest`).
- [x] The table offers 3Y and 5Y. All appears only in Charts. A link or switch to the table with All lands on 5Y, on the server and through `viewFilters()` in `lib/analytics.ts`, so the URL stays accurate.
- [x] Capitol Businesses pages by `cagayan.registry.directory_page_size` (10). The owner chose a fixed size over fitting rows to the viewport.
- [x] design.md, "Finance Report Polish" and Businesses, and the AGENTS.md finance bullet record the change.
- [x] Browser, finance: Economy and Capitol Analytics open on a 5Y table (2021 to 2025) with only 3Y and 5Y chips. Charts shows All, and Table after All writes `period=5y`. Back and Forward made 0 XHR or fetch requests.
- [x] Browser, Businesses: every cell stays on one line, and long text ends in an ellipsis with the full text on hover. At 1366x768 (dark) and 1440x900 (light, page 2) there are 10 rows of 34 px, the page is exactly the window height, the table does not scroll sideways, and the pagination shows. At 375 px the page stacks with no page-level sideways overflow.

## Deferred or Excluded

- No viewport-measured page size and no `per_page` parameter.
- The hidden `2y` and `recent` periods are unchanged.

## Decisions and Sources

- "26-12-07": All moves to Charts only because a table of every year overwhelms; charts read well over the full range (owner).
- "26-12-07": a fixed 10 rows, the same as Business Categories and the review queue (owner choice).

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| 26-12-07 | Owner chose one-line Businesses cells after 10 rows still scrolled (wrapped chips made rows up to 153 px). Fixed desktop column widths and `CategoryChip singleLine` | Owner answer "Yes, one line" |
| 26-12-07 | Plan recorded and implemented | Owner request; supersedes the All default from the [Finance Report Redesign](../archive/26-11-03-finance-report-redesign.md) |

## Verification and Handoff

- 26-12-07. `npm run check`, `npm run types:check` and `npm run build` passed. `composer test:analytics` passed 14 tests, including the new `viewFilters` case. `EconomicPerformanceTest.php` and `BusinessDirectoryTest.php` passed 35 tests with 524 assertions. Pint passed.
- 26-12-07. After the one-line change: `npm run check`, `npm run types:check` and `npm run build` passed. `tests/Feature/Privacy` and `BusinessDirectoryTest.php` passed 12 tests with 206 assertions. `/design-check` and `/privacy-check` found nothing blocking; P1 to P16 hold or do not apply.
- Limitation: on touch screens a cut-off category chip cannot show its full name, because it has no hover. The full name stays in the DOM for screen readers.
- Not run yet: full `composer ci:check`; the pre-push hook runs it.
