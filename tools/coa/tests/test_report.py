"""Whole reports read through both PDF readers, checked against values read from each page by hand."""

from decimal import Decimal

import pytest

from parsing import reader
from parsing.report import readExecutiveSummary
from parsing.settings import SUMMARIES
from parsing.table import defaultCatalog

CATALOG, ALIASES = defaultCatalog()


def parse(year: int, folder: str):
    path = next((SUMMARIES / str(year) / folder).glob("*.pdf"))
    return readExecutiveSummary(path, year, CATALOG, ALIASES)


def values(result) -> dict[tuple[str, int], Decimal]:
    return {(figure.lineCode, figure.fiscalYear): figure.value for figure in result.figures}


def testLongWrappedExpenseQualifierKeepsItsPageAndDefinition():
    result = parse(2014, "Gattaran")
    current = next(
        figure for figure in result.figures if figure.lineCode == "performance.expenses" and figure.fiscalYear == 2014
    )
    assert current.value == Decimal("124219472.51")
    assert current.page == 2
    assert current.variant == "includes_subsidy_to_other_funds"


# Expected values were read from each PDF's highlights table by hand, not from parser output.
LAYOUTS = {
    (2024, "Tuguegarao-City"): {
        ("position.assets", 2024): "4909278026.68",
        ("position.assets", 2023): "4755696722.35",
        ("position.liabilities", 2024): "1323381986.04",
        ("position.equity", 2024): "3585896040.64",
        ("performance.revenue", 2024): "1465722146.22",
        ("performance.revenue", 2023): "1328465373.08",
        ("performance.expenses", 2024): "1184642113.21",
        ("performance.net_income", 2023): "166669261.71",
        ("budget.appropriations_current", 2024): "1568978181.74",
        ("budget.obligations_current", 2023): "1170902599.47",
    },
    (2020, "Abulug"): {
        ("position.assets", 2020): "445737992.91",
        ("position.assets", 2019): "396488332.90",
        ("position.equity", 2019): "291128530.01",
        ("performance.revenue", 2020): "145949953.21",
        ("performance.expenses", 2019): "114319571.04",
        ("budget.appropriations_current", 2020): "153094380.00",
        ("budget.obligations_current", 2019): "117990546.25",
    },
    (2020, "Sto.-Nino"): {
        ("position.equity", 2020): "349107340.82",
        ("performance.revenue", 2020): "189806177.11",
        ("performance.revenue", 2019): "169257233.93",
        ("performance.expenses", 2020): "127319290.69",
        ("budget.appropriations_current", 2019): "169304878.99",
        ("budget.obligations_current", 2020): "149630370.66",
    },
    (2021, "Baggao"): {
        ("position.assets", 2021): "982072784.49",
        ("position.equity", 2020): "693704494.90",
        ("performance.revenue", 2021): "417659631.01",
        ("performance.expenses", 2020): "317013611.97",
    },
    (2023, "Rizal"): {
        ("position.assets", 2022): "299901040.54",
        ("position.equity", 2023): "187737473.46",
        ("performance.revenue", 2023): "136842656.46",
        ("performance.net_income", 2022): "23625441.70",
    },
    (2025, "Gattaran"): {
        ("position.assets", 2025): "1068248800.80",
        ("position.equity", 2024): "797743340.12",
        ("performance.revenue", 2025): "482695413.29",
        ("performance.net_income", 2024): "-6542951.65",
    },
    (2020, "Claveria"): {("position.equity", 2020): "308108347.93", ("position.equity", 2019): "219370031.29"},
    (2023, "Alcala"): {("position.equity", 2023): "501143393.29", ("performance.revenue", 2022): "246348606.41"},
    (2022, "Solana"): {("performance.expenses", 2022): "337236533.78", ("performance.expenses", 2021): "269208843.10"},
    (2025, "Amulung"): {("position.assets", 2025): "1061476967.29", ("position.assets", 2024): "820695165.21"},
    (2020, "Iguig"): {("performance.revenue", 2020): "139648447.21", ("performance.revenue", 2019): "115227409.44"},
    (2020, "Sta.-Praxedes"): {("position.assets", 2019): "116822544.28", ("performance.expenses", 2020): "58188869.14"},
}

# Checked to the cent against each town's audited workbook (data/towns/verified-finances-2024.md).
VERIFIED_2024 = {
    "Abulug": ("196960688.39", "179307711.01"),
    "Alcala": ("224744176.27", "201010574.32"),
    "Allacapan": ("232465478.52", "229812731.98"),
    "Tuguegarao-City": ("1465722146.22", "1184642113.21"),
}


@pytest.mark.parametrize(("report", "expected"), LAYOUTS.items(), ids=[f"{year}-{town}" for year, town in LAYOUTS])
def testReadsEachLayout(report, expected):
    found = values(parse(*report))

    assert {key: found.get(key) for key in expected} == {key: Decimal(value) for key, value in expected.items()}


@pytest.mark.parametrize("town", VERIFIED_2024)
def testReproducesVerified2024Figures(town):
    found = values(parse(2024, town))

    assert (str(found[("performance.revenue", 2024)]), str(found[("performance.expenses", 2024)])) == VERIFIED_2024[
        town
    ]


def testMarksDefinitionVariants():
    variants = {figure.lineCode: figure.variant for figure in parse(2020, "Sto.-Nino").figures}

    assert variants["performance.revenue"] == "includes_subsidy_from_other_funds"
    assert variants["performance.expenses"] == "includes_subsidy_to_other_funds"
    appropriations = parse(2020, "Abulug").figures
    assert {figure.variant for figure in appropriations if figure.lineCode == "budget.appropriations_current"} == {
        "unspecified_period"
    }


def testRepeatedHeaderYearFallsBackToReportAndPriorYear():
    result = parse(2020, "Sta.-Praxedes")

    assert {figure.fiscalYear for figure in result.figures} == {2019, 2020}
    assert "header_years_repeated" in {item.kind for item in result.findings}


def kinds(result, code: str) -> set[str]:
    return {item.kind for item in result.findings if item.lineCode == code}


def testABlankCellNeedsBothReadersToPrintTheLoneAmount(monkeypatch):
    # The text readers alone; test_geometry.py covers what the amount's position then settles.
    monkeypatch.setattr(reader, "readWords", lambda path, pageNumber: [])
    # Buguey 2020: both readers print one Continuing Allotments amount beside a blank cell.
    assert "blank_cell" in kinds(parse(2020, "Buguey"), "budget.allotments_continuing")
    # Rizal 2018 overlaps its assets amounts; pdfium keeps the first, pdfplumber reads all three. Not a blank cell.
    assert kinds(parse(2018, "Rizal"), "position.assets") == {"incomplete_row", "line_not_found"}
