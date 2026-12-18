"""Reads one Executive Summary PDF into figures and findings, with the fallback ladder:

1. pdfplumber reads the table, and pdfium confirms every amount.
2. When pdfplumber misses a core line or fails, pdfium reads the table instead, and pdfplumber confirms it.
3. Whatever neither reader can prove stays a finding for a reviewer.

Every amount one reader takes must be found by the other reader too, and the report must name the local
government and province its source register entry expects."""

import logging
import re
import unicodedata
from collections import defaultdict
from collections.abc import Callable
from dataclasses import dataclass, replace
from decimal import Decimal
from functools import partial
from pathlib import Path

from parsing import geometry, reader
from parsing.checks import checkReportArithmetic
from parsing.models import Figure, Finding, ParseResult, Progress, TableRow, Word, emit, family, finding
from parsing.reader import TOKEN, formatPeso, joinSplitDigits, lineAmounts, parseAmount
from parsing.settings import LABEL_LINES, MAX_SUMMARY_PAGES
from parsing.table import (
    CORE,
    HEADER_YEARS,
    START,
    Alias,
    CatalogLine,
    defaultCatalog,
    heldBack,
    lineLabel,
    matchLabel,
    matchWrappedLabel,
    readHighlights,
    withheldKind,
)

GOVERNMENT_NAME = re.compile(r"(?=\b(?:municipality|(?:municipal|city)\s+government|city)\s+of\s+(.{1,250}))", re.I)
AUDIT_SCOPE = re.compile(r"audit covered|accounts and operations|financial statements of", re.I)


@dataclass(frozen=True)
class NamedGovernment:
    page: int
    # The text after "Municipality of", up to 250 characters.
    text: str
    # True when the name follows the audit scope sentence ("the audit covered ... the Municipality of X").
    inAuditScope: bool


def normalizeTownName(text: str) -> str:
    """Lowercase ASCII words, with Sta. and Sto. spelled out, so "Sto. Niño" matches "Santo Niño"."""
    text = unicodedata.normalize("NFKD", text).encode("ascii", "ignore").decode().lower()
    text = re.sub(r"\bsta\b", "santa", text)
    text = re.sub(r"\bsto\b", "santo", text)
    return re.sub(r"[^a-z]+", " ", text).strip()


def checkIdentity(
    pages: list[tuple[int, str]], expectedTown: str | None, expectedProvince: str | None = None
) -> list[Finding]:
    if not expectedTown:
        return []
    earlyPages = [(number, text[:8000]) for number, text in pages if number <= 3]
    identities = _namedGovernments(earlyPages)
    words = normalizeTownName(expectedTown).removesuffix(" city").split()
    pattern = r"^" + r"\s*".join(re.escape(word) for word in words) + r"\b"

    def names(item: NamedGovernment) -> bool:
        return bool(words) and re.match(pattern, normalizeTownName(item.text)) is not None

    auditIdentities = [item for item in identities if item.inAuditScope]
    conflict = []
    if auditIdentities:
        matched = [item for item in auditIdentities if names(item)]
        # Lasam 2017 opens "The Municipality of Lasam", then says "the audit covered ... the Municipality of Abulug".
        # Only the introduction's own subject counts, never a neighbor it mentions later.
        introduction = next((item for item in identities if not item.inAuditScope), None)
        others = [introduction] if introduction and names(introduction) else []
        if not matched and others:
            other = re.split(r"[.;,\r\n]| for the year", auditIdentities[0].text, maxsplit=1)[0].strip()
            conflict = [
                finding(
                    "identity_text_conflict",
                    f"The title and introduction describe {expectedTown}, but the audit scope paragraph names {other}. The "
                    f"figures are kept under {expectedTown}; the scope paragraph appears to be carried over from another "
                    "report.",
                    page=auditIdentities[0].page,
                )
            ]
            matched = others
        if not conflict:
            identities = auditIdentities
    else:
        matched = [item for item in identities if names(item)]
    if matched:
        return conflict + _checkProvince(earlyPages, matched, expectedProvince)
    # Some city reports print the municipality as a standalone title before Executive Summary.
    firstPage = next((text for number, text in pages if number == 1), "")
    title = " ".join(firstPage.splitlines()[:12])
    titled = re.search(r"\b" + pattern.removeprefix("^"), normalizeTownName(title))
    if not identities and words and titled and re.search(r"executive summary", title, re.I):
        if expectedProvince and not re.search(
            r"\b" + re.escape(normalizeTownName(expectedProvince)) + r"\b", normalizeTownName(title)
        ):
            return [
                finding(
                    "province_unconfirmed",
                    f"The report title names the municipality but not the Province of {expectedProvince}. The report was "
                    "matched by municipality name and its entry in the source register.",
                    page=1,
                )
            ]
        return []
    if identities:
        return [
            finding(
                "municipality_mismatch",
                f"The opening pages name a different local government, not {expectedTown}. The figures are held back until "
                "the source is confirmed.",
                page=identities[0].page,
            )
        ]
    return [
        finding(
            "municipality_unconfirmed",
            f"The opening pages do not name {expectedTown}. The report was matched by its entry in the source register; "
            "confirm the municipality on the page.",
            page=1,
        )
    ]


