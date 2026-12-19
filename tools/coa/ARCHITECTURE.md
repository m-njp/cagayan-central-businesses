# Parser Architecture

How one COA Executive Summary becomes figures a person can sign off, stage by stage. The words are defined in [GLOSSARY.md](GLOSSARY.md); commands and troubleshooting are in [README.md](README.md). Version 2.0.0.

Python reads official COA files. Laravel decides what may be stored. Parsing never verifies or publishes a figure.

## The Flow

```mermaid
flowchart TD
    U[Upload in Capitol] --> G{Same file on record elsewhere?}
    G -- yes --> X[File Not Accepted]
    G -- no --> A{Admission}
    A -- wrong file --> X
    A -- expected file --> R
    B[Batch: every committed report] --> R
    subgraph Read one report
        R[Read pages with both readers] --> T[Find the table, match rows to lines]
        T --> L{Core line missing?}
        L -- yes --> F[Read again with the second reader]
        L -- no --> C
        F --> C[Identity check, then the other reader confirms digits]
        C --> Q[Position: settle held rows by where their amounts print]
    end
    Q --> P[Repairs the previous report proves]
    P --> N[Neighbour checks: blank cells, positions, year order, arithmetic, hints]
    N --> S[Between reports: restatements, same amount elsewhere, large changes]
    S --> O[Figures and findings]
    O --> I[Laravel import: figures arrive Pending]
    I --> V{Corroborated by two reports?}
    V -- yes --> VF[Verified]
    V -- no --> H[A person signs off, not the uploader]
    H --> VF
```

## Stages

| # | Stage | Module and interface | Findings raised |
| :- | :- | :- | :- |
| 0 | Laravel guard (upload only) | `ExtractFinanceUpload` refuses a SHA-256 already on record for another government or year, before Python starts | `duplicate_document_elsewhere` |
| 1 | Admission (upload only) | `report.admitUpload(path, year, town, province) -> Finding or None`. The batch pins its sources by checksum in `sources.csv` instead | `encrypted_pdf`, `wrong_document_kind`, `no_text_layer`, `not_coa_report`, `municipality_mismatch`, `province_mismatch`, `document_year_mismatch` |
| 2 | Read pages | `PageCache(path)` over `reader.readPages(path, engine)`. Each reader reads the file once; a failure is cached and raised again. A digit spaced off its group is joined only where the other reader prints the joined amount | `page_without_text` |
| 3 | Find the table and its rows | `table.readHighlights(lines, reportYear, catalog, aliases) -> ParseResult`. Year headings, labels matched to `lines.csv` aliases, labels wrapped over several lines, held rows, then years assigned | `no_highlights_section`, `document_year_mismatch`, `unsupported_units`, `unsupported_fund_scope`, `header_years_missing`, `header_years_repeated`, `header_year_mismatch`, `header_year_context_changed`, `column_order_changed`, `conflicting_values`, `unreadable_change`, `malformed_amount`, `incomplete_row`, `blank_cell`, `unreadable_label`, `line_not_found`, `no_financial_rows`, `value_not_reported` |
| 4 | Reading ladder | `report.readExecutiveSummary(path, reportYear, catalog, aliases, progress, town, province) -> ParseResult`. pdfplumber reads first; PDFium reads again only when pdfplumber misses a core line or raises a reading error, and its reading is kept only when it is better; the identity check runs; the other reader confirms every amount; then the Position rung (below) settles held rows | `read_with_fallback_engine`, `engine_failed`, `municipality_mismatch`, `municipality_unconfirmed`, `province_mismatch`, `province_unconfirmed` (info), `identity_text_conflict`, `engine_disagreement`, `digits_unconfirmed`, `read_by_position` |
| 5 | Repairs the previous report proves | `checks.repairWithPreviousReport(result, previous, year)`: swapped column years, and a budget heading one year behind | `header_years_swapped`, `header_years_stale` |
| 6 | Neighbour checks | `checks.checkReport(result, findings, previous, following, year, catalog, aliases) -> NeighbourCheck`, the one order upload and batch share, runs `checkWithNeighbours`: blank cells a neighbour report places, then `reconcilePositions` (a neighbour agreeing with a position replaces it, a neighbour disagreeing withdraws the figure), year order, the report's own arithmetic, `reviewerHints` on held core rows, every core cell read or explained | `blank_cell_placed`, `blank_cell`, `year_order_unproven`, `balance_mismatch`, `net_income_mismatch`, `change_mismatch`, `change_sign_reversed`, `minor_difference`, `unexpected_negative`, `budget_order_mismatch`, `cell_unexplained` |
| 7 | Between reports | `checks.checkRestatements` against the previous report, inside `checkReport`; `crossGovernmentFindings(rows)` and `implausibleChangeFindings(rows)` over CSV-shaped rows | `restated`, `repeats_previous_year`, `duplicate_across_governments`, `implausible_change` |
| 8 | Score and write | `checks.confidenceScore(...)` (upload only) and `checks.storableFigures(...)`; the upload JSON or the committed CSVs | none |
| 9 | Laravel | `FinanceParserStream` reads the events; `ImportFinancesCommand` loads the CSVs; `FinanceReportIssues::blocksAutomaticSignOff` and `blocksPersonSignOff` decide what holds sign-off; `finances:corroborate` (D45) and person sign-off (D35) verify | none |

