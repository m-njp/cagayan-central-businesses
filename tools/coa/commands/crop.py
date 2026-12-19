"""Draws the printed row behind one figure, with its year headings above it, so a reviewer checks the figure without
opening the PDF.

    python tools/coa/cli.py crop <pdf> --page 1 --report-year 2020 --fiscal-year 2019 --line budget.allotments_continuing
        --amount 3717797.95 [--pair 0] --sha256 <hex> --out crop.png

The row is the one band printing the amount (and the row's other amount, when given) whose label names the line, or
the only band printing both amounts in order. The headings are the nearest line above it naming both report years, on
the same page or, for a table continued from the page before, at the foot of that page. The figure's cell is outlined
only when the heading of its own year stands over an amount equal to it; otherwise the image carries no outline and
the reviewer reads the year from the page. A row that cannot be tied to one band draws nothing and exits 1.
"""

import argparse
import json
from dataclasses import dataclass
from decimal import Decimal
from pathlib import Path

import pypdfium2
from PIL import Image, ImageDraw

from parsing.geometry import YEAR_WORD, amountOf, locateRow, sameBand
from parsing.models import Word
from parsing.reader import readWords
from parsing.settings import sha256
from parsing.table import defaultCatalog

SCALE = 2
PAD = 4
OUTLINE = (180, 30, 30)


@dataclass
class Crop:
    """Where the row and its headings are printed, and the cell holding the figure when its heading proves it."""

    row: list[Word]
    rowPage: int
    headings: dict[int, Word] | None
    headingPage: int | None
    cell: Word | None


def findCrop(
    path: Path, page: int, reportYear: int, fiscalYear: int, lineCode: str, amount: Decimal, pair: Decimal | None
) -> Crop | None:
    catalog, aliases = defaultCatalog()
    words = readWords(path, page)
    row = None
    for values in ([amount, pair], [pair, amount]) if pair is not None else ([amount],):
        row = locateRow(words, values, lineCode, catalog, aliases)
        if row is not None:
            break
    if row is None:
        return None
    headings, headingPage = _headings(words, row[0].top, reportYear), page
    if headings is None and page > 1:
        headings, headingPage = _headings(readWords(path, page - 1), float("inf"), reportYear), page - 1
    if headings is None:
        headingPage = None
    return Crop(row, page, headings, headingPage, _cell(row, headings, fiscalYear, amount))


def _headings(words: list[Word], above: float, reportYear: int) -> dict[int, Word] | None:
    """The nearest line above `above` printing both report years, each year once."""
    years = [word for word in words if YEAR_WORD.fullmatch(word.text) and word.bottom <= above]
    lines = []
    for current in (word for word in years if int(word.text) == reportYear):
        prior = [word for word in years if int(word.text) == reportYear - 1 and sameBand(current, word)]
        if len(prior) == 1:
            lines.append({reportYear: current, reportYear - 1: prior[0]})
    return max(lines, key=lambda line: line[reportYear].top, default=None)


def _cell(row: list[Word], headings: dict[int, Word] | None, fiscalYear: int, amount: Decimal) -> Word | None:
    """The row's amount nearest under its year's heading, when that amount is the figure."""
    if headings is None or fiscalYear not in headings:
        return None
    heading = headings[fiscalYear]
    centre = (heading.x0 + heading.x1) / 2
    nearest = min(row, key=lambda word: abs((word.x0 + word.x1) / 2 - centre))
    return nearest if amountOf(nearest) == amount else None


def render(path: Path, crop: Crop, out: Path) -> None:
    document = pypdfium2.PdfDocument(path)
    try:
        strips = []
        if crop.headings is not None:
            strips.append(_strip(document, crop.headingPage, list(crop.headings.values()), None))
        strips.append(_strip(document, crop.rowPage, crop.row, crop.cell))
    finally:
        document.close()
    gap = 6 * SCALE
    image = Image.new(
        "RGB",
        (max(strip.width for strip in strips), sum(strip.height for strip in strips) + gap * (len(strips) - 1)),
        "white",
    )
    top = 0
    for strip in strips:
        image.paste(strip, (0, top))
        top += strip.height + gap
    image.save(out, "PNG")


def _strip(document: pypdfium2.PdfDocument, page: int, band: list[Word], cell: Word | None) -> Image.Image:
    pageImage = document[page - 1].render(scale=SCALE).to_pil().convert("RGB")
    top = max(0, (min(word.top for word in band) - PAD) * SCALE)
    bottom = min(pageImage.height, (max(word.bottom for word in band) + PAD) * SCALE)
    strip = pageImage.crop((0, int(top), pageImage.width, int(bottom)))
    if cell is not None:
        ImageDraw.Draw(strip).rectangle(
            (
                (cell.x0 - PAD) * SCALE,
                (cell.top - PAD) * SCALE - top,
                (cell.x1 + PAD) * SCALE,
                (cell.bottom + PAD) * SCALE - top,
            ),
            outline=OUTLINE,
            width=SCALE,
        )
    return strip


def addArguments(parser: argparse.ArgumentParser) -> None:
    parser.add_argument("pdf", type=Path)
    parser.add_argument("--page", type=int, required=True)
    parser.add_argument("--report-year", type=int, required=True)
    parser.add_argument("--fiscal-year", type=int, required=True)
    parser.add_argument("--line", required=True)
    parser.add_argument("--amount", type=Decimal, required=True)
    parser.add_argument("--pair", type=Decimal)
    parser.add_argument("--sha256", required=True)
    parser.add_argument("--out", type=Path, required=True)


def run(arguments: argparse.Namespace) -> int:
    if sha256(arguments.pdf) != arguments.sha256:
        print(json.dumps({"error": "source_changed"}))
        return 1
    crop = findCrop(
        arguments.pdf,
        arguments.page,
        arguments.report_year,
        arguments.fiscal_year,
        arguments.line,
        arguments.amount,
        arguments.pair,
    )
    if crop is None:
        print(json.dumps({"error": "row_not_found"}))
        return 1
    render(arguments.pdf, crop, arguments.out)
    print(json.dumps({"row_page": crop.rowPage, "heading_page": crop.headingPage, "outlined": crop.cell is not None}))
    return 0
