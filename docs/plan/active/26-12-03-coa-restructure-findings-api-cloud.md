---
title: "COA Parser Restructure, Findings, Print, Public API and Laravel Cloud"
created: "26-12-03"
updated: "26-12-17"
status: in-progress
branch: feat/coa-restructure
base: staging
predecessor: active/26-11-08-live-finance-parsing.md
---

# COA Parser Restructure, Findings, Print, Public API and Laravel Cloud

## Objective

The owner approved this plan on "26-12-03". It covers six things:

1. Make the COA Python tool in `tools/coa/` simpler and clearly named.
2. Make the parser more robust, with clear handling of blank cells and other fallbacks, and better discrepancy detection.
3. Show discrepancy amounts with proper peso formatting, and add a Print dialog for Report Differences.
4. Open registered businesses through a public read-only API.
5. Host on Laravel Cloud.
6. Run the parser on Cloud so that uploads update the live site.

The owner rejected the `__main__` structure and the current Python file and identifier names. So the Python work is a real restructure, not a light cleanup.

## Scope and Acceptance

**Step 0: Laravel Cloud guide**
- [x] `docs/engineering/deployment.md` is rewritten as the Laravel Cloud guide. It covers one application at the repository root (declining the detected `tools` Python app), Serverless Postgres 17 with PostGIS through the existing migration, presets, pooler, bucket, queue worker, build and deploy commands, environment variables, first data load, updates, rollback and costs.
- [x] D50 is recorded in `decisions.md`; it closes O5 and settles CD in D12.