Every finding comes from `finding(kind, message, ...)` in `parsing/models.py`. `KINDS` there gives each kind its family and severity.

## Position Rung (2.0.0)

`report.readByPosition` runs at the end of stage 4, after the second reader confirmed the digits, and only for rows text reading held: `blank_cell`, `incomplete_row` and `header_years_missing`. `parsing/geometry.py` is pure: it takes `Word`s and rows and returns placements. Words and the second reader's box text arrive through `PageCache.words(page)` and `PageCache.boxText(page, word)`, backed by `reader.readWords` (pdfplumber) and `reader.readBoxText` (PDFium).

- **Only where text reading kept the report.** A document-wide error (another government, no table, years that disagree) stops position entirely; missing headings are the one document-wide finding it may settle. The headings must name the report's own two years.
- **Columns are learned, never configured.** Each page teaches its own year column edges from at least two clean rows per year, under the same headings as the held row. A clean row straying more than `POSITION_MARGIN` (a fifth of the gap between the two year edges) means nothing is learned.
- **Headings are headings, not sentences.** A year heading must name its column's year, sit alone over its column on its line, share one line with the other heading and lie within `HEADING_REACH` text heights of the first row.
- **Position places, it never searches.** Only amounts the text reader already tied to a held row are placed. An amount printed on two rows is tied to its row by its label.
- **Three proofs.** One column within the margin and far from every other edge; the second reader reads exactly the same digits in that cell; the report's arithmetic raises no new finding. A rebuilt split row also needs its label to name a catalogue line and its printed change to equal current less prior exactly.
- **Failure is silent and safe.** Any failed proof or reading error leaves the row exactly as text reading held it.
- **Findings follow their figures.** When the previous report proves the headings swapped, every year-tagged finding moves with the figures, so `read_by_position` still names its figure's year. A lone placement (one position finding on its line) is reconciled with the neighbours; a row rebuilt for both years is not.
- **Never signed off automatically.** Each placement carries `read_by_position`, a warning `FinanceReportIssues` lists as blocking. A digit conflict between the readers is never lifted.

