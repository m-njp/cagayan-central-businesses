"""The PDF readers and the peso amount grammar."""

from decimal import Decimal, localcontext

import openpyxl
import pytest

from parsing.reader import TOKEN, formatPeso, parseAmount
from parsing.report import readExecutiveSummary
from parsing.settings import fileType
from parsing.table import defaultCatalog

CATALOG, ALIASES = defaultCatalog()


def testAFileIsIdentifiedByItsContentNotItsName(tmp_path):
    workbook = tmp_path / "report.pdf"
    book = openpyxl.Workbook()
    book.save(workbook)
    pdf = tmp_path / "statements.xlsx"
    pdf.write_bytes(b"%PDF-1.7\n%\xe2\xe3\xcf\xd3\n")

    assert fileType(workbook) == "xlsx"
    assert fileType(pdf) == "pdf"
    # A workbook named .pdf is refused by the summary reader.
    summary = readExecutiveSummary(workbook, 2024, CATALOG, ALIASES)
    assert summary.figures == []
    failures = [item for item in summary.findings if item.kind == "engine_failed"]
    assert len(failures) == 2
    assert all("not a PDF" in item.message for item in failures)


@pytest.mark.parametrize(
    ("token", "expected"),
    [
        ("₱4,909,278,026.68", Decimal("4909278026.68")),
        ("(18,619,155.28)", Decimal("-18619155.28")),
        ("P (294,252.42)", Decimal("-294252.42")),
        ("(₱38,608,400.23)", Decimal("-38608400.23")),
        ("269,208,843.1", Decimal("269208843.1")),
        ("12345678.90", Decimal("12345678.90")),
        ("P=123,456.78", Decimal("123456.78")),
        ("₱ (123,456.78)", Decimal("-123456.78")),
        ("-₱123,456.78", Decimal("-123456.78")),
        ("₱-123,456.78", Decimal("-123456.78")),
        ("P - 123,456.78", Decimal("-123456.78")),
        ("−123,456.78", Decimal("-123456.78")),
        ("− 123,456.78", Decimal("-123456.78")),
        ("P= −123,456.78", Decimal("-123456.78")),
        ("−₱123,456.78", Decimal("-123456.78")),
        ("0.00", Decimal("0.00")),
        ("(0.00)", Decimal("-0.00")),
        ("-", None),
    ],
)
def testParsesAmountsAsPrinted(token, expected):
    assert parseAmount(token) == expected


def testPercentColumnIsNotReadAsAnAmount():
    assert len(TOKEN.findall("Assets ₱1,061,476,967.29 ₱820,695,165.21 129.34%")) == 2


@pytest.mark.parametrize(
    "token",
    [
        "(123,456.78",
        "123,456.78)",
        "((123,456.78))",
        "(-123,456.78)",
        "₱ (123,456.78",
        "(₱ 123,456.78",
        "₱123,456.78)",
        "₱₱123,456.78",
        "123,45.67",
        "1234,567.89",
        "48,014,545,75",
        "21,468355.65",
        "1,,234.56",
        "123,456.",
        "123,456.789",
        ".50",
        "1e3.00",
        "NaN",
        "Infinity",
        "123.45%",
        "(123.45%)",
        "123.45 %",
        "$123.45",
        "USD123.45",
        "P==123.45",
        "+-123.45",
        "--123.45",
        "123.45-",
        "123.45abc",
        "abc123.45",
        "(-)",
        "−",
        "–",
        "—",
        "–123.45",
        "—123.45",
        "– 123.45",
        "— 123.45",
        "(−123.45)",
    ],
)
def testRejectsMalformedWholeMonetaryTokensWithoutRepairingThem(token):
    with pytest.raises(ValueError, match="Malformed monetary token"):
        parseAmount(token)


@pytest.mark.parametrize(
    "token",
    [
        "(123,456.78",
        "123,456.78)",
        "((123,456.78))",
        "(-123,456.78)",
        "₱ (123,456.78",
        "(₱ 123,456.78",
        "₱123,456.78)",
        "₱₱123,456.78",
        "123,45.67",
        "1234,567.89",
        "48,014,545,75",
        "21,468355.65",
        "1,,234.56",
        "123,456.",
        "123,456.789",
        ".50",
        "1e3.00",
        "123.45%",
        "(123.45%)",
        "123.45 %",
        "$123.45",
        "USD123.45",
        "P==123.45",
        "+-123.45",
        "--123.45",
        "123.45-",
        "123.45abc",
        "abc123.45",
        "(-)",
        "−",
        "–",
        "—",
        "–123.45",
        "—123.45",
        "– 123.45",
        "— 123.45",
        "(−123.45)",
    ],
)
def testDoesNotSalvageValidLookingSubstringsFromMalformedCells(token):
    assert TOKEN.findall(token) == []


def testTokenExtractionPreservesAccountingSignsAndSeparateCells():
    tokens = TOKEN.findall("Income ₱123,456.78 P (100,000.00) -23,456.78 18.25%")
    assert [parseAmount(token) for token in tokens] == [
        Decimal("123456.78"),
        Decimal("-100000.00"),
        Decimal("-23456.78"),
    ]


def testPrintedDashIsNotJoinedToTheNextFiscalColumnAsANegativeAmount():
    assert [parseAmount(token) for token in TOKEN.findall("Assets - 90.00 10.00")] == [
        None,
        Decimal("90.00"),
        Decimal("10.00"),
    ]
    with pytest.raises(ValueError, match="Malformed monetary token"):
        parseAmount("- 90.00")


def testParsingDoesNotRoundNegativeAmountsThroughTheAmbientDecimalContext():
    with localcontext() as context:
        context.prec = 3
        assert parseAmount("(123,456.78)") == Decimal("-123456.78")
        assert parseAmount("P= −123,456.78") == Decimal("-123456.78")
    assert parseAmount("(0.00)").as_tuple().sign == 1


def testUnicodeMinusRemainsInTheRawTokenAndNeverBecomesAPositiveAmount():
    tokens = TOKEN.findall("Income P= −123,456.78 −100,000.00 −23,456.78 −19.00%")
    assert tokens == ["P= −123,456.78", "−100,000.00", "−23,456.78"]
    assert [parseAmount(token) for token in tokens] == [
        Decimal("-123456.78"),
        Decimal("-100000.00"),
        Decimal("-23456.78"),
    ]


@pytest.mark.parametrize(
    ("value", "printed"), [("1234.5", "₱1,234.50"), ("-18619155.28", "(₱18,619,155.28)"), ("0", "₱0.00")]
)
def testMessagesPrintPesosWithNegativesInParentheses(value, printed):
    assert formatPeso(Decimal(value)) == printed
