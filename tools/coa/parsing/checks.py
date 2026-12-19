"""Checks inside one report (the balance sheet balances, Net Income adds up, the printed change column agrees) and
across reports, with the only repairs the parser makes, each proven by a neighbouring report."""

import re
from collections import Counter
from dataclasses import dataclass, replace
from decimal import Decimal
from typing import Any

from parsing.models import Figure, Finding, ParseResult, TableRow, YearEvidence, finding, findingRow
from parsing.reader import formatPeso, parseAmount
from parsing.settings import AUTO_LIMIT, CHANGE_FACTOR, CHANGE_FLOOR
from parsing.table import AMOUNT_START, CORE, Alias, CatalogLine, defaultCatalog, lineLabel, matchLabel

# Lines a report never prints below zero; Government Equity and Net Income can be negative.
NON_NEGATIVE = ("position.assets", "position.liabilities", "performance.revenue", "performance.expenses")
BUDGET_PERIODS = ("current", "continuing")
# The lines whose column order a neighbouring report can prove, as mislabelledYears() does.
YEAR_LINES = ("performance.revenue", "performance.expenses")
SUBSIDY_VARIANTS = ("includes_subsidy_from_other_funds", "includes_subsidy_to_other_funds")


@dataclass
class NeighbourCheck:
    """A report after the checks its neighbouring reports allow: its figures with any placed blank cells, every
    finding, and what settles its column years."""

    figures: list[Figure]
    findings: list[Finding]
    evidence: YearEvidence


@dataclass(frozen=True)
class RowFinding:
    """A finding about one extracted row (cross-government and implausible-change checks)."""

    row: dict[str, Any]
    finding: Finding


def storableFigures(figures: list[Figure], catalog: dict[str, CatalogLine]) -> list[Figure]:
    """Lines in the "checks" group are read for the arithmetic and section boundaries, never written."""
    return [figure for figure in figures if catalog[figure.lineCode].group != "checks"]


def repairWithPreviousReport(result: ParseResult, earlier: list[Figure], year: int) -> list[Finding]:
    """The two repairs the previous report can prove: swapped column years and a stale budget heading."""
    catalog, aliases = defaultCatalog()
    findings = []
    if mislabelledYears(result.figures, result.printedChanges, earlier, year):
        result.figures = swapYears(result.figures, year)
        # A finding read under the same headings names the same wrong year, and sign-off matches findings to
        # figures by year: a placed figure must keep its read_by_position.
        other = {year: year - 1, year - 1: year}
        result.findings = [
            replace(item, fiscalYear=other.get(item.fiscalYear, item.fiscalYear)) for item in result.findings
        ]
        findings.append(
            finding(
                "header_years_swapped",
                f"The columns are headed {year} and {year - 1}, but the {year - 1} report and the Increase (Decrease) "
                f"column show the amounts are printed in the order {year - 1} and {year}. The amounts were assigned to the "
                "years those reports confirm.",
            )
        )
    if restored := staleHeaderFigures(result.rows, earlier, year, catalog, aliases):
        result.figures += restored
        result.findings = [item for item in result.findings if item.kind != "header_year_context_changed"]
        findings.append(
            finding(
                "header_years_stale",
                f"Some rows are headed {year - 1} and {year - 2}, which does not match the {year} report. The {year - 1} "
                f"report shows the same amounts for {year - 1} in the second column, so the amounts were assigned to "
                f"{year} and {year - 1}. Confirm against the page.",
            )
        )
    return findings


