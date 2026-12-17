---
title: "COA Parser Hardening, Proven Confidence, Upload Admission and Remove Upload"
created: "26-12-17"
updated: "26-12-18"
status: in-progress
branch: feat/coa-parser-handoff-hardening
base: staging
predecessor: active/26-12-03-coa-restructure-findings-api-cloud.md
---

# COA Parser Hardening, Proven Confidence, Upload Admission and Remove Upload

## Objective

The owner asked to harden the COA Executive Summary parser (`tools/coa/`) and its upload pipeline, and to hand it off cleanly ("26-12-17"). The starting brief was a red-teamed handoff spec. The owner then put accuracy, reliability and structure first, and asked for a confidence score that means something.

The problems, each reproduced:

1. **A wrong year scored 100%.** Upload #5 in the local database (Gattaran 2024) finished at 100 with one `change_sign_reversed` (info). Its 2024 Income, ₱382,786,319.24, is the 2023 figure: the 2023 report prints that amount as its own year. Batch extraction repairs it only because it compares with the 2023 report; uploads never see a neighbouring report. Abulug 2021 prints the same reversed change column with its years correct, so one report alone cannot tell the two apart.
2. **The confidence score did not measure figures:** 100 less 25 per error and 10 per warning, info free.
3. **A wrong file took the source slot.** `ExtractFinanceUpload` saves any parsed file as the year's `finance_documents` row, so the right file then fails with `source_conflict` (upload #6, Alcala 2025, a textless file). No screen can remove an upload.
4. **Handoff gaps:**
   - `province_mismatch` and `no_highlights_section` do not block verification.
   - Dead kinds remain in PHP.
   - The README reads as a changelog.

## Owner Decisions ("26-12-17")

