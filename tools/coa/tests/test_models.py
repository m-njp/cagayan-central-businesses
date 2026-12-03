"""The finding catalogue and the transparent confidence score built from findings."""

import ast
import re
from decimal import Decimal

import pytest

from parsing.models import KINDS, confidenceScore, family, finding, findingJson, findingRow
from parsing.settings import TOOL


def issue(severity, kind="digits_mismatch", **context):
    return dict(severity=severity, kind=kind, **context)


def testCleanReportPassesEveryConfiguredCheck():
    assert confidenceScore([object()], []) == 100


def testNoFiguresCannotReceiveFullConfidence():
    assert confidenceScore([], []) == 0


def testWarningsErrorsAndInfoHaveTransparentDeductions():
    assert (
        confidenceScore([object()], [issue("warning"), issue("error", "malformed_amount"), issue("info", "note")]) == 65
    )


def testReadersCannotDoubleCountTheSameFinding():
    assert confidenceScore([object()], [issue("warning"), issue("warning"), issue("error")]) == 75


@pytest.mark.parametrize("field", ["code", "fiscalYear", "page", "document_kind"])
def testDistinctSourceFindingsEachReduceConfidence(field):
    assert confidenceScore([object()], [issue("warning", **{field: 1}), issue("warning", **{field: 2})]) == 80


def testScoreCannotBecomeNegative():
    assert confidenceScore([object()], [issue("error", str(index)) for index in range(8)]) == 0


def testTheCatalogueSetsSeverityAndFamily():
    item = finding("balance_mismatch", "Assets do not balance.", lineCode="position.assets", page=2, fiscalYear=2025)
    assert (item.severity, item.kind, item.lineCode, item.page, item.fiscalYear) == (
        "error",
        "balance_mismatch",
        "position.assets",
        2,
        2025,
    )
    assert family("balance_mismatch") == "report"


def testAnUnknownKindIsAProgrammingErrorNotAReadingFinding():
    with pytest.raises(KeyError):
        finding("digits_mismatch", "Not a catalogued kind.")


def withoutCatalogue(path):
    """The module's source without the KINDS definition, so the catalogue itself never counts as raising a kind."""
    text = path.read_text(encoding="utf-8")
    for node in ast.parse(text).body:
        if isinstance(node, ast.AnnAssign) and getattr(node.target, "id", None) == "KINDS":
            lines = text.splitlines()
            return "\n".join(lines[: node.lineno - 1] + lines[node.end_lineno :])
    return text


def testEveryCataloguedKindIsRaisedSomewhere():
    source = "\n".join(
        withoutCatalogue(path) for folder in ("parsing", "commands") for path in (TOOL / folder).glob("*.py")
    )
    assert "KINDS: dict" not in source
    quoted = set(re.findall(r'"([a-z_]+)"', source))
    assert sorted(set(KINDS) - quoted) == []


DOCUMENT = {
    "psgc_code": "0201527000",
    "town": "Tuguegarao City",
    "reported_in_year": 2024,
    "document_kind": "executive_summary",
    "document_sha256": "0" * 64,
}


def testStructuredAmountsReachTheCsvAndUploadShapes():
    item = finding(
        "balance_mismatch",
        "Does not balance.",
        lineCode="position.assets",
        printed=Decimal("1000"),
        expected=Decimal("900"),
        difference=Decimal("100"),
    )

    row = findingRow(DOCUMENT, item)
    assert (row["printed"], row["expected"], row["difference"]) == ("1000.00", "900.00", "100.00")
    upload = findingJson(item, "0" * 64)
    assert (upload["printed"], upload["expected"], upload["difference"]) == ("1000.00", "900.00", "100.00")


def testFindingsWithoutAmountsLeaveThemEmpty():
    item = finding("line_not_found", "Not found.", lineCode="position.equity")

    assert [findingRow(DOCUMENT, item)[key] for key in ("printed", "expected", "difference")] == ["", "", ""]
    assert [findingJson(item, "0" * 64)[key] for key in ("printed", "expected", "difference")] == [None, None, None]
