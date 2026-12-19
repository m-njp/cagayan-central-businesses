"""Damage a real page on purpose: every fault must leave the row held, exactly as the text readers left it, and no hint
may come from a doubtful input. Zero false positives is the rule; recovering less is always acceptable."""

from dataclasses import replace
from decimal import Decimal

import pytest

from parsing import geometry, reader
from parsing.checks import (
    checkWithNeighbours,
    confidenceScore,
    reconcilePositions,
    repairWithPreviousReport,
    reviewerHints,
)
from parsing.models import Figure, ParseResult, TableRow, Word, YearEvidence, finding
from parsing.report import PageCache, readExecutiveSummary
from parsing.settings import SUMMARIES
from parsing.table import defaultCatalog

CATALOG, ALIASES = defaultCatalog()
READ_WORDS, READ_BOX = reader.readWords, reader.readBoxText
LONE = "budget.allotments_continuing"


def parseBuguey(monkeypatch, words=None, boxText=None):
    """Buguey 2020 with its page words or the second reader's box text changed by the given functions."""
    if words:
        monkeypatch.setattr(reader, "readWords", lambda path, page: words(READ_WORDS(path, page)))
    if boxText:
        monkeypatch.setattr(reader, "readBoxText", lambda path, page, word: boxText(READ_BOX(path, page, word)))
    path = next((SUMMARIES / "2020" / "Buguey").glob("*.pdf"))
    return readExecutiveSummary(path, 2020, CATALOG, ALIASES)


def heldAsPrinted(result) -> bool:
    return (
        all(figure.lineCode != LONE for figure in result.figures)
        and "blank_cell" in {item.kind for item in result.findings if item.lineCode == LONE}
        and "read_by_position" not in {item.kind for item in result.findings if item.lineCode == LONE}
    )


def moved(text: str, shift: float):
    """Move every word printing `text` sideways by `shift` points."""

    def apply(words):
        return [replace(word, x0=word.x0 + shift, x1=word.x1 + shift) if word.text == text else word for word in words]

    return apply


def testTheUndamagedPageIsPlaced(monkeypatch):
    assert not heldAsPrinted(parseBuguey(monkeypatch))


@pytest.mark.parametrize(
    "fault",
    [
        # Halfway between the 2020 edge (329) and the 2019 edge (410).
        moved("3,717,797.95", -40.5),
        # Onto the Increase (Decrease) column, whose amounts end at 486.
        moved("3,717,797.95", 76),
        # The label is gone, and 3,717,797.95 is printed on two rows: the amount cannot be tied to its row.
        lambda words: [word for word in words if word.text != "Allotments-Continuing"],
        # Only one clean row (Current Obligations) left to learn the columns from.
        lambda words: [
            word
            for word in words
            if not 520 < word.top < 690 or not word.text[:1].isdigit() or word.text == "3,717,797.95"
        ],
        # A clean row strays from its column by 17 points, more than a fifth of the 81 point gap.
        moved("264,160,239.91", 17),
    ],
    ids=["between-columns", "on-change-column", "label-missing", "one-clean-row", "section-shifted"],
)
def testADamagedLayoutLeavesTheRowHeld(monkeypatch, fault):
    assert heldAsPrinted(parseBuguey(monkeypatch, words=fault))


@pytest.mark.parametrize(
    "boxText",
    [lambda text: "", lambda text: text.replace("3,717,797.95", "3,717,797.96"), lambda text: text + " 1,000.00"],
    ids=["second-reader-reads-nothing", "one-digit-differs", "two-amounts-in-the-box"],
)
def testTheSecondReaderMustReadTheSameDigitsInTheBox(monkeypatch, boxText):
    assert heldAsPrinted(parseBuguey(monkeypatch, boxText=boxText))


def testAPlacementThatBreaksTheReportsArithmeticIsRefused(monkeypatch):
    original = readExecutiveSummary.__globals__["confirmDigits"]

    def withSmallAppropriation(result, *arguments, **keywords):
        result = original(result, *arguments, **keywords)
        # Continuing Allotments of 3,717,797.95 would now exceed Continuing Appropriations.
        result.figures.append(Figure("budget.appropriations_continuing", 2019, Decimal("1.00"), None, "", 1))
        return result

    monkeypatch.setitem(readExecutiveSummary.__globals__, "confirmDigits", withSmallAppropriation)

    assert heldAsPrinted(parseBuguey(monkeypatch))


def testSwappedHeadingsDoNotProveTheColumnOrder(monkeypatch):
    def swap(words):
        swapped = {"2017": "2016", "2016": "2017"}
        return [
            replace(word, text=swapped[word.text]) if word.top > 490 and word.text in swapped else word
            for word in words
        ]

    monkeypatch.setattr(reader, "readWords", lambda path, page: swap(READ_WORDS(path, page)))
    result = readExecutiveSummary(next((SUMMARIES / "2017" / "Iguig").glob("*.pdf")), 2017, CATALOG, ALIASES)

    assert "header_years_missing" in {item.kind for item in result.findings}


