"""The values that pass between the parser's steps, the catalogue of every finding the parser can raise (who it is
about, how serious it is, and its CSV and upload shapes), and the optional progress events that keep parsing
independent of the terminal and the web app."""

from collections.abc import Callable
from dataclasses import dataclass, field
from decimal import Decimal
from typing import Any


@dataclass(frozen=True)
class Figure:
    """One amount for one catalog line and fiscal year, as printed on a page."""

    lineCode: str
    fiscalYear: int
    value: Decimal
    variant: str | None
    sourceLabel: str
    page: int


@dataclass(frozen=True)
class Finding:
    """Something a reviewer must know about a report. Build it with finding(), which sets the severity.

    printed, expected and difference carry the amounts behind an arithmetic, restatement or budget finding, so a
    reviewer sees them without reading the message; difference is printed less expected.
    """

    severity: str
    kind: str
    lineCode: str
    message: str
    page: int | None = None
    fiscalYear: int | None = None
    printed: Decimal | None = None
    expected: Decimal | None = None
    difference: Decimal | None = None


@dataclass
class TableRow:
    """A printed highlights row, kept so a later check can confirm it with the other reader or restore it."""

    page: int
    lineCode: str
    label: str
    raw: str
    # "candidate" when its amounts were read, "withheld" when the row is held for a reviewer.
    status: str
    tokens: list[str] = field(default_factory=list)
    printedYears: list[int] | None = None
    engine: str = ""

    def __post_init__(self) -> None:
        # A damaged text layer can run a whole page into one row; evidence keeps the start of it.
        self.raw = self.raw[:500]
        self.label = self.label[:300]


@dataclass(frozen=True)
class Word:
    """One word pdfplumber finds on a page, with its box in points from the top left corner."""

    text: str
    x0: float
    x1: float
    top: float
    bottom: float


@dataclass(frozen=True)
class LineMatch:
    """The catalog line a printed label names, its definition variant and the label text that matched."""

    lineCode: str
    variant: str | None
    label: str


@dataclass(frozen=True)
class YearEvidence:
    """What settles which year each column holds.

    byNeighbour: a neighbouring report agrees with the column order for Income or Expenses (the prior column equals the
    previous report's own figure, or the current column equals the next report's prior-year column).
    reversed: Income and Expenses both print an Increase (Decrease) equal to prior less current, which one report alone
    cannot tell apart from swapped headings (Abulug 2021 is correct, Gattaran 2024 was swapped).
    """

    byNeighbour: bool
    reversed: bool


@dataclass
class ParseResult:
    figures: list[Figure] = field(default_factory=list)
    findings: list[Finding] = field(default_factory=list)
    # The Increase (Decrease) column as printed, per line code.
    printedChanges: dict[str, Decimal] = field(default_factory=dict)
    rows: list[TableRow] = field(default_factory=list)


# Who a finding is about. Anything that may be the parser's own limitation is "reading", never the government's
# report; "report" only when the printed page proves it; "between_reports" when two reports disagree.
KINDS: dict[str, tuple[str, str]] = {
    # Reading, held for a person.
    "checksum_mismatch": ("reading", "error"),
    "digits_unconfirmed": ("reading", "error"),
    "duplicate_across_governments": ("reading", "error"),
    # Raised by app/Jobs/ExtractFinanceUpload.php before Python runs; catalogued here so every kind has one list.
    "duplicate_document_elsewhere": ("reading", "error"),
    "encrypted_pdf": ("reading", "error"),
    "engine_disagreement": ("reading", "error"),
    "engine_failed": ("reading", "error"),
    "blank_cell": ("reading", "error"),
    "header_years_missing": ("reading", "error"),
    "incomplete_row": ("reading", "error"),
    "no_financial_rows": ("reading", "error"),
    "no_highlights_section": ("reading", "error"),
    "no_text_layer": ("reading", "error"),
    "not_coa_report": ("reading", "error"),
    "parser_failed": ("reading", "error"),
    "unreadable_label": ("reading", "error"),
    "unsupported_fund_scope": ("reading", "error"),
    "unsupported_units": ("reading", "error"),
    "wrong_document_kind": ("reading", "error"),
    "year_order_unproven": ("reading", "error"),
    # Reading, for information only.
    "province_unconfirmed": ("reading", "info"),
    # Reading, shown for review.
    "cell_unexplained": ("reading", "warning"),
    "implausible_change": ("reading", "warning"),
    "line_not_found": ("reading", "warning"),
    "municipality_unconfirmed": ("reading", "warning"),
    "page_without_text": ("reading", "warning"),
    "read_with_fallback_engine": ("reading", "warning"),
    # Placed by where it is printed and confirmed by the second reader, so a person still confirms it on the page.
    "read_by_position": ("reading", "warning"),
    # The report's own page.
    "balance_mismatch": ("report", "error"),
    "conflicting_values": ("report", "error"),
    "document_year_mismatch": ("report", "error"),
    "header_year_context_changed": ("report", "error"),
    "header_year_mismatch": ("report", "error"),
    "header_years_repeated": ("report", "error"),
    "malformed_amount": ("report", "error"),
    "municipality_mismatch": ("report", "error"),
    "net_income_mismatch": ("report", "error"),
    "province_mismatch": ("report", "error"),
    "budget_order_mismatch": ("report", "warning"),
    "change_mismatch": ("report", "warning"),
    "column_order_changed": ("report", "warning"),
    "header_years_stale": ("report", "warning"),
    "identity_text_conflict": ("report", "warning"),
    "minor_difference": ("report", "warning"),
    "unexpected_negative": ("report", "warning"),
    "unreadable_change": ("report", "warning"),
    "change_sign_reversed": ("report", "info"),
    "value_not_reported": ("report", "info"),
    # One report against another.
    "repeats_previous_year": ("between_reports", "error"),
    "blank_cell_placed": ("between_reports", "warning"),
    "header_years_swapped": ("between_reports", "warning"),
    "restated": ("between_reports", "info"),
}

