---
title: "Repository Cleanup"
created: "26-12-12"
updated: "26-12-12"
status: completed
branch: "feat/finance-5y-paged-businesses"
base: staging
predecessor: "archive/26-10-27-single-source-of-truth-cleanup.md"
---

# Repository Cleanup

## Objective

Remove obsolete code and guidance, make active code easier to identify, and give the team one place to find project assets. The owner approved the [cleanup brief](https://chatgpt.com/space/page_1f3c99b4bd608191a2c02aec754e4c60) on "26-12-12".

## Scope and Acceptance

- [x] Removed `AskFigureIntent::mentionsAny()` after tracing its references. Renamed both Report Differences controllers to match the related query and requests. The audit found no whole `app/` file safe to delete. Decision D37 explicitly retains the privacy guard and its data object. The original workbook download still has a live route.
- [x] Corrected the README overview and the Ask Kita and API guides. Marked the promo prompt as a dated production brief and restored the pitch walkthrough to the plan index.
- [x] Added one README asset index, including local-only production paths. Reviewed all 38 tracked artwork, icon and font files. Their current directories fit their purpose, so the existing asset paths were retained.
- [x] Verified changed behavior through the existing Report Differences and Ask Kita tests, route inspection, PHP formatting and link checks.

## Deferred or Excluded

- Changes to the COA parser, its integration and its source data. Parser improvements are advisory.
- Moves or deletions of local production files. The asset index lists their existing locations.

## Decisions and Sources

- "26-12-12": Preserve existing route names, CLI signatures and public asset URLs. Follow the asset locations in the [front end guide](../../engineering/frontend.md).
- "26-12-12": Work in the shared checkout and preserve its in-progress changes.

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| "26-12-12" | Approved targeted renames, tracked asset organization and a local file index | Owner approval in the cleanup brief and chat |
| "26-12-12" | Updated the Front End guide to match D51 | The owner confirmed the public read-only API wording in chat |

## COA Parser Assessment

The two PDF readers currently pass plain text to the parser. A future experiment could retain word positions and use the printed row label and fiscal year headers to suggest where a lone amount belongs. The [December parser plan](../active/26-12-03-coa-restructure-findings-api-cloud.md) documents three held Buguey 2020 cells that could be included in a benchmark.

Use reviewer-labeled examples of accepted, held and missed cells. Compare the exact signed amount, municipality, line, year and source page with the current parser. Track recovery, false acceptances and runtime. Test OCR for recurring scanned pages or a model that ranks candidate cells if the benchmark shows a persistent gap. Keep the source-page evidence, corroboration and human sign-off requirements.

## Verification and Handoff

- `php artisan test --compact --filter='ReportDifferences|AskAnswerTest'` passed 68 tests with 336 assertions on PostGIS after the local service was ready.
- Pint passed for the two renamed controllers, the Ask Kita intent service and the Capitol route file.
- The controller content changed only at the class names. Before and after route inspection confirmed both URLs, route names, verbs and middleware.
- Checked documentation links, confirmed both production folders are Git-ignored, and compared the seven matching official SVG copies byte for byte. `git diff --check` passed.
- The cleanup is in the shared checkout with the existing work preserved. The COA parser, intake and source data were untouched.
