"""Matching labels to catalogue lines, and reading the Financial Highlights table."""

from decimal import Decimal

import pytest

from parsing.table import defaultCatalog, lineLabel, matchLabel, readHighlights

CATALOG, ALIASES = defaultCatalog()


@pytest.mark.parametrize(
    ("label", "code"),
    [
        ("Income", "performance.revenue"),
        ("Total Revenues", "performance.revenue"),
        (
            "Results of Operations Total Income (Includes Total Operating Income and Subsidy from Other Funds)",
            "performance.revenue",
        ),
        ("Expense", "performance.expenses"),
        ("Govt. Equity", "position.equity"),
        ("Total Government Equity", "position.equity"),
        ("Net Assets/ Equity", "position.equity"),
        ("Appropriations – Current", "budget.appropriations_current"),
        ("Appropriations-Continuing", "budget.appropriations_continuing"),
        ("Allotment- Current", "budget.allotments_current"),
        ("Total Obligations - Current", "budget.obligations_current"),
        ("Surplus(Deficit)", "performance.net_income"),
    ],
)
def testMatchesLabelVariants(label, code):
    assert matchLabel(label, CATALOG, ALIASES).lineCode == code


@pytest.mark.parametrize("label", ["Insurance Expenses", "Due to NGAs", "Total", "Prior Years", "Equipment"])
def testIgnoresRowsOutsideTheCatalog(label):
    assert matchLabel(label, CATALOG, ALIASES) is None


def testMatchKeepsTheDefinitionVariantFromTheQualifier():
    match = matchLabel("Total Income (Includes Subsidy from Other Funds)", CATALOG, ALIASES)
    assert (match.lineCode, match.variant) == ("performance.revenue", "includes_subsidy_from_other_funds")


def testReviewerMessagesUseTheCatalogName():
    assert lineLabel("performance.revenue") == "Income"
    assert lineLabel("not.a.line") == "not.a.line"


def values(result) -> dict[tuple[str, int], Decimal]:
    return {(figure.lineCode, figure.fiscalYear): figure.value for figure in result.figures}


@pytest.mark.parametrize(
    ("row", "expected", "warning"),
    [
        ("Total Income 161,123,318.30 150,883,392.66 10,239,925.64 7", "161123318.30", False),
        ("Total Income 161,123,318.30 150,883,392.66 10,239,925.64 (7.00%)", "161123318.30", False),
        ("Total Income P=115,719,714.68 P=144,610,946.50 (28,891,231.82)", "115719714.68", False),
        ("Income 217,772,319.49 199,052,338.47 18719981.02 9.00%", "217772319.49", False),
        ("Income 186,488,805.85 165,029,450.20 21,468355.65 13%", "186488805.85", True),
    ],
)
def testOlderNumericLayoutsRetainReadableAmountsAndFlagMalformedTrailingColumns(row, expected, warning):
    result = readHighlights([(1, "Financial Highlights"), (1, "2017 2016"), (1, row)], 2017, CATALOG, ALIASES)
    assert values(result)[("performance.revenue", 2017)] == Decimal(expected)
    assert ("unreadable_change" in {item.kind for item in result.findings}) == warning


def testMalformedMainAmountIsNotGuessed():
    result = readHighlights(
        [
            (1, "Financial Highlights"),
            (1, "2016 2015"),
            (1, "Total Income P 48,014,545,75 P 43,668,723.14 P 4,345,822.61"),
        ],
        2016,
        CATALOG,
        ALIASES,
    )
    assert not any(figure.lineCode == "performance.revenue" for figure in result.figures)
