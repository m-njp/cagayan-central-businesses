# Findings from the Cagayan finance archive

[Master report](README.md) · [Proposal](proposal.md) · 12 December 2026

## Which problems recur most?

Across the [12 annual findings files](../../../data/towns/finances/issues), 234 of 348 reports have at least one finding. There are **606 rows** across 212 between-report comparisons, 206 within-report findings and 188 reading limitations. Severity gives a different cut. There are 235 information rows, 297 warnings and 74 errors across 40 PDFs for the error category. The 114 reports with no flags have passed only the checks applicable to them.

| Pattern | Rows | Distinct PDFs | Interpretation |
| --- | ---: | ---: | --- |
| Prior-year amount differs between reports | 191 | 83 | Most frequent finding. Includes 45 expense and 30 income revisions |
| Province unconfirmed by reader | 105 | 105 | Widest document reach. Check identity evidence before financial analysis |
| Printed change differs from subtraction | 54 | 31 | Inspect column direction, units and source numbers |
| Minor differences | 44 | 30 | Keep the exact difference even when small |
| Large relative change | 37 | 29 | 22 continuing obligations, 9 continuing allotments, 4 liabilities and 2 current allotments |
| Readers disagree | 20 | 6 | Largest error count by row. Review six documents together |
| Malformed amount | 16 | 15 | Widest error reach by document |
| Balance mismatch | 15 | 14 | Test component scope and source page |
| Previous year's number repeated | 11 | 4 | A repeated amount warrants inspection |
| Net Income mismatch | 4 | 2 | Both reports reconciled below |

Selected categories overlap by document. The [catalogue](../../../tools/coa/parsing/models.py) assigns severity automatically. A reviewer would need to confirm each cause before estimating actual error prevalence. All **317** populated difference fields equal printed less expected using decimal arithmetic.

The [large-change check](../../../tools/coa/parsing/checks.py) compares absolute values, skips zero bases and uses a floor and a factor. **31 of 37** alerts concern continuing budgets. None concerns income or expenses. A change in comparison basis can reverse a trend without triggering that check. Keep separate tests for new or discontinued amounts, changes of sign and changed comparatives.

### What the retired workbooks teach us

| Frozen run | Leading issues | What to change |
| --- | --- | --- |
| [Broad scope](../../../data/towns/finances/history/26-11-14-workbook-retirement/issues.csv), 3,577 rows | 1,497 incomplete components in 158 files, 641 uncatalogued headings, 462 spending lines outside the catalogue | Map only the rows needed for a specific equation. Preserve missing components |
| [Narrow scope](../../../data/towns/finances/history/26-11-14-workbook-reading-retirement/issues.csv), 423 rows | 151 differences against summaries in 89 files, 131 unreconciled revenue findings in just 32 files | Investigate scope per document before classifying each row as an independent failure |

These are successive runs with overlapping inputs. Adding their counts or treating the reduction as improved accuracy would be misleading. The narrow run still had 242 reading limitations, 170 comparisons between reports and 11 within-report findings.

## Seven trends change direction

For report year Y, let A be the original Y−1 amount, B the Y−1 comparative reprinted in Y and C the current amount in Y. Then **C − A = (C − B) + (B − A)**. The first term on the right is the change within the newer report. The second is the revision of the base. Neither is automatically a like-for-like economic change.

Using [all extracted rows](../../../data/towns/finances/extracted), match on PSGC and line, require the three exact years and a unique observation per slot, and exclude incomplete triples. Of 319 possible consecutive pairs per line, 313 were available for income and 319 for expenses. The prior amount changed in 30 and 45 respectively. [The comparison file](comparisons.csv) contains every changed triple. Seven of the 632 usable comparisons reverse sign, across five government and report-year pairs. These are extracted observations, independent of publication status.

| Report and line | Across original reports C − A | Within newer report C − B | Basis revision B − A |
| --- | ---: | ---: | ---: |
| Buguey 2017 Income | +₱12,310,591.00 | −₱5,908,384.71 | +₱18,218,975.71 |
| Buguey 2017 Expenses | +₱7,688,963.16 | −₱10,467,919.61 | +₱18,156,882.77 |
| Lal-Lo 2020 Income | +₱105,941,843.05 | −₱5,016,180.92 | +₱110,958,023.97 |
| Santa Ana 2021 Income | −₱6,721,320.09 | +₱16,063,488.26 | −₱22,784,808.35 |
| Lal-Lo 2025 Income | −₱21,080,096.14 | +₱66,733,692.25 | −₱87,813,788.39 |
| Lal-Lo 2025 Expenses | −₱48,939,585.81 | +₱68,079,680.09 | −₱117,019,265.90 |
| Rizal 2025 Expenses | −₱14,652,982.06 | +₱16,039,864.53 | −₱30,692,846.59 |

