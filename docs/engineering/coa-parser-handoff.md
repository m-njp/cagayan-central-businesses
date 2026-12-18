# COA Parser 1.9.0 Handoff

> Superseded by parser 2.0.0 on "26-12-18" (D54). Start from [the 2.0.0 plan](../plan/active/26-12-18-coa-parser-v2-accuracy.md) and [tools/coa/ARCHITECTURE.md](../../tools/coa/ARCHITECTURE.md). This page records 1.9.0 as handed off.

Written "26-12-18" for a reader with no chat history. Plan: [COA Parser Hardening](../plan/active/26-12-17-coa-parser-handoff.md). Parser guide: [tools/coa/README.md](../../tools/coa/README.md). Decision: D53.

## Current State

- **Branch:** `feat/coa-parser-handoff-hardening`, cut from `staging` at `0515f9a` on "26-12-17". Nothing on it is committed or pushed; the owner reviews first.
- **Staging moved on:** PR #60 (Ask Kita closing question, 5Y finance, paged businesses) merged as `1f2bf60` after this branch was cut. Merge `origin/staging` into this branch before opening its pull request. Four files changed on both sides: `docs/engineering/decisions.md`, `docs/engineering/design.md`, `docs/plan/README.md` and `docs/team/roadmap.md`.
- **Parser:** `tools/coa/parsing/settings.py` `VERSION = "1.9.0"`. The committed CSVs in `data/towns/finances/extracted/` were regenerated; only the `extractor_version` column changed (5,180 lines). The issues CSVs and `documents.csv` are unchanged.
- **Database:** no migration. The development database was not imported to 1.9.0 (`composer data:finances` not run). Browser testing created two uploads and removed them again with Remove Upload; their two `finance_report_removed` rows stay in the append-only Activity Logs.
- **Dev server:** stopped. Start it again with `composer dev` (or the `cagayan-dev` preview); `dev:guard` refuses a second one.
- **Untracked and not part of this work:** `Claude outputs/` (one screenshot).

## Owner Instructions That Carry Forward

- Executive Summary PDFs only; no workbook reading, OCR or new Python package (D49). `requirements.txt` stays pdfplumber and pypdfium2.
- Never edit the protected `tools/coa/tests/test_evidence.py` and `tools/coa/tests/test_tuguegarao.py`.
- Every committed summary must be admitted (348 of 348) and the extract must report 0 added, 0 removed, 0 values changed.
- The upload result keeps exactly `parser_version`, `source_sha256`, `figures`, `issues`, `confidence`; the first event is `stage` `scanning`; `reader.readPages(path, engine, progress=None)` stays compatible with two-argument stand-ins.
- No `%` column check (24 false positives); never require "Commission on Audit" on pages 1 to 3 only (17 false refusals).
- Confidence is the share of proven figures (owner, "26-12-17"; D53). Wrong files are refused before parsing and never become the year's source. Remove Upload only until any figure is reviewed.
- The scope statement (workbooks not read, contradictions still need explanation) lives in the guides, not in each finding message.
- Source Checks are flags beside the figure they name, with a plain sentence first (owner, "26-12-17"; design.md, "Owner addition").
- No commit or push without the owner's go-ahead; never `--no-verify`.

## What Changed

Inherited: parser 1.8.0 from the 26-12-03 plan, the upload overlay from 26-11-08.

**Parser (`tools/coa/`)**
- `parsing/checks.py`:
  - holds `repairWithPreviousReport`, `checkWithNeighbours` (one check sequence for extract and upload), `yearEvidence`, `checkYearOrder` (`year_order_unproven`) and `storableFigures`;
  - `confidenceScore` is the proven-figure score;
  - `crossGovernmentFindings` and `implausibleChangeFindings` return findings for uploads;
  - `net_income_mismatch` adds the subsidy sentence when Income or Expenses carries a subsidy variant.
- `parsing/report.py`: `admitUpload`, `documentKindFinding`, `documentFinding` and `printedReportYear` decide whether an upload is the expected Executive Summary, with pdfplumber confirming identity and year refusals.
- `parsing/reader.py`:
  - `inspectPageCount` and `EncryptedPdfError` (the password error code only);
  - `readFirstPages`;
  - both readers map the non-breaking space, the soft hyphen, U+FFFE and the fi and fl ligatures.
- `parsing/models.py`: `YearEvidence`, five new kinds and `ADMISSION_ERROR_KINDS`. `parsing/settings.py`: `MAX_SUMMARY_PAGES = 35`, streamed `sha256`, version 1.9.0.
- `commands/upload.py`: `--neighbors PATH` (`-` reads standard input), admission before parsing, the batch checks.
- `commands/extract.py`: `--workers` (default CPU count up to six), with log lines replayed in report order. `cli.py` registers it.
- Tests:
  - new `tests/test_admission.py`;
  - neighbour cases in `tests/test_upload.py`, including the opt-in `-m corpus` run in `pyproject.toml`;
  - year evidence and confidence cases in `tests/test_checks.py`, which replace the deduction tests in `tests/test_models.py`.
- README rewritten as the handoff guide.

**Laravel**
- `app/Jobs/ExtractFinanceUpload.php`:
  - refuses a SHA-256 already on record under another municipality or year before Python runs (`duplicate_document_elsewhere`);
  - sends neighbours on standard input;
  - ends a refused file as Failed with the kind as `errorCode`, and writes no document.
