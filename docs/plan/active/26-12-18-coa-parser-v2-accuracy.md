---
title: "COA Parser 2.0.0: Position as a Third Witness, Reviewer Hints and Less Noise"
created: "26-12-18"
updated: "26-12-18"
status: in-progress
branch: feat/coa-parser-v2-accuracy
base: staging
predecessor: active/26-12-17-coa-parser-handoff.md
---

# COA Parser 2.0.0: Position as a Third Witness, Reviewer Hints and Less Noise

## Objective

Iteration 2 of the COA Executive Summary parser (`tools/coa/`). Iteration 1, parser 1.9.0, merged as PR #61. The owner's brief ("26-12-18") asks for these, in priority order:

1. Higher accuracy and reliability, with zero false positives. Live-upload speed is not a goal. No workbook reading (D49), no OCR or machine learning, and no new Python runtime package.
2. A documented flow of how the parser works, dissected stage by stage. Matt Pocock's codebase-design and domain-modeling skills were used to produce it.

The parser flattens each page to text and loses where each number sits. Iteration 2 adds the word positions pdfplumber already provides, but only for rows that text reading holds back. It also adds exact-math hints for reviewers on held core rows, lowers the province noise, and fixes a Remove Upload bug.

## Red Team ("26-12-18", read-only shadow run over all 348 committed reports)

The owner asked: "Are we essentially making our parser grounded in a way that one change in format or position blanks everything?" The shadow run tested every figure that 1.9.0 already reads. For each one, it asked whether position alone puts the figure under the right year, with column edges learned from the other figures on the same page.

| Rule | Right | Wrong | Undecided (stays held) | Cannot learn (stays held) |
| :- | :- | :- | :- | :- |
| Fixed 6 point tolerance | 4,201 | 0 | 20 | 211 |
| Margin relative to the column gap (adopted) | 4,220 | 0 | 1 | 211 |

- **Skipped:** 748 figures were not tested, because the same amount appears twice on the page or the amount is split across words.
- **Why the margin is relative:** whole sections sit 7 to 14 points off the rest of the table (in Buguey 2020 the budget rows sit 4 points left). So margins are relative to the column gap, and edges are learned from the same page.
- **Row identity:** 1,831 other amounts sit in a year column without being a recorded figure. Position therefore only settles the year of an amount the text reader has already tied to a catalogue line. It never searches the page for amounts.
- **Expected yield:** most of the 37 targeted findings are not layout problems. Aparri 2018 holds "729,833,072.4s9" in its text layer. Tuao 2014 prints "118,321.925.45" and Baggao 2014 prints "391, 545,748.61". Those rows stay held and get hints instead. The expected yield is a handful of figures and a few lifted blockers.
- **Shared text layer:** both readers read the same text layer, not the printed image, and Rizal 2018's hidden text differs from its print. So a digit conflict is never lifted, and every figure placed by position holds automatic sign-off.
- **A new format cannot blank anything:**
  - Text reading stays the main path, unchanged.
  - Position runs only on held rows and has no hard-coded coordinates.
  - When position fails, the row stays exactly as in 1.9.0.
  - The shadow run becomes a permanent corpus test.

## Owner Decisions ("26-12-18")

- **Province severity:** `province_unconfirmed` goes from warning to info, and the owner approved changing that one assertion in the protected `test_evidence.py` (line 218). Nothing else in the protected files changes.
- **Disclaimer:** the human-review disclaimer and the re-review of the 1,050 bulk-approved figures (`reviews.csv` notes "Signed off at the project owner's direction on 26-10-28 after the parser's automated checks") move to Iteration 3, together with evidence crops.
- **Shared checks:** the check sequence that runs twice, in `upload.py` and `extract.py`, is documented now and merged into one `checkReport` in Iteration 3.
- **Naming:** glossary only. Docs and new code use the glossary terms; existing code and screen names stay.
- **Also in 2.0.0:** fault-injection tests, an accuracy answer key tool and a plain-language catalogue ("add or improve it as you go").
- **Remove Upload:** `$shared` is deleted rather than scoped. The unique index `finance_uploads(municipality_id, fiscal_year, kind, sha256)`, together with the early return in `UploadFinanceReport`, means a scoped check could never be true.
- **New kind `read_by_position`:** it is a warning that blocks automatic sign-off. The brief proposed info; the change follows from the shared-text-layer limit above.

## Scope and Acceptance