The opt-in corpus test `testPositionNeverPutsACleanFigureInTheOtherYear` locates every clean figure by its amount and requires position to agree with text reading on all of them through `learnColumns`, leaving each row out in turn (run "26-12-19": 4,931 right, 0 wrong, 1 undecided, 120 not learned; each year's count is a floor). `tests/test_faults.py` damages real pages on purpose and requires the row to stay held.

## Reviewer Hints (2.0.0)

`checks.reviewerHints` runs after the arithmetic in stage 6 for a held core row (`malformed_amount`, `incomplete_row`, `line_not_found`). When exactly one amount follows from Assets = Liabilities + Government Equity, Income less Expenses = Net Income, or current less prior = the printed change, and no input is doubted, the finding gets `expected` and one sentence naming the amount. A report with any document-wide error gets no hints. Where a held row prints the line, the hint must equal the digits of one printed amount, or of two neighbouring words for an amount a stray space splits; a line not found at all has no print to compare, and the reviewer reads the page either way. A hint is never a figure and never changes confidence.

## Upload and Batch

Both paths call the same reading module (stages 2 to 4). They differ in where the neighbour reports come from and in who orders the checks after reading.

| | Upload (`commands/upload.py`) | Batch (`commands/extract.py`) |
| :- | :- | :- |
| Input | One PDF, its year and government | Every report in `sources.csv` |
| Admission | Yes (stages 0 and 1) | No: sources are pinned by checksum |
| Neighbour reports | Sent by Laravel on standard input (`--neighbors -`): the same government's previous and next reports, and other governments' figures for the report year and the year before | Read in the same run, in (year, town) order |
| Output | One JSON result with exactly `parser_version`, `source_sha256`, `figures`, `issues`, `confidence`, after `--events` lines that start with `stage` `scanning` | `extracted/<year>.csv`, `issues/<year>.csv`, `documents.csv`, and a printed diff against the committed CSVs |

**One check order (E3, closed "26-12-19").** Both paths repair against the previous report first, then call `checkReport`. Batch keeps two passes because a report's neighbour check needs the following report already repaired. The cross-government rules still take CSV-shaped rows, which the upload path builds from its figures; they are the same two functions on both paths. The opt-in corpus test (`composer data:finances:test -- -m corpus`) uploads every committed report with its neighbours and must reproduce the committed figures exactly.

## Seams

| Seam | Interface | Adapters |
| :- | :- | :- |
| Readers | `reader.readPages(path, engine, progress=None) -> list[(page, text)]`; `reader.readWords(path, page)`; `reader.readBoxText(path, page, word)` | pdfplumber, PDFium; the protected tests replace `readPages` with a two-argument function, so its signature never changes |
| Page cache | `PageCache(path, progress)`: `raw(engine)`, `joined(engine)`, `words(page)`, `boxText(page, word)` | The internal seam of the reading module. Every file read goes through it once, and failures are cached |
| Neighbour reports | JSON on standard input: `previous`, `following`, `otherGovernments` | `FinanceUploadQuery::neighbours` in Laravel; batch builds the same shapes in memory |
| Upload result | The five result keys and the event lines | `FinanceParserStream` in Laravel |
| Line catalogue | `data/towns/finances/lines.csv`: code, label, displayed, aliases as regular expressions | The one place a printed label is matched to a line |

## Proven and Blocking

Two questions, answered in two places on purpose. Do not change one to match the other.

- **Proven** (Python, `confidenceScore`): did this figure pass digits, totals and year? A finding on a total doubts every line of that total for its year, and a change-column finding doubts both years of its line. Missing core cells count as unproven, and a document-wide error makes the score 0.
- **Blocking** (PHP, `FinanceReportIssues`): may this figure be signed off? Errors block, plus the listed warnings (`BLOCKING_WARNINGS` holds `line_not_found` and `read_by_position`; `tests/Unit/FinanceKindsTest.php` fails until every warning kind is decided). `blocksAutomaticSignOff` applies them all to corroboration. `blocksPersonSignOff` lets a reviewer past `PERSON_CONFIRMS` (`read_by_position`) only, because checking the printed page is what that finding asks for; the review screen shows the step and links the guide entry.
- Position never proves. A figure placed by position is unproven (its own warning names its line and year) and Blocking until a person confirms it on the page. Headings proven by position give the report a score of 0, as the missing headings did, and block every figure. Balance, Net Income and change-column findings do not block, because the amounts are recorded as printed and the contradiction is the report's.

## Rules That Are Never Broken

- A cell is never guessed and never recorded as zero. A dash is "not reported".
- A finding belongs to the Within the Report family only when the printed page proves it. Split rows, damaged text and reader disagreements are Reading Limits.
- A repair to text or years needs independent proof: the other reader plus the row's arithmetic, or a neighbour report.
- Every value change in the extract diff is checked on its PDF page before import. A passing suite is not proof that amounts are right.
- `tools/coa/tests/test_evidence.py` and `test_tuguegarao.py` are protected: never change them to pass a change.
- Only the Executive Summary is read (D49). No workbook, no OCR, no new runtime package.

## Where to Change Things

| To | Change |
| :- | :- |
| Match a new printed label | An alias in `lines.csv`, with a `test_table.py` case using the printed label |
| Read a new layout | A test from the printed page first, then `table.py` (rows) or `report.py` (ladder) |
| Add a finding kind | `KINDS`, the `finding()` call, the blocking decision (`FinanceReportIssues` and `tests/Unit/FinanceKindsTest.php`), and its entry in `resources/js/lib/finding-guide.ts` (`tests/Frontend/finding-guide.test.mjs` checks coverage and plain wording) |
| Recover a held row by position | `geometry.py` with a `test_geometry.py` case from the printed page and a `test_faults.py` case that damages it |
| Measure accuracy | Rows people read off the page in `data/towns/finances/answer-key.csv`, then `composer data:finances:accuracy` |
| Show a reviewer the printed row | `cli.py crop`: `geometry.locateRow` ties the amount to one band, the nearest line above naming both report years (or the foot of the page before) is the heading, and the cell is outlined only under its own year's heading when that amount equals the figure. Laravel's `FinanceCrops` keeps each image by document hash, page, line, year and amounts |
| Add a check across reports | `checks.py`, called from `checkReport` so upload and batch both run it |
