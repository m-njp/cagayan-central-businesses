# COA Executive Summary Parser

The language of reading Commission on Audit (COA) Executive Summaries into figures that people can review. The parser reads; people decide. How the parser does it is in [ARCHITECTURE.md](ARCHITECTURE.md).

## Sources

**Executive Summary**:
The short opening part of a COA Annual Audit Report for one local government and one year, with a Financial Highlights table. It is the only source the parser reads figures from.
_Avoid_: audit report (that is the whole document), workbook, financial statement

**Financial Highlights table**:
The table in an Executive Summary that prints the report year and the year before, side by side, with an Increase (Decrease) column.
_Avoid_: summary table, highlights section

**Report year**:
The year an Executive Summary reports on. Its table prints the report year and the year before.
_Avoid_: reported in year, document year

**Fiscal year**:
The year one figure belongs to. A report holds figures for two fiscal years.
_Avoid_: column year

**Neighbour report**:
The same government's Executive Summary for the year before or the year after.
_Avoid_: other report, adjacent report

**Admission**:
Deciding that an uploaded file is the expected Executive Summary, for the right government, province and year, before anything is read from it. A file that fails is not accepted and never becomes the year's source.
_Avoid_: validation, upload check

## What Is Read

**Line**:
One entry in the parser's catalogue of what it reads, such as Assets or Current Allotments.
_Avoid_: field, measure, item, row

**Core line**:
Assets, Liabilities, Government Equity, Income or Expenses. Every report is expected to print them for both years.

**Check-only line**:
A line read only to check other lines, such as the printed Net Income. It is never displayed as a figure.
_Avoid_: hidden line

**Row**:
One printed line of the Financial Highlights table: a label, the amounts and the change.
_Avoid_: line (when meaning the print)

**Figure**:
One amount for one line and one fiscal year, as printed on one page of one report.
_Avoid_: value, number, observation

**Reader**:
One of the two independent ways the parser turns a PDF page into text. They read the same text stored in the PDF, not the printed image.
_Avoid_: engine (in prose), OCR

**Held**:
A row or figure kept back for a person because the parser cannot read or place it with certainty. Something held is never guessed and never recorded as zero.
_Avoid_: withheld, held back, blocked, rejected

**Hint**:
An amount that the report's own arithmetic implies for a held core row, given to the reviewer. It is never a figure.
_Avoid_: estimate, suggestion, correction

**Placed by position**:
A held row's amount given its year by where it is printed under the year headings, when the text alone cannot say. It is always confirmed by the second reader and always waits for a person.
_Avoid_: guessed, inferred, layout match

## What Is Found

**Finding**:
Something a reviewer must know about one report, of one kind, with a severity and a family.
_Avoid_: issue, error, Source Check, report difference (those are a folder and two screens)

**Family**:
Whom a finding is about. Within the Report: the printed page contradicts itself. Between Reports: two reports print different amounts. Reading Limit: the parser could not be sure, and the page may be right.
_Avoid_: category, type

**Severity**:
How much a finding matters: error, warning or info. Info never doubts a figure.
_Avoid_: level, priority

**Restatement**:
A later report printing a different amount for a year an earlier report already covered. The later report prevails, and the earlier amount stays as history.
_Avoid_: correction, revision

## How Sure

**Confirmed**:
A figure the second reader reads with the same digits, on the same line and page.
_Avoid_: verified, validated, double-checked

**Proven**:
A figure that is confirmed, whose totals agree, and whose year is settled by a neighbour report or by the printed change. The confidence score is the share of figures that are proven.
_Avoid_: correct, accurate, certain

**Confidence**:
The share of a report's figures that are proven, as a whole percentage rounded down. It summarises checks; it is not a probability that the figures are right.
_Avoid_: accuracy, probability, quality score

**Blocking**:
A finding that holds a figure's sign-off until a person acts. Blocking and proven answer different questions, so a figure can be unproven without being blocked.
_Avoid_: failing, invalid

**Corroborated**:
A figure two COA reports print as the same amount, for the same line and fiscal year, to the centavo.
_Avoid_: confirmed, matched

**Verified**:
A figure that has been signed off. Only verified figures are shown publicly. Each one records how it was checked: by a **person** against the report, **corroborated** by two reports, or **automatic** (only the parser's checks passed, as for the newest year and the 26-10-28 batch).
_Avoid_: approved, checked, reviewed, correct

**Accuracy**:
How often the parser's figures equal what a person reads on the page, measured against an answer key. It is never measured against the parser's own output.
_Avoid_: confidence, parity

**Answer key**:
Printed cells a named person read off the page, with the date, that accuracy is measured against. The parser's output and corroboration are never answers.
_Avoid_: expected output, golden file

## Scenarios

- A figure placed by position is confirmed but never proven, and it is held from automatic sign-off, so it becomes verified only when a person signs it off.
- A restated figure is corroborated only when the next report prints the later amount again.
- A held row can carry a hint. The hint helps the reviewer read the page; it is never stored as a figure.
- A report can score full confidence while a figure on it is still pending: confidence describes the parser's checks, verification describes a decision.