def testARebuiltLabelThatNamesNoLineIsNotUsed(monkeypatch):
    monkeypatch.setattr(
        reader,
        "readWords",
        lambda path, page: [
            replace(word, text="Remarks") if word.text == "Continuing" else word for word in READ_WORDS(path, page)
        ],
    )
    result = readExecutiveSummary(next((SUMMARIES / "2022" / "Alcala").glob("*.pdf")), 2022, CATALOG, ALIASES)

    assert "incomplete_row" in {item.kind for item in result.findings}
    assert not any(figure.lineCode == "budget.appropriations_continuing" for figure in result.figures)


def balanceSheet(year: int, liabilities: str, equity: str) -> list[Figure]:
    return [
        Figure("position.liabilities", year, Decimal(liabilities), None, "", 1),
        Figure("position.equity", year, Decimal(equity), None, "", 1),
    ]


def heldAssets(raw: str) -> tuple[list, list[TableRow]]:
    held = finding("malformed_amount", "Assets: misprinted.", lineCode="position.assets", page=1)
    return [held], [TableRow(1, "position.assets", "Assets", raw, "withheld", engine="pdfplumber")]


def testAHintFillsAMisprintedCellWithTheDigitsItPrints():
    findings, rows = heldAssets("Assets 1.300.50 900.00 400.50")

    hinted = reviewerHints(balanceSheet(2020, "1000.00", "300.50"), findings, rows, 2020)

    assert hinted[0].expected == Decimal("1300.50")
    assert hinted[0].message.endswith("Assets is ₱1,300.50 for 2020; read it from the page to confirm.")


@pytest.mark.parametrize(
    "doubt",
    [
        finding("engine_disagreement", "Unsure.", lineCode="position.equity", fiscalYear=2020),
        finding("balance_mismatch", "Off.", lineCode="position.assets", fiscalYear=2020),
    ],
    ids=["input-unconfirmed", "year-does-not-balance"],
)
def testNoHintComesFromADoubtfulInput(doubt):
    findings, rows = heldAssets("Assets 1.300.50 900.00 400.50")

    hinted = reviewerHints(balanceSheet(2020, "1000.00", "300.50"), [*findings, doubt], rows, 2020)

    assert hinted[0].expected is None


def testNoHintContradictsTheDigitsTheRowPrints():
    # Santa Teresita 2014: the balance sheet implies 28,307,801.35 but the row prints 28,352,801.35.
    findings, rows = heldAssets("Assets 28,352,801.35 17,530,755,09 (10,822,046.26)")

    hinted = reviewerHints(balanceSheet(2020, "10000000.00", "18307801.35"), findings, rows, 2020)

    assert hinted[0].expected is None
    assert "arithmetic" not in hinted[0].message


def testAReportHeldAsAWholeGetsNoFigureByPosition():
    # Read as Abulug's report, Buguey 2020 names another municipality, so text reading keeps none of its figures.
    path = next((SUMMARIES / "2020" / "Buguey").glob("*.pdf"))

    result = readExecutiveSummary(path, 2020, CATALOG, ALIASES, expectedTown="Abulug")

    assert "municipality_mismatch" in {item.kind for item in result.findings}
    assert result.figures == []
    assert "read_by_position" not in {item.kind for item in result.findings}


def testYearsInASentenceAboveTheTableAreNotHeadings():
    columns = geometry.Columns({2017: (200.0, 260.0), 2016: (280.0, 340.0)}, None)
    sentence = [
        Word("For", 150, 170, 100, 110),
        Word("2017", 215, 240, 100, 110),
        Word("budget", 245, 280, 100, 110),
        Word("compared", 200, 270, 250, 260),
        Word("2016", 295, 320, 250, 260),
        Word("actuals", 325, 360, 250, 260),
    ]
    # The same two years on one line just above the first row, but inside a sentence.
    onOneLine = [
        Word("in", 180, 195, 470, 480),
        Word("2017", 215, 240, 470, 480),
        Word("and", 245, 262, 470, 480),
        Word("2016", 295, 320, 470, 480),
        Word("compared", 322, 370, 470, 480),
    ]

    assert geometry.headingYears(sentence, columns, 500.0) is None
    assert geometry.headingYears(onOneLine, columns, 500.0) is None


def testAZeroPrintedInTheOtherYearIsNotABlankCell():
    columns = geometry.Columns({2020: (266.0, 329.0), 2019: (347.0, 410.0)}, 486.0)
    words = [
        Word("Allotments-Continuing", 80, 200, 600, 610),
        Word("3,717,797.95", 276, 329, 600, 610),
        Word("0.00", 390, 410, 600, 610),
    ]
    row = TableRow(1, LONE, "Allotments-Continuing", "Allotments-Continuing 3,717,797.95", "withheld", ["3,717,797.95"])

    assert geometry.placeLoneAmount(words, row, columns, CATALOG, ALIASES) is None