**Slice 1: Restructure `tools/coa` with no behaviour change**
- [x] The layout becomes (done 26-12-03; tests are one file per module, and the extract, identity and confirmation cases stay in the protected `test_evidence.py`):
  - `cli.py`, the only entry point, with no `__main__.py`;
  - `parsing/` with settings, models, reader, table, report and checks (merged from 12 modules on the owner's request, see Change History);
  - `commands/` with extract, upload and sample;
  - `collecting/` with pdfs, workbooks and bundle;
  - `pyproject.toml`, plus split `requirements.txt` (runtime) and `requirements-dev.txt`.
- [x] Dataclasses replace positional tuples. One finding catalogue supplies severity and family, and one serializer each handles findings and figures. Paths live in one settings module, and there are no imports inside functions. Two exceptions, both commented: `cli.py` imports the commands inside `buildParser()` so a fresh checkout can create the venv first, and `collecting/pdfs.py` imports `msvcrt` or `fcntl` for its platform's file lock. An unknown finding kind raises (`test_models.py`).
- [x] Removed (the `data:finances:audit` Composer script too):
  - `audit.py` and its tests;
  - the staged `--output` mode;
  - the upload JSON's unused `evidence` key;
  - `readLines`;
  - 21 dead workbook finding kinds.
- [x] Ruff formats and lints the tool, without the pep8-naming rules, since camelCase is the owner's rule. `composer data:finances:lint -- --check`: 37 files formatted, all checks passed; CI runs it after the parser tests.
- [x] `composer data:finances:extract` reproduces the baseline `extracted/` and `issues/` CSVs byte for byte at version 1.7.1. 26-12-03: "0 added, 0 removed, 0 values changed"; `diff -r` against `storage/app/source-review/coa/baseline-26-12-03/` is empty for both folders; `git status data/towns/finances` shows only the edited README.
- [ ] The test bodies in `test_evidence.py` and `test_tuguegarao.py` are unchanged. Not met as written: the bodies follow the renamed API (`Issue.code` to `Finding.lineCode`, `peso` to `formatPeso`, `summary.parseSummary` to `readExecutiveSummary` and similar). A script proved each file equals HEAD with only the listed renames applied (76 of 325 compared lines in `test_evidence.py`, 13 of 131 in `test_tuguegarao.py`); no assertion, expected value or test was removed. Awaits the owner's acceptance.
- [x] `ExtractFinanceUpload` runs `cli.py upload`. The composer scripts, `FinanceUploadTest` and the active docs name the new files. Archived plans and the retired workbook handoff stay as history.
- [x] Upload events stay as they are: phases, half-second pacing within the 20-second budget, ASCII JSON and the flushed JSON lines from the predecessor plan. `test_upload.py` passes, including a test of the exact result keys; the job's own command (venv Python, `-u cli.py upload ... --events --pace 0 --town --province`) on Tuguegarao 2025 exited 0 with 42 events and a result of `parser_version, source_sha256, figures, issues, confidence`.

**Slice 2: Robustness (version 1.8.0)**
- [x] `blank_cell` names the real reason for a lone amount. It is placed only when a neighbouring report proves the column. 12 rows: Gonzaga 2018 and Buguey 2019 placed in the prior year by the previous report, Gonzaga 2019 in the current year by the 2020 report (9 `blank_cell_placed`, 6 stored figures; the appropriations rows are check-only). Buguey 2020 stays held (3 `blank_cell`). Every placed amount was read on its page with both readers and matches the neighbouring report's figure to the cent.
- [x] New checks: `cell_unexplained` 0 across the 348 PDFs (a test keeps it at 0), `unexpected_negative` 0, `budget_order_mismatch` 9. All 9 match their pages in both readers: Tuguegarao City 2017 to 2019 print Continuing Appropriations of ₱0.00 or ₱1,580,902.93 beside Continuing Allotments above ₱257 million; Gattaran 2015, repeated by 2016, prints Current Obligations of ₱147,194,022.64 above Current Allotments of ₱27,655,343.89; Baggao 2025 prints Current Allotments ₱2.00 above Current Appropriations.
- [x] Label findings suggest the closest catalogue line (`line_not_found` names the closest unmatched printed label; Aparri 2015 is the one message that changed).
- [x] Findings carry structured `printed`, `expected` and `difference` amounts, in the issue CSV and the upload JSON.

**Slices 3 and 4: Display and print**
- [x] Report Differences shows a Difference column with exact pesos (accounting parentheses; N/A where no two amounts are compared, and for a missing year or page).
- [x] The entry grid shows grouped amounts with two decimals when not focused (counts grouped without decimals; plain digits while focused; a pasted peso sign, separator or space is dropped). The formatting audit found no other unformatted amount on the Capitol finance and population screens; `FigureRow` is used only by public Wishes with `formatCount`.
- [x] Report Differences has a Print dialog, locked to the selected year, for all municipalities or one, covering Within the Report and/or Between Reports.

**Slices 5 and 6: API and Cloud**
- [x] Public read-only API v1 for approved businesses, recorded as D51. It uses cursor paging, a throttle, cache headers and the simulated label. Built on `feat/public-api` from `staging` (`973e479`), so this branch holds only the record.
- [ ] Uploads and registry documents use a private disk, with Object Storage on Cloud. `deploy.yml` is deleted, and the upload control shows Not Available when the parser is missing.

## Deferred or Excluded

- No OCR, no new runtime Python packages, and no second Cloud application.
- No managed queues for now: they need `aws/aws-sdk-php` and limit Flex jobs to 90 seconds.
- No workbook reading (D49).
- Archived plans stay as written.
- Commit, push and pull requests happen only when the owner asks.

## Decisions and Sources

- "26-12-03": the API is read-only with no keys (D51, amending D1 and D15).
- "26-12-03": dead code removal approved, including `audit.py`.
- "26-12-03": the parser runs on Cloud. A plan that kept it on laptops was rejected: "How would the cloud update?"
- "26-12-03": the restructure was requested after the second plan was rejected.
- "26-12-03": Laravel Cloud hosting is D50. The sources:
  - [Serverless Postgres](https://cloud.laravel.com/docs/resources/databases/postgres) (Neon; Postgres 17, 18 and 19; pooler);
  - [Neon extensions](https://neon.com/docs/extensions/pg-extensions) (postgis 3.5.7 on Postgres 17);
  - [Monorepos](https://cloud.laravel.com/docs/knowledge-base/monorepo-support) and [Runtimes](https://cloud.laravel.com/docs/runtimes) (Python detected from `requirements.txt`);
  - [Base images](https://cloud.laravel.com/docs/base-images) (PHP image has `python3-minimal` only);
  - [Workers](https://cloud.laravel.com/docs/workers), [Managed queues](https://cloud.laravel.com/docs/queues), [Object Storage](https://cloud.laravel.com/docs/resources/object-storage) and the [Laravel deploy guide](https://cloud.laravel.com/docs/deploy-guides/laravel).
- New tools approved with the plan:
  - `ruff` (dev only);
  - `uv` (Cloud build only, never committed);
  - `league/flysystem-aws-s3-v3` (Slice 6).

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| "26-12-03" | Plan approved and recorded. The decision numbers were swapped: hosting is D50 and the API is D51. | The Cloud guide comes first, at the owner's request ("best advice in an .md as we focus first on the work"). |
| "26-12-03" | `feat/kita-qol` was renamed to `feat/coa-restructure` and reset softly onto `origin/staging`. Its tree matched staging after the squash merge of PR #46. The uncommitted Kita docs stay in the working tree. | Owner: "just rename branch". |
| "26-12-03" | Merged `parsing/` from 12 modules into six: settings (+files), models (+findings, events), reader (+amounts), table (+catalog), report (identity, confirm, document) and checks (arithmetic, comparisons); `archives.py` went into `collecting/workbooks.py`; tests went from 13 files to 10. Functions moved unchanged. `text.py` from the proposal is `reader.py`, because `text` is a loop variable throughout the parser and the protected tests already import `reader`. | Owner: "I feel like it might be too fragmented", then "Yes, merge them". |
| "26-12-03" | Slice 5 details. The API lives on its own branch, `feat/public-api`, from `staging`, because it shares no code with the parser or print work. The listing returns the public fields as a list row (id, name, type, category, barangay, municipality, year established, BIR registered, permit status, storefront point) and the profile endpoint reuses the public page's profile object. A business id must be a UUID: the test found that a malformed id reached PostgreSQL and answered 500. The privacy check found that a missing id answered with Laravel's model message while an unapproved one answered with an empty message, which revealed that the record exists; every API 404 now reads "Not found.". D51 is appended after D49 on that branch, while D50 lives on `feat/coa-restructure`, so `decisions.md` and the roadmap's top lines need a one-line merge when both reach `staging`. The Kita pitch plan line the original plan named is untracked Kita work, left alone. | Owner: "finish and do until slice 5". |
| "26-12-03" | Slices 3 and 4 details. The print route is `capitol.report-differences.printout` at `/capitol/report-differences/printout`, because URLs carry nouns, not verbs (`architecture.md`, "Clean URLs"). Cells that do not apply read N/A rather than "Not applicable", which fits the narrow Year and Page columns and matches the finance tables. The printout skips the workspace layout in `app.tsx`: Inertia falls back to the default layout when a page's own layout returns its argument. It switches to the light theme before printing, since dark text colours would print pale. The findings view's blank Year and Page cells now read N/A (design check). | Owner: "finish and do until slice 5". |
| "26-12-03" | Slice 2 details. Label suggestions cover `line_not_found` only: `unreadable_label` already quotes the printed label it could not match. A `blank_cell` needs both readers to print the same lone amount; otherwise the row stays `incomplete_row` (Rizal 2018 overlaps its assets amounts in the text layer, and pdfium keeps only the first). `FinanceReportIssues::blocksVerification` needs no change: warnings block only when listed, so the new warnings are non-blocking and `blank_cell`, an error, blocks like `incomplete_row` did. Uploads run `unexplainedCells` but never place a blank cell, because they have no neighbouring reports. | Owner: "finish and do until slice 5". |
| "26-12-03" | Slice 1 details. The two protected corpus tests got mechanical renames in their bodies, not only their imports, and are excluded from Ruff so their reviewed text stays as it is. Ruff ignores E501 (long reviewer messages) and B905 (columns zipped with years on purpose). `checkRestatements` returns findings per report year. `requirements-dev.txt` installs locally; `requirements.txt` alone is what Cloud installs. CI gains a Ruff check. AGENTS.md gains the Python layout rule. | The renamed API made the old names fail; the forward-rename proof replaces "bodies unchanged" until the owner accepts it. |
| "26-12-17" | Parser work continues in [COA Parser Hardening](26-12-17-coa-parser-handoff.md) (1.9.0, D53): uploads get the batch checks with neighbouring reports, proven-figure confidence, admission before parsing and Remove Upload. Laravel Cloud and the public API stay in this plan. | Owner handoff brief, "26-12-17" |

## Verification and Handoff

**Step 0:** every setting and command in the guide was checked against the Cloud pages listed above and the repository. The checks covered the seeder classes, the Artisan signatures, `ci.yml` versions, the absence of any schedule, and the `COA_PYTHON` default. Not yet checked: `postgis_full_version()` on a real staging deploy, which waits for the owner's Cloud setup.

**Slice 1 (26-12-03):** extraction byte-identical to the baseline (see the checks above). `composer data:finances:test`: 688 passed in 22 seconds. `composer data:finances:lint -- --check`: passed. `tests/Unit/FinanceParserStreamTest.php`: 6 passed. Pint and `git diff --check`: clean. `FinanceUploadTest`: 10 passed (72 assertions); `FinanceParserContractTest`: 25 passed (83 assertions), after starting Docker Desktop (the first attempt hit a stopped engine). Not done: the manual upload on `composer dev`; the job's exact command was run on a real PDF instead.

**Slices 3 and 4 (26-12-03, branch `feat/report-differences-print`, stacked on `feat/coa-restructure`):** `ReportDifferencesPrintoutTest` (new) and `ReportDifferencesTest`: 12 passed (117 assertions), covering both categories, one municipality, municipalities without a report left out, Extraction Limits refused, validation, guest 404 and no-role 403. `tests/Frontend/entry-format.test.mjs`: 3 passed. Pint, PHPStan, `npm run check`, `npm run types:check` and `npm run build` passed. Browser on `composer dev` as the demo Admin: the dialog changes Municipality and categories with zero application requests; the 2025 printout lists 29 municipalities without the sidebar, light, with Baggao's ₱2.00 and the restatements in parentheses; a population entry reads 3,812, then 3812 while focused, and a typed "3,9 00" becomes 3900 and reads 3,900 after blur (not saved); phone width checked; no console errors. Not checked: the browser's own print preview and paper output, because the native print dialog blocks the automated pane (the printout was reached by an Inertia visit with `window.print` stubbed); dark appearance of the dialog was seen, light was not.

**Slice 2 (26-12-03):** `composer data:finances:extract` at 1.8.0 against the 1.7.1 baseline: 6 figures added (Gonzaga 2018 and 2019, Buguey 2019 continuing allotments and obligations), 0 removed, 0 values changed; issues 74 errors, 297 warnings, 235 info. Only the extractor version and the new finding rows differ otherwise. `composer data:finances:test`: 709 passed in 25 seconds. `composer data:finances:lint`: passed. PHP: `CorroborateFinancesTest`, `ReportDifferencesTest`, `FinanceReviewEvidenceTest`, `FinanceUploadTest`, `FinanceParserContractTest` and `FinanceParserStreamTest` 94 passed (549 assertions); `FinanceImportTest` 34 passed. `npm run check`, `npm run types:check` and `npm run build` passed for `finding-guide.ts`. `test_collecting_pdfs::testCheckpointReplacementRetriesTemporaryWindowsLocksAndPreservesOldFile[2]` failed once under parallel load (four lock retries instead of three) and passed three times alone; it is unrelated to this slice.

**Slice 5 (26-12-03, branch `feat/public-api` from `staging`, `973e479`):** `PublicBusinessApiTest` (new): 16 passed (126 assertions), covering exact keys, admin sentinels and a seeded sales figure absent, approved records only, no point for a home-based business, the simulated mark and header, the flag off, cursor paging, the three filters, 422, identical JSON 404s for missing, malformed and unapproved ids, 429 after the configured 60, `Cache-Control: max-age=300, public`, ETag and 304, CORS for another origin and no cookie. Removing the storefront check or the throttle made their tests fail, and restoring them passed. With `PublicBusinessesTest`, `ErrorRecoveryTest`, the Privacy folder, `SimulatedLabelTest` and `AdminSessionTest`: 45 passed. Pint and PHPStan passed. `curl -i` on `composer dev` answered 200 with the same headers and no `Set-Cookie`; `?town=x` answered 422. The privacy check walked P1 to P15: P1, P8, P10, P11, P13, P14 and P15 hold, P2 to P7, P9 and P12 do not apply. No frontend file changed (Wayfinder output is ignored). Not done: full `composer ci:check`, which runs at pre-push.
