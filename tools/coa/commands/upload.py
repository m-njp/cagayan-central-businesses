"""Reads one uploaded Executive Summary for the queue job (app/Jobs/ExtractFinanceUpload.php).

Prints the result as JSON; with --events, prints JSON progress lines first and the result as the last line.
"""

import argparse
import json
import logging
import time
from pathlib import Path
from typing import Any

from parsing.checks import checkReportArithmetic, unexplainedCells
from parsing.models import Figure, Progress, confidenceScore, emit, findingJson
from parsing.report import readExecutiveSummary
from parsing.settings import VERSION, fileType, sha256
from parsing.table import CatalogLine, defaultCatalog

PACE_BUDGET_SECONDS = 20  # total pacing per run, well inside the queue job timeout


def readUpload(
    path: Path,
    year: int,
    progress: Progress = None,
    expectedTown: str | None = None,
    expectedProvince: str | None = None,
) -> dict[str, Any]:
    """Read one Executive Summary PDF. Workbooks and archives are kept as sources, never read (D49)."""
    if fileType(path) != "pdf":
        raise ValueError("Only an Executive Summary PDF can be read; workbooks stay in the source library")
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
    result = readExecutiveSummary(
        path, year, catalog, aliases, documentProgress if progress else None, expectedTown, expectedProvince
    )
    result.findings += checkReportArithmetic(result.figures, result.printedChanges, year)
    # An upload has no neighbouring reports, so a blank cell stays held for the reviewer.
    result.findings += unexplainedCells(result.figures, result.findings, year)
    if not result.figures and sum(item.kind == "engine_failed" for item in result.findings) == 2:
        raise ValueError("Neither PDF reader could open this report")
    issues = []
    for item in result.findings:
        issue = findingJson(item, sourceHash)
        issues.append(issue)
        emit(progress, "issue", issue=issue, document_kind="executive_summary")
    figures = [figureJson(figure) for figure in result.figures if isDisplayed(figure.lineCode, catalog)]
    emit(progress, "replace", document_kind="executive_summary", figures=figures)
    if sha256(path) != sourceHash:
        raise ValueError("The input source changed during extraction; no final result is safe to save")
    return {
        "parser_version": VERSION,
        "source_sha256": sourceHash,
        "figures": figures,
        "issues": issues,
        "confidence": confidenceScore(figures, issues),
    }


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


def run(arguments: argparse.Namespace) -> int:
    output = EventOutput(arguments.pace)
    try:
        result = readUpload(
            arguments.file, arguments.year, output if arguments.events else None, arguments.town, arguments.province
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