def _namedGovernments(earlyPages: list[tuple[int, str]]) -> list[NamedGovernment]:
    found = []
    for number, text in earlyPages:
        header = re.sub(r"\s+", " ", text)
        for match in GOVERNMENT_NAME.finditer(header):
            before = header[max(0, match.start() - 100) : match.start()]
            found.append(NamedGovernment(number, match[1], AUDIT_SCOPE.search(before) is not None))
    return found


def _checkProvince(
    earlyPages: list[tuple[int, str]], matched: list[NamedGovernment], expectedProvince: str | None
) -> list[Finding]:
    if not expectedProvince:
        return []
    provincePattern = r"\b" + re.escape(normalizeTownName(expectedProvince)) + r"\b"
    # Province headers precede the government; later geographic neighbors are not its identity.
    identityHeaders = []
    for _, text in earlyPages:
        headerLines = text.splitlines()
        governmentLine = next(
            (
                index
                for index, line in enumerate(headerLines)
                if re.search(r"\b(?:municipality|city|government)\s+of\b", line, re.I)
            ),
            0,
        )
        identityHeaders.extend(headerLines[:governmentLine])
    identityText = "\n".join(identityHeaders)
    identityText += "\n" + "\n".join(re.split(r"[.;\r\n]", item.text, maxsplit=1)[0] for item in matched)
    explicit = re.search(r"\bprovince\s+of\s+([^\r\n,;.]{1,80})", identityText, re.I)
    if explicit and not re.match(provincePattern, normalizeTownName(explicit[1])):
        return [
            finding(
                "province_mismatch",
                f"The report names a province other than {expectedProvince}. A municipality of the same name may exist "
                "elsewhere; the figures are held back until the source is confirmed.",
                page=matched[0].page,
            )
        ]
    if explicit is None and not any(re.search(provincePattern, normalizeTownName(item.text)) for item in matched):
        return [
            finding(
                "province_unconfirmed",
                f"The opening pages name the municipality but not the Province of {expectedProvince}. The report was "
                "matched by municipality name and its entry in the source register.",
                page=matched[0].page,
            )
        ]
    return []


# Wording only an audit document carries. 17 real summaries print it on pages 4 to 7 only, so every page is searched.
COA_MARKER = re.compile(
    r"commission on audit|annual audit report|independent auditor|audit opinion|auditor.s report"
    r"|significant audit observations|status of implementation of prior year",
    re.I,
)
EXECUTIVE_SUMMARY = re.compile(r"executive\s+summary", re.I)
YEAR_ENDED = re.compile(r"\byear\s+ended\s+(?:december\s+31,?\s*)?(20\d\d)\b", re.I)
# pdfplumber reads this many opening pages to confirm an identity or year refusal.
CONFIRM_PAGES = 5


