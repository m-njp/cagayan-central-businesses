# Finance Parser

The parser reads COA Executive Summary PDFs into figures and findings (version 2.0.0). It reads nothing else: workbook reading was retired on "26-11-14" (D49), and the original workbooks stay downloadable. The retired reader is described in the [workbook cleanup record](../../docs/plan/archive/26-11-13-coa-workbook-cleanup-handoff.md#folded-handoff-record).

Python reads official COA files. Laravel decides what may be stored. Parsing never verifies or publishes a figure.

How a report flows through the parser, stage by stage, is in [ARCHITECTURE.md](ARCHITECTURE.md). The words used for it are in [GLOSSARY.md](GLOSSARY.md). For downloading the PDFs and workbooks from COA, see [COA PDF Collection](COLLECTION.md).

## Start Here

| You want to | Run (PowerShell, repository root) |
| :- | :- |
| Run the tests | `composer data:finances:test` (all cores; add `-- -n 0` for one process) |
| Upload-parse every committed report and compare with batch | `composer data:finances:test -- -m corpus` (about a minute) |
| Format and lint | `composer data:finances:lint` |
| Read every committed report into the CSVs | `composer data:finances:extract` (add `-- --workers 1` to read in one process) |
| Read one PDF as an upload | `composer data:finances:parse -- <pdf> <year> --town "Tuguegarao City" --events --pace 0` |
| Load the CSVs into the database | `composer data:finances` |
| Score the figures against cells people read off the page | `composer data:finances:accuracy` (answer key in `data/towns/finances/answer-key.csv`) |
| Draw the printed row behind one figure for a reviewer | `cli.py crop` (the Capitol crop route runs it; see `commands/crop.py`) |
| Draw a sample for people to read into the answer key | `composer data:finances:sample` |

`cli.py` is the only entry point. On first use it creates `.venv` from `requirements-dev.txt`, then runs itself inside it. `requirements.txt` (pdfplumber and pypdfium2) is what the parser needs at run time and what Laravel Cloud installs. Python code uses camelCase (AGENTS.md, "Python layout").

## Layout

| Folder | Holds |
| :- | :- |
| `parsing/` | One PDF in, figures and findings out. Never writes files or prints. |
| `parsing/report.py` | `readExecutiveSummary` (the fallback ladder, second-reader confirmation, town check) and `admitUpload` (whether an upload is the expected Executive Summary at all). |
| `parsing/reader.py` | The two PDF readers, their character clean-up and the peso grammar; word positions and the second reader's text inside one cell. |
| `parsing/geometry.py` | Pure placement of a held row's amounts under year columns learned from the same page (2.0.0). |
| `parsing/table.py` | Finds the Financial Highlights table and matches row labels to `data/towns/finances/lines.csv`. |
| `parsing/checks.py` | Checks inside one report, checks between reports, the repairs a neighbouring report proves, and `confidenceScore`. |
| `parsing/models.py` | Data types, and `KINDS`: every finding kind with its family and severity. |
| `parsing/settings.py` | Version, paths, thresholds and file helpers. |
| `commands/` | `extract.py` (every committed report to the CSVs), `upload.py` (one uploaded PDF to JSON for the queue job), `sample.py` (accuracy sample), `accuracy.py` (score against the answer key), `crop.py` (the printed row and its year headings for a reviewer). |
| `collecting/` | COA downloads and the public ZIP check. |
| `tests/` | One file per module. `test_evidence.py` and `test_tuguegarao.py` are protected corpus tests: never change them to pass a change (`.claude/rules/coa-collection.md`). `test_faults.py` damages real pages and requires the row to stay held. |

## One Upload, Start to End

1. `UploadFinanceReport` stores the file privately and queues `ExtractFinanceUpload`.
2. The job refuses a file whose SHA-256 is already on record for another municipality or year (`duplicate_document_elsewhere`), before Python starts.
3. The job runs `python -u cli.py upload <pdf> <year> --events --town <name> --province Cagayan --neighbors -` and writes the neighbouring reports' figures to its standard input (`FinanceUploadQuery::neighbours`).
4. `commands/upload.py` emits `stage scanning`, then `admitUpload` decides whether this is the expected file (below). A refused file returns no figures, and the parser never reads it.
5. `readExecutiveSummary` reads the table. Then the same checks as batch extraction run: the previous report's repairs, blank cells a neighbour places, year order, the report's arithmetic, restatements, implausible changes and the same amount under another government.
6. Laravel's `FinanceParserStream` rebuilds the JSON lines and `FinanceParsingProgress` keeps a bounded snapshot for the overlay.
7. A result with no figures and a kind in `FinanceReportIssues::REJECTED_KINDS` ends as File Not Accepted: no document, no figures. Otherwise the file becomes the year's document and its figures wait as Pending for someone other than the uploader.
8. Until any of its figures is reviewed, an upload can be removed from Recent Uploads (`RemoveFinanceUpload`), which frees the year for the right file.

## Contracts

**Result.** The last line (or the only line without `--events`) is one JSON object with exactly `parser_version`, `source_sha256`, `figures`, `issues` and `confidence`. `FinanceParserStream` reads these keys.

**Events** (`--events`). One JSON object per line. The first is always `stage` with `stage: "scanning"`. `scan` describes real page work, `figure` is provisional, `issue` is one finding, `replace` replaces the provisional figures after the checks, `result` carries the result once. A fatal error emits `failure` and exits nonzero. `--pace` (0 to 1 second, 20 seconds in total) spaces real events for the overlay and never changes a figure.

**Neighbours** (`--neighbors PATH`, `-` for standard input). Without it, an upload is checked as a lone report.

```json
{
  "previous": {"reportYear": 2023, "figures": [{"line_code": "performance.revenue", "fiscal_year": 2023, "value": "382786319.24", "definition_variant": null, "location": "page 2"}]},
  "following": null,
  "otherGovernments": [{"town": "Aparri", "line_code": "performance.revenue", "fiscal_year": 2024, "value": "123.45"}]
}
```

The job sends the same municipality's previous and next reports, and other municipalities' own-year figures for the report year and the year before. Rejected figures are never sent; per line and year a Verified figure wins, then Pending, then the newest.

**Readers.** `reader.readPages(path, engine, progress=None)` keeps this signature: the protected tests replace it with two-argument functions.

## Admission

`admitUpload` runs on uploads only; batch sources are pinned by checksum in `sources.csv`. It refuses only a clearly wrong file, in this order:

| Kind | When |
| :- | :- |
| `encrypted_pdf` | The PDF opens only with a password. 341 of the 348 committed PDFs carry owner restrictions and open without one, so only the password error counts. |
| `wrong_document_kind` | More than `MAX_SUMMARY_PAGES` (35) pages, decided before any text is read; or COA wording without "Executive Summary" on pages 1 to 3. |
| `no_text_layer` | No page has text (a scanned copy). |
| `not_coa_report` | No COA wording on any page. 17 real summaries print it on pages 4 to 7 only, so every page is searched. |
| `municipality_mismatch`, `province_mismatch` | The opening pages name another government or province. |
| `document_year_mismatch` | The highlights' header and its "year ended" statement both name another year. |

Identity and year refusals found by PDFium must be confirmed by pdfplumber on pages 1 to 5. A right file the parser then cannot read (`no_highlights_section`, unsupported units or fund scope) is still accepted and stays the year's source. All 348 committed summaries are admitted, and `test_admission.py` keeps it that way.

## Automated Confidence

Rewritten "26-12-17" (owner decision). The score is the share of figures proven, as a whole percentage rounded down, so 100 means every figure is proven. A figure is proven when all three hold:

- **Digits.** No error or warning names its line and year, including `engine_disagreement`.
- **Totals.** No error or warning on a total it belongs to. A balance finding covers Assets, Liabilities and Government Equity for that year; a Net Income finding covers Income and Expenses; a change-column finding covers both years of its line.
- **Year.** A neighbouring report agrees with the column order, or the line prints an Increase (Decrease) equal to current less prior.

Core cells (Assets, Liabilities, Government Equity, Income, Expenses, both years) that were not read count as unproven. Any document-wide error, such as `year_order_unproven`, gives 0, and so do no figures. Info notes and document warnings, such as a missing province name, do not unprove a figure.

Gattaran 2024 shows why the year test matters: its columns are headed 2024 and 2023 but the 2023 amounts are printed first. Alone, its change column is reversed on Income and Expenses, which Abulug 2021 also prints with its years right, so the upload is held with `year_order_unproven` and scores 0. With the 2023 report on record the columns are swapped back (`header_years_swapped`) and it scores 100.

The score is a summary of these checks, not a probability that the figures are right. Shared reader mistakes or a wrong source can still escape it, so a person still verifies every figure.

## Fallback Ladder

Each amount goes down the ladder only as far as it must:

1. pdfplumber reads the table, and PDFium confirms every amount on its page.
2. When pdfplumber misses a core line or fails, PDFium reads the table instead, and pdfplumber confirms it.
3. A row text reading holds (a lone amount, a split row, unreadable year headings) may be settled by where its amounts print, with the second reader reading the same digits in that cell and the arithmetic unchanged (`read_by_position`, never signed off automatically). See [ARCHITECTURE.md](ARCHITECTURE.md#position-rung-200).
4. What one report cannot settle, a neighbouring report may prove: swapped column years, a stale budget heading, or the year of a lone amount beside a blank cell. A neighbour that contradicts a position withdraws the figure.
5. Everything else stays a finding for a reviewer, who reads the page. A held core row gets the amount the report's own arithmetic implies as a hint, never as a figure. A cell is never guessed and never recorded as zero.

Both readers map a non-breaking space to a space, a soft hyphen and PDFium's U+FFFE to a hyphen, and the fi and fl ligatures to letters before any pattern runs.

## Findings

`KINDS` in `parsing/models.py` is the one list, and every finding comes from `finding(kind, message, ...)`. Each kind has a family: `report` (the summary disagrees with itself as printed), `between_reports` (two reports differ) or `reading` (the parser's limit). Never put a kind in `report` unless the printed page proves it. Laravel decides what blocks sign-off in `FinanceReportIssues` (`blocksAutomaticSignOff`, `blocksPersonSignOff`), and `resources/js/lib/finding-guide.ts` explains each kind in plain words.

To add a kind, follow [Where to Change Things](ARCHITECTURE.md#where-to-change-things). Three tests fail until it is done: `test_models.py` (never raised), `tests/Unit/FinanceKindsTest.php` (no blocking decision) and `tests/Frontend/finding-guide.test.mjs` (no plain sentence).

## When a Report Does Not Read

1. Upload-parse it with `composer data:finances:parse -- <pdf> <year> --town <name>` and read the findings.
2. A row label that names no line: add a pattern to the `aliases` column of `data/towns/finances/lines.csv` (a regular expression matched against the normalized label), with a test in `test_table.py` using the printed label.
3. A new layout: write the test from the printed page first, then change `table.py` or `report.py`.
4. Run `composer data:finances:extract`. It prints what it added, removed and changed against the committed CSVs. Every value change is checked against its PDF page before `composer data:finances` imports it.

## Extraction Speed

`extract` reads the reports in `min(CPU count, 6)` processes, then runs every check between reports in (year, town) order, so the files written do not depend on the number of workers. Worker log lines are replayed in the same order. `extract(output, workers=1)` reads in one process, which the tests use.

| "26-12-17", this laptop | Time |
| :- | :- |
| Extract, 348 reports, one process | 269 s |
| Extract, 348 reports, six processes | 54 s |
| Upload, Tuguegarao 2025, no pacing | about 2.4 s |
| Admission of all 348 reports | 12 s |

## History

- **2.0.0, "26-12-18"** ([plan](../../docs/plan/active/26-12-18-coa-parser-v2-accuracy.md), D54). Position settles held rows with the second reader's digits (`read_by_position`, blocking); neighbours reconcile positions; arithmetic hints on held core rows; `province_unconfirmed` is info; the accuracy answer key; plain-language guide for every kind.
- **1.9.0, "26-12-17"** ([plan](../../docs/plan/active/26-12-17-coa-parser-handoff.md)). Uploads run the batch checks with neighbouring reports; `year_order_unproven`; proven-figure confidence; upload admission; parallel extraction.
- **1.8.0, "26-12-03"**. Blank cells placed by a neighbouring report, every core cell read or explained, budget order and negative checks, structured printed, expected and difference amounts.
- **1.4.0, "26-11-12"** ([plan](../../docs/plan/archive/26-11-12-coa-accuracy-and-differences.md)). One source of truth in the committed CSVs, finding families, second-reader confirmation by line, year, sign, definition and page.
- **1.2.0**. Older layouts: `P=` currency, ungrouped digits, unmarked percentages, longer wrapped labels.

## Troubleshoot

- **Waiting:** run `composer dev`, which includes the queue worker. Tasks that do not start become retryable after the configured queue wait.
- **Disconnected:** reconnect in the dialog. Closing it leaves the server job running.
- **Interrupted:** retry the stored file. A new attempt UUID keeps the earlier worker from changing the new attempt.
- **File Not Accepted:** the message names the reason. Upload the right file; nothing from the refused file was saved.
- **Wrong file accepted:** remove it from Recent Uploads before any figure is reviewed, then upload the right file.
- **Python cannot start:** check `COA_PYTHON` and the pinned environment. Tracebacks and server paths stay in Laravel's server log.
- **pytest temporary-directory permissions:** use `composer data:finances:test -- --basetemp <new-writable-directory>`. Pytest cleans this directory; never point it at existing work.

Bounds, progress limits, polling and process timeouts live in `config/cagayan.php`.

## Verify a Public Report Archive

Download the ZIP from About the Data, then run `composer data:finances:check-archive -- path/to/cagayan-coa-reports.zip`. It compares every entry with its manifest and the approved checksums in `data/towns/finances/documents.csv`, and exits with an error when a report differs, an entry is missing, or the archive holds an unexpected file. Add `--events` for JSON progress lines.
