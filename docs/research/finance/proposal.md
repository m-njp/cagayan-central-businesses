# Proposal for a small R finance study

[Master report](README.md) · [Findings](findings.md) · 12 December 2026

## Decision requested

Start with **one R file, one case table and one output CSV**. The existing extractor already supplies the observations required to find changes of direction. Use its CSV format as an input contract. Run the analysis independently of the application. Delay automated workbook reading until a second reviewer can reproduce the six worked comparisons from their source pages and cells.

This is a proposed experiment. No new package, live reader, deployment, database table or public metric is needed for step 1. The research tables in this folder stay outside the finance importer.

## Step 1   Find comparisons that need an explanation

Allow half a day for an analyst familiar with R, plus review. This is a planning estimate. Use base R from the repository root. The first example checks the supplied evidence. The second builds the comparison table directly from the existing extracts. These are proposed snippets, not run times or tested R deliverables.

```r
readText <- function(path) read.csv(path, colClasses = "character",
                                    na.strings = "", fileEncoding = "UTF-8")
cents <- function(x) {
  stopifnot(!anyNA(x), all(grepl("^-?[0-9]+[.][0-9]{2}$", x)))
  n <- as.numeric(sub(".", "", x, fixed = TRUE))
  stopifnot(all(is.finite(n)), all(abs(n) < 2^50))
  n
}
cases <- readText("docs/research/finance/cases.csv")
money <- c("income", "expenses", "operating_result", "adjustment_a",
           "adjustment_b", "period_result", "pdf_net", "gap")
cases[money] <- lapply(cases[money], cents)
with(cases, stopifnot(
  nrow(cases) == 6, income - expenses == operating_result,
  operating_result + adjustment_a + adjustment_b == period_result,
  pdf_net - operating_result == gap, sum(gap != 0) == 4
))
```

Use numeric whole centavos within the exact integer range of doubles. The input guard leaves headroom for these short equations. Avoid R's 32-bit integer coercion for money. Preserve PSGC strings, including leading zeros. This helper deliberately rejects raw workbook floats and malformed text. Handle workbook precision separately.

```r
files <- list.files("data/towns/finances/extracted",
                    pattern = "^[0-9]{4}[.]csv$", full.names = TRUE)
x <- do.call(rbind, lapply(files, readText))
x <- subset(x, document_kind == "executive_summary" & basis == "actual" &
             line_code %in% c("performance.revenue", "performance.expenses"))
x$year <- as.integer(x$reported_in_year)
x$fy <- as.integer(x$fiscal_year)
x$amount <- cents(x$value)
key <- c("psgc_code", "line_code", "year")
stopifnot(!anyNA(x[c(key, "fy")]), !anyDuplicated(x[c(key, "fy")]))
now <- subset(x, fy == year, select = c(psgc_code, line_code, year, amount))
prior <- subset(x, fy == year - 1, select = c(psgc_code, line_code, year, amount))
original <- transform(now, year = year + 1)
names(now)[4] <- "current"
names(prior)[4] <- "comparative"
names(original)[4] <- "original"
z <- merge(merge(now, prior, by = key, all.x = TRUE),
           original, by = key, all.x = TRUE)
z <- subset(z, year > min(x$year))
missing <- z[!complete.cases(z), ]
z <- transform(z[complete.cases(z), ],
               revision = comparative - original,
               across = current - original, withinReport = current - comparative)
z$flip <- with(z, sign(across) * sign(withinReport) == -1)
stopifnot(all(z$across == z$withinReport + z$revision))
review <- subset(z, revision != 0)
review <- review[order(!review$flip, -abs(review$revision)), ]
stopifnot(nrow(z) == 632, nrow(review) == 75, sum(review$flip) == 7)
```

The final counts are assertions for this snapshot only. The example returns centavos in memory. For the actual review export, join the three page references and original hashes back by key and fiscal year, format peso strings once, and include the rule version. Join the full expected government, year and line grid to count missing current observations too. The snippet's `missing` includes only rows with a current observation. Never fill a missing amount with zero.

