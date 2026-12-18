"""The two independent PDF text readers and the peso amount grammar.

pdfplumber keeps table rows on one line; pdfium is a separate engine used to confirm the digits and as a fallback.
The grammar decides what counts as one printed amount, how it reads, and how a message prints it."""

import re
from decimal import Decimal
from pathlib import Path

import pdfplumber
import pypdfium2

from parsing.models import Progress, Word, emit
from parsing.settings import AUTO_LIMIT, fileType

ENGINES = ("pdfplumber", "pdfium")
BOX_PADDING = 1.5
# Characters a PDF can carry that would hide a label from the patterns: a non-breaking space, a soft hyphen, PDFium's
# soft line-break hyphen U+FFFE ("Appropriations￾Continuing", Gattaran 2020) and the fi and fl ligatures.
_CHARACTERS = str.maketrans({" ": " ", "­": "-", "￾": "-", "ﬁ": "fi", "ﬂ": "fl"})


class EncryptedPdfError(ValueError):
    """The PDF opens only with a password. Most COA PDFs carry owner restrictions and open without one."""


def inspectPageCount(path: Path) -> int:
    """The page count alone, without reading any text."""
    try:
        document = pypdfium2.PdfDocument(path)
    except pypdfium2.PdfiumError as error:
        if error.err_code == pypdfium2.raw.FPDF_ERR_PASSWORD:
            raise EncryptedPdfError(f"{path.name} needs a password to open") from error
        raise
    try:
        return len(document)
    finally:
        document.close()


def readFirstPages(path: Path, count: int) -> list[tuple[int, str]]:
    """pdfplumber's text of the first pages only, to confirm what the fast reader found before refusing a file."""
    with pdfplumber.open(path, pages=list(range(1, count + 1))) as pdf:
        pages = [(page.page_number, (page.extract_text() or "").translate(_CHARACTERS)) for page in pdf.pages]
        for page in pdf.pages:
            page.close()
    return pages


def otherEngine(engine: str) -> str:
    return ENGINES[1] if engine == ENGINES[0] else ENGINES[0]


def readPages(path: Path, engine: str, progress: Progress = None) -> list[tuple[int, str]]:
    """(page number, page text) for every page, read by one engine."""
    if (found := fileType(path)) != "pdf":
        # A workbook or archive is never handed to a PDF engine, whatever its name says.
        raise ValueError(f"{path.name} is {found or 'not a recognized document'}, not a PDF")
    if engine == "pdfplumber":
        return _readWithPdfplumber(path, progress)
    return _readWithPdfium(path, progress)


def readWords(path: Path, pageNumber: int) -> list[Word]:
    """pdfplumber's words on one page with their boxes, cleaned like the page text."""
    if fileType(path) != "pdf":
        raise ValueError(f"{path.name} is not a PDF")
    with pdfplumber.open(path, pages=[pageNumber]) as pdf:
        page = pdf.pages[0]
        words = [
            Word(item["text"].translate(_CHARACTERS), item["x0"], item["x1"], item["top"], item["bottom"])
            for item in page.extract_words()
        ]
        page.close()
    return words


def readBoxText(path: Path, pageNumber: int, word: Word) -> str:
    """The text pdfium finds inside one word's box, so the second reader confirms an amount at its position. The box
    grows by BOX_PADDING points to take in a glyph's edge, never far enough to reach the next column."""
    document = pypdfium2.PdfDocument(path)
    try:
        page = document[pageNumber - 1]
        try:
            height = page.get_height()
            textPage = page.get_textpage()
            try:
                return textPage.get_text_bounded(
                    left=word.x0 - BOX_PADDING,
                    bottom=height - word.bottom - BOX_PADDING,
                    right=word.x1 + BOX_PADDING,
                    top=height - word.top + BOX_PADDING,
                ).translate(_CHARACTERS)
            finally:
                textPage.close()
        finally:
            page.close()
    finally:
        document.close()


def textLines(pages: list[tuple[int, str]]) -> list[tuple[int, str]]:
    """(page number, line) for every non-blank line, stripped."""
    return [(number, line.strip()) for number, text in pages for line in text.splitlines() if line.strip()]


def _readWithPdfplumber(path: Path, progress: Progress) -> list[tuple[int, str]]:
    pages = []
    with pdfplumber.open(path) as pdf:
        total = len(pdf.pages)
        for number, page in enumerate(pdf.pages, start=1):
            emit(
                progress,
                "scan",
                stage="scanning",
                message=f"Reading page {number} of {total}.",
                location=f"page {number}",
                current=number,
                total=total,
                engine="pdfplumber",
            )
            pages.append((number, (page.extract_text() or "").translate(_CHARACTERS)))
            page.close()
    return pages


def _readWithPdfium(path: Path, progress: Progress) -> list[tuple[int, str]]:
    pages = []
    document = pypdfium2.PdfDocument(path)
    try:
        total = len(document)
        for number in range(1, total + 1):
            emit(
                progress,
                "scan",
                stage="checking",
                message=f"Confirming digits on page {number} of {total}.",
                location=f"page {number}",
                current=number,
                total=total,
                engine="pdfium",
            )
            page = document[number - 1]
            try:
                textPage = page.get_textpage()
                try:
                    pages.append((number, textPage.get_text_range().translate(_CHARACTERS)))
                finally:
                    textPage.close()
            finally:
                page.close()
        return pages
    finally:
        document.close()