I checked the financial tables on both sides of each reversal using the registered PDF text. The CSV records page numbers. The [PDF register](../../../data/towns/finances/documents.csv) gives the file and COA URL by PSGC and report year. All workbook references below can be resolved by municipality, report year and kind in the [workbook index](../../../data/towns/financial-statements/index.csv).

The existing `definition_variant` field was blank on both prior-year observations for all seven reversals. In contrast, seven income comparisons and eight expense comparisons changed variant labels with no amount change. This is why the proposed checks use both numbers and statement context.

## Four flags explained and a useful counterexample

The following amounts are pesos. Parentheses indicate negative amounts. The “operating” column is PDF income less PDF expenses in these six examples. The “period” column includes the signed adjustments below operations in the workbook. [Case data](cases.csv) records the six source cells in order, income, expenses, operating result, adjustments A and B, then period result. The year in each row is the fiscal column of the **2025** report.

| Government and fiscal year | Operating | Adjustment A | Adjustment B | Period | PDF Net Income matches |
| --- | ---: | ---: | ---: | ---: | --- |
| Rizal 2024 | (2,530,709.07) | (499,200.00) | (30,513,391.01) | (33,543,300.08) | Period |
| Rizal 2025 | 4,081,910.57 | 0.00 | (377,615.12) | 3,704,295.45 | Period |
| Amulung 2024 | 6,256,992.08 | 1,500,000.00 | (14,345,291.33) | (6,588,299.25) | Period |
| Amulung 2025 | 45,851,084.58 | 1,800,000.00 | (15,629,263.27) | 32,021,821.31 | Period |
| Lal-Lo 2024 | 30,492,669.64 | 87,813,788.39 | (117,019,265.90) | 1,287,192.13 | Operating |
| Lal-Lo 2025 | 29,146,681.80 | 113,531,442.58 | (142,012,626.83) | 665,497.55 | Operating |

For Rizal, A is assistance or subsidy to others and B is transfers out. For Amulung and Lal-Lo, A and B are combined transfers, assistance and subsidies from and to others. Each period equation closes to the cent at the displayed precision. These are four flag rows from two documents and two contrasting columns from a third. They were selected for investigation and cannot establish a general accuracy rate. The application's derived Net Income definition stays unchanged.

## Rizal

