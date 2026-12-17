"""Reads every registered Executive Summary into data/towns/finances/ (extracted/, issues/, documents.csv), then prints
what changed against the files it replaced. Run through `composer data:finances:extract`."""

import argparse
import logging
import os
from collections import Counter, defaultdict
from concurrent.futures import ProcessPoolExecutor
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

from parsing.checks import (
    checkRestatements,
    checkWithNeighbours,
    crossGovernmentDuplicates,
    implausibleChanges,
    repairWithPreviousReport,
    storableFigures,
)
from parsing.models import Figure, Finding, ParseResult, finding, findingRow
from parsing.report import readExecutiveSummary
from parsing.settings import FINANCES, LOG_FILE, ROOT, SUMMARIES, VERSION, readCsv, sha256, writeCsv
from parsing.table import defaultCatalog

EXTRACTED_COLUMNS = [
    "psgc_code",
    "town",
    "reported_in_year",
    "document_kind",
    "fiscal_year",
    "line_code",
    "basis",
    "value",
    "definition_variant",
    "source_label",
    "location",
    "document_sha256",
    "extractor_version",
    "input_values",
]
ISSUE_COLUMNS = [
    "psgc_code",
    "town",
    "reported_in_year",
    "severity",
    "kind",
    "family",
    "line_code",
    "message",
    "location",
    "document_kind",
    "document_sha256",
    "fiscal_year",
    "printed",
    "expected",
    "difference",
]
DOCUMENT_COLUMNS = [
    "psgc_code",
    "town",
    "fiscal_year",
    "kind",
    "availability",
    "file",
    "source_url",
    "sha256",
    "checked_on",
]
# What identifies one extracted figure across runs.
KEY_FIELDS = ("psgc_code", "reported_in_year", "document_kind", "fiscal_year", "line_code", "basis")

log = logging.getLogger("coa")
# Reading is the slow part and each report reads on its own; past six workers the disk, not the CPU, sets the pace.
MAX_WORKERS = 6


@dataclass
class SourceReading:
    """One registered report as a worker read it: the parse, or the finding that replaces it, and the log lines the
    worker wrote, replayed by the parent in report order so the log reads the same with any number of workers."""

    result: ParseResult | None = None
    failure: Finding | None = None
    logLines: list[tuple[int, str]] = field(default_factory=list)


class _Collector(logging.Handler):
    def __init__(self) -> None:
        super().__init__(logging.DEBUG)
        self.lines: list[tuple[int, str]] = []

    def emit(self, record: logging.LogRecord) -> None:
        # The message with any exception traceback, as the file handler would write it.
        self.lines.append((record.levelno, logging.Formatter("%(message)s").format(record)))


def addArguments(parser: argparse.ArgumentParser) -> None:
    parser.add_argument(
        "--workers",
        type=int,
        default=min(os.cpu_count() or 1, MAX_WORKERS),
        help=f"Processes that read reports at once (default: CPU count up to {MAX_WORKERS}; 1 reads in this process)",
    )


def run(arguments: argparse.Namespace) -> int:
    configureLogging()
    extract(workers=max(1, arguments.workers))
    return 0


def readSource(source: dict[str, str]) -> SourceReading:
    """Read one registered report, with the log lines it wrote."""
    collector = _Collector()
    log.addHandler(collector)
    logging.getLogger("pdfminer").setLevel(logging.ERROR)
    try:
        reading = _read(source)
    finally:
        log.removeHandler(collector)
    reading.logLines = collector.lines
    return reading


def _read(source: dict[str, str]) -> SourceReading:
    """A file whose checksum differs from sources.csv, before or after reading, gives no figures."""
    year, path = int(source["year"]), SUMMARIES / source["file"]
    try:
        if sha256(path) != source["sha256"]:
            return SourceReading(
                failure=finding("checksum_mismatch", "File differs from sources.csv; no figures emitted")
            )
        result = readExecutiveSummary(
            path, year, *defaultCatalog(), expectedTown=source["town"], expectedProvince="Cagayan"
        )
        if sha256(path) != source["sha256"]:
            return SourceReading(
                failure=finding("checksum_mismatch", "Source changed during extraction; no figures emitted")
            )
        return SourceReading(result=result)
    except Exception as error:
        # One unreadable file must not stop the run; its figures are simply absent and the finding says why.
        log.exception("%s %s: parser failed", year, source["town"])
        return SourceReading(
            failure=finding("parser_failed", f"{type(error).__name__}: {error}; see tools/coa/logs/extract.log")
        )


def readSources(sources: list[dict[str, str]], workers: int) -> list[SourceReading]:
    if workers == 1:
        readings = [readSource(source) for source in sources]
    else:
        with ProcessPoolExecutor(workers) as pool:
            readings = list(pool.map(readSource, sources, chunksize=4))
    return readings


