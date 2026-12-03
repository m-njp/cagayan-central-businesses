"""Checks inside one report (the balance sheet balances, Net Income adds up, the printed change column agrees) and
across reports, with the only repairs the parser makes, each proven by a neighbouring report."""

from dataclasses import replace
from decimal import Decimal
from typing import Any

from parsing.models import Figure, Finding, TableRow, finding, findingRow
from parsing.reader import formatPeso, parseAmount
from parsing.settings import AUTO_LIMIT, CHANGE_FACTOR, CHANGE_FLOOR
from parsing.table import CORE, Alias, CatalogLine, lineLabel, matchLabel

# Lines a report never prints below zero; Government Equity and Net Income can be negative.
NON_NEGATIVE = ("position.assets", "position.liabilities", "performance.revenue", "performance.expenses")
BUDGET_PERIODS = ("current", "continuing")


def checkReportArithmetic(figures: list[Figure], printedChanges: dict[str, Decimal], reportYear: int) -> list[Finding]:
    """Flag source arithmetic for the reviewer without changing the printed amounts."""
    value = {(figure.lineCode, figure.fiscalYear): figure.value for figure in figures}
    pages = {(figure.lineCode, figure.fiscalYear): figure.page for figure in figures}
    findings: list[Finding] = []
    for year in sorted({figure.fiscalYear for figure in figures}):
        if balance := checkBalance(value, year, pages.get(("position.assets", year))):
            findings.append(balance)
        if netIncome := checkNetIncome(value, year, pages.get(("performance.net_income", year))):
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


def checkNetIncome(value: dict[tuple[str, int], Decimal], year: int, page: int | None) -> Finding | None:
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
        provesPrior = value is not None and earlier.get(code) == value
        provesCurrent = value is not None and later.get(code) == value
        if provesPrior == provesCurrent:
            continue
        row = next(row for row in rows if row.lineCode == code and len(row.tokens) == 1)
        match = matchLabel(row.label, catalog, aliases)
        year, blankYear = (reportYear - 1, reportYear) if provesPrior else (reportYear, reportYear - 1)
        proof = (
            f"The {reportYear - 1} report shows the same amount for {reportYear - 1}"
            if provesPrior
            else f"The {reportYear + 1} report shows the same amount for {reportYear} in its prior-year column"
        )
        placed.append(Figure(code, year, value, match.variant if match else None, row.label, row.page))
        findings = [item for item in findings if not (item.kind == "blank_cell" and item.lineCode == code)]
        findings += [
            finding(
                "blank_cell_placed",
                f"{lineLabel(code)}: the row prints one amount, {formatPeso(value)}, and leaves the other year's cell "
                f"blank. {proof}, so it was assigned to {year}. Confirm against the page.",
                lineCode=code,
                page=row.page,
                fiscalYear=year,
                printed=value,
            ),
            finding(
                "value_not_reported",
                f"{lineLabel(code)} for {blankYear} is printed blank. It is recorded as not reported, not as zero.",
                lineCode=code,
                page=row.page,
                fiscalYear=blankYear,
            ),
        ]
    return placed, findings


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


def implausibleChanges(rows: list[dict[str, Any]]) -> list[dict[str, Any]]:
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


def _rowFinding(row: dict[str, Any], kind: str, message: str) -> dict[str, Any]:
    """A finding about one extracted row, as an issues/ CSV row citing that row's place."""
    item = finding(kind, message, lineCode=row["line_code"], fiscalYear=row["fiscal_year"])
    return findingRow(row, item, location=row["location"])
