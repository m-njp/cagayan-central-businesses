# Explaining changes in Cagayan government finances

**Master research report · 12 December 2026**

Scope covers 29 city and municipal governments, report years 2014 to 2025. These are research results for review. They carry no financial sign-off.

**Build the comparison first.** Keep both versions of last year's number, measure how much the comparison changes, then look for a documented explanation in the statements and fund schedules. The first useful version needs only the existing CSVs and base R. Add workbook support one tested statement at a time.

The strongest evidence for this approach comes from Rizal. Its reported period result improved by **₱37,247,595.53** in the 2025 report. Of that improvement, **₱27,822,680.46** came from a project counterpart deduction that appeared in 2024 and was explicitly zero in 2025. The same report shows a large decline in receipts from other agencies. Treating those receipts as the explanation would have picked the wrong amount and the wrong direction. [Follow the cells and calculations](findings.md#rizal).

## Reading guide

| Deliverable | What it answers |
| --- | --- |
| [Findings and case evidence](findings.md) | Which flags recur, which changes reverse direction, and what the schedules actually explain |
| [Coding proposal](proposal.md) | How to implement a small R study, test it and decide whether to expand |
| [Six source comparisons](cases.csv) | Two fiscal columns each for Rizal, Amulung and Lal-Lo, with page, cells and file hashes |
| [All 75 changed comparison bases](comparisons.csv) | Exact income and expense comparisons, including seven sign reversals |

## What should count as a pattern

There are three different questions behind “why did this change?” Each needs a different unit of evidence.

| Question | Unit | Evidence that can answer it |
| --- | --- | --- |
| What keeps going wrong in our reading process? | Document, rule and source location | Disagreement between readers, a damaged number, missing header or failed component check, followed by review |
| What explains a difference between reports? | Same government, fiscal period, line and scope, observed in different report years | The original amount, the comparative amount, matched statement totals and any note explaining the revision |
| What actually changed during the year? | Comparable account or fund movements over two periods | Signed contributions, cash flow or equity reconciliation and, when available, transaction evidence |

The current data can answer frequency and many arithmetic questions. A count of true reporting errors needs reviewers to distinguish extraction mistakes, differences in scope, genuine inconsistencies and cases still open. The most frequent flag is a changed comparative amount. The most frequent error-level flag is a disagreement between extraction engines. These rankings tell different teams where to start.

## Evidence reviewed

I read the [workbook handoff](../../plan/archive/26-11-13-coa-workbook-cleanup-handoff.md#folded-handoff-record), [four original expense reconciliations](../../plan/archive/26-11-13-historical-expense-differences.md), both retirement records, the [current parser plan](../../plan/active/26-12-03-coa-restructure-findings-api-cloud.md), and the complete [finding catalogue](../../../tools/coa/parsing/models.py) and [arithmetic and comparison checks](../../../tools/coa/parsing/checks.py). The current parser already compares consecutive reports, checks arithmetic, handles some headers and flags large ratios. Reimplementing those functions would add little to this study.

I processed the complete [PDF register](../../../data/towns/finances/documents.csv), [workbook index](../../../data/towns/financial-statements/index.csv), [extracted figures](../../../data/towns/finances/extracted), [findings](../../../data/towns/finances/issues) and both frozen issue sets. SHA-256 checks matched all 868 registered originals and all six files named in the historical manifests.

| Inventory | Measured coverage | Implication |
| --- | --- | --- |
| Executive Summaries | 348 PDFs, 1,574 pages | Begin with the same source type across all government and report-year pairs |
| Current extracts | 5,180 rows including comparative figures | Report year and fiscal year must remain separate |
| Registered workbooks | 520 files, 5,472 worksheet XML parts | 238 financial statements, 278 annexes, 3 AAPSI and 1 appendices file |
| Matched sources | 215 pairs with both financial statements and annexes, 23 statements alone, 63 annexes alone, 47 with neither | A complete pair exists for only 61.8% of the 348 possible pairs. Actual usable coverage is lower or equal |
| Formula evidence | 201,190 formula cells, 39 files with at least one absent, empty or error result | Check the specific cells used. An unrelated failed formula need not invalidate a whole file |

The earlier handoff describes 521 collected originals and an earlier 516-entry register. This study uses the **current 520 index entries**. The historical collections and narrowed parser outputs are different populations. The retirement records explain the [earlier broad extraction](../../../data/towns/finances/history/26-11-14-workbook-retirement/README.md) and the [final narrow extraction](../../../data/towns/finances/history/26-11-14-workbook-reading-retirement/README.md).

**Depth and limits.** I used PDFium to read every page's text layer and inspected the worksheet XML throughout the register. The inventory counts below are machine measurements. For the cases I read the relevant financial highlights, year headings, complete selected performance statements and supporting schedules in context, including Rizal's cash flow and equity statements. This was not a manual reading of every paragraph or visual inspection of every page and cell. Tables embedded as images, hidden formatting, missing notes and individual vouchers may change what can be established. No OCR, recalculation, source edits or external uploads were used.

## Finding transfer evidence

The fastest additional source is already in the PDF library. Normalizing case and whitespace within each page, **72 PDFs** contain “funds received from other agencies” and **98** contain “funds transferred to other agencies”. The narrower phrase “comparative statement of fund transfers” occurs in only 19 PDFs. These counts overlap. A table may continue across pages or contain only dashes. A heading identifies a place to read.

In the workbooks, I resolved shared strings and inline strings, normalized whitespace and case, and counted each matching file once per phrase. “Due to other funds” occurs in 87 files and “due from other funds” in 85. The exact normalized label “transfers of unspent current year DRRM funds to the trust funds” appears in 55 cells, including repeated layouts. Other labels include real property transfer tax, transfers of property and equipment, and transfers or adjustments. A single search for “transfer” mixes unrelated events.

### Read each statement for a specific purpose

| Source | What to take from it | What would be unsafe to infer |
| --- | --- | --- |
| Executive Summary | Published headings, period, total, comparative and any separately printed transfer schedule | That every government uses the same definition of Net Income |
| Financial performance | Operating result, adjustments and period surplus or deficit | That every expense is a cash payment |
| Financial position | Closing assets, receivables, liabilities, trust balances | That a difference in year-end balances equals gross money transferred |
| Changes in net assets or equity | Opening balance, prior adjustments, direct entries, period result and closing balance | That the period result explains every change in equity |
| Cash flows | Operating, investing and financing cash movements | That cash receipts equal revenue recognized in the same period |
| Fund-specific annexes | Account detail, direction, specific fund and components of a subtotal | That adding every fund and the consolidated statement gives a valid total |
| Notes and supporting schedules | Definitions, restrictions, reclassifications and named counterparties if disclosed | That a note number establishes what the missing note says |
| Budget comparison | Authority, obligations and execution under the stated basis | That an obligation proves payment or a fund transfer |

Separate the General Fund, Special Education Fund and trust funds. A special account within the General Fund also needs its own identifier. The distinction follows the [Local Government Code, sections 306 and 308 to 313](https://lawphil.net/statutes/repacts/ra1991/ra_7160_1991.html). For disaster risk reduction and management (DRRM), [RA 10121, section 21](https://lawphil.net/statutes/repacts/ra2010/ra_10121_2010.html) gives context for moving unspent amounts into a special trust fund. A schedule showing this movement alone cannot establish a future disbursement or compliance.

### How much can we claim?

1. **Mention only.** A label exists. The value may be blank, a dash or a template placeholder. Retain the original token.
2. **Reported movement.** The document states direction, amount, year and a fund or counterparty category. Describe exactly that scope. Keep combined transfers, assistance and subsidies together until a schedule separates them.
3. **Reconciled amount.** Non-overlapping components explain a known total under the same scope. Show the signed equation and residual. An equal number in a different table is only a lead.
4. **Linked transaction.** Reserve a specific source-to-recipient assertion for records that identify both sides, period, amount and a common reference or an explicit cross-reference. Track releases, receipts, utilization, refunds and liquidation separately. Partial receipts or multiple releases need a one-to-many match with an outstanding balance.

For inter-agency work, the [COA documentary guidance](https://www.coa.gov.ph/FAQS/what-are-the-documents-required-for-the-implementation-of-the-project-and-the-liquidation-of-the-funds-transferred-to-the-implementing-agency/) gives examples of agreements, receipts, disbursement reports and evidence of refunds. These are leads for corroboration, not a compliance checklist. No transaction-level linkage was established in this research. If only aggregate schedules exist, stop there. Use “no amount reported” for an empty schedule and “no schedule found” for missing evidence. Use zero only for an explicit zero or an independently verified notation.

## Choosing the analysis method

| Method | Decision | Reason and evidence needed to revisit |
| --- | --- | --- |
| Counts by document and rule | Start now | Reveals whether one badly read page generates many alerts |
| Same-year revision and signed component arithmetic | Start now | Detects seven direction reversals and reconciles all four flagged Net Income differences. Some revision causes remain open |
| Table layout recognition | Next | Use statement headings, period columns and row hierarchy. A repeated layout earns a rule after independent examples agree |
| Median and median absolute deviation (MAD) | Later, for review order | Compare only similar scopes and fiscal years. Display the peer count and skip scoring when the peer set is inadequate or MAD is zero. [R's MAD definition](https://stat.ethz.ch/R-manual/R-devel/library/stats/html/mad.html) |
| Clustering or isolation forests | Defer | First demonstrate that ranking by unexplained pesos, direction change and repeat occurrences misses useful cases in a held-out sample |
| Change points and forecasting | Defer | At most 12 report years per government, with scope changes that can imitate economic shocks |
| Transfer networks | Defer | Category totals cannot identify individual counterparties. Add edges only for documented links |
| Generative summaries | Optional last step | A short sentence template can already state the amount, scope, residual and source. Any future model should receive reviewed facts only |

A useful extension is to **group repeated presentation choices**. For each statement record whether income and expenses include adjustments and whether the printed result is operating or final. Group by that combination and layout year. If several apparent errors disappear under one documented comparison, prioritize the shared rule. Preserve every original finding. Never choose a classification just because it minimizes a difference.

## Research boundary

The proposed study concerns local government accounts. It does not measure business sales, household welfare, misconduct or investment potential. [Decision D49](../../engineering/decisions.md#d49-executive-summary-only-and-parallel-tests) keeps workbook intake retired in this application. This report proposes research against read-only evidence. Changes to published definitions, workbook imports, review policy or product scope would be separate decisions. No deployment assumption enters the language comparison.

**Recommendation** — Approve the first two study steps in the [proposal](proposal.md) before considering an application rewrite. The success criterion is whether a reviewer can explain a previously confusing change faster, show the source and leave an ambiguous case open.