def admitUpload(
    path: Path, reportYear: int, expectedTown: str | None = None, expectedProvince: str | None = None
) -> Finding | None:
    """Whether an uploaded file is the expected COA Executive Summary, decided before the parser reads it.

    Only a clear wrong file is refused: another kind of document, another government or year, a password, or no
    text. A right file the parser then cannot read stays the year's source. Identity and year refusals need the two
    readers to agree."""
    try:
        totalPages = reader.inspectPageCount(path)
    except reader.EncryptedPdfError:
        return finding(
            "encrypted_pdf", "This PDF needs a password to open. Upload the file as published by COA.", page=1
        )
    if totalPages > MAX_SUMMARY_PAGES:
        return documentKindFinding([], totalPages)
    pages = reader.readPages(path, reader.ENGINES[1])
    if refusal := documentKindFinding(pages, totalPages):
        return refusal
    if documentFinding(pages, reportYear, expectedTown, expectedProvince) is None:
        return None
    return documentFinding(
        reader.readFirstPages(path, min(CONFIRM_PAGES, totalPages)), reportYear, expectedTown, expectedProvince
    )


def documentKindFinding(pages: list[tuple[int, str]], totalPages: int) -> Finding | None:
    """A file that is not an Executive Summary at all: too long, without text, or not from COA."""
    if totalPages > MAX_SUMMARY_PAGES:
        return finding(
            "wrong_document_kind",
            f"This PDF has {totalPages} pages, which suggests a full Annual Audit Report. Upload the Executive Summary "
            "PDF only.",
        )
    if not any(text.strip() for _, text in pages):
        return finding(
            "no_text_layer",
            "This PDF has no readable text and appears to be a scanned copy. Upload the PDF as published by COA.",
            page=1,
        )
    if not any(COA_MARKER.search(text) for _, text in pages):
        return finding(
            "not_coa_report",
            "This file is not a COA Executive Summary. Upload the Executive Summary PDF published by the Commission on "
            "Audit.",
            page=1,
        )
    if not any(EXECUTIVE_SUMMARY.search(text) for number, text in pages if number <= 3):
        return finding(
            "wrong_document_kind",
            "This is a COA document but not an Executive Summary. Upload the Executive Summary PDF only.",
            page=1,
        )
    return None


def documentFinding(
    pages: list[tuple[int, str]], reportYear: int, expectedTown: str | None, expectedProvince: str | None
) -> Finding | None:
    """An Executive Summary for another government or another year."""
    identity = next(
        (item for item in checkIdentity(pages, expectedTown, expectedProvince) if item.severity == "error"), None
    )
    if identity and identity.kind == "municipality_mismatch":
        return finding(
            "municipality_mismatch",
            f"This report names another local government, not {expectedTown}. Upload the Executive Summary for "
            f"{expectedTown}.",
            page=identity.page,
        )
    if identity and identity.kind == "province_mismatch":
        return finding(
            "province_mismatch",
            f"This report names a province other than {expectedProvince}. Upload the Executive Summary for "
            f"{expectedTown}, {expectedProvince}.",
            page=identity.page,
        )
    if (printed := printedReportYear(pages)) and printed != reportYear:
        return finding(
            "document_year_mismatch",
            f"This is the {printed} Executive Summary, not the {reportYear} report. Upload the report for {reportYear}.",
            page=1,
        )
    return None


def printedReportYear(pages: list[tuple[int, str]]) -> int | None:
    """The year a report covers, only when its highlights heading names it twice: the column header's first year and
    the "year ended" statement. One reading alone can be a stale heading (header_years_stale)."""
    lines = reader.textLines(pages)
    start = next((index for index, (_, line) in enumerate(lines) if START.search(line)), None)
    if start is None:
        return None
    region = lines[start + 1 : start + 40]
    stated = YEAR_ENDED.search(" ".join(line for _, line in region[:12]))
    header = next((found for _, line in region if (found := HEADER_YEARS.search(line))), None)
    if stated is None or header is None or int(header[1]) != int(stated[1]):
        return None
    return int(stated[1])


# Where the label ends on a printed row: the first digit, currency mark or opening parenthesis.
LABEL_END = re.compile(r"[0-9₱$€£(]|P=?\s*[(−-]?[0-9]")

log = logging.getLogger("coa")