- Commit the Ask Kita work on its own branch first (PR #60), then branch from `staging`.
- **Confidence** is the share of proven figures.
- **Scope statement** ("the Executive Summary is read, the workbooks are not, contradictions still need explanation"): once in the guides, not in every message.
- **File Not Accepted** applies to wrong files only. It is decided inside the background task, before the full parser reads, and nothing is saved as the source. A right file the parser cannot read stays the source.
- **Remove** on Recent Uploads, allowed only while none of the file's figures has been reviewed.
- **Not built:** the pdfplumber page window. It needs production code that detects test stand-ins, because the protected `test_tuguegarao.py` replaces `reader.readPages` with a two-argument function.
- **Dependencies:** none added.

## Scope and Acceptance

**Step 0**
- [x] Ask Kita work committed (`73712cf`), `staging` merged, pushed by the owner; PR #60 retitled and merged by the owner (`1f2bf60` on `staging`).
- [x] Branch `feat/coa-parser-handoff-hardening` from `staging` (`0515f9a`); PostGIS up.
- [x] Baseline recorded below: extract 293 s, 0 added, 0 removed, 0 values changed at 1.8.0; uploads 2.43 s and 4.29 s.

**Slice 1: year placement and neighbour parity (Python)**
- [x] `repairWithPreviousReport` moves to `parsing/checks.py`.
- [x] `yearEvidence` adds the `YearEvidence` dataclass.
- [x] `checkYearOrder` raises `year_order_unproven` (reading, error, document-wide) when Income and Expenses both print a reversed change column and no neighbouring report settles the order.
- [x] `checkWithNeighbours` is shared by extract and upload.
- [x] `upload --neighbors PATH` (`-` reads stdin) adds previous and following figures and other governments.
- [x] Upload runs the same repairs, blank-cell placement, restatements, implausible changes and cross-government duplicates as batch.
- [x] Subsidy sentence on `net_income_mismatch` only.
- [x] `VERSION` 1.9.0.
- [x] `composer data:finances:extract` reports 0 added, 0 removed, 0 values changed; the issues CSVs gained no row, so there was none to read on its page.

**Slice 2: proven-figure confidence**
- [x] A figure is proven when all three hold:
  - **Digits:** no `engine_disagreement`.
  - **Totals:** no error or warning on its line and year. Balance and Net Income findings cover their whole group; change findings cover both years.
  - **Year:** a neighbouring report agrees, or the line prints a normal change column.
- [x] Missing core cells count as unproven. A document-wide error gives 0. Score = floor(100 × proven / total).
- [x] README and design.md updated.

**Slice 3: admission before the parser**
- [x] `reader.inspectPageCount` and `EncryptedPdfError`, which fires only on the password error code: 341 of 348 real PDFs carry `/Encrypt` and open without a password.
- [x] Non-breaking space, soft hyphen and ligatures are mapped in both readers.
- [x] `MAX_SUMMARY_PAGES` 35; streamed `sha256`.
- [x] Built as `admitUpload` in `parsing/report.py`, with `documentKindFinding(pages, totalPages)` (`wrong_document_kind`, `no_text_layer`, `not_coa_report`), `documentFinding` (identity and year) and `printedReportYear`. `encrypted_pdf` comes from `reader.inspectPageCount`.
- [x] Identity and year refusals are confirmed by pdfplumber on pages 1 to 5.
- [x] Runs in `readUpload` only.
- [x] KINDS gains the new kinds; `ADMISSION_ERROR_KINDS` holds 8 kinds.

**Slice 4: Laravel job**
- [x] A duplicate sha256 under another town or year fails before Python.
- [x] Neighbours are sent on stdin.
- [x] A rejection writes no document; `errorCode` is the kind.
- [x] `notAccepted` on the task data.
- [x] Blockers added; `found_after_section_end` and `section_failed` removed (no stored upload uses them, checked "26-12-17").
- [x] `sheet_not_found` test kind becomes `incomplete_row`.

**Slice 5: Remove Upload**
- [x] Route `capitol.finances.uploads.destroy`.
- [x] `RemoveFinanceUpload` refuses while parsing and after review, and keeps repository documents.
- [x] File deleted after commit; activity logged.
- [x] `removable` flag; confirm dialog from `components/ui/dialog.tsx`.

**Slice 6: overlay and guides**
- [x] File Not Accepted state with Upload Another File.
- [x] Guide entries for `province_mismatch`, `no_highlights_section` and `year_order_unproven`.
- [x] Scope statement in `FAMILIES.report`, the three mismatch entries and the Government Finances guide's "Where the Figures Come From" note (`resources/content/analytics-guide.json`).

**Slice 7: structure and handoff**
- [x] Parallel extract (`--workers`, default `min(cpu, 6)`): 54 s against 269 s in one process, CSVs and log byte-identical.
- [x] Traced dead-code audit: `found_after_section_end` and `section_failed` removed (no stored upload used them), 14 stale local `.pyc` files of deleted modules removed; no unused Python definition or public finance service method found.
- [x] README handoff guide, roadmap entry and decision entry.

**Verification**
- [x] Timing table before and after.
- [x] Python suite, the opt-in `-m corpus` parity run and lint.
- [x] The listed Pest files.
- [x] Pint, PHPStan, npm check, types and build.
- [x] Browser checks.
- [x] Design check, by hand against design.md.
- [ ] Privacy check (`/privacy-check` or `privacy-reviewer`): not run; no business data is touched, but it runs before the pull request.
- [ ] Full `composer ci:check`: runs at pre-push.
- [ ] Import 1.9.0 locally and compare verified counts before and after (R12): not run.

## Deferred or Excluded

- The pdfplumber page window; the `%` column check (24 false positives); "Commission on Audit" required on pages 1 to 3 (17 false rejections).
- Workbook reading, OCR and new packages (D49).
- Commit and push of this branch wait for the owner's review.
- Archiving [Calmer Finance Tables](26-12-07-calmer-finance-and-business-pages.md): it shipped in PR #60 but lives only on `staging`, so it is archived after `staging` is merged here.

## Red Team

| # | Risk | Mitigation |
| :- | :- | :- |
| R1 | The page window breaks the protected tests' two-argument stand-ins. | Not built. |
| R2 | Admission inside `readExecutiveSummary` rejects the protected synthetic reports. | Admission runs in `readUpload` only. |
| R3 | The two readers read identity or year text differently. | A refusal needs both readers to agree; the job keeps a safety net. |
| R4 | Over-tight admission refuses a real summary with no way out. | Refuse only clear wrong files; Remove fixes a wrong admit. |
| R5 | Uploads skip the cross-government duplicate check. | Other governments' figures are sent with the neighbours. |
| R6 | Database neighbours lack check-only lines and may hold corrections. | Parity exceptions are listed. |
| R7 | New batch errors could disturb D45 corroboration. | Only Abulug 2021 prints both lines reversed, and its 2020 report proves the order; any new row is checked and the owner asked before import. |
| R8 | A "no findings" year proof would give 100 without evidence. | The year needs positive evidence. |
| R9 | The confidence total uses the wrong year when the current year is missing. | The report year is passed in. |
| R10 | The rejection list drifts between Python, PHP and TypeScript. | One PHP constant, compared with Python by a test; TypeScript reads a server flag. |
| R11 | Parallel workers lose logs or monkeypatches. | Workers default to 1 in-process; logs are replayed in order. |
| R12 | The 1.9.0 bump reopens figures on import. | `FinanceImportTest`, plus verified counts before and after. |
| R13 | A file is deleted, then the transaction rolls back. | Delete after commit. |
| R14 | Remove frees a repository source. | Repository documents are never deleted. |

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| "26-12-17" | Plan approved after a red team. The spec was mapped task by task. The page window was not built, admission moved to upload, and the scope statement goes in the guides only. Proven-figure confidence, year-order proof and Remove Upload were added. | The owner put accuracy and structure first; "I feel like you removed the task" led to the coverage map. |
| "26-12-17" | The Government Finances guide wording no longer says a person verifies every figure. | That contradicted D45, which shows figures two COA reports agree on. |
| "26-12-17" | Ask Kita, 5Y finance and paged businesses committed as `73712cf` on `feat/finance-5y-paged-businesses`; the owner pushed it without the pre-push hook, PR #60 was retitled, and the owner merged it. | Owner: "just commit and do PR for it. let the runner in git do it", then "proper naming convention, not met" |
| "26-12-17" | Source Checks became flags: a warning icon beside the figure a check names, with a plain sentence and the exact wording on tap or hover; only report-wide checks and Net Income stay above the table, open, one line each, for the selected fiscal year. Each finding kind gained a plain sentence; `finding-guide.ts` moved to `lib/` | Owner: Source Checks were "not properly seen by default" and asked for "a better, more compact and less overwhelming" display with descriptions "generally understood" |

## Verification and Handoff

Handoff for the next agent: [COA Parser 1.9.0 Handoff](../../engineering/coa-parser-handoff.md) ("26-12-18"). It lists the state, the owner instructions that carry forward, every changed file, which checks are fresh or carried forward, and the next commands.

"26-12-17", all on this laptop, one test command at a time.

| Check | Result |
| :- | :- |
| `composer data:finances:extract` (1.9.0) | 0 added, 0 removed, 0 values changed. Against the committed CSVs only `extractor_version` changed; issues CSVs identical apart from it, so no `year_order_unproven` and no subsidy sentence entered the batch. |
| Extract timing | 293 s baseline (1.8.0), 269 s one process, 54 s six processes, outputs byte-identical. |
| Upload timing, no pacing (median of 3) | Tuguegarao 2025: 2.43 s before, 2.49 s after. Alcala 2021: 4.29 s before, 4.10 s after. A 50-page PDF is refused in 26 ms. |
| Admission of all 348 committed summaries | 348 admitted (12 s). Tuguegarao 2025 as Aparri and Tuguegarao 2024 as 2025 refused. |
| `composer data:finances:test` | 1,076 passed (27 s). Protected `test_evidence.py` and `test_tuguegarao.py` unchanged. |
| `composer data:finances:test -- -m corpus` | 348 passed (46 s): every committed report uploaded with neighbours from the committed CSVs reproduces its displayed figures exactly. |
| `composer data:finances:lint -- --check` | Passed. |
| Pest: the nine listed files | 148 passed (815 assertions). The review guard was broken once and two Remove Upload tests failed, then restored. |
| Pint, PHPStan (changed files), `npm run check`, `npm run types:check`, `npm run build` | Passed. |
| Browser, Admin, Tuguegarao 2025, dark and light, desktop and 375 px | Wrong-year file already on record for 2024: File Not Accepted before Python, naming Tuguegarao City 2024. A non-COA PDF: File Not Accepted from the parser in 1 s, no document saved. Upload Another File reopens the form. Recent Uploads shows Not Accepted and a Remove icon; Remove Upload removed both test uploads, their files and nothing else, with two `finance_report_removed` log rows. |

Results:

- Gattaran 2024 alone: `year_order_unproven`, confidence 0. With the 2023 report: `header_years_swapped`, 2024 Income ₱401,727,932.51, confidence 100.
- Abulug 2021 alone: held at 0. With either neighbour: only `change_sign_reversed`, years kept, 100.
- Tuguegarao 2025 alone: 100, proven by its printed change column.

Not checked:

- The Report Differences guide entries and the Government Finances guide sentence were not opened in the browser; they are typed data rendered by existing components.
- A Gattaran 2024 upload in the browser with 2023 on record (covered by `test_upload.py` and the Pest neighbour test).
- Full `composer ci:check` runs at pre-push.
- Nothing is committed or pushed; the owner reviews first.

Source Checks follow-up, "26-12-17": Rizal 2025 in the browser shows Net Income Does Not Agree and Province Not Stated above the table and a grey warning flag on Current Obligations whose tooltip reads the plain sentence and the exact wording; fiscal year 2024 shows only its own Net Income check. Pest: the six finance page files, 86 passed, including a new prop test for each check's line and year. PHPStan, `npm run check`, `npm run types:check` and `npm run build` passed. Not checked: the phone width for the flags.