def checkWithNeighbours(
    result: ParseResult,
    findings: list[Finding],
    previous: list[Figure],
    following: list[Figure],
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> NeighbourCheck:
    """The checks batch extraction and an upload share once the previous report's repairs are made: blank cells a
    neighbour places, the column order a neighbour settles, the report's own arithmetic and every core cell explained."""
    placed, findings = placeBlankCells(result.rows, findings, previous, following, reportYear, catalog, aliases)
    # After the neighbour placements, so a row a contradiction holds again is not placed by a neighbour after all.
    figures, findings = reconcilePositions(
        result.figures + placed, findings, result.rows, previous, following, reportYear
    )
    evidence = yearEvidence(figures, result.printedChanges, previous, following, reportYear)
    if order := checkYearOrder(evidence, reportYear):
        findings.append(order)
    findings += checkReportArithmetic(figures, result.printedChanges, reportYear)
    findings = reviewerHints(figures, findings, result.rows, reportYear)
    findings += unexplainedCells(figures, findings, reportYear)
    return NeighbourCheck(figures, findings, evidence)


def checkReport(
    result: ParseResult,
    findings: list[Finding],
    previous: list[Figure],
    following: list[Figure],
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> NeighbourCheck:
    """The one check order batch extraction and an upload share after the previous report's repairs: the neighbour
    checks, then this report's prior-year column against the previous report's own figures."""
    checked = checkWithNeighbours(result, findings, previous, following, reportYear, catalog, aliases)
    restated = checkRestatements({reportYear - 1: previous, reportYear: checked.figures}).get(reportYear, [])
    return NeighbourCheck(checked.figures, checked.findings + restated, checked.evidence)


# A held core line from the other lines of its year: the terms and whether each is added or taken away.
IDENTITIES = {
    "position.assets": (("position.liabilities", 1), ("position.equity", 1)),
    "position.liabilities": (("position.assets", 1), ("position.equity", -1)),
    "position.equity": (("position.assets", 1), ("position.liabilities", -1)),
    "performance.revenue": (("performance.expenses", 1), ("performance.net_income", 1)),
    "performance.expenses": (("performance.revenue", 1), ("performance.net_income", -1)),
}
HINT_KINDS = ("malformed_amount", "incomplete_row", "line_not_found")
# A year whose totals already disagree cannot vouch for a missing line.
DOUBTED_KINDS = ("balance_mismatch", "net_income_mismatch", "engine_disagreement")


def reviewerHints(
    figures: list[Figure], findings: list[Finding], rows: list[TableRow], reportYear: int
) -> list[Finding]:
    """Give the reviewer of a held core row the amount the report's own arithmetic implies, never a figure.

    A year's amount is implied when exactly one line of an identity is missing and every other term is a figure no
    finding doubts (Baggao 2014 misprints Government Equity, which is Assets less Liabilities), or when the held row
    prints its other year and its change cleanly (Tuao 2014 misprints Income as 118,321.925.45 beside
    101,019,566.04 and an increase of 17,302,359.41). Where both apply they must agree, and a held row's print must
    carry the hinted digits. The finding gets the amount in expected and one sentence; the row stays held."""
    value = {(figure.lineCode, figure.fiscalYear): figure.value for figure in figures}
    # A report held as a whole (unproven year order, unconfirmed digits, missing headings) vouches for nothing.
    if any(item.severity == "error" and not item.lineCode for item in findings):
        return findings
    doubted = {(item.lineCode, item.fiscalYear) for item in findings if item.kind in DOUBTED_KINDS}
    doubtedYears = {item.fiscalYear for item in findings if item.kind in DOUBTED_KINDS[:2]}
    hinted: set[str] = set()
    result = []
    for item in findings:
        code = item.lineCode
        if item.kind not in HINT_KINDS or code not in IDENTITIES or code in hinted:
            result.append(item)
            continue
        printed = [_printedAmounts(row.raw) for row in rows if row.lineCode == code and row.status == "withheld"]
        hints = {}
        for year in (reportYear, reportYear - 1):
            if (code, year) in value or year in doubtedYears:
                continue
            implied = {_fromIdentity(code, year, value, doubted), _fromChange(code, year, rows, reportYear)} - {None}
            if len(implied) != 1:
                continue
            amount = implied.pop()
            # A held row's print must carry the same digits as one printed amount, misprinted or not: Santa Teresita
            # 2014 balances to 28,307,801.35 but prints 28,352,801.35, so it gets no hint for that year. A line not
            # found at all has no print to compare, and the reviewer reads the page either way.
            if printed and not any(_digits(f"{abs(amount):.2f}") in amounts for amounts in printed):
                continue
            hints[year] = amount
        if not hints:
            result.append(item)
            continue
        hinted.add(code)
        amounts = " and ".join(f"{formatPeso(amount)} for {year}" for year, amount in hints.items())
        result.append(
            replace(
                item,
                message=f"{item.message} If the report's own arithmetic holds, {lineLabel(code)} is {amounts}; read it "
                "from the page to confirm.",
                expected=hints.get(reportYear, hints.get(reportYear - 1)),
            )
        )
    return result


def _digits(text: str) -> str:
    return re.sub(r"\D", "", text)


def _printedAmounts(raw: str) -> set[str]:
    """The digits of each printed word and of each two neighbouring words, so an amount a stray space splits
    (Baggao 2014 prints "391, 545,748.61") still counts as one, and no amount matches inside a longer one."""
    parts = [_digits(part) for part in raw.split()]
    return {*parts, *(first + second for first, second in zip(parts, parts[1:], strict=False))} - {""}


def _fromIdentity(
    code: str, year: int, value: dict[tuple[str, int], Decimal], doubted: set[tuple[str, int | None]]
) -> Decimal | None:
    terms = IDENTITIES[code]
    if any((term, year) not in value or (term, year) in doubted or (term, None) in doubted for term, _ in terms):
        return None
    return sum((sign * value[(term, year)] for term, sign in terms), Decimal(0))


def _fromChange(code: str, year: int, rows: list[TableRow], reportYear: int) -> Decimal | None:
    """Current less prior equals the printed change: the held row's two other cells must parse cleanly, and the page's
    clean rows must all be headed with the report year first, so the cells' order is known."""
    held = [row for row in rows if row.lineCode == code and row.status == "withheld" and row.engine]
    if len({row.engine for row in held}) != len(held) or not held:
        return None
    row = held[0]
    headings = {
        tuple(other.printedYears or ())
        for other in rows
        if other.engine == row.engine and other.status == "candidate" and other.page == row.page
    }
    if headings != {(reportYear, reportYear - 1)}:
        return None
    start = AMOUNT_START.search(row.raw)
    cells = row.raw[start.start() :].split() if start else []
    if len(cells) != 3:
        return None
    parsed = []
    for cell in cells:
        try:
            parsed.append(parseAmount(cell))
        except ValueError:
            parsed.append(None)
    if parsed.count(None) != 1 or parsed[2] is None:
        return None
    current, prior, change = parsed
    if year == reportYear and current is None:
        return prior + change
    if year == reportYear - 1 and prior is None:
        return current - change
    return None


def yearEvidence(
    figures: list[Figure],
    printedChanges: dict[str, Decimal],
    previous: list[Figure],
    following: list[Figure],
    reportYear: int,
) -> YearEvidence:
    value = {(figure.lineCode, figure.fiscalYear): figure.value for figure in figures}
    earlier = {figure.lineCode: figure.value for figure in previous if figure.fiscalYear == reportYear - 1}
    later = {figure.lineCode: figure.value for figure in following if figure.fiscalYear == reportYear}
    byNeighbour, reversedLines = False, 0
    for code in YEAR_LINES:
        current, prior = value.get((code, reportYear)), value.get((code, reportYear - 1))
        if current is None or prior is None or current == prior:
            continue
        if earlier.get(code) == prior or later.get(code) == current:
            byNeighbour = True
        stated = printedChanges.get(code)
        if (
            stated is not None
            and abs(current - prior + stated) <= AUTO_LIMIT
            and abs(current - prior - stated) > AUTO_LIMIT
        ):
            reversedLines += 1
    return YearEvidence(byNeighbour, reversedLines == len(YEAR_LINES))


def checkYearOrder(evidence: YearEvidence, reportYear: int) -> Finding | None:
    """Reversed change columns on Income and Expenses mean either a report that subtracts the other way or swapped
    headings. Only a neighbouring report can tell which, so without one the years of every amount are held."""
    if not evidence.reversed or evidence.byNeighbour:
        return None
    return finding(
        "year_order_unproven",
        f"Income and Expenses show an Increase (Decrease) equal to the {reportYear - 1} amount less the {reportYear} "
        "amount. Either the report computes the change in reverse or its column headings are reversed, and no "
        f"{reportYear - 1} or {reportYear + 1} report on record settles which. The year of every amount is held for a "
        "reviewer; confirm the column order on the page.",
    )


# A finding on a total puts every line of that total in doubt for its year.
TOTAL_GROUPS = {
    "position.assets": ("position.assets", "position.liabilities", "position.equity"),
    "performance.net_income": ("performance.revenue", "performance.expenses", "performance.net_income"),
}
# A change column links both years of its line.
CHANGE_KINDS = ("change_mismatch", "unreadable_change")


def confidenceScore(
    figures: list[Figure],
    findings: list[Finding],
    printedChanges: dict[str, Decimal],
    evidence: YearEvidence,
    reportYear: int,
) -> int:
    """The share of figures proven three ways, as a whole percentage rounded down, so 100 means every figure is.

    Digits and totals: no error or warning names the figure's line and year (a total's finding covers every line of
    that total, and a change-column finding covers both years of its line). Year: a neighbouring report agrees with the
    column order, or the line prints an Increase (Decrease) equal to current less prior. Core cells that were not read
    count as unproven, and a document-wide error proves nothing. Position never proves: a figure placed by position
    is doubted by its own finding, and headings proven by position leave every figure's year to a person, as the
    missing headings did. A score, not a probability of correctness."""
    if not figures or any(
        not item.lineCode and (item.severity == "error" or item.kind == "read_by_position") for item in findings
    ):
        return 0
    doubted: set[tuple[str, int | None]] = set()
    for item in findings:
        if item.severity == "info" or not item.lineCode:
            continue
        bothYears = item.kind in CHANGE_KINDS or (item.kind == "minor_difference" and item.lineCode not in TOTAL_GROUPS)
        year = None if bothYears else item.fiscalYear
        doubted |= {(code, year) for code in TOTAL_GROUPS.get(item.lineCode, (item.lineCode,))}
    value = {(figure.lineCode, figure.fiscalYear): figure.value for figure in figures}

    def yearProven(code: str) -> bool:
        if evidence.byNeighbour:
            return True
        current, prior = value.get((code, reportYear)), value.get((code, reportYear - 1))
        stated = printedChanges.get(code)
        return (
            current is not None
            and prior is not None
            and stated is not None
            and abs(current - prior - stated) <= AUTO_LIMIT
        )

    proven = sum(
        1
        for figure in figures
        if (figure.lineCode, figure.fiscalYear) not in doubted
        and (figure.lineCode, None) not in doubted
        and yearProven(figure.lineCode)
    )
    missing = sum(1 for code in CORE for year in (reportYear, reportYear - 1) if (code, year) not in value)
    return 100 * proven // (len(figures) + missing)


def checkReportArithmetic(figures: list[Figure], printedChanges: dict[str, Decimal], reportYear: int) -> list[Finding]:
    """Flag source arithmetic for the reviewer without changing the printed amounts."""
    value = {(figure.lineCode, figure.fiscalYear): figure.value for figure in figures}
    pages = {(figure.lineCode, figure.fiscalYear): figure.page for figure in figures}
    subsidised = {
        figure.fiscalYear for figure in figures if figure.lineCode in YEAR_LINES and figure.variant in SUBSIDY_VARIANTS
    }
    findings: list[Finding] = []
    for year in sorted({figure.fiscalYear for figure in figures}):
        if balance := checkBalance(value, year, pages.get(("position.assets", year))):
            findings.append(balance)
        if netIncome := checkNetIncome(value, year, pages.get(("performance.net_income", year)), year in subsidised):
            findings.append(netIncome)
    for code, stated in printedChanges.items():
        if change := checkChange(value, code, stated, reportYear, pages.get((code, reportYear))):
            findings.append(change)
    findings += [negative for figure in figures if (negative := checkSign(figure))]
    findings += checkBudgetOrder(figures)
    return findings


def checkSign(figure: Figure) -> Finding | None:
    """A negative amount on a line that is never negative. Both readers already agree on the sign."""
    if figure.value >= 0 or not (figure.lineCode in NON_NEGATIVE or figure.lineCode.startswith("budget.")):
        return None
    return finding(
        "unexpected_negative",
        f"{lineLabel(figure.lineCode)} for {figure.fiscalYear} is printed as {formatPeso(figure.value)}. This line is "
        "not normally negative; confirm the sign against the page.",
        lineCode=figure.lineCode,
        page=figure.page,
        fiscalYear=figure.fiscalYear,
        printed=figure.value,
    )


def checkBudgetOrder(figures: list[Figure]) -> list[Finding]:
    """Obligations are incurred against Allotments, and Allotments are released from Appropriations, so in one period
    Obligations above Allotments, or Allotments above Appropriations, is worth a reviewer's look. Appropriations with
    no stated period are not compared."""
    byLine = {(figure.lineCode, figure.fiscalYear): figure for figure in figures}
    findings = []
    for year in sorted({figure.fiscalYear for figure in figures}):
        for period in BUDGET_PERIODS:
            appropriations, allotments, obligations = (
                byLine.get((f"budget.{name}_{period}", year))
                for name in ("appropriations", "allotments", "obligations")
            )
            if appropriations is not None and appropriations.variant is not None:
                appropriations = None
            for larger, limit in ((obligations, allotments), (allotments, appropriations)):
                if larger is None or limit is None or larger.value <= limit.value:
                    continue
                findings.append(
                    finding(
                        "budget_order_mismatch",
                        f"{year}: {lineLabel(larger.lineCode)} of {formatPeso(larger.value)} exceed "
                        f"{lineLabel(limit.lineCode)} of {formatPeso(limit.value)} by "
                        f"{formatPeso(larger.value - limit.value)}. They are normally no higher; confirm both amounts "
                        "against the page.",
                        lineCode=larger.lineCode,
                        page=larger.page,
                        fiscalYear=year,
                        printed=larger.value,
                        expected=limit.value,
                        difference=larger.value - limit.value,
                    )
                )
    return findings


def checkBalance(value: dict[tuple[str, int], Decimal], year: int, page: int | None) -> Finding | None:
    assets, liabilities, equity = (
        value.get((code, year)) for code in ("position.assets", "position.liabilities", "position.equity")
    )
    if assets is None or liabilities is None or equity is None:
        return None
    difference = assets - (liabilities + equity)
    if difference == 0:
        return None
    description = (
        f"{year}: Total Assets of {formatPeso(assets)} do not equal Total Liabilities plus Government Equity of "
        f"{formatPeso(liabilities + equity)}, a difference of {formatPeso(difference)}. The Statement of Financial "
        "Position should balance."
    )
    if abs(difference) <= AUTO_LIMIT:
        return minorDifference("position.assets", description, difference, page, year, assets, liabilities + equity)
    return finding(
        "balance_mismatch",
        description,
        lineCode="position.assets",
        page=page,
        fiscalYear=year,
        printed=assets,
        expected=liabilities + equity,
        difference=difference,
    )


def checkNetIncome(
    value: dict[tuple[str, int], Decimal], year: int, page: int | None, subsidised: bool = False
) -> Finding | None:
    income, expenses, netIncome = (
        value.get((code, year)) for code in ("performance.revenue", "performance.expenses", "performance.net_income")
    )
    if income is None or expenses is None or netIncome is None or income - expenses == netIncome:
        return None
    description = (
        f"{year}: Income less Expenses is {formatPeso(income - expenses)}, but the report shows Net Income of "
        f"{formatPeso(netIncome)}."
    )
    gap = income - expenses - netIncome
    if abs(gap) <= AUTO_LIMIT:
        return minorDifference("performance.net_income", description, gap, page, year, netIncome, income - expenses)
    if subsidised:
        description += (
            " Income or Expenses here include subsidies between funds, so check the transfers in the Financial "
            "Statements."
        )
    return finding(
        "net_income_mismatch",
        description,
        lineCode="performance.net_income",
        page=page,
        fiscalYear=year,
        printed=netIncome,
        expected=income - expenses,
        difference=netIncome - (income - expenses),
    )


def checkChange(
    value: dict[tuple[str, int], Decimal], code: str, stated: Decimal, reportYear: int, page: int | None
) -> Finding | None:
    current, prior = value.get((code, reportYear)), value.get((code, reportYear - 1))
    if current is None or prior is None or current - prior == stated:
        return None
    description = (
        f"{lineLabel(code)}: the Increase (Decrease) column shows {formatPeso(stated)}, but the {reportYear} amount less "
        f"the {reportYear - 1} amount is {formatPeso(current - prior)}."
    )
    if abs(current - prior - stated) <= AUTO_LIMIT:
        return minorDifference(code, description, current - prior - stated, page, reportYear, stated, current - prior)
    # Some reports print prior minus current; the stored values are unaffected.
    if abs(current - prior + stated) <= AUTO_LIMIT:
        return finding(
            "change_sign_reversed",
            f"{lineLabel(code)}: the Increase (Decrease) column shows {formatPeso(stated)}, which is the "
            f"{reportYear - 1} amount less the {reportYear} amount rather than the reverse.",
            lineCode=code,
            page=page,
            fiscalYear=reportYear,
            printed=stated,
            expected=current - prior,
        )
    return finding(
        "change_mismatch",
        description,
        lineCode=code,
        page=page,
        fiscalYear=reportYear,
        printed=stated,
        expected=current - prior,
        difference=stated - (current - prior),
    )


def minorDifference(
    code: str,
    description: str,
    difference: Decimal,
    page: int | None,
    year: int,
    printed: Decimal,
    expected: Decimal,
) -> Finding:
    """difference is the amount the message states; the structured difference is always printed less expected."""
    return finding(
        "minor_difference",
        f"{description} The difference of {formatPeso(difference)} is within {formatPeso(AUTO_LIMIT)}, so it is shown "
        "for review but does not hold sign-off.",
        lineCode=code,
        page=page,
        fiscalYear=year,
        printed=printed,
        expected=expected,
        difference=printed - expected,
    )


def mislabelledYears(
    figures: list[Figure], printedChanges: dict[str, Decimal], earlier: list[Figure], reportYear: int
) -> bool:
    """Columns headed current then prior but printed prior then current (Gattaran 2024).

    Both proofs must hold for revenue and expenses: the column headed with the report year repeats the
    previous report's own figure to the cent, and the stated change only adds up the other way round.
    """
    value = {(figure.lineCode, figure.fiscalYear): figure.value for figure in figures}
    previous = {figure.lineCode: figure.value for figure in earlier if figure.fiscalYear == reportYear - 1}
    for code in ("performance.revenue", "performance.expenses"):
        headedCurrent, headedPrior = value.get((code, reportYear)), value.get((code, reportYear - 1))
        stated = printedChanges.get(code)
        if headedCurrent is None or headedPrior is None or stated is None or previous.get(code) != headedCurrent:
            return False
        if abs(headedPrior - headedCurrent - stated) > AUTO_LIMIT:
            return False
    return True


def swapYears(figures: list[Figure], reportYear: int) -> list[Figure]:
    other = {reportYear: reportYear - 1, reportYear - 1: reportYear}
    return [replace(figure, fiscalYear=other.get(figure.fiscalYear, figure.fiscalYear)) for figure in figures]


def staleHeaderFigures(
    rows: list[TableRow], earlier: list[Figure], reportYear: int, catalog: dict[str, CatalogLine], aliases: list[Alias]
) -> list[Figure]:
    """Rows withheld under a second header one year behind the table's (Alcala 2021 heads its budget rows "2020 2019").

    They belong to the report's own years only when the previous report proves it: every withheld row it also prints
    has its second column equal to that report's own figure, its first column differs, and at least one row matches.
    """
    previous = {figure.lineCode: figure.value for figure in earlier if figure.fiscalYear == reportYear - 1}
    staleRows: dict[str, TableRow] = {}
    for row in rows:
        if row.status == "withheld" and len(row.tokens) > 1 and row.printedYears == [reportYear - 1, reportYear - 2]:
            staleRows.setdefault(row.lineCode, row)
    figures, proven = [], 0
    for code, row in staleRows.items():
        try:
            amounts = [parseAmount(token) for token in row.tokens[:2]]
        except ValueError:
            return []
        match = matchLabel(row.label, catalog, aliases)
        if len(amounts) < 2 or match is None or match.lineCode != code:
            return []
        if code in previous:
            if amounts[1] != previous[code] or amounts[0] == previous[code]:
                return []
            proven += 1
        figures += [
            Figure(code, year, value, match.variant, row.label, row.page)
            for year, value in zip((reportYear, reportYear - 1), amounts)
            if value is not None
        ]
    return figures if proven else []


def checkRestatements(byReport: dict[int, list[Figure]]) -> dict[int, list[Finding]]:
    """Compare each report's prior-year column with the previous report's current column, per report year."""
    findings: dict[int, list[Finding]] = {}
    for reportYear, figures in byReport.items():
        earlier = {
            figure.lineCode: figure
            for figure in byReport.get(reportYear - 1, [])
            if figure.fiscalYear == reportYear - 1
        }
        for figure in figures:
            before = earlier.get(figure.lineCode)
            if before is None:
                continue
            # A current-year figure equal to last year's own figure usually means swapped column headers.
            # Sector budgets such as Aid to Barangays are often the same fixed amount every year.
            repeats = figure.fiscalYear == reportYear and before.value == figure.value
            if repeats and figure.value != 0 and not figure.lineCode.startswith("sector."):
                findings.setdefault(reportYear, []).append(
                    finding(
                        "repeats_previous_year",
                        f"{lineLabel(figure.lineCode)}: the {reportYear} column shows {formatPeso(figure.value)}, the same "
                        f"amount the {reportYear - 1} report shows for {reportYear - 1}. Either the column headings are "
                        f"reversed or the {reportYear - 1} amount was carried forward; confirm on the page.",
                        lineCode=figure.lineCode,
                        page=figure.page,
                        fiscalYear=figure.fiscalYear,
                    )
                )
            elif figure.fiscalYear == reportYear - 1 and before.value != figure.value:
                findings.setdefault(reportYear, []).append(
                    finding(
                        "restated",
                        f"{lineLabel(figure.lineCode)} for {figure.fiscalYear}: the {reportYear - 1} report shows "
                        f"{formatPeso(before.value)}, while this {reportYear} report shows {formatPeso(figure.value)} in its "
                        f"prior-year column, a difference of {formatPeso(figure.value - before.value)}. The later report "
                        "prevails.",
                        lineCode=figure.lineCode,
                        page=figure.page,
                        fiscalYear=figure.fiscalYear,
                        printed=figure.value,
                        expected=before.value,
                        difference=figure.value - before.value,
                    )
                )
    return findings


def placeBlankCells(
    rows: list[TableRow],
    findings: list[Finding],
    previous: list[Figure],
    following: list[Figure],
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> tuple[list[Figure], list[Finding]]:
    """Place the lone amount of a blank-cell row in the column a neighbouring report proves: the previous report's own
    figure for the year before (Gonzaga 2018), or the next report's prior-year column for this year (Gonzaga 2019).
    When neither or both prove it, the row stays held. Returns the placed figures and the findings with each placed
    blank_cell replaced by the repair and a not-reported finding for the blank year."""
    earlier = {figure.lineCode: figure.value for figure in previous if figure.fiscalYear == reportYear - 1}
    later = {figure.lineCode: figure.value for figure in following if figure.fiscalYear == reportYear}
    held = {item.lineCode for item in findings if item.kind == "blank_cell"}
    lone: dict[str, set[str]] = {}
    for row in rows:
        if row.status == "withheld" and len(row.tokens) == 1 and row.lineCode in held:
            lone.setdefault(row.lineCode, set()).add(row.tokens[0])
    placed: list[Figure] = []
    for code, tokens in lone.items():
        # Both readers must have printed the same single amount.
        value = parseAmount(next(iter(tokens))) if len(tokens) == 1 else None
        year = _neighbourYear(code, value, earlier, later, reportYear) if value is not None else None
        if year is None:
            continue
        row = next(row for row in rows if row.lineCode == code and len(row.tokens) == 1)
        match = matchLabel(row.label, catalog, aliases)
        blankYear = reportYear if year == reportYear - 1 else reportYear - 1
        placed.append(Figure(code, year, value, match.variant if match else None, row.label, row.page))
        findings = [item for item in findings if not (item.kind == "blank_cell" and item.lineCode == code)]
        findings += [
            _blankCellPlaced(code, value, year, reportYear, row.page),
            finding(
                "value_not_reported",
                f"{lineLabel(code)} for {blankYear} is printed blank. It is recorded as not reported, not as zero.",
                lineCode=code,
                page=row.page,
                fiscalYear=blankYear,
            ),
        ]
    return placed, findings


def reconcilePositions(
    figures: list[Figure],
    findings: list[Finding],
    rows: list[TableRow],
    previous: list[Figure],
    following: list[Figure],
    reportYear: int,
) -> tuple[list[Figure], list[Finding]]:
    """Check each lone amount the page's layout placed against the neighbouring reports. A neighbour proving the same
    year is the stronger, independent proof, so its repair replaces the position's (Gonzaga 2018 and 2019, Buguey 2019
    agree both ways). A neighbour proving the other year withdraws the figure and holds the row again. With no proof
    either way, the position stands and a person confirms it."""
    earlier = {figure.lineCode: figure.value for figure in previous if figure.fiscalYear == reportYear - 1}
    later = {figure.lineCode: figure.value for figure in following if figure.fiscalYear == reportYear}
    # A lone amount gets one position finding; a row rebuilt from split text gets one per year and is not reconciled.
    placed = Counter(item.lineCode for item in findings if item.kind == "read_by_position" and item.lineCode)
    lone = {
        row.lineCode for row in rows if row.status == "withheld" and len(row.tokens) == 1 and placed[row.lineCode] == 1
    }
    for item in [item for item in findings if item.kind == "read_by_position" and item.lineCode in lone]:
        code, placedYear, value = item.lineCode, item.fiscalYear, item.printed
        year = _neighbourYear(code, value, earlier, later, reportYear)
        if year is None:
            continue
        if year == placedYear:
            findings = [
                _blankCellPlaced(code, value, year, reportYear, item.page) if other is item else other
                for other in findings
            ]
            continue
        figures = [figure for figure in figures if (figure.lineCode, figure.fiscalYear) != (code, placedYear)]
        findings = [
            other
            for other in findings
            if other is not item and not (other.kind == "value_not_reported" and other.lineCode == code)
        ]
        findings.append(
            finding(
                "blank_cell",
                f"{lineLabel(code)}: only one amount, {formatPeso(value)}, is printed in this row; the other year's cell "
                f"is blank. Its position on the page places it under {placedYear}, but a neighbouring report shows the "
                f"same amount for {year}, so the row is held back for a reviewer.",
                lineCode=code,
                page=item.page,
                printed=value,
            )
        )
    return figures, findings


def _neighbourYear(
    code: str, value: Decimal, earlier: dict[str, Decimal], later: dict[str, Decimal], reportYear: int
) -> int | None:
    """The year a neighbouring report proves for a lone amount, or None when neither or both prove one."""
    provesPrior, provesCurrent = earlier.get(code) == value, later.get(code) == value
    if provesPrior == provesCurrent:
        return None
    return reportYear - 1 if provesPrior else reportYear


def _blankCellPlaced(code: str, value: Decimal, year: int, reportYear: int, page: int | None) -> Finding:
    proof = (
        f"The {reportYear - 1} report shows the same amount for {reportYear - 1}"
        if year == reportYear - 1
        else f"The {reportYear + 1} report shows the same amount for {reportYear} in its prior-year column"
    )
    return finding(
        "blank_cell_placed",
        f"{lineLabel(code)}: the row prints one amount, {formatPeso(value)}, and leaves the other year's cell blank. "
        f"{proof}, so it was assigned to {year}. Confirm against the page.",
        lineCode=code,
        page=page,
        fiscalYear=year,
        printed=value,
    )


def unexplainedCells(figures: list[Figure], findings: list[Finding], reportYear: int) -> list[Finding]:
    """Every core line, for both years of the report, ends as a figure or a finding that names it. A finding without a
    line that holds the whole report back explains every cell."""
    if any(item.severity == "error" and not item.lineCode for item in findings):
        return []
    read = {(figure.lineCode, figure.fiscalYear) for figure in figures}
    named = {(item.lineCode, item.fiscalYear) for item in findings if item.lineCode}
    return [
        finding(
            "cell_unexplained",
            f"{lineLabel(code)} for {year} was neither read nor explained by another finding. Check the page for this "
            "amount.",
            lineCode=code,
            fiscalYear=year,
        )
        for code in CORE
        for year in (reportYear, reportYear - 1)
        if (code, year) not in read and (code, year) not in named and (code, None) not in named
    ]


def crossGovernmentDuplicates(rows: list[dict[str, Any]]) -> list[dict[str, Any]]:
    return [findingRow(item.row, item.finding, location=item.row["location"]) for item in crossGovernmentFindings(rows)]


def implausibleChanges(rows: list[dict[str, Any]]) -> list[dict[str, Any]]:
    return [
        findingRow(item.row, item.finding, location=item.row["location"]) for item in implausibleChangeFindings(rows)
    ]


def crossGovernmentFindings(rows: list[dict[str, Any]]) -> list[RowFinding]:
    """The same non-zero amount for the same line and year under two governments. Two local governments almost never
    print an identical amount to the centavo; when they do, a sheet usually belongs to the other government (Enrile 2019
    Annexes carried Solana's statement). Every such figure is held for a person; neither side is presumed right."""
    groups: dict[tuple, list[dict]] = {}
    for row in rows:
        if Decimal(row["value"]) != 0:
            groups.setdefault((row["line_code"], row["fiscal_year"], row["value"]), []).append(row)
    issues = []
    for (code, year, value), group in groups.items():
        towns = sorted({row["town"] for row in group})
        if len(towns) < 2:
            continue
        for row in group:
            others = ", ".join(town for town in towns if town != row["town"])
            issues.append(
                _rowFinding(
                    row,
                    "duplicate_across_governments",
                    (
                        f"{lineLabel(code)} for {year}: {formatPeso(Decimal(value))} is also recorded for {others}. Two "
                        "governments rarely print the same amount to the centavo, so the sheet may belong to another "
                        "government. Held for a reviewer."
                    ),
                )
            )
    return issues


def implausibleChangeFindings(rows: list[dict[str, Any]]) -> list[RowFinding]:
    """A year's own figure more than three times, or less than a third of, the year before as the same report prints
    it, or as the previous report printed it when this report has no prior-year column. A real change can be this
    large, so it is a warning that holds automatic sign-off, not a correction."""
    byKey = {
        (
            row["psgc_code"],
            row["document_kind"],
            row["line_code"],
            int(row["fiscal_year"]),
            int(row["reported_in_year"]),
        ): row
        for row in rows
    }
    issues = []
    for (psgc, kind, code, year, reported), row in byKey.items():
        if year != reported:
            continue
        before = byKey.get((psgc, kind, code, year - 1, reported)) or byKey.get(
            (psgc, kind, code, year - 1, reported - 1)
        )
        if before is None:
            continue
        current, previous = abs(Decimal(row["value"])), abs(Decimal(before["value"]))
        if max(current, previous) < CHANGE_FLOOR or min(current, previous) == 0:
            continue
        if current > previous * CHANGE_FACTOR or current * CHANGE_FACTOR < previous:
            issues.append(
                _rowFinding(
                    row,
                    "implausible_change",
                    (
                        f"{lineLabel(code)}: {formatPeso(Decimal(row['value']))} for {year} against "
                        f"{formatPeso(Decimal(before['value']))} for {year - 1} ({before['reported_in_year']} report), a change "
                        "of more than three times. Confirm against the source before it is shown."
                    ),
                )
            )
    return issues


def _rowFinding(row: dict[str, Any], kind: str, message: str) -> RowFinding:
    """A finding about one extracted row; its page comes from the row's "page N" location."""
    page = re.fullmatch(r"page ([0-9]+)", row["location"])
    item = finding(
        kind, message, lineCode=row["line_code"], fiscalYear=row["fiscal_year"], page=int(page[1]) if page else None
    )
    return RowFinding(row, item)