**Step 0: Branch and baseline**
- [x] Branch `feat/coa-parser-v2-accuracy` cut from `staging` at `4f25913`.
- [x] Baseline copied to `storage/app/source-review/coa/baseline-26-12-18/`: 606 findings; `issue-counts.csv` holds the counts by family, severity and kind.
- [x] `composer data:finances:test` baseline count: 1,076 passed (30 s).
- [x] 1.9.0 imported into the development database: 2,379 verified (1,583 corroborated, 796 other), 670 pending.

**Step 1: Position as a third witness, only for held rows**
- [x] `reader.readWords` and `reader.readBoxText` added, reached only through `PageCache.words` and `PageCache.boxText`.
- [x] Pure `parsing/geometry.py` added: column layout learned from the page's own bound rows, a gap-relative margin, years paired by heading centre, and row rebuilding.
- [x] Three proofs before any figure is added: one column, the second reader reads the same digits in that cell, and no new arithmetic finding.
- [x] Runs inside `readExecutiveSummary`, for `blank_cell`, `incomplete_row` and `header_years_missing`. The `engine_disagreement` case was dropped (Change History).
- [x] `read_by_position` added to `KINDS`, `finding-guide.ts` and `blocksVerification` (split on "26-12-19" into `blocksAutomaticSignOff` and `blocksPersonSignOff`, Change History).
- [x] `VERSION = "2.0.0"`.

**Step 2: Exact-math hints**
- [x] `reviewerHints` sets `expected` and adds one sentence on held core rows when exactly one value is unknown and the inputs are clean. It never creates a figure.

**Step 3: Noise and reliability**
- [x] `province_unconfirmed` is info, and the one approved protected assertion is updated.
- [x] `RemoveFinanceUpload` no longer uses `$shared`. The regression test failed on the old code (the document stayed) and passes after the fix.
- [x] Helpers left unused by the change are traced: none (every new or changed function has a caller; Ruff reports no unused import).

**Step 4: Guard tests**
- [x] `test_geometry.py`: Buguey 2020, Iguig 2017, Alcala 2022, plus a corpus shadow test (0 wrong).
- [x] `test_faults.py` (16 cases): damaged layouts and damaged digits never place a figure; hints are refused on doubtful inputs.
- [x] `tests/Unit/FinanceKindsTest.php`: every kind in `KINDS` has an explicit blocking decision.

**Step 5: Accuracy answer key**
- [x] `commands/accuracy.py` and `composer data:finances:accuracy`, reading a person-filled `data/towns/finances/answer-key.csv`, which ships with a header only.

**Step 6: Plain-language catalogue**
- [x] Every `plain` sentence in `finding-guide.ts` rewritten for a resident, with staff steps moved to `effect`.
- [x] `tests/Frontend/finding-guide.test.mjs` checks coverage of `KINDS` and families, length, sentence case, dashes, staff imperatives and jargon. It found 14 kinds with no guide entry; all 14 were added.

**Step 7: Documentation**
- [x] `tools/coa/GLOSSARY.md` and `tools/coa/ARCHITECTURE.md` written for 1.9.0, then updated for 2.0.0.
- [x] README links to them; AGENTS.md "Read before you touch" row; D54; handoff, finances README and roadmap updated.

**Verification**
- [x] Extract diff: 2 added, 0 changed or removed; every placement and hint opened on its rendered page (below).
- [x] `composer data:finances:test` 1,101 passed (30 s); `-m corpus` 360 passed (348 parity plus 12 shadow years, 72 s); lint and format clean.
- [x] Import: "5182 parsed figures (2 new, 0 changed back to pending, 0 removed)", 2,379 verified (unchanged), 672 pending; both Buguey figures Pending.
- [x] `composer test:frontend` 64 passed; the accuracy command on the empty key says no accuracy can be stated yet and exits 0.
- [x] Pest finance files and `tests/Unit` 221 passed (1,236 assertions); Pint, PHPStan on the changed PHP, `npm run check`, `npm run types:check`, `npm run build` passed.
- [x] `/privacy-check` (no findings; P14 holds, the rest do not apply; 4 privacy tests passed), `/design-check` (no blocking findings; 52 titles in Title Case, no dashes or middots), `composer ci:check` passed (64 frontend tests, Pint, PHPStan, 655 Pest tests) on "26-12-19". Committed on the branch with the owner's go-ahead; not pushed.

## Deferred or Excluded

- Iteration 3:
  - the disclaimer and the re-review of the bulk-approved figures
  - evidence crops
  - the `checkReport` merge
  - a "How This Was Checked" status per figure
