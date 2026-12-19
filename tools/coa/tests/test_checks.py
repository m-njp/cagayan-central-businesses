"""Checks inside one report and across reports, and the repairs neighbouring reports prove."""

from decimal import Decimal

import pytest

from parsing import reader
from parsing.checks import (
    checkReportArithmetic,
    checkRestatements,
    checkYearOrder,
    confidenceScore,
    crossGovernmentDuplicates,
    implausibleChanges,
    mislabelledYears,
    placeBlankCells,
    swapYears,
    unexplainedCells,
    yearEvidence,
)
from parsing.models import Figure, YearEvidence, finding
from parsing.report import readExecutiveSummary
from parsing.settings import FINANCES, SUMMARIES, readCsv
from parsing.table import defaultCatalog

CATALOG, ALIASES = defaultCatalog()


def parse(year: int, folder: str):
    path = next((SUMMARIES / str(year) / folder).glob("*.pdf"))
    return readExecutiveSummary(path, year, CATALOG, ALIASES)


@pytest.fixture
def textOnly(monkeypatch):
    """The text readers alone: no word positions, so a lone amount stays a blank cell for the neighbour rules."""

    def unreadable(path, pageNumber):
        raise OSError("word positions are not read in this test")

    monkeypatch.setattr(reader, "readWords", unreadable)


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


def figure(code, year, value, variant=None):
    return Figure(code, year, Decimal(value), variant, code, 1)


def testBalanceFindingCarriesPrintedExpectedAndDifference():
    figures = [
        figure("position.assets", 2020, "1000.00"),
        figure("position.liabilities", 2020, "300.00"),
        figure("position.equity", 2020, "600.00"),
    ]

    balance = next(item for item in checkReportArithmetic(figures, {}, 2020) if item.kind == "balance_mismatch")
    assert (balance.printed, balance.expected, balance.difference) == (Decimal("1000"), Decimal("900"), Decimal("100"))


def testNetIncomeDifferenceIsPrintedLessExpected():
    figures = [
        figure("performance.revenue", 2020, "500.00"),
        figure("performance.expenses", 2020, "300.00"),
        figure("performance.net_income", 2020, "150.00"),
    ]

    gap = next(item for item in checkReportArithmetic(figures, {}, 2020) if item.kind == "net_income_mismatch")
    assert (gap.printed, gap.expected, gap.difference) == (Decimal("150"), Decimal("200"), Decimal("-50"))


@pytest.mark.parametrize(
    ("code", "flagged"),
    [
        ("position.assets", True),
        ("performance.expenses", True),
        ("budget.obligations_current", True),
        ("position.equity", False),
        ("performance.net_income", False),
    ],
)
def testFlagsNegativeAmountsOnlyOnLinesThatAreNeverNegative(code, flagged):
    findings = checkReportArithmetic([figure(code, 2020, "-5.00")], {}, 2020)

    assert ("unexpected_negative" in {item.kind for item in findings}) == flagged


def testFlagsObligationsAboveAllotmentsAndAllotmentsAboveAppropriations():
    figures = [
        figure("budget.appropriations_current", 2020, "100.00"),
        figure("budget.allotments_current", 2020, "120.00"),
        figure("budget.obligations_current", 2020, "130.00"),
    ]

    findings = [item for item in checkReportArithmetic(figures, {}, 2020) if item.kind == "budget_order_mismatch"]
    assert {(item.lineCode, item.difference) for item in findings} == {
        ("budget.obligations_current", Decimal("10")),
        ("budget.allotments_current", Decimal("20")),
    }


def testAppropriationsWithoutAStatedPeriodAreNotCompared():
    figures = [
        figure("budget.appropriations_current", 2020, "100.00", "unspecified_period"),
        figure("budget.allotments_current", 2020, "120.00"),
    ]

    assert "budget_order_mismatch" not in {item.kind for item in checkReportArithmetic(figures, {}, 2020)}


def testPreviousReportPlacesABlankCellInThePriorYear(textOnly):
    result, previous = parse(2018, "Gonzaga"), parse(2017, "Gonzaga")

    placed, findings = placeBlankCells(result.rows, result.findings, previous.figures, [], 2018, CATALOG, ALIASES)

    assert ("budget.allotments_continuing", 2017, Decimal("34672230.07")) in {
        (item.lineCode, item.fiscalYear, item.value) for item in placed
    }
    kinds = {(item.kind, item.lineCode, item.fiscalYear) for item in findings}
    assert ("blank_cell_placed", "budget.allotments_continuing", 2017) in kinds
    assert ("value_not_reported", "budget.allotments_continuing", 2018) in kinds
    assert not any(item.kind == "blank_cell" and item.lineCode == "budget.allotments_continuing" for item in findings)


def testNextReportPlacesABlankCellInTheReportYear(textOnly):
    result, following = parse(2019, "Gonzaga"), parse(2020, "Gonzaga")

    placed, _ = placeBlankCells(result.rows, result.findings, [], following.figures, 2019, CATALOG, ALIASES)

    assert ("budget.obligations_continuing", 2019, Decimal("12563398.09")) in {
        (item.lineCode, item.fiscalYear, item.value) for item in placed
    }


def testBlankCellStaysHeldWithoutProofOrWithProofForBothYears(textOnly):
    result = parse(2018, "Gonzaga")
    lone = Decimal("34672230.07")
    both = [figure("budget.allotments_continuing", 2017, lone), figure("budget.allotments_continuing", 2018, lone)]

    for previous, following in (([], []), (both, both)):
        placed, findings = placeBlankCells(result.rows, result.findings, previous, following, 2018, CATALOG, ALIASES)
        assert not any(item.lineCode == "budget.allotments_continuing" for item in placed)
        assert any(item.kind == "blank_cell" and item.lineCode == "budget.allotments_continuing" for item in findings)