def configureLogging() -> None:
    """Everything goes to tools/coa/logs/extract.log, rewritten each run; warnings and errors also print."""
    LOG_FILE.parent.mkdir(exist_ok=True)
    fileHandler = logging.FileHandler(LOG_FILE, mode="w", encoding="utf-8")
    fileHandler.setFormatter(logging.Formatter("%(asctime)s %(levelname)s %(message)s"))
    consoleHandler = logging.StreamHandler()
    consoleHandler.setLevel(logging.WARNING)
    consoleHandler.setFormatter(logging.Formatter("%(levelname)s %(message)s"))
    log.setLevel(logging.DEBUG)
    log.handlers = [fileHandler, consoleHandler]
    logging.getLogger("pdfminer").setLevel(logging.ERROR)


def extract(output: Path = FINANCES, workers: int = 1) -> None:
    """Every report is read on its own, by `workers` processes; checks across reports and governments then run in
    (year, town) order, so the files written do not depend on the number of workers."""
    output = output.resolve()
    log.info("Extractor version %s", VERSION)
    catalog, aliases = defaultCatalog()
    sources = readCsv(SUMMARIES / "sources.csv")
    extracted: dict[int, list[dict]] = defaultdict(list)
    issues: dict[int, list[dict]] = defaultdict(list)
    byTown: dict[str, dict[int, list[Figure]]] = defaultdict(dict)
    read: dict[tuple[str, int], tuple[dict[str, Any], ParseResult, list[Finding]]] = {}
    ordered = sorted(sources, key=lambda row: (int(row["year"]), row["town"]))

    for source, reading in zip(ordered, readSources(ordered, workers), strict=True):
        year = int(source["year"])
        document = documentFields(source, year)
        for level, line in reading.logLines:
            log.log(level, line)
        if reading.result is None:
            issues[year].append(findingRow(document, reading.failure))
            continue
        result = reading.result
        documentFindings = repairWithPreviousReport(result, byTown[source["psgc_code"]].get(year - 1, []), year)
        documentFindings += result.findings
        byTown[source["psgc_code"]][year] = result.figures
        read[(source["psgc_code"], year)] = (document, result, documentFindings)

    # A blank cell can be proven by the next report, so these checks wait until every report is read.
    for source in ordered:
        code, year = source["psgc_code"], int(source["year"])
        if (code, year) not in read:
            continue
        document, result, documentFindings = read[(code, year)]
        checked = checkWithNeighbours(
            result,
            documentFindings,
            byTown[code].get(year - 1, []),
            byTown[code].get(year + 1, []),
            year,
            catalog,
            aliases,
        )
        figures, documentFindings = checked.figures, checked.findings
        byTown[code][year] = figures
        storedFigures = storableFigures(figures, catalog)
        extracted[year] += [extractedRow(document, figure) for figure in storedFigures]
        issues[year] += [findingRow(document, item) for item in documentFindings]
        logDocument(f"{year} {source['town']} executive summary", len(storedFigures), documentFindings)

    for code, reports in byTown.items():
        for year, findings in checkRestatements(reports).items():
            source = next(row for row in sources if row["psgc_code"] == code and int(row["year"]) == year)
            issues[year] += [findingRow(documentFields(source, year), item) for item in findings]

    allRows = [row for rows in extracted.values() for row in rows]
    for row in crossGovernmentDuplicates(allRows) + implausibleChanges(allRows):
        issues[int(row["reported_in_year"])].append(row)

    # The committed CSVs are the one source of truth: source errors stay visible in issues/ and Pending until signed off.
    before = observations(output) if (output / "extracted").is_dir() else {}
    (output / "extracted").mkdir(parents=True, exist_ok=True)
    (output / "issues").mkdir(parents=True, exist_ok=True)
    for year in sorted(extracted.keys() | issues.keys()):
        writeCsv(output / "extracted" / f"{year}.csv", EXTRACTED_COLUMNS, extracted[year])
        writeCsv(
            output / "issues" / f"{year}.csv",
            ISSUE_COLUMNS,
            sorted(issues[year], key=lambda row: (row["town"], row["severity"], row["kind"], row["line_code"])),
        )
    writeCsv(output / "documents.csv", DOCUMENT_COLUMNS, documentRegister(sources))
    printSummary(extracted, issues, len(sources))
    printChanges(before, observations(output))


def documentFields(source: dict[str, str], year: int) -> dict[str, Any]:
    """A source register row in the shape findingRow() reads."""
    return {
        "psgc_code": source["psgc_code"],
        "town": source["town"],
        "reported_in_year": year,
        "document_kind": "executive_summary",
        "document_sha256": source["sha256"],
    }