- No OCR, no workbook reading, no new Python runtime package (D49).
- No commit or push until the owner reads the verification report.

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| "26-12-18" | `engine_disagreement` is never lifted by position. | Both readers read the same text layer, which can differ from the print (Rizal 2018 Liabilities reads "32,096,560.933"), and `read_by_position` blocks sign-off anyway. |
| "26-12-18" | `reconcilePositions` added, and runs after the neighbour placements. | The first extract relabelled 8 neighbour-placed cells (Gonzaga 2018, 2019, Buguey 2019) as positions; a neighbour that agrees now keeps `blank_cell_placed`, and one that disagrees withdraws the figure (`test_geometry.py`). |
| "26-12-18" | Hints need the held row to print the same digits. | Santa Teresita 2014: the balance sheet implies 28,307,801.35 but the row prints a clean 28,352,801.35. |
| "26-12-18" | `read_by_position` is a blocking warning, not info. | The brief proposed info; a placement must never be signed off automatically (D45). |
| "26-12-18" | `$shared` deleted rather than scoped. | A scoped check can never be true under the unique index; the unscoped one was the bug. |
| "26-12-18" | 14 guide entries added for kinds the guide never listed (admission refusals, reading failures, `value_not_reported`, `change_sign_reversed`). | Found by the new catalogue test. |
| "26-12-19" | Second red team (owner-supplied review, every claim reproduced first): 10 defects fixed, 2 claims rejected. Details under Verification. | Owner: "you failed to uphold standard" |
| "26-12-19" | Position never proves: a document-level `read_by_position` scores 0, and ARCHITECTURE's "Proven when" line was wrong. | The approved Domain Language scenario: "A figure placed by position is Confirmed but never Proven until a person verifies it." |
| "26-12-19" | A person may now confirm a position placement: `blocksPersonSignOff` skips `PERSON_CONFIRMS` (`read_by_position`), and corroboration keeps `blocksAutomaticSignOff`. The warning tooltip beside a figure and the Source Checks list say what to check on the page, and the list links the finding to its guide entry. Nothing is added inside table cells (owner correction, same day: inline text inflates the cells). | Iteration 3 red team (R1): the one rule refused the reviewer too, so Buguey 2020 and Iguig 2017 could only be re-entered, against D54 and the guide. Owner: person may confirm, and the screen should lead them to what Placed by Position means. `FinanceReviewEvidenceTest` failed before the fix. |
| "26-12-18" | Plan approved after a read-only red team over 348 reports and an evaluation with the codebase-design and domain-modeling skills. | Owner brief for Iteration 2; owner: "did u even red team", then "use or call matt pocock's engineering skills to evaluate" |

## Verification and Handoff

**Figures added (rendered page checked):**

| Report | Line | Year | Amount | Page shows |
| :- | :- | :- | :- | :- |
| Buguey 2020, page 1 | Continuing Allotments | 2019 | ₱3,717,797.95 | Under 2019; the 2020 cell is blank |
| Buguey 2020, page 1 | Continuing Obligations | 2019 | ₱2,271,966.00 | Under 2019; the 2020 cell is blank |

Buguey 2020 Continuing Appropriations (₱3,717,797.95, 2019) and Alcala 2022 Continuing Appropriations (₱24,874,000.91 and ₱22,238,928.89, change ₱2,635,072.02, page 3) are check-only lines, read and checked but not stored; both match the page. Iguig 2017's headings print 2017 then 2016 at different heights, so `header_years_missing` became a document-level `read_by_position`.

**Findings, 1.9.0 to 2.0.0:** `blank_cell` 3 to 0, `header_years_missing` 1 to 0, `incomplete_row` 2 to 1 (Rizal 2018 stays held), `province_unconfirmed` 105 warning to 105 info, `read_by_position` 0 to 6, `value_not_reported` 27 to 30. Total 606 to 610.