# An upload with one of these and no figures is the wrong file: it is refused and never becomes the year's source.
# FinanceReportIssues::REJECTED_KINDS in PHP must hold the same kinds (test_admission.py compares them).
ADMISSION_ERROR_KINDS = frozenset(
    {
        "not_coa_report",
        "wrong_document_kind",
        "encrypted_pdf",
        "no_text_layer",
        "municipality_mismatch",
        "province_mismatch",
        "document_year_mismatch",
        "duplicate_document_elsewhere",
    }
)


def finding(
    kind: str,
    message: str,
    *,
    lineCode: str = "",
    page: int | None = None,
    fiscalYear: int | None = None,
    printed: Decimal | None = None,
    expected: Decimal | None = None,
    difference: Decimal | None = None,
) -> Finding:
    """A finding with its catalogued severity. An unknown kind is a programming error, never silently reading."""
    _, severity = KINDS[kind]
    return Finding(severity, kind, lineCode, message, page, fiscalYear, printed, expected, difference)


def amountText(value: Decimal | None) -> str:
    """An amount as the CSV and upload JSON carry it: two decimals, or empty when the finding has none."""
    return "" if value is None else f"{value:.2f}"


def family(kind: str) -> str:
    return KINDS[kind][0]


def findingRow(document: dict[str, Any], item: Finding, location: str | None = None) -> dict[str, Any]:
    """A finding as an issues/ CSV row.

    document holds psgc_code, town, reported_in_year, document_kind and document_sha256: a source register row put in
    that shape, or an extracted row, which already is. location replaces "page N" for checks made on extracted rows.
    """
    return {
        "psgc_code": document["psgc_code"],
        "town": document["town"],
        "reported_in_year": document["reported_in_year"],
        "severity": item.severity,
        "kind": item.kind,
        "family": family(item.kind),
        "line_code": item.lineCode,
        "message": item.message,
        "location": location if location is not None else (f"page {item.page}" if item.page else ""),
        "document_kind": document["document_kind"],
        "document_sha256": document["document_sha256"],
        "fiscal_year": item.fiscalYear if item.fiscalYear is not None else "",
        "printed": amountText(item.printed),
        "expected": amountText(item.expected),
        "difference": amountText(item.difference),
    }


def findingJson(item: Finding, documentSha256: str) -> dict[str, Any]:
    """A finding in the upload result read by FinanceParserStream; its keys predate the CSV names."""
    return {
        "severity": item.severity,
        "kind": item.kind,
        "code": item.lineCode,
        "message": item.message,
        "page": item.page,
        "fiscalYear": item.fiscalYear,
        "family": family(item.kind),
        "document_kind": "executive_summary",
        "document_sha256": documentSha256,
        "printed": amountText(item.printed) or None,
        "expected": amountText(item.expected) or None,
        "difference": amountText(item.difference) or None,
    }


Progress = Callable[[dict[str, Any]], None] | None


def emit(progress: Progress, eventType: str, **details: Any) -> None:
    if progress is not None:
        progress({"type": eventType, **details})


def emitFigure(progress: Progress, figure: Figure) -> None:
    emit(
        progress,
        "figure",
        figure={
            "line_code": figure.lineCode,
            "fiscal_year": figure.fiscalYear,
            "basis": "actual",
            "value": f"{figure.value:.2f}",
            "location": f"page {figure.page}",
        },
    )
