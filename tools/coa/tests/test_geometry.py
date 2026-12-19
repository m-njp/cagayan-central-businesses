"""Where an amount is printed settles a row the text readers hold, and never contradicts a clean figure."""

from collections import Counter, defaultdict
from decimal import Decimal

import pytest

from parsing import geometry, reader
from parsing.checks import checkWithNeighbours
from parsing.models import Figure, TableRow
from parsing.report import readExecutiveSummary
from parsing.settings import FINANCES, SUMMARIES, TOWNS, readCsv
from parsing.table import defaultCatalog

CATALOG, ALIASES = defaultCatalog()


def parse(year: int, folder: str):
    path = next((SUMMARIES / str(year) / folder).glob("*.pdf"))
    return readExecutiveSummary(path, year, CATALOG, ALIASES)


def values(result) -> dict[tuple[str, int], Decimal]:
    return {(figure.lineCode, figure.fiscalYear): figure.value for figure in result.figures}


def kinds(result, code: str = "") -> set[str]:
    return {item.kind for item in result.findings if item.lineCode == code}


def testALoneAmountIsPlacedUnderTheColumnItIsPrintedIn():
    # Buguey 2020 prints each continuing budget amount once, ending where every 2019 amount on the page ends.
    result = parse(2020, "Buguey")

    assert values(result)[("budget.allotments_continuing", 2019)] == Decimal("3717797.95")
    assert values(result)[("budget.obligations_continuing", 2019)] == Decimal("2271966.00")
    assert ("budget.allotments_continuing", 2020) not in values(result)
    assert kinds(result, "budget.allotments_continuing") == {"read_by_position", "value_not_reported"}
    assert not any(item.kind == "blank_cell" for item in result.findings)


def testARowSplitAcrossLinesIsRebuiltFromItsWords():
    # Alcala 2022 prints "Appropriations-" and "Continuing" above and below the amounts; 24,874,000.91 less
    # 22,238,928.89 is the printed increase of 2,635,072.02.
    result = parse(2022, "Alcala")

    assert values(result)[("budget.appropriations_continuing", 2022)] == Decimal("24874000.91")
    assert values(result)[("budget.appropriations_continuing", 2021)] == Decimal("22238928.89")
    assert not any(item.kind == "incomplete_row" for item in result.findings)


def testYearHeadingsPrintedAtDifferentHeightsProveTheColumnOrder():
    # Iguig 2017 prints 2016 three points above 2017, so the text reader never sees one heading.
    result = parse(2017, "Iguig")

    assert "header_years_missing" not in kinds(result)
    assert "read_by_position" in kinds(result)
    assert values(result)[("position.assets", 2017)] == Decimal("170086595.29")


def testDamagedTextStaysHeld():
    # Rizal 2018 runs its Assets amounts into each other; the second reader keeps only the first.
    assert kinds(parse(2018, "Rizal"), "position.assets") == {"incomplete_row", "line_not_found"}


def testANeighbourReportThatAgreesReplacesThePosition():
    result, previous = parse(2018, "Gonzaga"), parse(2017, "Gonzaga")

    checked = checkWithNeighbours(result, result.findings, previous.figures, [], 2018, CATALOG, ALIASES)

    lines = {
        (item.kind, item.fiscalYear) for item in checked.findings if item.lineCode == "budget.allotments_continuing"
    }
    assert ("blank_cell_placed", 2017) in lines
    assert not any(kind == "read_by_position" for kind, _ in lines)


def testANeighbourReportThatDisagreesWithdrawsThePlacedFigure():
    result = parse(2020, "Buguey")
    # A next report printing the lone amount as its prior-year (2020) figure contradicts the position (2019).
    following = [Figure("budget.allotments_continuing", 2020, Decimal("3717797.95"), None, "", 1)]

    checked = checkWithNeighbours(result, result.findings, [], following, 2020, CATALOG, ALIASES)

    assert ("budget.allotments_continuing", 2019) not in {(item.lineCode, item.fiscalYear) for item in checked.figures}
    assert "blank_cell" in {item.kind for item in checked.findings if item.lineCode == "budget.allotments_continuing"}


# Clean figures position put under their own year on the 26-12-19 shadow run, per report year. A layout change that
# makes position learn fewer columns shows as a drop here, not as a silent loss of recovery.
SHADOW_FLOOR = {
    2014: 410,
    2015: 414,
    2016: 438,
    2017: 454,
    2018: 428,
    2019: 447,
    2020: 456,
    2021: 444,
    2022: 458,
    2023: 314,
    2024: 324,
    2025: 344,
}


def shadowRows(year: int) -> dict[tuple[str, int], list[TableRow]]:
    """Every line read for both years in the year's committed figures, as the clean rows the text reader found, by
    report and page. A row lists the current amount first, as the headings print it."""
    values = defaultdict(dict)
    for row in readCsv(FINANCES / "extracted" / f"{year}.csv"):
        if row["document_kind"] == "executive_summary":
            page = int(row["location"].split()[-1])
            values[(row["psgc_code"], page, row["line_code"])][int(row["fiscal_year"])] = Decimal(row["value"])
    byPage = defaultdict(list)
    for (psgc, page, code), amounts in values.items():
        if set(amounts) == {year, year - 1}:
            tokens = [f"{amounts[column]:.2f}" for column in (year, year - 1)]
            byPage[(psgc, page)].append(
                TableRow(page, code, "", " ".join(tokens), "candidate", tokens, [year, year - 1])
            )
    return byPage


def shadowRun(year: int) -> Counter:
    """Leave each clean row out in turn, learn the page's columns from the others exactly as the position rung does,
    and put the left-out row's amounts under a column. Right, wrong or undecided against the year text reading gave."""
    files = {
        row["psgc_code"]: TOWNS / row["file"]
        for row in readCsv(FINANCES / "documents.csv")
        if row["kind"] == "executive_summary" and row["file"] and row["fiscal_year"] == str(year)
    }
    outcome = Counter()
    for (psgc, page), rows in shadowRows(year).items():
        words = reader.readWords(files[psgc], page)
        for index, row in enumerate(rows):
            learned = geometry.learnColumns(words, rows[:index] + rows[index + 1 :], (year, year - 1), CATALOG, ALIASES)
            values = [Decimal(token) for token in row.tokens]
            found = geometry.locateRow(words, values, row.lineCode, CATALOG, ALIASES) if learned else None
            if found is None:
                outcome["not learned"] += 1
                continue
            for column, word in zip((year, year - 1), found, strict=True):
                placed = geometry.columnFor(word, learned[0])
                outcome[
                    "undecided" if placed in (None, geometry.CHANGE) else "right" if placed == column else "wrong"
                ] += 1
    return outcome


@pytest.mark.corpus
@pytest.mark.parametrize("year", range(2014, 2026))
def testPositionNeverPutsACleanFigureInTheOtherYear(year):
    """Opt in with -m corpus. On every committed report, a clean figure position can place goes under the year text
    reading gave it, never the other, and no fewer figures are placed than on the recorded run."""
    outcome = shadowRun(year)

    assert outcome["wrong"] == 0
    assert outcome["right"] >= SHADOW_FLOOR[year]