def extractedRow(document: dict[str, Any], figure: Figure) -> dict[str, Any]:
    return {
        **document,
        "fiscal_year": figure.fiscalYear,
        "line_code": figure.lineCode,
        "basis": "actual",
        "value": f"{figure.value:.2f}",
        "definition_variant": figure.variant or "",
        "source_label": figure.sourceLabel,
        "location": f"page {figure.page}",
        "extractor_version": VERSION,
        # Executive Summary figures are printed, never computed from inputs.
        "input_values": "[]",
    }


def documentRegister(sources: list[dict]) -> list[dict]:
    """Every town and year in the collected range, including years COA has not published."""
    towns = {row["psgc_code"]: row["town"] for row in sources}
    years = sorted({int(row["year"]) for row in sources})
    held = {(row["psgc_code"], int(row["year"])): row for row in sources}
    checked = {int(row["year"]): max(r["retrieved_on"] for r in sources if r["year"] == row["year"]) for row in sources}
    rows = []
    for year in years:
        for code, town in sorted(towns.items(), key=lambda item: item[1]):
            source = held.get((code, year))
            rows.append(
                {
                    "psgc_code": code,
                    "town": town,
                    "fiscal_year": year,
                    "kind": "executive_summary",
                    "availability": "available" if source else "not_published",
                    "file": f"executive-summaries/{source['file']}" if source else "",
                    "source_url": source["source_url"] if source else "",
                    "sha256": source["sha256"] if source else "",
                    "checked_on": source["retrieved_on"] if source else checked[year],
                }
            )
    return rows


def observations(folder: Path) -> dict[tuple[str, ...], dict[str, str]]:
    found = {}
    for path in sorted((folder / "extracted").glob("*.csv")):
        for row in readCsv(path):
            key = tuple(row[field] for field in KEY_FIELDS)
            if key in found:
                raise ValueError(f"Duplicate observation key: {key}")
            found[key] = row
    return found


def printChanges(before: dict, after: dict) -> None:
    """What this run changed against the files it replaced, so a reviewer reads the diff before importing."""
    added = [after[key] for key in sorted(after.keys() - before.keys())]
    removed = [before[key] for key in sorted(before.keys() - after.keys())]
    changed = [
        key for key in sorted(before.keys() & after.keys()) if before[key].get("value") != after[key].get("value")
    ]
    messages = [
        f"Compared with the previous files: {len(added)} added, {len(removed)} removed, {len(changed)} values changed"
    ]
    byDocument = Counter()
    for change, rows in (("added", added), ("removed", removed)):
        byDocument.update((row["reported_in_year"], row["town"], row["document_kind"], change) for row in rows)
    for (year, town, kind, change), count in sorted(byDocument.items()):
        messages.append(f"  {year} {town} {kind}: {count} {change}")
    for key in changed:
        fields = dict(zip(KEY_FIELDS, key))
        messages.append(
            f"  {fields['reported_in_year']} {fields['psgc_code']} {fields['document_kind']} {fields['fiscal_year']} "
            f"{fields['line_code']}: {before[key].get('value')} -> {after[key].get('value')}"
        )
    for message in messages:
        print(message)
        log.info(message)


def logDocument(name: str, figureCount: int, documentFindings: list[Finding]) -> None:
    log.info("%s: %d figures stored", name, figureCount)
    for item in documentFindings:
        level = {"error": logging.ERROR, "warning": logging.WARNING}.get(item.severity, logging.INFO)
        log.log(level, "%s: %s %s %s", name, item.kind, item.lineCode, item.message)


def printSummary(extracted: dict[int, list[dict]], issues: dict[int, list[dict]], documentsRead: int) -> None:
    rows = [row for yearRows in extracted.values() for row in yearRows]
    current = {
        (row["psgc_code"], row["reported_in_year"], row["line_code"])
        for row in rows
        if row["fiscal_year"] == row["reported_in_year"]
    }
    print(f"Documents read: {documentsRead}")
    print(f"Figures extracted: {len(rows)}")
    for code in (
        "performance.revenue",
        "performance.expenses",
        "budget.appropriations_current",
        "budget.obligations_current",
    ):
        print(f"  {code}: {sum(1 for key in current if key[2] == code)} of {documentsRead} reports")
    severities = Counter(row["severity"] for yearRows in issues.values() for row in yearRows)
    kinds = Counter((row["severity"], row["kind"]) for yearRows in issues.values() for row in yearRows)
    print(f"Issues: {dict(severities)}")
    for (severity, kind), count in sorted(kinds.items()):
        print(f"  {severity} {kind}: {count}")
    print(f"Log: {LOG_FILE.relative_to(ROOT).as_posix()}")