def confirmDigits(
    result: ParseResult,
    path: Path,
    engine: str,
    pageReader: Callable[[str], list[tuple[int, str]]] | None = None,
    reportYear: int | None = None,
    catalog: dict[str, CatalogLine] | None = None,
    aliases: list[Alias] | None = None,
) -> ParseResult:
    """The other reader must agree on line, fiscal column, sign, definition and page wherever it reads a row whole: its
    label and amounts on one line. Where it splits a row instead (pdfium prints Iguig 2017's amounts on the lines below
    each label, and ends Gattaran 2020's section early), the row's signed amounts must still be printed within three
    lines of that page, starting at a line whose label, with any wrapped lines above it, names the same catalog line."""
    if catalog is None or aliases is None:
        catalog, aliases = defaultCatalog()
    try:
        sourcePages = pageReader(engine) if pageReader else reader.readPages(path, engine)
        reportYear = reportYear or max((figure.fiscalYear for figure in result.figures), default=0)
        reference = readHighlights(reader.textLines(sourcePages), reportYear, catalog, aliases)
    except Exception:
        log.exception("%s: %s could not confirm the digits", path.name, engine)
        result.findings.append(
            finding(
                "digits_unconfirmed",
                "The second PDF reader could not open the report, so no amount on it could be confirmed independently.",
            )
        )
        return result
    result.findings = _confirmBlankCells(result.findings, result.rows, reference.rows)
    result.rows += [replace(row, engine=engine) for row in reference.rows]
    pageLines = {number: [line.strip() for line in text.splitlines() if line.strip()] for number, text in sourcePages}
    wholeRows = {
        row.lineCode for row in reference.rows if row.status == "candidate" and _readWhole(row, catalog, aliases)
    }
    otherReading = {
        (figure.lineCode, figure.fiscalYear): figure for figure in reference.figures if figure.lineCode in wholeRows
    }
    rowValues = defaultdict(set)
    for figure in result.figures:
        rowValues[(figure.lineCode, figure.page)].add(figure.value)
    for figure in result.figures:
        other = otherReading.get((figure.lineCode, figure.fiscalYear))
        if other is not None:
            if (other.value, other.variant, other.page) == (figure.value, figure.variant, figure.page):
                continue
            if other.value == figure.value:
                problem = (
                    f"the second reader finds a different description in the line label on page {other.page} (for "
                    "example, whether subsidies are included)"
                )
            else:
                problem = f"the second reader reads {formatPeso(other.value)} on page {other.page}"
        elif _printedRow(
            pageLines.get(figure.page, []), figure.lineCode, rowValues[(figure.lineCode, figure.page)], catalog, aliases
        ):
            continue
        else:
            problem = (
                f"the second reader does not find this amount on the {catalog[figure.lineCode].label} line of that page"
            )
        result.findings.append(
            finding(
                "engine_disagreement",
                f"{catalog[figure.lineCode].label} for {figure.fiscalYear}: the first PDF reader reads "
                f"{formatPeso(figure.value)} on page {figure.page}, but {problem}. The PDF text may be damaged or misaligned; "
                "confirm the amount on the page.",
                lineCode=figure.lineCode,
                page=figure.page,
                fiscalYear=figure.fiscalYear,
            )
        )
    return result


def _confirmBlankCells(findings: list[Finding], rows: list[TableRow], reference: list[TableRow]) -> list[Finding]:
    """A blank cell needs both readers to print the same lone amount on the row. Otherwise the text is damaged or split
    (Rizal 2018 overlaps its assets amounts, and pdfium keeps only the first), so the row is held as an ordinary
    withheld row."""
    otherLone = {
        row.lineCode: parseAmount(row.tokens[0])
        for row in reference
        if row.status == "withheld" and len(row.tokens) == 1
    }
    ownLone = {row.lineCode: row for row in rows if row.status == "withheld" and len(row.tokens) == 1}
    confirmed = []
    for item in findings:
        own = ownLone.get(item.lineCode)
        if item.kind == "blank_cell" and own is not None and otherLone.get(item.lineCode) != item.printed:
            item = finding(
                withheldKind(own.raw), heldBack(item.lineCode, own.raw), lineCode=item.lineCode, page=item.page
            )
        confirmed.append(item)
    return confirmed