def swappedReport() -> tuple[ParseResult, list[Figure]]:
    """A 2024 report headed 2024 then 2023 that prints 2023 first (as Gattaran 2024 does), with one amount placed by
    position under its 2024 heading."""
    figures = [
        Figure("performance.revenue", 2024, Decimal("100.00"), None, "", 1),
        Figure("performance.revenue", 2023, Decimal("150.00"), None, "", 1),
        Figure("performance.expenses", 2024, Decimal("80.00"), None, "", 1),
        Figure("performance.expenses", 2023, Decimal("90.00"), None, "", 1),
        Figure(LONE, 2024, Decimal("50.00"), None, "", 1),
    ]
    findings = [
        finding("read_by_position", "Placed.", lineCode=LONE, page=1, fiscalYear=2024, printed=Decimal("50.00")),
        finding("value_not_reported", "Blank.", lineCode=LONE, page=1, fiscalYear=2023),
    ]
    changes = {"performance.revenue": Decimal("50.00"), "performance.expenses": Decimal("10.00")}
    rows = [TableRow(1, LONE, "Allotments-Continuing", "Allotments-Continuing 50.00", "withheld", ["50.00"])]
    earlier = [
        Figure("performance.revenue", 2023, Decimal("100.00"), None, "", 1),
        Figure("performance.expenses", 2023, Decimal("80.00"), None, "", 1),
    ]
    return ParseResult(figures, findings, changes, rows), earlier


def testSwappedHeadingsMoveAPlacedFiguresFindingsWithIt():
    result, earlier = swappedReport()

    repairWithPreviousReport(result, earlier, 2024)

    assert (LONE, 2023) in {(figure.lineCode, figure.fiscalYear) for figure in result.figures}
    assert {(item.kind, item.fiscalYear) for item in result.findings} == {
        ("read_by_position", 2023),
        ("value_not_reported", 2024),
    }


def testANeighbourAgreeingAfterASwapKeepsThePlacedFigure():
    result, earlier = swappedReport()
    findings = repairWithPreviousReport(result, earlier, 2024) + result.findings
    previous = [*earlier, Figure(LONE, 2023, Decimal("50.00"), None, "", 1)]

    checked = checkWithNeighbours(result, findings, previous, [], 2024, CATALOG, ALIASES)

    assert (LONE, 2023) in {(figure.lineCode, figure.fiscalYear) for figure in checked.figures}
    kinds = {(item.kind, item.fiscalYear) for item in checked.findings if item.lineCode == LONE}
    assert ("blank_cell_placed", 2023) in kinds
    assert not any(kind in ("blank_cell", "read_by_position") for kind, _ in kinds)


def testARowRebuiltForBothYearsIsNotReconciledAsALoneAmount():
    # A split row whose text held one token, rebuilt by position into both years.
    figures = [Figure(LONE, 2020, Decimal("50.00"), None, "", 1), Figure(LONE, 2019, Decimal("40.00"), None, "", 1)]
    findings = [
        finding("read_by_position", "Rebuilt.", lineCode=LONE, page=1, fiscalYear=2020, printed=Decimal("50.00")),
        finding("read_by_position", "Rebuilt.", lineCode=LONE, page=1, fiscalYear=2019, printed=Decimal("40.00")),
    ]
    rows = [TableRow(1, LONE, "Allotments-", "Allotments- 50.00", "withheld", ["50.00"])]
    following = [Figure(LONE, 2020, Decimal("40.00"), None, "", 1)]

    kept, checked = reconcilePositions(figures, findings, rows, [], following, 2020)

    assert kept == figures
    assert checked == findings


def testHeadingsProvenByPositionLeaveEveryFigureUnproven():
    figures = [Figure("position.assets", 2017, Decimal("1.00"), None, "", 1)]
    proven = finding("read_with_fallback_engine", "Read by the second reader.")
    placed = finding("read_by_position", "Headings placed by position.", page=1)
    evidence = YearEvidence(byNeighbour=True, reversed=False)

    assert confidenceScore(figures, [proven], {}, evidence, 2017) > 0
    assert confidenceScore(figures, [placed], {}, evidence, 2017) == 0


def testTheSecondReaderReadsEachBoxOnce(monkeypatch):
    calls = []
    monkeypatch.setattr(reader, "readBoxText", lambda path, page, word: calls.append(word) or "1.00")
    pages = PageCache(next((SUMMARIES / "2020" / "Buguey").glob("*.pdf")), None)
    word = Word("1.00", 1, 2, 3, 4)

    assert pages.boxText(1, word) == pages.boxText(1, word) == "1.00"
    assert len(calls) == 1


def testNoHintForAWholeReportInDoubt():
    findings, rows = heldAssets("Assets 1.300.50 900.00 400.50")
    unproven = finding("year_order_unproven", "Years unproven.")

    hinted = reviewerHints(balanceSheet(2020, "1000.00", "300.50"), [*findings, unproven], rows, 2020)

    assert hinted[0].expected is None


def testAHintMustMatchAWholePrintedAmount():
    # 300.50 balances, and its digits sit inside the printed 1,300.50, but no amount on the row prints 300.50.
    findings, rows = heldAssets("Assets 1.300.50 900.00 400.50")

    hinted = reviewerHints(balanceSheet(2020, "100.00", "200.50"), findings, rows, 2020)

    assert hinted[0].expected is None