**Hints (9, each checked on the rendered page; none stored):** Baggao 2014 Government Equity ₱268,503,510.88 and ₱391,545,748.61 (printed "391, 545,748.61"); Santa Teresita 2014 Liabilities ₱17,530,755.09 for 2013 (printed "17,530,755,09"; no 2014 hint, digit guard); Tuao 2014 Income ₱118,321,925.45 (printed "118,321.925.45"); Aparri 2015 Liabilities ₱61,561,326.53 and ₱25,117,390.91 (2015 amount printed a line below); Calayan 2015 Assets ₱199,993,613.06 and ₱180,171,373.31; Tuao 2015 Income ₱118,321,925.45 for 2014; Enrile 2016 Assets ₱187,328,242.14 and ₱165,138,224.26 (printed "P187.328,242.14"); Aparri 2018 Assets ₱729,833,072.49 and ₱603,373,979.74 (printed "729,833,072.4s9"); Gattaran 2018 Income ₱231,382,293.32 for 2017 (printed "231,382,293,32").

**Second red team ("26-12-19").** Each claim was reproduced on the working tree before any change, and each fix has a test that failed with the fix removed and passes with it:

| # | Defect (reproduced) | Fix | Test |
| :- | :- | :- | :- |
| 1 | Read as Abulug's report, Buguey 2020 raised `municipality_mismatch` yet position returned 3 Buguey figures | `readByPosition` stops on any document-wide error except `header_years_missing` | `testAReportHeldAsAWholeGetsNoFigureByPosition` |
| 2 | Swapped headings moved a placed figure to the other year but left its `read_by_position` on the old year, so sign-off was not held for it | The swap moves every year-tagged finding with its figure | `testSwappedHeadingsMoveAPlacedFiguresFindingsWithIt`, `testANeighbourAgreeingAfterASwapKeepsThePlacedFigure` |
| 3 | Years in sentences above a headerless table were taken as headings | Headings must share one line, sit alone over their column and lie within six text heights of the first row (Iguig 2017: four) | `testYearsInASentenceAboveTheTableAreNotHeadings` |
| 4 | Iguig 2017 scored 100 with headings settled only by position | A document-level `read_by_position` scores 0 | `testHeadingsProvenByPositionLeaveEveryFigureUnproven` |
| 5 | A printed 0.00 in the other year counted as a blank cell (a zero `Decimal` is falsy) | `is not None` | `testAZeroPrintedInTheOtherYearIsNotABlankCell` |
| 6 | The shadow test built column spans by hand and only required more than 100 per year | It runs `learnColumns` and `locateRow`, leaving each row out, with per-year floors (4,931 right, 0 wrong); a biased or tighter column rule fails it | `testPositionNeverPutsACleanFigureInTheOtherYear` |
| 7 | A rebuilt two-year row with one text token would be reconciled as a lone amount | Only a line with one position finding is reconciled | `testARowRebuiltForBothYearsIsNotReconciledAsALoneAmount` |
| 8 | The second reader's box was reread on every call | Cached with its failures, like `words` | `testTheSecondReaderReadsEachBoxOnce` |
| 9 | Hints ignored document-wide doubt, and the digit check was a substring of the whole row | No hints with a document-wide error; the hint must equal one printed amount or two neighbouring words | `testNoHintForAWholeReportInDoubt`, `testAHintMustMatchAWholePrintedAmount` |
| 10 | A rebuilt row compared the first column less the second, wrong for ascending columns | Current less prior by year; position also requires the report's own two years, so a stale heading is never placed | Covered by the years guard; no committed report prints ascending columns |
| 11 | The answer key accepted NaN, Infinity and 1E5 | Plain amounts only | `testKeyRowsThatAreNotAPersonsReadingAreRefused` |
| 12 | No test of a document-level position finding in PHP | Added | `FinanceKindsTest`, "every figure when the column headings were placed by position" |

Rejected: the CRLF claim (`core.autocrlf` is true, every checked-out file is CRLF and Git stores LF), and the hint gap for `line_not_found` is kept by design and documented (no printed row to compare; the reviewer reads the page).

Results: extract byte-identical to the "26-12-18" 2.0.0 output (0 figures or findings changed; all 9 hints and 3 placements kept), so the earlier import stands. `composer data:finances:test` 1,111 passed; `-m corpus` 360 passed; lint clean; `FinanceKindsTest` 3 passed; Pint and PHPStan clean. Upload confidence: Iguig 2017 0, Buguey 2020 88, Alcala 2022 100 (its rebuilt line is check-only, never stored).

**Committed "26-12-19"** on `feat/coa-parser-v2-accuracy` as one commit, after the owner said "Run checks and commit". Not pushed; no pull request.

**Open:** the guide's new entries were not checked in a browser. Design-check refinement, not done: the four upload refusals (Not a COA Report, Not an Executive Summary, Password Protected, Already on Record Elsewhere) never reach Report Differences but now sit in its Reading Limits tab.