def _readWhole(row: TableRow, catalog: dict[str, CatalogLine], aliases: list[Alias]) -> bool:
    """The other reader's row carries its own label on the line with its amounts."""
    number = LABEL_END.search(row.raw)
    label = row.raw[: number.start()].rstrip(" (−–—-") if number else ""
    match = matchLabel(label, catalog, aliases) if label else None
    return match is not None and match.lineCode == row.lineCode


def _printedRow(
    pageText: list[str], code: str, values: set[Decimal], catalog: dict[str, CatalogLine], aliases: list[Alias]
) -> bool:
    for index, line in enumerate(pageText):
        if not values <= set().union(*(lineAmounts(nearby) for nearby in pageText[index : index + 3])):
            continue
        number = LABEL_END.search(line)
        label = line[: number.start()] if number else line
        match = matchWrappedLabel(
            label.rstrip(" (−–—-"),
            pageText[max(0, index - LABEL_LINES) : index],
            pageText[index + 1 : index + 2],
            catalog,
            aliases,
        )
        # An "Appropriations" line without its qualifier still carries the Current or Continuing amounts.
        if match is not None and (
            match.lineCode == code
            or match.variant == "unspecified_period"
            and match.lineCode.rsplit("_", 1)[0] == code.rsplit("_", 1)[0]
        ):
            return True
    return False


class PageCache:
    """Each engine reads the file at most once. A failure is remembered and raised again on the next request."""

    def __init__(self, path: Path, progress: Progress) -> None:
        self.path = path
        self.progress = progress
        self.read: dict[str, list[tuple[int, str]] | list[Word] | Exception] = {}
        self.boxes: dict[tuple[int, Word], str | Exception] = {}

    def raw(self, engine: str) -> list[tuple[int, str]]:
        if engine not in self.read:
            try:
                # Tests replace reader.readPages with a two-argument stand-in.
                self.read[engine] = (
                    reader.readPages(self.path, engine)
                    if self.progress is None
                    else reader.readPages(self.path, engine, self.progress)
                )
            except Exception as error:
                self.read[engine] = error
        cached = self.read[engine]
        if isinstance(cached, Exception):
            raise cached
        return cached

    def words(self, page: int) -> list[Word]:
        """pdfplumber's words on one page, read once; a failure is remembered and raised again."""
        key = f"words {page}"
        if key not in self.read:
            try:
                self.read[key] = reader.readWords(self.path, page)
            except Exception as error:
                self.read[key] = error
        cached = self.read[key]
        if isinstance(cached, Exception):
            raise cached
        return cached

    def boxText(self, page: int, word: Word) -> str:
        """What pdfium reads inside one word's box, read once; a failure is remembered and raised again."""
        key = (page, word)
        if key not in self.boxes:
            try:
                self.boxes[key] = reader.readBoxText(self.path, page, word)
            except Exception as error:
                self.boxes[key] = error
        cached = self.boxes[key]
        if isinstance(cached, Exception):
            raise cached
        return cached

    def joined(self, engine: str) -> list[tuple[int, str]]:
        """A digit spaced off its group is joined only where the other reader prints the joined amount on that page."""
        try:
            other = dict(self.raw(reader.otherEngine(engine)))
        except Exception:
            other = {}
        return [(number, joinSplitDigits(text, other.get(number, ""))) for number, text in self.raw(engine)]


