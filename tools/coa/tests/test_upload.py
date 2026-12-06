"""An uploaded report is read the same way with or without live progress, and only a PDF is ever read (D49)."""

import json
import os
import subprocess
import sys
import zipfile

import pytest

from commands.upload import EventOutput, readUpload
from parsing import reader
from parsing.models import confidenceScore
from parsing.report import readExecutiveSummary
from parsing.settings import ROOT, TOOL
from parsing.table import defaultCatalog

PDF = ROOT / "data/towns/executive-summaries/2025/Tuguegarao-City/Tuguegarao-City-Executive-Summary-2025.pdf"
FS = ROOT / "data/towns/financial-statements/2025/Tuguegarao-City/Tuguegarao-City-FS-2025.xlsx"
CLI = TOOL / "cli.py"
CATALOG, ALIASES = defaultCatalog()


def testProgressAndDefaultUploadHaveIdenticalFinancialOutput():
    events = []

    streamed = readUpload(PDF, 2025, events.append)
    plain = readUpload(PDF, 2025)

    assert streamed == plain
    # The queue job reads exactly these keys (app/Services/FinanceParserStream.php).
    assert set(streamed) == {"parser_version", "source_sha256", "figures", "issues", "confidence"}
    assert streamed["confidence"] == confidenceScore(streamed["figures"], streamed["issues"])
    assert events[0]["stage"] == "scanning"
    assert any(event["type"] == "figure" and event["figure"]["value"] == "1679019473.60" for event in events)
    assert events[-1]["type"] == "replace"
    assert events[-1]["figures"] == streamed["figures"]


def testFallbackDoesNotReadAnEngineTwice(monkeypatch):
    original = reader.readPages
    calls = []

    def incomplete(path, engine):
        calls.append(engine)
        pages = original(path, engine)
        if engine == "pdfplumber":
            return [(number, text.replace("Financial Highlights", "Missing Heading")) for number, text in pages]
        return pages

    monkeypatch.setattr(reader, "readPages", incomplete)
    result = readExecutiveSummary(PDF, 2025, CATALOG, ALIASES)

    assert result.figures
    assert calls.count("pdfplumber") == 1
    assert calls.count("pdfium") == 1


def testCommandFlushesEventsBeforeExitAndKeepsPlainJsonCompatible():
    command = [sys.executable, "-u", str(CLI), "upload", str(PDF), "2025"]
    # communicate() must not bypass bytes read ahead by a buffered text readline().
    process = subprocess.Popen(command + ["--events"], stdout=subprocess.PIPE, stderr=subprocess.PIPE, bufsize=0)
    try:
        first = json.loads(process.stdout.readline())
        stillRunning = process.poll() is None
        remaining, error = process.communicate(timeout=60)
    finally:
        if process.poll() is None:
            process.kill()
            process.communicate()

    assert first["stage"] == "scanning"
    assert stillRunning
    assert process.returncode == 0, error
    events = [json.loads(line) for line in remaining.splitlines()]
    assert events[-1]["type"] == "result"
    assert sum(event["type"] == "result" for event in events) == 1
    plain = subprocess.run(command, capture_output=True, text=True, encoding="utf-8", check=True)
    assert json.loads(plain.stdout) == events[-1]["result"]
    result = events[-1]["result"]
    assert result["confidence"] == confidenceScore(result["figures"], result["issues"])


def testUnreadableFileEmitsSafeFailureWithoutResult(tmp_path):
    source = tmp_path / "broken.pdf"
    source.write_text("not a PDF", encoding="utf-8")
    process = subprocess.run(
        [sys.executable, str(CLI), "upload", str(source), "2025", "--events"],
        capture_output=True,
        text=True,
        encoding="utf-8",
    )

    events = [json.loads(line) for line in process.stdout.splitlines()]
    assert process.returncode != 0
    assert events[-1]["type"] == "failure"
    assert str(tmp_path) not in events[-1]["message"]
    assert not any(event["type"] == "result" for event in events)


def testWindowsPipeEncodingPreservesUnicodeSourceLabels():
    process = subprocess.run(
        [sys.executable, str(CLI), "upload", str(PDF), "2025", "--events"],
        env={**os.environ, "PYTHONIOENCODING": "cp1252"},
        capture_output=True,
        check=True,
    )

    events = [json.loads(line) for line in process.stdout.decode("utf-8").splitlines()]
    result = events[-1]["result"]
    assert len(result["figures"]) == 20
    revenue = next(
        row for row in result["figures"] if row["line_code"] == "performance.revenue" and row["fiscal_year"] == 2025
    )
    assert revenue["value"] == "1679019473.60"


@pytest.mark.parametrize("pace", ["-0.1", "1.5", "nan"])
def testPaceOutsideOneSecondIsRefused(pace):
    process = subprocess.run(
        [sys.executable, str(CLI), "upload", str(PDF), "2025", "--pace", pace],
        capture_output=True,
        text=True,
        encoding="utf-8",
    )

    assert process.returncode == 2
    assert "Pace must be between 0 and 1 second" in process.stderr


def testInteractivePacingDelaysOnlyRealWorkAndNeverExceedsItsBudget(monkeypatch, capsys):
    sleeps = []
    monkeypatch.setattr("commands.upload.time.sleep", sleeps.append)
    output = EventOutput(0.5, 0.75)
    events = [
        {"type": "stage", "stage": "scanning"},
        {"type": "scan", "location": "page 1"},
        {"type": "figure", "figure": {"value": "20.00"}},
        {"type": "scan", "location": "page 2"},
        {"type": "result", "result": {}},
    ]

    for event in events:
        output(event)

    assert sleeps == [0.5, 0.25]
    assert [json.loads(line) for line in capsys.readouterr().out.splitlines()] == events


def testAWorkbookIsRefusedAndLeftUntouched():
    before = FS.read_bytes()

    with pytest.raises(ValueError, match="Only an Executive Summary PDF"):
        readUpload(FS, 2025)

    assert FS.read_bytes() == before


def testAnArchiveOrAWorkbookNamedPdfIsRefused(tmp_path):
    archive = tmp_path / "reports.zip"
    with zipfile.ZipFile(archive, "w") as bundle:
        bundle.write(FS, "07-Tuguegarao-FS.xlsx")
    disguised = tmp_path / "summary.pdf"
    disguised.write_bytes(FS.read_bytes())

    for path in (archive, disguised):
        with pytest.raises(ValueError, match="Only an Executive Summary PDF"):
            readUpload(path, 2025)
