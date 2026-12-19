"""The parser version, every repository path and the thresholds the checks share, and the helpers that read and
write the tool's files: what a file really is, its checksum, and atomic CSV and JSON writes."""

import csv
import hashlib
import json
import time
import zipfile
from decimal import Decimal
from pathlib import Path

# Bump when extraction rules change, so imported rows show which rules produced them.
VERSION = "2.0.0"

TOOL = Path(__file__).resolve().parents[1]
ROOT = TOOL.parents[1]
TOWNS = ROOT / "data" / "towns"
SUMMARIES = TOWNS / "executive-summaries"
WORKBOOKS = TOWNS / "financial-statements"
FINANCES = TOWNS / "finances"
CATALOG = FINANCES / "lines.csv"
LOG_FILE = TOOL / "logs" / "extract.log"
SOURCE_REVIEW = ROOT / "storage" / "app" / "source-review" / "coa"

# Owner rule, 26-11-14: every difference, even one centavo, is a finding so reviewers know. A difference of at most
# AUTO_LIMIT is a minor_difference warning that does not hold automatic sign-off; anything larger keeps its own
# finding and waits for a person. AUTO_LIMIT also bounds layout recognition (swapped or reversed change columns).
AUTO_LIMIT = Decimal("1.00")

# A change this large between consecutive years is shown only after a person confirms it (owner, 26-11-14).
CHANGE_FACTOR = Decimal("3")
# Smaller lines swing for ordinary reasons (one market fee, one grant), so only amounts this large are compared.
CHANGE_FLOOR = Decimal("1000000")
# The longest committed Executive Summary has 15 pages; a full Annual Audit Report runs past a hundred.
MAX_SUMMARY_PAGES = 35

# An amount is under a column when its right edge is within this share of the gap between the two year columns from
# that column's edge, and at least the rest of the gap from every other column. Learned per page, so no coordinate is
# fixed; the 348 committed reports place every clean figure in its own year this way (shadow run "26-12-18").
POSITION_MARGIN = 0.2

# Older Gattaran summaries wrap the expense label and its qualifier across six lines.
LABEL_LINES = 8


def fileType(path: Path) -> str | None:
    """ "pdf", "xlsx" (an Office Open XML workbook), "zip" (any other archive), or None when unrecognized.

    Read from the first bytes, so a reader never trusts a filename or a declared kind.
    """
    with path.open("rb") as handle:
        head = handle.read(8)
    if head.startswith(b"%PDF-"):
        return "pdf"
    if head.startswith(b"PK\x03\x04"):
        try:
            with zipfile.ZipFile(path) as archive:
                return "xlsx" if "xl/workbook.xml" in archive.namelist() else "zip"
        except zipfile.BadZipFile:
            return None
    return None


def sha256(path: Path) -> str:
    with path.open("rb") as source:
        return hashlib.file_digest(source, "sha256").hexdigest()


def readCsv(path: Path) -> list[dict]:
    with path.open(encoding="utf-8-sig", newline="") as handle:
        return list(csv.DictReader(handle))


def writeCsv(path: Path, columns: list[str], rows: list[dict]) -> None:
    temporary = path.with_suffix(".tmp")
    with temporary.open("w", encoding="utf-8", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=columns, lineterminator="\n")
        writer.writeheader()
        writer.writerows(rows)
    replaceFile(temporary, path)


def writeJson(path: Path, value) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary = path.with_suffix(".tmp")
    temporary.write_text(json.dumps(value, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    replaceFile(temporary, path)


def replaceFile(temporary: Path, path: Path) -> None:
    for attempt in range(6):
        try:
            temporary.replace(path)
            return
        except PermissionError:
            if attempt == 5:
                raise
            # Windows readers can briefly lock the previous file during replacement.
            time.sleep(0.05 * (attempt + 1))
