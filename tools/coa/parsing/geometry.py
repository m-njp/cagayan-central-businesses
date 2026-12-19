"""Where amounts are printed on a page, used only for rows the text readers hold back. Words in, placements out: this
module reads no file. A column is learned from the page's own clean rows, never from a fixed coordinate, and an amount
is placed only when it sits plainly under one column; anything less leaves the row held."""

import re
from dataclasses import dataclass
from decimal import Decimal
from statistics import median

from parsing.models import LineMatch, TableRow, Word
from parsing.reader import TOKEN, parseAmount
from parsing.settings import POSITION_MARGIN
from parsing.table import Alias, CatalogLine, matchLabel

# The Increase (Decrease) column, as a column key beside the years.
CHANGE = 0
# Words on one printed row lie within this share of a word's height of each other (Iguig 2017 prints its labels 6
# points above their amounts); the next row is a full line away.
BAND_SHARE = 0.75
YEAR_WORD = re.compile(r"20\d\d")
# A table's year headings sit at most this many text heights above its first row (Iguig 2017: four).
HEADING_REACH = 6


@dataclass(frozen=True)
class Columns:
    """The left and right edges of each year column, and the right edge of the change column when it is learned."""

    spans: dict[int, tuple[float, float]]
    change: float | None

    @property
    def gap(self) -> float:
        first, second = (right for _, right in self.spans.values())
        return abs(first - second)


@dataclass(frozen=True)
class Cell:
    """An amount, the column it is printed under and the word that prints it."""

    column: int
    value: Decimal
    word: Word


@dataclass(frozen=True)
class RebuiltRow:
    """A row the text readers split, put back together from its words: the line its label names and its cells."""

    match: LineMatch
    cells: list[Cell]
    change: Cell | None


def amountOf(word: Word) -> Decimal | None:
    """The signed amount a word prints, or None when it is not exactly one amount."""
    if not TOKEN.fullmatch(word.text):
        return None
    try:
        return parseAmount(word.text)
    except ValueError:
        return None


def sameBand(first: Word, second: Word) -> bool:
    return abs(first.top - second.top) <= BAND_SHARE * (first.bottom - first.top)


