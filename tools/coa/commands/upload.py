"""Reads one uploaded Executive Summary for the queue job (app/Jobs/ExtractFinanceUpload.php).

Prints the result as JSON; with --events, prints JSON progress lines first and the result as the last line. With
--neighbors, the figures Laravel holds for the neighbouring reports and other governments run the same cross-report
checks as batch extraction.
"""

import argparse
import json
import logging
import re
import sys
import time
from dataclasses import dataclass, field
from decimal import Decimal
from pathlib import Path
from typing import Any

from parsing.checks import (
    checkRestatements,
    checkWithNeighbours,
    confidenceScore,
    crossGovernmentFindings,
    implausibleChangeFindings,
    repairWithPreviousReport,
    storableFigures,
)
from parsing.models import Figure, Progress, emit, findingJson
from parsing.report import admitUpload, readExecutiveSummary
from parsing.settings import VERSION, fileType, sha256
from parsing.table import CatalogLine, defaultCatalog

PACE_BUDGET_SECONDS = 20  # total pacing per run, well inside the queue job timeout


@dataclass
class Neighbours:
    """What Laravel holds beside this upload: the previous and next reports' figures, and other governments' figures
    for the same fiscal years as rows ({town, line_code, fiscal_year, value})."""

    previous: list[Figure] = field(default_factory=list)
    following: list[Figure] = field(default_factory=list)
    otherGovernments: list[dict[str, Any]] = field(default_factory=list)


def readNeighbours(text: str) -> Neighbours:
    data = json.loads(text)

    def figures(report: dict[str, Any] | None) -> list[Figure]:
        return [
            Figure(
                row["line_code"],
                int(row["fiscal_year"]),
                Decimal(row["value"]),
                row.get("definition_variant"),
                "",
                pageNumber(row.get("location") or ""),
            )
            for row in (report or {}).get("figures", [])
        ]

    others = [
        {
            "town": row["town"],
            "psgc_code": row["town"],
            "line_code": row["line_code"],
            "fiscal_year": int(row["fiscal_year"]),
            "value": f"{Decimal(row['value']):.2f}",
            "location": "",
        }
        for row in data.get("otherGovernments") or []
    ]
    return Neighbours(figures(data.get("previous")), figures(data.get("following")), others)


def pageNumber(location: str) -> int:
    found = re.fullmatch(r"page ([0-9]+)", location)
    return int(found[1]) if found else 0


def readUpload(
    path: Path,
    year: int,
    progress: Progress = None,
    expectedTown: str | None = None,
    expectedProvince: str | None = None,
    neighbours: Neighbours | None = None,
) -> dict[str, Any]:
    """Read one Executive Summary PDF. Workbooks and archives are kept as sources, never read (D49)."""
    if fileType(path) != "pdf":
        raise ValueError("Only an Executive Summary PDF can be read; workbooks stay in the source library")
    neighbours = neighbours or Neighbours()
    sourceHash = sha256(path)
    catalog, aliases = defaultCatalog()

    def documentProgress(event: dict[str, Any]) -> None:
        if event["type"] == "figure" and not isDisplayed(event["figure"]["line_code"], catalog):
            return
        emit(
            progress,
            event["type"],
            **{key: value for key, value in event.items() if key != "type"},
            document_kind="executive_summary",
        )

    emit(progress, "stage", stage="scanning", message="Reading executive summary.")
    if refusal := admitUpload(path, year, expectedTown, expectedProvince):
        # A wrong file never reaches the parser, so nothing from it can become the year's figures.
        issue = findingJson(refusal, sourceHash)
        emit(progress, "issue", issue=issue, document_kind="executive_summary")
        emit(progress, "replace", document_kind="executive_summary", figures=[])
        return {
            "parser_version": VERSION,
            "source_sha256": sourceHash,
            "figures": [],
            "issues": [issue],
            "confidence": 0,
        }
    result = readExecutiveSummary(
        path, year, catalog, aliases, documentProgress if progress else None, expectedTown, expectedProvince
    )
    if not result.figures and sum(item.kind == "engine_failed" for item in result.findings) == 2:
        raise ValueError("Neither PDF reader could open this report")
    findings = repairWithPreviousReport(result, neighbours.previous, year) + result.findings
    checked = checkWithNeighbours(result, findings, neighbours.previous, neighbours.following, year, catalog, aliases)
    findings = checked.findings + checkRestatements({year - 1: neighbours.previous, year: checked.figures}).get(
        year, []
    )
    findings += otherReportFindings(checked.figures, neighbours, year, expectedTown or "", catalog)
    issues = []
    for item in findings:
        issue = findingJson(item, sourceHash)
        issues.append(issue)
        emit(progress, "issue", issue=issue, document_kind="executive_summary")
    displayed = [figure for figure in checked.figures if isDisplayed(figure.lineCode, catalog)]
    figures = [figureJson(figure) for figure in displayed]
    emit(progress, "replace", document_kind="executive_summary", figures=figures)
    if sha256(path) != sourceHash:
        raise ValueError("The input source changed during extraction; no final result is safe to save")
    return {
        "parser_version": VERSION,
        "source_sha256": sourceHash,
        "figures": figures,
        "issues": issues,
        "confidence": confidenceScore(displayed, findings, result.printedChanges, checked.evidence, year),
    }