- `app/Queries/FinanceUploadQuery.php`:
  - `neighbours()` builds the neighbour payload (Rejected excluded; Verified first, then Pending, then newest);
  - each row gets a Not Accepted label and a `removable` flag.
- `app/Actions/RemoveFinanceUpload.php` (new), `FinanceUploadController::destroy`, route `capitol.finances.uploads.destroy`, event `finance_report_removed`.
- `app/Services/FinanceReportIssues.php`:
  - `REJECTED_KINDS`;
  - new document-wide blockers (`province_mismatch`, `no_highlights_section`, `year_order_unproven` and the refusal kinds);
  - `found_after_section_end` removed.
- `FinanceParsingProgress` drops `section_failed`.
- Data objects: `FinanceUploadTask::$notAccepted`, `FinanceUploadRow::$removable`, `FinanceIssue::$line` and `$fiscalYear`, `FinanceFigureRow::$line`.

**Front end**
- `components/capitol/finance-parsing-task.tsx`: File Not Accepted state with Upload Another File.
- `components/capitol/finance-upload.tsx`: Remove icon and confirmation dialog.
- `components/capitol/source-checks.tsx` (new): the flag beside a figure and the compact list above the table. It is used by `finance-figures-table.tsx` and `pages/capitol/finances/show/index.tsx`.
- `components/capitol/field-help.tsx` accepts another icon and label.
- `lib/finding-guide.ts`, moved from `pages/capitol/report-differences/`:
  - a `plain` sentence for every kind;
  - entries for `province_mismatch`, `no_highlights_section` and `year_order_unproven`;
  - the scope statement.
- `resources/content/analytics-guide.json`: the sources note says workbooks are not read.

**Docs**
- D53 in `decisions.md`.
- `design.md`: confidence, File Not Accepted and Remove, and Source Checks.
- The roadmap line and the plan index.

**Before the branch:** the Ask Kita, 5Y finance and paged businesses work was committed as `73712cf` on `feat/finance-5y-paged-businesses`. PR #60 was retitled to `feat(public): Ask Kita closing question, 5Y finance and paged businesses`; the owner pushed it and merged it.

## Verification

All results were taken on "26-12-17", one test command at a time.

| Check | Result | Status |
| :- | :- | :- |
| `composer data:finances:extract` | 0 added, 0 removed, 0 values changed; issues identical apart from the version | Fresh, after the last Python change |
| Extract time | 293 s at 1.8.0; 269 s with one process and 54 s with six at 1.9.0, byte-identical output | Fresh |
| Upload time, no pacing | Tuguegarao 2025: 2.43 s before, 2.49 s after. Alcala 2021: 4.29 s before, 4.10 s after. 50-page refusal: 26 ms | Fresh |
| `composer data:finances:test` | 1,076 passed | Fresh, after the last Python change |
| `composer data:finances:test -- -m corpus` | 348 passed: each report uploaded with neighbours reproduces its committed figures | Fresh |
| `composer data:finances:lint -- --check` | Passed | Fresh |
| Pest, nine parser and upload files | 148 passed; the review guard was broken once to prove the test | Carried forward: run before the Source Checks change |
| Pest, six finance page files after the Source Checks change | 86 passed, including a new prop test | Fresh |
| `FinanceUploadTest` and `RemoveFinanceUploadTest` after the Source Checks change | Not rerun; the change added fields they do not assert | Carried forward |
| Pint, PHPStan (changed files), `npm run check`, `npm run types:check`, `npm run build` | Passed | Fresh, after the last change |
| Browser: File Not Accepted, Remove Upload, Recent Uploads | Passed on desktop and 375 px, dark and light | Fresh |
| Browser: Source Checks on Rizal 2025 and fiscal year 2024 | Passed on desktop, dark | Fresh; phone width not checked |
| `/design-check` | Done by hand against design.md; no dashes or middots added | Fresh |
| `/privacy-check` or `privacy-reviewer` | Not run. The change touches no business data; it should still run before the pull request | Not run |
| `composer ci:check` | Not run; the pre-push hook runs it | Not run |

## Not Done

- Commit, merge `origin/staging`, push and open the pull request into `staging`.
- `/privacy-check` and `composer ci:check` on the merged branch.
- Source Checks flags at phone width; the Report Differences guide entries and the Government Finances guide sentence in the browser.
- A browser upload of Gattaran 2024 with its 2023 report on record (covered by `test_upload.py` and the Pest neighbour test only).
- Import 1.9.0 into the development database (`composer data:finances`) and compare verified counts before and after (red team R12).
- The [Calmer Finance Tables](../plan/active/26-12-07-calmer-finance-and-business-pages.md) plan shipped in PR #60. Archive it on `staging`, or here after the merge. It is not on this branch, so archiving it here first would bring the active copy back on merge.
- Not built by decision: the pdfplumber page window, the `%` column check, workbook reading.

## Start Here Next

1. Read the plan and this file. Run `git status --short` and confirm the branch is `feat/coa-parser-handoff-hardening`.
2. With the owner's go-ahead, commit by area, then merge staging and resolve the four shared docs (keep both sides):

   ```powershell
   git fetch origin
   git merge origin/staging
   ```

3. Run the checks, then push and open the pull request with `/open-pr`:

   ```powershell
   composer db:up
   composer data:finances:test
   composer ci:check
   ```