def readExecutiveSummary(
    path: Path,
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
    progress: Progress = None,
    expectedTown: str | None = None,
    expectedProvince: str | None = None,
) -> ParseResult:
    """Read with pdfplumber; reread with pdfium only when pdfplumber misses a core line or fails outright."""
    pages = PageCache(path, progress)
    first, second = reader.ENGINES
    readWith = partial(
        _readWith,
        pages,
        reportYear=reportYear,
        catalog=catalog,
        aliases=aliases,
        progress=progress,
        expectedTown=expectedTown,
        expectedProvince=expectedProvince,
    )
    try:
        primary = readWith(first)
    except Exception as error:
        log.exception("%s: %s failed", path.name, first)
        primary = ParseResult(findings=[finding("engine_failed", f"{first}: {type(error).__name__}: {error}")])
    # A printing error in the report (Alcala 2018 "101,724,726,81") is not a reading failure; another engine cannot fix it.
    if not missingCore(primary, reportYear) and not readingErrors(primary):
        emit(progress, "stage", stage="checking", message="Confirming digits with the second PDF reader.")
        confirmed = confirmDigits(primary, path, second, pages.joined, reportYear, catalog, aliases)
        return readByPosition(confirmed, pages, first, reportYear, catalog, aliases)

    log.warning(
        "%s: %s missed %s, retrying with %s",
        path.name,
        first,
        ", ".join(missingCore(primary, reportYear)) or "the table",
        second,
    )
    emit(progress, "stage", stage="checking", message="Checking missing lines with the fallback PDF reader.")
    try:
        fallback = readWith(second)
    except Exception as error:
        log.exception("%s: %s failed", path.name, second)
        primary.findings.append(finding("engine_failed", f"{second}: {type(error).__name__}: {error}"))
        return primary
    if readingQuality(fallback, reportYear) >= readingQuality(primary, reportYear):
        log.warning("%s: %s found no more core lines; keeping the %s reading", path.name, second, first)
        confirmed = confirmDigits(primary, path, second, pages.joined, reportYear, catalog, aliases)
        return readByPosition(confirmed, pages, first, reportYear, catalog, aliases)
    log.warning("%s: read with the fallback engine %s", path.name, second)
    fallback.findings += [item for item in primary.findings if item.kind == "engine_failed"]
    fallback.findings.append(
        finding(
            "read_with_fallback_engine",
            "The first PDF reader could not read the full financial highlights table, so the amounts were taken from the "
            "second reader and confirmed against the first.",
        )
    )
    confirmed = confirmDigits(fallback, path, first, pages.joined, reportYear, catalog, aliases)
    return readByPosition(confirmed, pages, second, reportYear, catalog, aliases)


def _readWith(
    pages: PageCache,
    engine: str,
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
    progress: Progress,
    expectedTown: str | None,
    expectedProvince: str | None,
) -> ParseResult:
    joined = pages.joined(engine)
    if not any(text.strip() for _, text in joined):
        return ParseResult(
            findings=[
                finding(
                    "no_text_layer",
                    "The PDF has no readable text; it appears to be a scanned image. The amounts must be entered by a reviewer "
                    "from the page.",
                    page=1,
                )
            ]
        )
    # Only the first reader reports figures as they are found; the second only confirms.
    result = readHighlights(
        reader.textLines(joined), reportYear, catalog, aliases, progress if engine == reader.ENGINES[0] else None
    )
    result.findings += [
        finding(
            "page_without_text",
            f"Page {number} has no readable text. It may be blank or a scanned image; check the page for any amounts.",
            page=number,
        )
        for number, text in joined
        if not text.strip()
    ]
    identityFindings = checkIdentity(joined, expectedTown, expectedProvince)
    result.findings += identityFindings
    if any(item.severity == "error" for item in identityFindings):
        result.figures = []
    result.rows = [replace(row, engine=engine) for row in result.rows]
    return result


# The held findings where the printed position can settle a row.
POSITION_KINDS = ("blank_cell", "incomplete_row", "header_years_missing")


