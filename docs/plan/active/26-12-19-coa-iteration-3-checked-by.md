---
title: "COA Iteration 3: Say How Each Figure Was Checked"
created: "26-12-19"
updated: "26-12-19"
status: in-progress
branch: "feat/coa-checked-by (Step 0, #66), feat/coa-verification-method (Step 1 onward)"
base: staging
predecessor: "26-12-18-coa-parser-v2-accuracy.md"
---

# COA Iteration 3: Say How Each Figure Was Checked

## Objective

The owner asked (Iteration 1) for a disclaimer that the parser is an automatic checker and a person must still review. The public guide said "A team member checks each figure against the report before it is shown", but 796 of the 2,379 published figures had no person check them. Every verified figure now records how it was checked, the public sees that honestly, and a person confirms figures quickly against a crop of the printed row. Predecessor: [COA Parser 2.0.0](26-12-18-coa-parser-v2-accuracy.md).

## Scope and Acceptance

- [x] Step 0 (R1): a person may confirm a figure placed by position; corroboration still never does. [#66](https://github.com/m-njp/cagayan-central-businesses/pull/66).
- [x] Step 1: `finance_figures.verification` (`person`, `corroborated`, `automatic`) with a CHECK constraint; every sign-off names it and every return to Pending clears it; both CSVs carry it; reopen reads it instead of notes (D55).
- [x] Step 2: `cli.py crop` draws the printed row with its year headings; Capitol crop route (`capitol.finances.figures.crop`), kept on the local disk.
- [x] Step 3: review screen opens each crop from an icon in the Source cell into an overlay; automatic figures read Checked Automatically and can be selected; Verify makes them `person`, Return sends them to Returned. The review dialog and upload overlay say a person confirms each figure.
- [x] Step 4: corrected guide sentence, Ask Kita says "published" (prompt, years line, answer openers, generated knowledge), each amount's tooltip says how it was checked; a Sum of Reporting Towns amount says when it adds a figure checked automatically.
- [x] Step 5: one `checkReport` for upload and batch (E3), byte-identical extract, 360 corpus tests passed.
- [x] Step 6: Report Differences Guide leaves out the four upload refusals unless opened at one (`UPLOAD_REFUSALS`); a 198-cell answer-key sample drawn.
- [ ] Answer key filled by people and scored with `composer data:finances:accuracy` (needs people to read the sampled cells off the page).

## Deferred or Excluded

- No public crops (owner, "26-12-19": staff review first).
- No disclaimer line under public tables; the guide, tooltips and Capitol screens carry it.
- Nothing inside table cells (owner correction, "26-12-19": inline text inflates cells).
- Iguig 2017 and Buguey 2020 are confirmable by a person but not signed off by this work.

## Decisions and Sources

- "26-12-19" Red team before coding (owner: "red team and double check"): R1 person sign-off defect in #65; R2 four bulk sign-offs public despite `header_years_repeated`; R3 a crop needs its year headings; R4 crops cannot locate every row; R5 five Pending writes; R6 backfill only from evidence; R7 E3 is not a drop-in merge.
- "26-12-19" The 796 stay published, labelled as checked automatically (owner). R2's four are the evidence-driven exception.
- "26-12-19" A person may confirm a report-wide position placement too (owner), and the screen leads them to the guide entry.
- D55 in `docs/engineering/decisions.md`.

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| "26-12-19" | Step 0 shipped as its own PR (#66). | #65 merged while its push was in pre-push CI; the fix was carried over to a branch from fresh `staging`, line for line identical. |
| "26-12-19" | Crop draft: the outlined cell is the one under its own year's heading, and only when that amount equals the figure. | Shadow run over 5,182 figures: 5,119 rows found, 5,093 outlined, 63 refused (repeated amounts with no distinguishing label), 16 without headings. The 10 found-but-not-outlined are all Gattaran 2024, the known `header_years_swapped` report, so the parser's years agree with the printed headings everywhere else. |
| "26-12-19" | When a report carries Headings Swapped, the crop view names that finding beside the image instead of a generic year note. | Owner question on Gattaran 2024. |
| "26-12-19" | Step 3 shows Checked Automatically as each figure's status badge rather than a separate tab. | The review screen is one table with the fiscal filter on the right (design.md, "Government Finances Simplification"); a tab row would add a second filter for the same rows. The badge marks every automatic figure where it is reviewed. |
| "26-12-19" | A Sum of Reporting Towns amount carries its own `includesAutomatic` flag instead of a method on a citation. | The sum cites the COA reports as a whole and has no per-figure source keys; the flag follows `stats_finance_year` (verified displayed actual figures, and Net Income only over towns with both lines). Amounts with no tooltip before now get one when their method is known. |
| "26-12-19" | The parser stays 2.0.0; the crop command does not bump it. | `extractor_version` is written into every extracted row, so a bump rewrites every CSV with no figure changed and breaks Step 5's byte-identical gate. The crop images carry their own cache version in `FinanceCrops`. |
| "26-12-19" | E3: `checkReport` covers the neighbour checks and this report's restatements; repair stays its own first step, and the cross-government rules stay on CSV-shaped rows. | Folding repair in would change batch's order (a report's neighbour check needs the following report already repaired). The cross-government and implausible-change rules were already the same two functions on both paths; only the row building differs. |
| "26-12-19" | Iteration 3 lands as one commit on top of #66's fix. | Owner. |
| "26-12-19" | Plan approved after a read-only red team. | Owner. |

## Verification

- Step 0: `FinanceReviewEvidenceTest` failed before the fix (a person was refused) and passes after; 275 Unit, Finances and Capitol Pest tests and 66 frontend tests passed.
- Step 1: backfill on the dev ledger gave 1,583 corroborated and 796 automatic verified, 0 person. `finances:export` changed every `reviews.csv` line only by the new column. `finances:corroborate --reopen-only` returned exactly four figures to Pending (Santa Praxedes, 2020 report, 2019 Appropriations, Obligations, Income, Expenses); the re-export removed exactly those four rows. The new reopen test fails under note matching.
- Step 2: `test_crop.py` 5 passed on real reports (Buguey 2020 outlined under 2019, Iguig 2017 split headings, Gattaran 2024 not outlined, Claveria 2014 refused, a changed file refused). `FinanceCropTest` 3 passed (drawn once then kept, not found when no row ties, authorization by town and report year). On the dev server the route drew Buguey's crop.
- Step 3: `FinanceReviewTest` 35 passed; the new confirm and return test fails without the change. In the browser (Admin, 1024 wide) the crop opens from the Source cell, fits the overlay, and Escape returns focus to its button; row heights equal the committed table (31, 48 and 49 px). The Headings Swapped note was not seen live: the dev database's Gattaran 2024 upload was read on 12-07 by an older parser and stores no such finding.
- Step 4: `EconomicPerformanceTest` 27 passed (the source carries `verification` and the page never shows the reviewer's name; the sum flag follows its inputs, including Net Income); `AskAnswerTest`, `AskFinanceContextTest` and `FinanceUploadTest` passed (101 with the economy file); frontend 69 passed, 3 new for the label. `php artisan ask:index` re-indexed 12 entries. In the browser, Buguey reads "Two COA reports agree" for 2021 to 2024 and "Checked automatically" for 2025; all 55 sum amounts read "Includes figures checked automatically", which matches the ledger.
- Step 2 corpus guard (`-m corpus`): passed in 21 min 46 s, at least 5,119 rows located, and only Gattaran 2024's headings disagree with a figure's year.
- Step 5: a full extract printed "0 added, 0 removed, 0 values changed" and left every committed CSV byte-identical; 1,116 parser tests passed, including `test_evidence.py` and `test_tuguegarao.py` unchanged. The opt-in parity run (`-m corpus`, uploading every report against batch) passed 360 of 360 in 2 min 3 s.
- Step 6: the new frontend test proves every left-out refusal is an admission refusal in `models.py` with a guide entry. `cli.py sample --size 200` drew 198 cells over three strata into `storage/app/source-review/coa/accuracy-sample.csv`; `answer-key.csv` still has no rows, so no accuracy figure yet.
- Finalize: privacy tests 4 passed; every privacy rule holds or does not apply (no business record or sales value touched; public sources carry how a figure was checked, never who; the crop route is Capitol only and authorized by town). Design check: no dashes or middots in added text; at 375 px in dark mode the crop keeps a readable 576 px and scrolls inside its frame with no page overflow.