def testAMissingCoreCellWithoutAFindingIsUnexplained():
    figures = [
        figure(code, year, "1.00")
        for code in (
            "position.assets",
            "position.liabilities",
            "position.equity",
            "performance.revenue",
            "performance.expenses",
        )
        for year in (2020, 2019)
    ]
    figures = [item for item in figures if (item.lineCode, item.fiscalYear) != ("position.equity", 2019)]

    unexplained = unexplainedCells(figures, [], 2020)
    assert [(item.lineCode, item.fiscalYear) for item in unexplained] == [("position.equity", 2019)]
    named = finding("value_not_reported", "Printed as a dash.", lineCode="position.equity", fiscalYear=2019)
    assert unexplainedCells(figures, [named], 2020) == []
    assert unexplainedCells([], [finding("no_text_layer", "Scanned.")], 2020) == []


def testEveryCoreCellInTheCommittedExtractionIsReadOrExplained():
    unexplained = [
        row
        for path in (FINANCES / "issues").glob("*.csv")
        for row in readCsv(path)
        if row["kind"] == "cell_unexplained"
    ]

    assert unexplained == []


PROVEN = YearEvidence(byNeighbour=True, reversed=False)
UNPROVEN = YearEvidence(byNeighbour=False, reversed=False)
CORE_LINES = (
    "position.assets",
    "position.liabilities",
    "position.equity",
    "performance.revenue",
    "performance.expenses",
)


def coreFigures(year=2020):
    return [figure(code, fiscalYear, "100.00") for code in CORE_LINES for fiscalYear in (year, year - 1)]


def testGattaranSwapIsUnprovenAloneAndProvenByThePreviousReport():
    result, earlier = parse(2024, "Gattaran"), parse(2023, "Gattaran")

    alone = yearEvidence(result.figures, result.printedChanges, [], [], 2024)
    assert alone == YearEvidence(byNeighbour=False, reversed=True)
    assert checkYearOrder(alone, 2024).kind == "year_order_unproven"
    repaired = swapYears(result.figures, 2024)
    assert yearEvidence(repaired, result.printedChanges, earlier.figures, [], 2024).byNeighbour


def testAbulugReversedChangeIsSettledByEitherNeighbour():
    result = parse(2021, "Abulug")

    for previous, following in ((parse(2020, "Abulug").figures, []), ([], parse(2022, "Abulug").figures)):
        evidence = yearEvidence(result.figures, result.printedChanges, previous, following, 2021)
        assert evidence == YearEvidence(byNeighbour=True, reversed=True)
        assert checkYearOrder(evidence, 2021) is None


def testOneReversedLineDoesNotHoldTheYears():
    figures = [
        figure("performance.revenue", 2020, "150.00"),
        figure("performance.revenue", 2019, "100.00"),
        figure("performance.expenses", 2020, "90.00"),
        figure("performance.expenses", 2019, "80.00"),
    ]
    changes = {"performance.revenue": Decimal("-50.00"), "performance.expenses": Decimal("10.00")}

    assert yearEvidence(figures, changes, [], [], 2020).reversed is False


def testEveryFigureProvenScoresOneHundred():
    assert confidenceScore(coreFigures(), [], {}, PROVEN, 2020) == 100


def testAPrintedChangeInTheNormalDirectionProvesItsLineYears():
    figures = [figure("performance.revenue", 2020, "150.00"), figure("performance.revenue", 2019, "100.00")]
    changes = {"performance.revenue": Decimal("50.00")}

    # 2 proven of 2 figures plus 8 core cells not read.
    assert confidenceScore(figures, [], changes, UNPROVEN, 2020) == 20
    assert confidenceScore(figures, [], {}, UNPROVEN, 2020) == 0


def testABalanceFindingUnprovesEveryLineOfThatYearOnly():
    found = finding("balance_mismatch", "Off.", lineCode="position.assets", fiscalYear=2020)

    assert confidenceScore(coreFigures(), [found], {}, PROVEN, 2020) == 70


def testAChangeFindingUnprovesBothYearsOfItsLine():
    found = finding("change_mismatch", "Off.", lineCode="performance.revenue", fiscalYear=2020)

    assert confidenceScore(coreFigures(), [found], {}, PROVEN, 2020) == 80


def testInfoFindingsAndDocumentWarningsLeaveFiguresProven():
    findings = [
        finding("restated", "Restated.", lineCode="position.assets", fiscalYear=2019),
        finding("read_with_fallback_engine", "Read by the second reader."),
    ]

    assert confidenceScore(coreFigures(), findings, {}, PROVEN, 2020) == 100


def testAMissingCoreCellCountsAsUnprovenAndAReportYearIsRequired():
    figures = [item for item in coreFigures() if (item.lineCode, item.fiscalYear) != ("position.equity", 2020)]

    assert confidenceScore(figures, [], {}, PROVEN, 2020) == 90
    # Read as the 2021 report, all five 2021 cells are missing too: 9 proven of 15.
    assert confidenceScore(figures, [], {}, PROVEN, 2021) == 60


def testADocumentWideErrorOrNoFiguresScoresZero():
    unproven = finding("year_order_unproven", "Held.")

    assert confidenceScore(coreFigures(), [unproven], {}, PROVEN, 2020) == 0
    assert confidenceScore([], [], {}, PROVEN, 2020) == 0