_CURRENCY = r"(?:₱|P=?)"
_NUMBER = r"(?:[0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)\.[0-9]{1,2}"
_POSITIVE = rf"(?:{_CURRENCY}\s*)?{_NUMBER}"
_NEGATIVE = rf"(?:{_CURRENCY}\s*[-−]\s*|-(?:{_CURRENCY}\s*)?|−\s*(?:{_CURRENCY}\s*)?){_NUMBER}"
_ACCOUNTING = rf"(?:\(\s*(?:{_CURRENCY}\s*)?{_NUMBER}\s*\)|{_CURRENCY}\s*\(\s*{_NUMBER}\s*\))"
_BODY = rf"(?:{_ACCOUNTING}|{_NEGATIVE}|{_POSITIVE})"
_ADJACENT = r"\w.,()₱$€£¥₹₽₩=+%−–—\-"
# Do not salvage a suffix from malformed grouping, signs, currencies or percentages.
# "Allotments – 58,465,219.29" (Peñablanca 2022): a spaced dash after a word is label punctuation, not a sign.
_LEFT = rf"(?<![{_ADJACENT}])" + "".join(
    rf"(?:(?<=[A-Za-z] [–—]{' ' * count})|(?<![₱P(=+−–—]{' ' * count}))" for count in range(1, 5)
)
_RIGHT = rf"(?![{_ADJACENT}])(?!\s*%)"
AMOUNT = rf"{_LEFT}{_BODY}{_RIGHT}"
DASH = rf"{_LEFT}-{_RIGHT}"
TOKEN = re.compile(rf"{AMOUNT}|{DASH}")
PERCENT = re.compile(r"\(?[-−]?\d+(?:\.\d+)?\)?\s?%\)?")
_VALID_AMOUNT = re.compile(_BODY)
_SPLIT_DIGITS = re.compile(r"(?<![\d,.])(\d{1,2}) (\d{1,2}(?:,\d{3})+\.\d{2})(?![\d,])")
_NUMBERING = re.compile(r"^\s*(?:[a-z]|[0-9]+|[ivx]+)[.)]\s+", re.I)
_TRAILING_PERCENTS = re.compile(rf"(?:\s*{PERCENT.pattern})+\s*$")
# Digits, a stray % or $, or a parenthesis or peso mark with no amount beside it.
_LEFTOVER_MARK = re.compile(r"\d|%|\$|\(\s*(?:P=?|₱)?\s*(?:\s|$)|(?:^|\s)\)|(?:^|\s)(?:P=?|₱)(?:\s|$)")


def parseAmount(token: str) -> Decimal | None:
    """The signed amount a whole token prints; None for a printed dash. Anything malformed raises ValueError."""
    token = token.strip()
    if token == "-":
        return None
    if _VALID_AMOUNT.fullmatch(token) is None:
        raise ValueError(f"Malformed monetary token: {token!r}")
    isNegative = "(" in token or "-" in token or "−" in token
    digits = re.sub(r"[₱P=,\s()−\-]", "", token)
    value = Decimal(digits)
    return value.copy_negate() if isNegative else value


def lineAmounts(line: str) -> set[Decimal]:
    """Every well-formed amount printed on a line; dashes and malformed cells are skipped."""
    amounts = set()
    for token in TOKEN.findall(line):
        try:
            if (value := parseAmount(token)) is not None:
                amounts.add(value)
        except ValueError:
            continue
    return amounts


def formatPeso(value: Decimal) -> str:
    """₱1,234.56, a negative in parentheses, for reviewer messages."""
    return f"(₱{-value:,.2f})" if value < 0 else f"₱{value:,.2f}"


def hasMisprintedAmount(line: str) -> bool:
    """Marks left after removing every readable amount, the closing percentages and list numbering were printed
    malformed ("48,014,545,75", "347,374.045.73"). Nothing left means the row's cells wrapped or split instead."""
    leftover = TOKEN.sub(" ", _TRAILING_PERCENTS.sub(" ", _NUMBERING.sub("", line)))
    return _LEFTOVER_MARK.search(leftover) is not None


def joinSplitDigits(text: str, otherReading: str) -> str:
    """Solana 2014's text layer spaces the first digit off ("1 41,203,192.33" for 141,203,192.33). A line's pairs are
    joined only when each joined amount is correctly grouped, the other reader prints it on the same page, and the
    row's own change column proves the result (current minus prior). Aparri 2015 drops a cell, so it stays as printed."""
    printed = set(re.findall(r"\d{1,3}(?:,\d{3})+\.\d{2}", otherReading))

    def join(found: re.Match) -> str:
        joined = found[1] + found[2]
        return joined if len(joined.split(",")[0]) <= 3 and joined in printed else found[0]

    def proven(line: str) -> str:
        joined = _SPLIT_DIGITS.sub(join, line)
        if joined == line:
            return line
        amounts = []
        for token in TOKEN.findall(joined):
            try:
                amounts.append(parseAmount(token))
            except ValueError:
                return line
        if len(amounts) < 3 or None in amounts[:3]:
            return line
        current, prior, change = amounts[:3]
        return joined if min(abs(current - prior - change), abs(prior - current - change)) <= AUTO_LIMIT else line

    return "\n".join(proven(line) for line in text.split("\n"))
