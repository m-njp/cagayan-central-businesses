"""Checks inside one report and across reports, and the repairs neighbouring reports prove."""

from decimal import Decimal

import pytest

from parsing.checks import (
    checkReportArithmetic,
    checkRestatements,
    crossGovernmentDuplicates,
    implausibleChanges,
    mislabelledYears,
    swapYears,
)
from parsing.models import Figure
from parsing.report import readExecutiveSummary
from parsing.settings import SUMMARIES
from parsing.table import defaultCatalog

CATALOG, ALIASES = defaultCatalog()


def parse(year: int, folder: str):
    path = next((SUMMARIES / str(year) / folder).glob("*.pdf"))
    return readExecutiveSummary(path, year, CATALOG, ALIASES)


def testBalanceAndNetIncomeHoldForACleanReport():
    result = parse(2024, "Tuguegarao-City")

    findings = checkReportArithmetic(result.figures, result.printedChanges, 2024)
    assert [item for item in findings if item.severity == "error"] == []


def testFlagsSourceNetIncomeThatDoesNotAddUp():
    result = parse(2025, "Rizal")

    findings = checkReportArithmetic(result.figures, result.printedChanges, 2025)
    assert "net_income_mismatch" in {item.kind for item in findings}


def testReversedChangeColumnIsOnlyInformational():
    result = parse(2021, "Abulug")
    findings = checkReportArithmetic(result.figures, result.printedChanges, 2021)

    assert {item.kind for item in findings} == {"change_sign_reversed"}
    assert {item.severity for item in findings} == {"info"}


def testEveryDifferenceIsFlaggedAndOnlyThoseOverOnePesoHoldSignOff():
    def position(assets, liabilities, equity):
        return [
            Figure("position.assets", 2025, Decimal(assets), None, "Assets", 1),
            Figure("position.liabilities", 2025, Decimal(liabilities), None, "Liabilities", 1),
            Figure("position.equity", 2025, Decimal(equity), None, "Government Equity", 1),
        ]

    balanced = checkReportArithmetic(position("100.00", "60.00", "40.00"), {}, 2025)
    centavos = checkReportArithmetic(position("100.32", "60.00", "40.00"), {}, 2025)
    pesos = checkReportArithmetic(position("105.00", "60.00", "40.00"), {}, 2025)

    assert balanced == []
    assert [(item.kind, item.severity) for item in centavos] == [("minor_difference", "warning")]
    assert "₱0.32" in centavos[0].message and "₱100.32" in centavos[0].message
    assert [(item.kind, item.severity) for item in pesos] == [("balance_mismatch", "error")]


def row(town, code, year, value, reported=None, kind="annex_workbook"):
    return {
        "psgc_code": town[:3],
        "town": town,
        "reported_in_year": str(reported or year),
        "document_kind": kind,
        "fiscal_year": str(year),
        "line_code": code,
        "value": value,
        "location": "B1!F14",
        "document_sha256": "0" * 64,
    }


def testTheSameAmountUnderTwoGovernmentsHoldsBothForAReviewer():
    rows = [
        row("Enrile", "local.permit_fees", 2018, "2540951.56", reported=2019),
        row("Solana", "local.permit_fees", 2018, "2540951.56"),
        row("Enrile", "local.permit_fees", 2017, "661015.00", reported=2018),
        row("Enrile", "local.permit_fees", 2017, "661015.00"),
    ]

    issues = crossGovernmentDuplicates(rows)

    # The same government repeating its own amount in a later report is the normal prior-year column, not a duplicate.
    assert sorted((issue["town"], issue["kind"], issue["severity"]) for issue in issues) == [
        ("Enrile", "duplicate_across_governments", "error"),
        ("Solana", "duplicate_across_governments", "error"),
    ]
    assert "also recorded for Solana" in next(issue["message"] for issue in issues if issue["town"] == "Enrile")
    assert {issue["location"] for issue in issues} == {"B1!F14"}


def testAZeroAmountIsNeverADuplicate():
    rows = [
        row("Enrile", "local.market_operations", 2018, "0.00"),
        row("Solana", "local.market_operations", 2018, "0.00"),
    ]
    assert crossGovernmentDuplicates(rows) == []


def testAChangeOfMoreThanThreeTimesIsHeldButSmallLinesAndOrdinaryChangesAreNot():
    rows = [
        row("Aparri", "revenue.tax", 2024, "40000000.00"),
        row("Aparri", "revenue.tax", 2023, "10000000.00", reported=2024),
        row("Iguig", "revenue.tax", 2024, "12000000.00"),
        row("Iguig", "revenue.tax", 2023, "10000000.00", reported=2024),
        row("Piat", "local.market_operations", 2024, "90000.00"),
        row("Piat", "local.market_operations", 2023, "10000.00", reported=2024),
    ]

    issues = implausibleChanges(rows)

    assert [(issue["town"], issue["kind"], issue["severity"]) for issue in issues] == [
        ("Aparri", "implausible_change", "warning")
    ]


def testTheYearBeforeComesFromThePreviousReportWhenThisReportHasNoPriorColumn():
    rows = [row("Aparri", "revenue.tax", 2024, "1500000.00"), row("Aparri", "revenue.tax", 2023, "9000000.00")]

    assert [issue["town"] for issue in implausibleChanges(rows)] == ["Aparri"]


def testFlagsSwappedColumnsAgainstThePreviousReport():
    reports = {2023: parse(2023, "Gattaran").figures, 2024: parse(2024, "Gattaran").figures}

    swapped = {item.lineCode for item in checkRestatements(reports)[2024] if item.kind == "repeats_previous_year"}

    assert {"position.assets", "performance.revenue", "performance.expenses"} <= swapped


def testReadsMislabelledColumnHeadersInPrintedOrder():
    # Gattaran 2024 heads its columns "2024 2023" but prints 2023 first; values read from page 2 by hand.
    earlier, result = parse(2023, "Gattaran").figures, parse(2024, "Gattaran")
    assert mislabelledYears(result.figures, result.printedChanges, earlier, 2024)

    found = {(figure.lineCode, figure.fiscalYear): figure.value for figure in swapYears(result.figures, 2024)}

    assert found[("performance.revenue", 2024)] == Decimal("401727932.51")
    assert found[("performance.expenses", 2024)] == Decimal("408270884.16")
    assert found[("performance.revenue", 2023)] == Decimal("382786319.24")


@pytest.mark.parametrize(("year", "town"), [(2021, "Abulug"), (2024, "Tuguegarao-City"), (2025, "Gattaran")])
def testCorrectlyLabelledColumnsAreNeverSwapped(year, town):
    result = parse(year, town)

    assert not mislabelledYears(result.figures, result.printedChanges, parse(year - 1, town).figures, year)