def otherReportFindings(
    figures: list[Figure], neighbours: Neighbours, year: int, town: str, catalog: dict[str, CatalogLine]
) -> list:
    """The checks batch extraction runs over extracted rows, kept to the findings about this report: a change of more
    than three times against the previous report, and an amount another government also prints to the centavo."""

    def rows(reportFigures: list[Figure], reportedIn: int) -> list[dict[str, Any]]:
        return [
            {
                "town": town,
                "psgc_code": town,
                "reported_in_year": reportedIn,
                "document_kind": "executive_summary",
                "fiscal_year": figure.fiscalYear,
                "line_code": figure.lineCode,
                "value": f"{figure.value:.2f}",
                "location": f"page {figure.page}",
            }
            for figure in storableFigures(reportFigures, catalog)
        ]

    own = rows(figures, year)
    others = [
        {**row, "reported_in_year": year, "document_kind": "executive_summary"} for row in neighbours.otherGovernments
    ]
    found = implausibleChangeFindings(own + rows(neighbours.previous, year - 1)) + crossGovernmentFindings(own + others)
    ownIds = {id(row) for row in own}
    return [item.finding for item in found if id(item.row) in ownIds]


def figureJson(figure: Figure) -> dict[str, Any]:
    return {
        "line_code": figure.lineCode,
        "fiscal_year": figure.fiscalYear,
        "basis": "actual",
        "value": f"{figure.value:.2f}",
        "source_label": figure.sourceLabel,
        "location": f"page {figure.page}",
        "definition_variant": figure.variant,
        "inputs": [],
        "document_kind": "executive_summary",
    }


def isDisplayed(code: str, catalog: dict[str, CatalogLine]) -> bool:
    line = catalog[code]
    return line.displayed and line.source != "derived"


def printEvent(event: dict[str, Any]) -> None:
    # ASCII JSON survives Windows pipes; decoding restores the original Unicode labels.
    print(json.dumps(event), flush=True)


class EventOutput:
    """Pace real scan and figure events for an interactive walkthrough, within a fixed time budget."""

    def __init__(self, delaySeconds: float = 0, maxDelaySeconds: float = PACE_BUDGET_SECONDS) -> None:
        self.delaySeconds = delaySeconds
        self.remainingDelay = maxDelaySeconds

    def __call__(self, event: dict[str, Any]) -> None:
        printEvent(event)
        if event["type"] in ("scan", "figure") and self.remainingDelay > 0:
            delay = min(self.delaySeconds, self.remainingDelay)
            if delay > 0:
                time.sleep(delay)
                self.remainingDelay -= delay


def pace(text: str) -> float:
    value = float(text)
    if not 0 <= value <= 1:  # also rejects nan and inf
        raise argparse.ArgumentTypeError("Pace must be between 0 and 1 second")
    return value


def addArguments(parser: argparse.ArgumentParser) -> None:
    parser.add_argument("file", type=Path)
    parser.add_argument("year", type=int)
    parser.add_argument("--events", action="store_true", help="Print JSON progress lines before the result")
    parser.add_argument("--town", help="Expected government name supplied by the authorized review context")
    parser.add_argument("--province", help="Expected province supplied by the authorized review context")
    parser.add_argument("--pace", type=pace, default=0, help="Seconds to show each real scan or figure event")
    parser.add_argument(
        "--neighbors", help="JSON of the neighbouring reports' and other governments' figures; - reads standard input"
    )


def run(arguments: argparse.Namespace) -> int:
    output = EventOutput(arguments.pace)
    try:
        neighbours = None
        if arguments.neighbors:
            text = (
                sys.stdin.read()
                if arguments.neighbors == "-"
                else Path(arguments.neighbors).read_text(encoding="utf-8")
            )
            neighbours = readNeighbours(text)
        result = readUpload(
            arguments.file,
            arguments.year,
            output if arguments.events else None,
            arguments.town,
            arguments.province,
            neighbours,
        )
    except Exception:
        logging.exception("Report upload could not be read")
        if arguments.events:
            printEvent(
                {
                    "type": "failure",
                    "code": "report_unreadable",
                    "message": "The report could not be read. Check the file and try again.",
                }
            )
        return 1
    if arguments.events:
        printEvent({"type": "result", "result": result})
    else:
        print(json.dumps(result))
    return 0