def readByPosition(
    result: ParseResult,
    pages: PageCache,
    engine: str,
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> ParseResult:
    """The last rung: where an amount is printed settles a row the text readers hold. It runs only for a lone amount
    beside a blank cell, a row split across lines and column headings printed on separate lines. A held amount is
    placed only with three proofs: it sits plainly under one column learned from the page's own clean rows, the second
    reader reads the same digits in that box, and the report's arithmetic gains no new finding. Whatever fails a proof
    stays exactly as the text readers left it. A reader disagreement over digits is never settled here: both readers
    read the same text layer, which can differ from the print (Rizal 2018). A report held as a whole (another
    government, no table, years that disagree) gets nothing back here: only missing headings are a document-wide
    finding position may settle."""
    if any(
        item.severity == "error" and not item.lineCode and item.kind != "header_years_missing"
        for item in result.findings
    ):
        return result
    targets = [item for item in result.findings if item.kind in POSITION_KINDS and item.page is not None]
    for item in targets:
        try:
            words = pages.words(item.page)
            if item.kind == "header_years_missing":
                _proveHeadingYears(result, item, words, pages, engine, reportYear, catalog, aliases)
            else:
                _placeHeldRow(result, item, words, pages, engine, reportYear, catalog, aliases)
        except Exception:
            # A stand-in or unreadable file proves nothing; the row stays held.
            log.debug("%s: position could not be read on page %s", pages.path.name, item.page, exc_info=True)
    return result


def _pageColumns(
    result: ParseResult,
    words: list[Word],
    page: int,
    engine: str,
    printedYears: list[int] | None,
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> tuple[geometry.Columns, set[Word], tuple[int, int]] | None:
    """The columns learned from the reader's clean rows on the page under the same headings as the held row. A row
    held as split carries no heading of its own, so it takes the page's only one; two headings on the page prove
    nothing."""
    pageRows = [row for row in result.rows if row.engine == engine and row.status == "candidate" and row.page == page]
    if printedYears is None:
        headings = {tuple(row.printedYears) if row.printedYears else None for row in pageRows}
        if len(headings) != 1:
            return None
        printedYears = list(next(iter(headings)) or []) or None
    years = tuple(printedYears) if printedYears else (reportYear, reportYear - 1)
    # Only the report's own two years: a stale or mismatched heading is for the neighbour checks to prove.
    if set(years) != {reportYear, reportYear - 1}:
        return None
    rows = [row for row in pageRows if row.printedYears == printedYears]
    learned = geometry.learnColumns(words, rows, years, catalog, aliases)
    return (*learned, years) if learned else None


def _readsAt(pages: PageCache, page: int, word: Word, value: Decimal) -> bool:
    """The second reader prints exactly this one amount inside the word's box."""
    tokens = TOKEN.findall(pages.boxText(page, word))
    try:
        return len(tokens) == 1 and parseAmount(tokens[0]) == value
    except ValueError:
        return False


def _arithmeticHolds(result: ParseResult, added: list[Figure], changes: dict[str, Decimal], reportYear: int) -> bool:
    """Adding the figures raises no arithmetic finding the report did not already have."""

    def keys(figures: list[Figure], printed: dict[str, Decimal]) -> set[tuple[str, str, int | None]]:
        return {
            (item.kind, item.lineCode, item.fiscalYear) for item in checkReportArithmetic(figures, printed, reportYear)
        }

    before = keys(result.figures, result.printedChanges)
    return keys(result.figures + added, {**result.printedChanges, **changes}) <= before


def _placeHeldRow(
    result: ParseResult,
    item: Finding,
    words: list[Word],
    pages: PageCache,
    engine: str,
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> None:
    held = [
        row
        for row in result.rows
        if row.engine == engine and row.status == "withheld" and row.lineCode == item.lineCode and row.page == item.page
    ]
    if len(held) != 1:
        return
    row = held[0]
    learned = _pageColumns(result, words, row.page, engine, row.printedYears, reportYear, catalog, aliases)
    if learned is None:
        return
    columns, used, years = learned
    present = {(figure.lineCode, figure.fiscalYear) for figure in result.figures}
    if item.kind == "blank_cell":
        cell = geometry.placeLoneAmount(words, row, columns, catalog, aliases)
        if (
            cell is None
            or (row.lineCode, cell.column) in present
            or not _readsAt(pages, row.page, cell.word, cell.value)
        ):
            return
        match = matchLabel(row.label, catalog, aliases)
        figure = Figure(row.lineCode, cell.column, cell.value, match.variant if match else None, row.label, row.page)
        if not _arithmeticHolds(result, [figure], {}, reportYear):
            return
        blankYear = next(year for year in years if year != cell.column)
        result.figures.append(figure)
        result.findings = [other for other in result.findings if other is not item]
        result.findings += [
            finding(
                "read_by_position",
                f"{lineLabel(row.lineCode)}: the row prints one amount, {formatPeso(cell.value)}, and leaves the other "
                f"year's cell blank. On page {row.page} the amount is printed under the {cell.column} column, where the "
                f"{cell.column} amounts of the other rows end, and the second PDF reader reads the same amount there, so "
                f"it was assigned to {cell.column}. Confirm it on the page.",
                lineCode=row.lineCode,
                page=row.page,
                fiscalYear=cell.column,
                printed=cell.value,
            ),
            finding(
                "value_not_reported",
                f"{lineLabel(row.lineCode)} for {blankYear} is printed blank. It is recorded as not reported, not as zero.",
                lineCode=row.lineCode,
                page=row.page,
                fiscalYear=blankYear,
            ),
        ]
        return
    rebuilt = geometry.rebuildRow(words, row, columns, used, catalog, aliases)
    if rebuilt is None or rebuilt.change is None:
        return
    code = rebuilt.match.lineCode
    value = {cell.column: cell.value for cell in rebuilt.cells}
    # Current less prior, whichever order the columns print in.
    if value[reportYear] - value[reportYear - 1] != rebuilt.change.value:
        return
    if any((code, year) in present for year in value):
        return
    if not all(_readsAt(pages, row.page, cell.word, cell.value) for cell in [*rebuilt.cells, rebuilt.change]):
        return
    figures = [
        Figure(code, cell.column, cell.value, rebuilt.match.variant, rebuilt.match.label, row.page)
        for cell in rebuilt.cells
    ]
    if not _arithmeticHolds(result, figures, {code: rebuilt.change.value}, reportYear):
        return
    result.figures += figures
    result.printedChanges[code] = rebuilt.change.value
    result.findings = [
        other
        for other in result.findings
        if other is not item and not (other.kind == "line_not_found" and other.lineCode == code)
    ]
    amounts = " and ".join(f"{formatPeso(value[year])} under {year}" for year in years)
    result.findings += [
        finding(
            "read_by_position",
            f"{lineLabel(code)}: the PDF text splits this row across lines. On page {row.page} its label and amounts "
            f"were put back together from where they are printed, {amounts}, and its Increase (Decrease) of "
            f"{formatPeso(rebuilt.change.value)} equals the difference. The second PDF reader reads the same amounts "
            "there. Confirm them on the page.",
            lineCode=code,
            page=row.page,
            fiscalYear=figure.fiscalYear,
            printed=figure.value,
        )
        for figure in figures
    ]


def _proveHeadingYears(
    result: ParseResult,
    item: Finding,
    words: list[Word],
    pages: PageCache,
    engine: str,
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> None:
    learned = _pageColumns(result, words, item.page, engine, None, reportYear, catalog, aliases)
    if learned is None:
        return
    columns, used, years = learned
    headings = geometry.headingYears(words, columns, min(word.top for word in used))
    if headings is None:
        return
    for year, word in headings.items():
        if pages.boxText(item.page, word).strip() != str(year):
            return
    result.findings = [
        finding(
            "read_by_position",
            f"The column year headings are printed on separate lines, so they could not be read as one heading. On page "
            f"{item.page}, {years[0]} is printed above the first amount column and {years[1]} above the second, and the "
            "second PDF reader reads the same years there, so the columns were assigned those years. Confirm the column "
            "order on the page.",
            page=item.page,
        )
        if other is item
        else other
        for other in result.findings
    ]


def missingCore(result: ParseResult, reportYear: int | None = None) -> list[str]:
    found = {(figure.lineCode, figure.fiscalYear) for figure in result.figures}
    if reportYear is None:
        foundCodes = {code for code, _ in found}
        return [code for code in CORE if code not in foundCodes]
    return [f"{code} {year}" for code in CORE for year in (reportYear, reportYear - 1) if (code, year) not in found]


def readingErrors(result: ParseResult) -> int:
    return sum(item.severity == "error" and family(item.kind) == "reading" for item in result.findings)


def readingQuality(result: ParseResult, reportYear: int) -> tuple[int, int, int]:
    """Lower is better: missing core lines, then fewer figures read, then reading errors (Alcala 2022: one split row
    must not swap 16 figures for the other reader's 10)."""
    return (len(missingCore(result, reportYear)), -len(result.figures), readingErrors(result))