For recurring issues, read the annual issues files using the same helper. Compare `table(issues$kind)` with `table(unique(issues[c("kind", "document_sha256")])$kind)`. Keep severity and family as separate filters. For rates use distinct eligible documents tested by that rule. Where eligibility was never recorded, report counts only. A document with many failed rows should receive one investigation with linked details.

## Step 2   Explain the changes by hand first

Allow one working day for a first pass on the three cases with a finance reviewer. Keep a small evidence table. The [included cases](cases.csv) are a starting fixture. The cells column follows the six-value order in the [findings](findings.md#four-flags-explained-and-a-useful-counterexample). Join document hashes to the source registers. For a new layout add the actual printed labels, year header, fund, units, raw value, sign role and basis. Use a separate row per component when multiple deductions appear.

1. Read the heading and both year columns. Confirm the government, fund, statement, currency, units, fiscal period and whether a column is comparative. A fiscal-year match alone is insufficient.
2. Match both PDF income and expense to identified statement rows. Evaluate operating and final results independently. When both agree because adjustments net to zero, mark the interpretation ambiguous unless the label resolves it.
3. Test only documented components below the relevant subtotal. Preserve a signed residual. Reject duplicate rows, mixed funds, unclear signs and missing inputs. Never search arbitrary subsets until the numbers match.
4. Compare current and prior components using the same scope. An income increase contributes positively to surplus. An expense increase contributes negatively. Subtract prior signed contributions from current signed contributions. Keep the unexplained remainder visible.
5. For any proposed movement, record the source's exact direction and level of detail. Separate an internal transfer, an external subsidy, a tax allocation, an in-kind grant, a payable, a budget authorization and a cash payment.
6. Write one sentence about the largest supported component, one about any residual and a link to the page and cell. Keep the original automated flag and an independent reviewer disposition.

**Example review output**

> Rizal's period result improved by ₱37.25 million. A ₱27.82 million project counterpart deduction in 2024 fell to zero in 2025. The General Fund schedule identifies the amount. The reason for the change is still open. See Annex B-1, G154 and I154.

Use absolute peso impact for ordering. If the overall change is zero, omit percentage shares. Offsetting contributions can exceed 100% or be negative. Do not force them into a pie chart. If scope changes, show the revision first and withhold any unsupported like-for-like interpretation.

## Step 3   Automate only the repeated reading

Time-box the first reader trial to two analyst days after approval. Choose one layout family with labeled performance and annex tables. The initial scope is annual statement evidence. There is no automatic import.

| Option | Best use | Limitation to test |
| --- | --- | --- |
| Base R with curated cells | Few cases, fast transparent checks | Reviewer time scales with new layouts |
| R with [tidyxl](https://nacnudus.github.io/tidyxl/reference/xlsx_cells.html) | Read cell addresses, raw contents, types, formulas and formatting keys in one table | New package approval, memory on large sheets, missing caches, shared formulas and external references |
| Python with [openpyxl](https://openpyxl.readthedocs.io/en/stable/tutorial.html#loading-from-a-file) | Comparable read-only trial using formula and saved-value views | Two views to reconcile, layout code and source precision |
| Existing PDF extract plus manual page references | Stable starting point for detecting revised comparisons | Current finance CSVs omit some printed lines, including standalone printed Net Income and detailed transfer schedules |

An R reader trial can begin with a single call after package approval.

```r
cells <- tidyxl::xlsx_cells(path, sheets = sheet, include_blank_cells = FALSE)
evidence <- cells[match(addresses, cells$address),
                  c("sheet", "address", "content", "data_type", "formula", "error")]
stopifnot(length(sheet) == 1, !anyNA(evidence$address), all(is.na(evidence$error)))
```

This is a lookup after a reviewer identifies a sheet and cells. It does not validate the period, label or value. Read the scope headers separately. Retain cached content as text and flag blank caches, external references, error tokens and ambiguous precision. Never run spreadsheet formulas or save originals. Compare displayed precision against raw inputs, record any rounding effect separately and retain all nonzero residuals. If conversion depends on rounding at a half cent or a format cannot be established, hold the case. For longer exact-decimal calculations, use the verified decimal path in Python or PostgreSQL numeric once, instead of adding two competing rounding policies.

Use a short mapping table keyed by statement, heading, fund and exact normalized label. Find the year column from the header and stop at the end of the fund block. A mapping is valid only when exactly one row and column match. Use fixed cell addresses for reproducible tests, never as universal rules. Normalize spacing and case for lookup while preserving the original label. “To” can be a positive deduction or already negative. Verify through the printed subtotal before applying its sign.

The first PDF extension worth testing is a transfer-table locator. Locate the heading, read adjacent pages when needed, retain the named agency category, split inbound and outbound sections, and compare their totals with the printed total. Review actual tables before deciding whether R needs a PDF library. A PDF text search alone cannot distinguish a balance labeled “Due to” from a period receipt.

## How to choose R or Python fairly

Use identical original files, required outputs, precision rules and review time. Compare the same tasks in each language. A language gets no credit for a shorter solution that omits provenance or holds. Keep a simple manual baseline. Test the existing PDF reader separately if replacing PDF extraction becomes a goal.

- **Development examples** include the six rows supplied here, the four 2014 expense investigations, a missing statement and an ambiguous year header. These cases are already known.
- **Blind review** should start with 12 additional government and year pairs, four each from 2014 to 2017, 2018 to 2021 and 2022 to 2025. Select within periods before coding. Include apparently clean reports, flagged reports, sparse evidence and unseen layouts. Keep adjacent reports for a given government together and exclude previously examined governments from the blind group. A reviewer records the expected cells and supported claims without seeing the proposed answers.
- **Count** correct explanations divided by all explanations given, supported cases recovered divided by all reviewer-explainable cases, unsupported transaction claims, appropriate holds, missed problems in clean controls, and time to verify each case. Also measure source lines excluding fixtures, dependencies, elapsed time on the same machine and edits required for the next layout.
- **Stop** on any unsupported transfer claim, silent zero, duplicate component or wrong year, sign or fund. Fix and test on fresh examples. Require source references and reproducible arithmetic for every claim. A small perfect trial only justifies the next research batch.
- **Choose** the simplest implementation meeting those checks and saving reviewer time over manual inspection. If times and correctness are similar, prefer fewer maintained rules and dependencies. If the R experiment adds no measurable benefit, keep one Python implementation. If R wins, keep its batch output independent of the future frontend.

## What to improve next

1. **Save an explicit reason for each review decision.** Use reading failure, arithmetic difference, presentation scope, comparative revision, documented movement or unresolved. Record a primary disposition and supporting tags. Count confirmed patterns per eligible report, stratified by layout and period.
2. **Compare opposite cases.** A balanced equation can hide a changed definition, as in Lal-Lo. A mismatch can be fully explained, as in Amulung. Check both flagged and unflagged documents.
3. **Prioritize the next document by residual.** If a large subtotal is known, find the note or fund schedule explaining its biggest component. If the note is absent, name it as missing. For the Rizal deductions, start with the notes referenced by Financial Performance rows 23 and 24. For Santa Ana, seek the 2020 and 2021 financial statements.
4. **Measure the benefit of statistical ranking.** Compare the top ten unexplained amounts with a peer-based median and MAD ranking under the same review budget. Track newly explained cases. Exclude sign switches, zero bases and unmatched scopes from ratio comparisons. Keep the simpler ranking if the alternative adds no reviewed findings.
5. **Keep the future application thin.** A possible Python backend can read reviewed output and return decimal strings, period, scope, evidence, residual and review status. TypeScript can present a compact table of original, comparative, current, change and sources. Keep calculations in one place. Any future application metric follows the project's approved SQL definitions. Keep unreviewed research out of public answers and live figures.

## Completion test for the pilot

The first pilot is successful when a second reviewer can reproduce all seven reversals, the four mismatches and the two Lal-Lo counterexamples, distinguish the two Rizal transfer populations, retain the ₱0.01 and ₱0.10 residuals, and leave the Santa Ana explanation open. Run the blind trial before expanding. There is no reason to introduce a graph database, model service, forecasting pipeline or application rewrite to answer these questions.