**Why did the period result improve by ₱37,247,595.53?** In the [2025 Summary, page 2](https://www.coa.gov.ph/download/9032/cagayan/102354/rizal-executive-summary-2025-6.pdf#page=2), compare the two columns against [the 2025 statements and annexes](https://www.coa.gov.ph/download/9032/cagayan/102352/rizal-annual-audit-report-2025-6.zip). Financial Performance uses G for 2025 and I for 2024. The General Fund schedule is Annex B-1.

| Signed effect on the period result | Calculation | Pesos |
| --- | --- | ---: |
| Operating improvement | Financial Performance G21 less I21 | +6,612,619.64 |
| Lower project equity or LGU counterpart deduction | Annex B-1 I154 less G154 | +27,822,680.46 |
| Lower transfer of unused DRRM funds to trust funds | I153 less G153 | +2,313,095.43 |
| Lower subsidy to national government agencies | I150 less G150 | +499,200.00 |
| **Total improvement** | G25 less I25 | **+37,247,595.53** |

The three deductions fell from ₱31,012,591.01 to ₱377,615.12. Their reduction accounts for **82.2%** of the improvement. The counterpart line alone accounts for **74.7%**. The annex prints zero in G154. It does not explain the decision behind that zero. Do not count the transfer subtotal again. Within the operating improvement, revenue rose ₱22,652,484.17 and operating expenses rose ₱16,039,864.53.

**Why did the expense trend reverse?** The [2024 Summary, page 2](https://www.coa.gov.ph/download/8393/cagayan/95296/rizal-executive-summary-2024-4.pdf#page=2) shows ₱162,027,018.04. The 2024 General Fund annex B-1 G127 plus G141 gives ₱131,014,427.03 + ₱31,012,591.01, exactly that amount. The 2025 comparative drops the deductions and aligns with the broader operating total. Its difference from the General Fund operating subtotal is ₱319,744.42. Special Education Fund B-2 I37 stores ₱319,744.428, which rounds to ₱319,744.43. **Retain a one-cent residual** when reconciling the rounded fund subtotals. Separately, the income revision of ₱314,171.24 matches B-2 I13. The pattern supports a change in fund and subtotal coverage. The preparer's reason is unconfirmed.

**What funds came in?** The separate transfer table on page 2 reports ₱50,763,055.92 in 2024 and ₱13,847,915.21 in 2025. The printed changes by category reconcile as −₱47,395,325.92 from national agencies, +₱4,997,915.21 from government corporations and +₱5,482,270.00 from local governments, totaling **−₱36,915,140.71**. The table shows dashes for outward inter-agency transfers. The General Fund schedule identifies a trust-fund movement. Those statements address different populations. No individual remittance was traced.

**Why can cash fall while the period result improves?** In Cash Flows G25, G33 and G41, operating cash was −₱1,221,786.50, investing −₱6,913,689.32 and financing −₱13,644,010.47. Cash fell ₱21,779,486.29 from ₱99,073,967.12 to ₱77,294,480.83. Financing was the largest net outflow, with loan amortization in G39. Cash Flows G14 is blank. It cannot establish zero receipts.

**Why did equity rise by more than the surplus?** Changes in Equity G7, G10, G15, G16 and G18 reconcile ₱167,036,159.63 opening + ₱2,342,493.78 prior-period adjustment + ₱4,433,349.85 direct adjustment + ₱3,704,295.45 period result = ₱177,516,298.71 closing. Different questions require different equations.

## Amulung

The [2025 Summary, page 1](https://www.coa.gov.ph/download/9032/cagayan/101902/amulung-executive-summary-2025.pdf#page=1) prints an operating income and expense pair alongside a final period result. In [SFPerformance](https://www.coa.gov.ph/download/9032/cagayan/101903/amulung-annual-audit-report-2025.zip), rows 26 and 27 explain the entire gap in each year. The [2024 Summary, page 1](https://www.coa.gov.ph/download/8393/cagayan/95281/amulung-executive-summary-2024.pdf#page=1) instead includes ₱1,500,000.00 in income and ₱14,345,291.33 in expenses above the newer comparative amounts. Both reports show the same 2024 loss.

The 2025 General Fund annex A-2.1 E152, E153, E154 and E156 gives ₱10,553,390.00 to other local governments, ₱1,500,000.00 to other funds, ₱494,298.44 in other subsidies and ₱3,081,574.83 in unused DRRM transfers. These total E157, ₱15,629,263.27. A-2.2 E29 shows ₱1,500,000.00 received from other funds by the Special Education Fund. This is a plausible reciprocal pair. Both labels leave the counterparty generic. Do not create a confirmed payment link or count ₱3 million of external activity.

An additional clue appears in A-2.1 E52. The ₱39,820,764.69 grants and donations line is explicitly **in kind**. A rise in reported revenue can therefore contain a large noncash component.

## Lal-Lo

The [2024 Summary, page 1](https://www.coa.gov.ph/download/8393/cagayan/95034/lal-lo-executive-summary-2024.pdf#page=1) includes both adjustment lines. The [2025 Summary, page 1](https://www.coa.gov.ph/download/9032/cagayan/103813/lal-lo-executive-summary-2025.pdf#page=1) uses operating amounts for both columns. In the [2025 Performance sheet](https://www.coa.gov.ph/download/9032/cagayan/103816/lal-lo-annual-audit-report-2025.zip), F27 and F28 match the full income and expense revisions. The ₱29,205,477.51 net revision is their combined effect. The 2025 operating surplus of ₱29,146,681.80 becomes ₱665,497.55 after both adjustments. A test limited to income minus expenses misses this distinction.

There is a sign trap. In Performance per fund D29 the General Fund shows −₱139,625,901.10. D53 shows a positive ₱2,386,725.73 for the Special Education Fund. D50 less D53 equals D54. The combined deduction is ₱142,012,626.83. Store the source sign and the arithmetic role separately.

The reverse presentation occurred in 2020. The 2019 Performance D16 of ₱255,315,652.54 became ₱255,268,652.64 in 2020 Performance F16, a reduction of ₱46,999.90 matching the Other Income change at row 15. Adding F27 of ₱111,005,023.97 yields ₱366,273,676.61, **₱0.10 above** the comparative printed on page 2. Leave that residual open. An apparent large transfer match can conceal a second revision.

## Buguey and Santa Ana

Buguey's 2016 Financial Performance I14 shows ₱18,218,975.71 in shares, grants and donations, exactly the income revision. I17 and I24 match the 2017 comparative income and expenses. The ₱18,156,882.77 expense revision differs from the grants amount. Its specific components remain open. Do not assign both changes to grants.

Santa Ana's 2020 and 2021 summaries confirm the reversal on page 1. Neither year has a registered workbook. The 2020 transfer schedule alone cannot explain the ₱22,784,808.35 revision. Request the matching performance statement and notes if the investigation continues. This is a useful test of whether software can decline to explain a change.