def locateRow(
    words: list[Word],
    values: list[Decimal],
    lineCode: str,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> list[Word] | None:
    """The words printing a row's amounts, left to right on one band. The label left of them on that band must name
    the row's line, or, for two amounts or more, the band must be the only one on the page printing them in order.
    Buguey 2020 prints 3,717,797.95 on two rows, so a single amount is placed only by its label."""
    labelled, unlabelled = [], []
    for first in (word for word in words if amountOf(word) == values[0]):
        band = sorted((word for word in words if sameBand(first, word)), key=lambda word: word.x0)
        found, cursor = [first], first
        for value in values[1:]:
            following = [word for word in band if word.x0 > cursor.x1 and amountOf(word) == value]
            if not following:
                break
            cursor = following[0]
            found.append(cursor)
        if len(found) != len(values):
            continue
        label = " ".join(
            word.text for word in sorted(band, key=lambda word: (word.top, word.x0)) if word.x1 <= first.x0
        )
        match = matchLabel(label, catalog, aliases) if label else None
        (labelled if match and match.lineCode == lineCode else unlabelled).append(found)
    if len(labelled) == 1:
        return labelled[0]
    if not labelled and len(values) > 1 and len(unlabelled) == 1:
        return unlabelled[0]
    return None


def learnColumns(
    words: list[Word],
    rows: list[TableRow],
    years: tuple[int, int],
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> tuple[Columns, set[Word]] | None:
    """Each year column's edges from at least two clean rows on the page, and every word those rows print.

    rows are the reader's rows read whole on this page, under headings naming the same years in the same order as the
    held row's. None when fewer than two rows place each column, or when any row's amount strays from its column by
    more than the margin (a section printed in another order or shifted too far)."""
    samples: dict[int, list[Word]] = {years[0]: [], years[1]: [], CHANGE: []}
    used: set[Word] = set()
    for row in rows:
        try:
            values = [parseAmount(token) for token in row.tokens[:3]]
        except ValueError:
            continue
        if len(values) < 2 or None in values:
            continue
        found = locateRow(words, values, row.lineCode, catalog, aliases)
        if found is None:
            continue
        used |= {*found, *(word for word in words if sameBand(found[0], word) and word.x1 <= found[0].x0)}
        for column, word in zip((years[0], years[1], CHANGE), found, strict=False):
            samples[column].append(word)
    if len(samples[years[0]]) < 2 or len(samples[years[1]]) < 2:
        return None
    spans = {
        year: (median(word.x0 for word in samples[year]), median(word.x1 for word in samples[year])) for year in years
    }
    change = median(word.x1 for word in samples[CHANGE]) if len(samples[CHANGE]) >= 2 else None
    columns = Columns(spans, change)
    edges = {year: right for year, (_, right) in spans.items()} | ({CHANGE: change} if change is not None else {})
    if columns.gap <= 0 or any(
        abs(word.x1 - edges[column]) > POSITION_MARGIN * columns.gap
        for column, placed in samples.items()
        if column in edges
        for word in placed
    ):
        return None
    return columns, used


def columnFor(word: Word, columns: Columns) -> int | None:
    """The year (or CHANGE) a word is printed under, or None when it is not plainly under one column."""
    edges = {year: right for year, (_, right) in columns.spans.items()}
    if columns.change is not None:
        edges[CHANGE] = columns.change
    distance = {column: abs(word.x1 - edge) for column, edge in edges.items()}
    nearest = min(distance, key=distance.get)
    if distance[nearest] > POSITION_MARGIN * columns.gap:
        return None
    if any(value < (1 - POSITION_MARGIN) * columns.gap for column, value in distance.items() if column != nearest):
        return None
    return nearest


def placeLoneAmount(
    words: list[Word],
    row: TableRow,
    columns: Columns,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> Cell | None:
    """The year column of a row that prints one amount and leaves the other year's cell blank (Buguey 2020). The other
    year's cell on that band must hold no amount."""
    try:
        value = parseAmount(row.tokens[0])
    except ValueError:
        return None
    found = locateRow(words, [value], row.lineCode, catalog, aliases) if value is not None else None
    if found is None:
        return None
    column = columnFor(found[0], columns)
    if column is None or column == CHANGE:
        return None
    otherYear = next(year for year in columns.spans if year != column)
    if any(
        columnFor(word, columns) == otherYear
        for word in words
        if sameBand(found[0], word) and amountOf(word) is not None
    ):
        return None
    return Cell(column, value, found[0])


def rebuildRow(
    words: list[Word],
    row: TableRow,
    columns: Columns,
    used: set[Word],
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> RebuiltRow | None:
    """A row whose label and amounts the text readers split across lines (Alcala 2022 prints "Appropriations-" and
    "Continuing" above and below its amounts). It starts from an amount the reader printed on the held row, takes the
    unused words around it, and needs exactly one amount under each year column, at most one change, and a label that
    names a line with its period."""
    free = [word for word in words if word not in used]
    anchors = [
        word
        for token in TOKEN.findall(row.raw)
        for word in free
        if amountOf(word) is not None and amountOf(word) == _value(token)
    ]
    if len(anchors) != 1:
        return None
    anchor = anchors[0]
    near = [word for word in free if sameBand(anchor, word) and amountOf(word) is not None]
    cells = [Cell(column, amountOf(word), word) for word in near if (column := columnFor(word, columns)) is not None]
    yearCells = [cell for cell in cells if cell.column != CHANGE]
    changes = [cell for cell in cells if cell.column == CHANGE]
    if sorted(cell.column for cell in yearCells) != sorted(columns.spans) or len(changes) > 1:
        return None
    if len(near) != len(cells):
        return None
    middle = sum(cell.word.top for cell in yearCells) / len(yearCells)
    height = anchor.bottom - anchor.top
    left = min(cell.word.x0 for cell in yearCells)
    labelWords = sorted(
        (
            word
            for word in free
            if amountOf(word) is None and word.x1 <= left and abs(word.top - middle) <= BAND_SHARE * height
        ),
        key=lambda word: (word.top, word.x0),
    )
    match = matchLabel(" ".join(word.text for word in labelWords), catalog, aliases) if labelWords else None
    if match is None or match.variant == "unspecified_period":
        return None
    return RebuiltRow(match, yearCells, changes[0] if changes else None)


def headingYears(words: list[Word], columns: Columns, firstRowTop: float) -> dict[int, Word] | None:
    """The year heading printed over each column just above the table's first row (Iguig 2017 prints 2017 and 2016
    three points apart). Each heading names its own column's year, its centre lies within the column, it is the only
    word on its line over that column, both headings share one line, and they sit within HEADING_REACH text heights of
    the first row. A year in a sentence above the table fails these, so it never settles the columns."""
    headings: dict[int, Word] = {}
    for year, (left, right) in columns.spans.items():
        above = [
            word
            for word in words
            if YEAR_WORD.fullmatch(word.text)
            and word.bottom <= firstRowTop
            and firstRowTop - word.bottom <= HEADING_REACH * (word.bottom - word.top)
            and left <= (word.x0 + word.x1) / 2 <= right
        ]
        if not above:
            return None
        nearest = max(above, key=lambda word: word.top)
        overColumn = [word for word in words if sameBand(nearest, word) and word.x1 >= left and word.x0 <= right]
        if int(nearest.text) != year or overColumn != [nearest]:
            return None
        headings[year] = nearest
    first, second = headings.values()
    return headings if sameBand(first, second) else None


def _value(token: str) -> Decimal | None:
    try:
        return parseAmount(token)
    except ValueError:
        return None
