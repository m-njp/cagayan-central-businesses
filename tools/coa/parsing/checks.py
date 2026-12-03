"""Checks inside one report (the balance sheet balances, Net Income adds up, the printed change column agrees) and
across reports, with the only repairs the parser makes, each proven by a neighbouring report."""

from dataclasses import replace
from decimal import Decimal
from typing import Any

from parsing.models import Figure, Finding, TableRow, finding, findingRow
from parsing.reader import formatPeso, parseAmount
from parsing.settings import AUTO_LIMIT, CHANGE_FACTOR, CHANGE_FLOOR
from parsing.table import Alias, CatalogLine, lineLabel, matchLabel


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
        return minorDifference("position.assets", description, difference, page, year)
    return finding("balance_mismatch", description, lineCode="position.assets", page=page, fiscalYear=year)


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
        return minorDifference("performance.net_income", description, gap, page, year)
    return finding("net_income_mismatch", description, lineCode="performance.net_income", page=page, fiscalYear=year)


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
        return minorDifference(code, description, current - prior - stated, page, reportYear)
    # Some reports print prior minus current; the stored values are unaffected.
    if abs(current - prior + stated) <= AUTO_LIMIT:
        return finding(
            "change_sign_reversed",
            f"{lineLabel(code)}: the Increase (Decrease) column shows {formatPeso(stated)}, which is the "
            f"{reportYear - 1} amount less the {reportYear} amount rather than the reverse.",
            lineCode=code,
            page=page,
            fiscalYear=reportYear,
        )
    return finding("change_mismatch", description, lineCode=code, page=page, fiscalYear=reportYear)


def minorDifference(code: str, description: str, difference: Decimal, page: int | None, year: int) -> Finding:
    return finding(
        "minor_difference",
        f"{description} The difference of {formatPeso(difference)} is within {formatPeso(AUTO_LIMIT)}, so it is shown "
        "for review but does not hold sign-off.",
        lineCode=code,
        page=page,
        fiscalYear=year,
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
        if row.status == "withheld" and row.tokens and row.printedYears == [reportYear - 1, reportYear - 2]:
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
                    )
                )
    return findings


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
