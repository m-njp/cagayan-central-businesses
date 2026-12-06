"""Finds the Financial Highlights table in a report's text and reads its column years and rows into figures, matching
each printed label to a line of the finance catalog (data/towns/finances/lines.csv)."""

import csv
import difflib
import re
from dataclasses import dataclass
from decimal import Decimal
from functools import cache
from pathlib import Path

from parsing.models import Figure, Finding, LineMatch, ParseResult, Progress, TableRow, emitFigure, finding
from parsing.reader import AMOUNT, DASH, PERCENT, TOKEN, formatPeso, hasMisprintedAmount, parseAmount
from parsing.settings import CATALOG, LABEL_LINES

# Only Executive Summary labels are matched; the catalog's other sources are derived lines.
SOURCE = "executive_summary"

# Group headings that wrap onto the first row of a highlights table.
SECTION_PREFIX = re.compile(
    r"^(?:accounts|particulars|financial (?:position|condition|performance)|results of operations?"
    r"|appropriations?,? allotments?,? and obligations?)\s*:?\s*"
)
QUALIFIER = re.compile(r"\s*\(([^()]*)\)?\s*$")


@dataclass(frozen=True)
class Alias:
    lineCode: str
    pattern: re.Pattern
    variant: str | None


@dataclass(frozen=True)
class CatalogLine:
    code: str
    label: str
    group: str
    source: str
    displayed: bool = True


def loadCatalog(path: Path = CATALOG) -> tuple[dict[str, CatalogLine], list[Alias]]:
    catalog: dict[str, CatalogLine] = {}
    aliases: list[Alias] = []
    with path.open(encoding="utf-8", newline="") as handle:
        for row in csv.DictReader(handle):
            catalog[row["code"]] = CatalogLine(
                row["code"], row["label"], row["group"], row["source"], row["displayed"] == "1"
            )
            for entry in row["aliases"].split(";"):
                pattern, _, variant = entry.partition("@")
                aliases.append(Alias(row["code"], re.compile(pattern), variant or None))
    return catalog, aliases


@cache
def defaultCatalog() -> tuple[dict[str, CatalogLine], list[Alias]]:
    """The repository catalog, loaded once per process. Callers never change it."""
    return loadCatalog(CATALOG)


def lineLabel(code: str) -> str:
    """The catalog name of a line, such as "Income", for reviewer messages."""
    line = defaultCatalog()[0].get(code)
    return line.label if line else code


def normalize(label: str) -> str:
    label = label.lower().replace("’", "'").replace("–", "-").replace("—", "-").replace("₱", "")
    label = re.sub(r"\s*-\s*", " - ", label)
    label = re.sub(r"\s+", " ", label).strip(" :.")
    return re.sub(r"^(?:[a-z]|\d+|[ivx]+)[.)]\s+", "", label)


def matchLabel(label: str, catalog: dict[str, CatalogLine], aliases: list[Alias]) -> LineMatch | None:
    """The catalog line the whole label names, with its definition variant, or None."""
    text = normalize(label)
    while (stripped := SECTION_PREFIX.sub("", text)) != text:
        text = stripped
    qualifier = ""
    if found := QUALIFIER.search(text):
        qualifier = found.group(1).strip()
        text = text[: found.start()].strip()
    for alias in aliases:
        if catalog[alias.lineCode].source == SOURCE and alias.pattern.fullmatch(text):
            return LineMatch(alias.lineCode, alias.variant or variantFor(alias.lineCode, qualifier), label)
    return None


def variantFor(code: str, qualifier: str) -> str | None:
    if code == "performance.revenue" and "subsidy from other funds" in qualifier:
        return "includes_subsidy_from_other_funds"
    if code == "performance.expenses" and "subsidy to other funds" in qualifier:
        return "includes_subsidy_to_other_funds"
    return None


START = re.compile(r"financial highlights|highlights of financial|financial information", re.I)
END = re.compile(
    r"operational highlights|independent auditor|auditor.s report|summary of (?:significant|audit|total)"
    r"|fund transfers|transferred funds|status of implementation",
    re.I,
)
HEADER_YEARS = re.compile(r"\b(20\d\d)\b[^\d]{1,40}\b(20\d\d)\b")
# Words a column heading may carry around its two years; anything else makes the line narrative.
HEADER_WORDS = re.compile(
    r"\b20\d\d\b|particulars?|accounts?|description|financial (?:condition|position|performance)|increase|decrease"
    r"|amount|percent\w*|change|current|prior|year",
    re.I,
)
ROW = re.compile(rf"^(?P<label>.*?)\s*(?P<amounts>(?:(?:{AMOUNT}|{DASH})\s*){{2,4}})(?P<trailing>[\d\s,().%+-]*)$")
# Where a row's first amount starts, so the text before it can be matched as a label.
AMOUNT_START = re.compile(r"[0-9₱$€£]|P=?\s*[(−-]?[0-9]")
FUND_SCOPE = re.compile(r"\s*(?:general fund|special education fund|trust fund)\s*", re.I)
LIST_NUMBERING = re.compile(r"^(?:[a-z]|[0-9]+|[ivx]+)[.)]\s+", re.I)
CORE = ("position.assets", "position.liabilities", "position.equity", "performance.revenue", "performance.expenses")
# Evidence rows kept per section; more means the section boundary was missed.
ROW_LIMIT = 80
LABEL_LIMIT = 300


@dataclass(frozen=True)
class _MatchedRow:
    amounts: list[Decimal | None]
    variant: str | None
    label: str
    page: int
    printedYears: tuple[int, int] | None


def readHighlights(
    textLines: list[tuple[int, str]],
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
    progress: Progress = None,
) -> ParseResult:
    """Read the first highlights section that has rows. Lal-Lo 2014 lists "Financial Highlights" on page 1 right
    before "Operational Highlights"; its table follows a second heading on page 2."""
    starts = [index for index, (_, line) in enumerate(textLines) if START.search(line)]
    if not starts:
        return ParseResult(
            findings=[
                finding(
                    "no_highlights_section",
                    "No Financial Highlights table was found in the report. The amounts must be entered by a reviewer from the page.",
                )
            ]
        )
    first = None
    for start in starts:
        result = readSection(textLines, start, reportYear, catalog, aliases, progress)
        if not any(item.kind == "no_financial_rows" for item in result.findings):
            return result
        first = first or result
    return first


def readSection(
    textLines: list[tuple[int, str]],
    start: int,
    reportYear: int,
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
    progress: Progress = None,
) -> ParseResult:
    findings: list[Finding] = []
    rows: list[TableRow] = []
    years: tuple[int, int] | None = None
    matched: dict[str, _MatchedRow] = {}
    buffer: list[str] = []
    # Labels of printed rows that named no catalog line, to suggest one when a core line is missing.
    unmatched: list[tuple[int, str]] = []
    conflictingHeader = False
    unsupportedContext = False

    region = textLines[start + 1 :]
    stated = re.search(
        r"\byear\s+ended\s+(?:december\s+31,?\s*)?(20\d\d)\b", " ".join(line for _, line in region[:12]), re.I
    )
    if stated and int(stated[1]) != reportYear:
        unsupportedContext = True
        findings.append(
            finding(
                "document_year_mismatch",
                f"The financial highlights refer to the year ended {stated[1]}, but this is the {reportYear} report. All rows "
                "are held back until a reviewer confirms which year the table describes.",
                page=textLines[start][0],
            )
        )
    for index, (page, line) in enumerate(region):
        if END.search(line):
            break
        if unsupportedUnits(line):
            unsupportedContext = True
            findings.append(
                finding(
                    "unsupported_units",
                    f'The table states amounts in another unit or scale ("{line[:120]}"). No conversion to pesos is '
                    "assumed; the rows are held back.",
                    page=page,
                )
            )
        if FUND_SCOPE.fullmatch(line):
            unsupportedContext = True
            findings.append(
                finding(
                    "unsupported_fund_scope",
                    f'The table covers a single fund ("{line}"), not all funds combined. The rows are held back until a '
                    "reviewer confirms their scope.",
                    page=page,
                )
            )
        header = HEADER_YEARS.search(line)
        # Narrative dates are not column headings.
        if header and not re.search(r"[a-z]", HEADER_WORDS.sub("", line), re.I):
            nextYears = (int(header.group(1)), int(header.group(2)))
            conflictingHeader = years is not None and sorted(nextYears) != sorted(years)
            if conflictingHeader:
                findings.append(
                    finding(
                        "header_year_context_changed",
                        f"A later heading on page {page} changes the column years from {years[0]} and {years[1]} to "
                        f"{nextYears[0]} and {nextYears[1]}. It cannot be determined from this report alone whether the "
                        "heading or the amounts below it are wrong, so those rows are held back.",
                        page=page,
                    )
                )
            elif years is not None and years != nextYears:
                findings.append(
                    finding(
                        "column_order_changed",
                        f"A later heading on page {page} lists the years in the opposite order ({nextYears[0]} then "
                        f"{nextYears[1]}). Each row is read in the order of the heading printed above it.",
                        page=page,
                    )
                )
            years = nextYears
            buffer = []
            continue
        row = ROW.match(line)
        following = _labelLinesBelow(region, index)
        if not row:
            number = AMOUNT_START.search(line)
            label = line[: number.start()].rstrip(" (−–—-") if number else ""
            if number and (match := matchWrappedLabel(label, buffer, following, catalog, aliases)):
                if lone := _loneAmount(line, number.start(), match, catalog, aliases):
                    token, value = lone
                    findings.append(
                        finding(
                            "blank_cell",
                            f"{lineLabel(match.lineCode)}: only one amount, {formatPeso(value)}, is printed in this row; the "
                            "other year's cell is blank. This report alone does not show which year the amount belongs "
                            "to, so the row is held back for a reviewer.",
                            lineCode=match.lineCode,
                            page=page,
                            printed=value,
                        )
                    )
                    rows.append(
                        TableRow(
                            page,
                            match.lineCode,
                            match.label,
                            line,
                            "withheld",
                            tokens=[token],
                            printedYears=list(years) if years else None,
                        )
                    )
                else:
                    _withhold(findings, rows, match, line, page)
                buffer = []
                continue
            if number and label.strip():
                unmatched.append((page, label))
            buffer = (buffer + [line])[-LABEL_LINES:]
            continue
        match = matchWrappedLabel(row.group("label"), buffer, following, catalog, aliases)
        if match is None and (number := AMOUNT_START.search(line)):
            malformed = matchWrappedLabel(line[: number.start()].rstrip(" (−–—-"), buffer, following, catalog, aliases)
            if malformed:
                _withhold(findings, rows, malformed, line, page)
        buffer = []
        if match is None:
            if row.group("label").strip():
                unmatched.append((page, row.group("label")))
            continue
        code, variant, label = match.lineCode, match.variant, match.label
        # Santo Niño 2019 prints "Total Appropriations –" with its "Current" two lines down, below another row; the
        # hyphen in "Total Appropriations - 59,825,645.91" is label punctuation, not a not-reported dash cell.
        if variant == "unspecified_period" and (
            re.search(r"[-–—]\s*$", row.group("label")) or row.group("amounts").lstrip().startswith("-")
        ):
            _withhold(
                findings,
                rows,
                match,
                line,
                page,
                finding(
                    "incomplete_row",
                    f"{lineLabel(code)}: the words Current or Continuing are printed on a separate line from the amounts, "
                    "so the row cannot be matched to its line automatically. The row is held back for a reviewer; the "
                    "printed page may be correct.",
                    lineCode=code,
                    page=page,
                ),
            )
            continue
        tokens = TOKEN.findall(row.group("amounts"))
        try:
            amounts = _rowAmounts(row, tokens)
        except ValueError:
            _withhold(findings, rows, match, line, page)
            continue
        if len(label) > LABEL_LIMIT:
            findings.append(
                finding(
                    "unreadable_label",
                    f"{lineLabel(code)}: the row label is too long to record as evidence. The row is held back for a reviewer.",
                    lineCode=code,
                    page=page,
                )
            )
            continue
        rows.append(
            TableRow(
                page,
                code,
                label,
                line,
                "withheld" if conflictingHeader else "candidate",
                tokens=tokens,
                printedYears=list(years) if years else None,
            )
        )
        if conflictingHeader:
            continue
        trailing = row.group("trailing").strip()
        if trailing and not (PERCENT.fullmatch(trailing) or re.fullmatch(r"\(?-?\d+(?:\.\d+)?\)?|%", trailing)):
            findings.append(
                finding(
                    "unreadable_change",
                    f'{lineLabel(code)}: the Increase (Decrease) or percentage column is printed as "{trailing}", which '
                    "is not a valid figure. The amounts for both years were read normally.",
                    lineCode=code,
                    page=page,
                )
            )
        if code in matched:
            earlier = matched[code]
            earlierYears = earlier.printedYears or (reportYear, reportYear - 1)
            rowYears = years or (reportYear, reportYear - 1)
            if (dict(zip(earlierYears, earlier.amounts[:2])), earlier.variant) != (
                dict(zip(rowYears, amounts[:2])),
                variant,
            ):
                findings.append(
                    finding(
                        "conflicting_values",
                        f"{lineLabel(code)} appears twice in the table with different amounts. Neither row is published "
                        "until a reviewer decides which applies.",
                        lineCode=code,
                        page=page,
                    )
                )
            continue
        matched[code] = _MatchedRow(amounts, variant, label, page, years)

    columns = _assignYears(matched, reportYear, progress)
    findings += columns.findings
    for code in CORE:
        if code not in matched:
            nearest = _nearestLabel(catalog[code].label, unmatched)
            findings.append(
                finding(
                    "line_not_found",
                    f"{catalog[code].label} was not found in the Financial Highlights table. The report may not show it, or "
                    "its row could not be read."
                    + (f' The closest printed row label is "{nearest[1]}" on page {nearest[0]}.' if nearest else ""),
                    lineCode=code,
                    page=textLines[start][0],
                )
            )
    if not matched:
        findings.append(
            finding(
                "no_financial_rows",
                "No amounts could be read from the Financial Highlights table. The amounts must be entered by a reviewer "
                "from the page.",
                page=textLines[start][0],
            )
        )
    figures = [] if unsupportedContext else columns.figures
    return ParseResult(figures, findings, columns.printedChanges, rows[:ROW_LIMIT])


def _assignYears(matched: dict[str, _MatchedRow], reportYear: int, progress: Progress) -> ParseResult:
    """Each row's first two amounts become figures for the years headed above it, the third its printed change."""
    figures: list[Figure] = []
    findings: list[Finding] = []
    printedChanges: dict[str, Decimal] = {}
    reported = set()
    for code, row in matched.items():
        rowYears = row.printedYears
        if rowYears is None or rowYears[0] == rowYears[1]:
            kind = "header_years_missing" if rowYears is None else "header_years_repeated"
            if kind not in reported:
                findings.append(
                    finding(
                        kind,
                        "The two amount columns carry the same year heading. The years were assigned from the report year "
                        "and must be confirmed by a reviewer."
                        if kind == "header_years_repeated"
                        else "The column year headings could not be read. The years were assigned from the report year and must "
                        "be confirmed by a reviewer.",
                        page=row.page,
                    )
                )
                reported.add(kind)
            rowYears = (reportYear, reportYear - 1)
        elif sorted(rowYears) != [reportYear - 1, reportYear] and rowYears not in reported:
            findings.append(
                finding(
                    "header_year_mismatch",
                    f"The columns are headed {rowYears[0]} and {rowYears[1]}, which does not match the {reportYear} report. "
                    "It cannot be determined from this report alone whether the headings or the amounts are wrong; the "
                    "amounts are not published until a reviewer confirms them.",
                    page=row.page,
                )
            )
            reported.add(rowYears)
        for year, value in zip(rowYears, row.amounts[:2]):
            if value is not None:
                figures.append(Figure(code, year, value, row.variant, row.label, row.page))
                emitFigure(progress, figures[-1])
            else:
                findings.append(
                    finding(
                        "value_not_reported",
                        f"{lineLabel(code)} for {year} is printed as a dash. It is recorded as not reported, not as zero.",
                        lineCode=code,
                        page=row.page,
                        fiscalYear=year,
                    )
                )
        if len(row.amounts) > 2 and row.amounts[2] is not None:
            printedChanges[code] = row.amounts[2]
    return ParseResult(figures, findings, printedChanges)


def _rowAmounts(row: re.Match, tokens: list[str]) -> list[Decimal | None]:
    """The row's amounts, or ValueError when its label carries part of an amount or a cell is malformed."""
    prefix = LIST_NUMBERING.sub("", row.group("label"))
    if re.search(r"[0-9₱$€£=]", prefix) or re.search(
        r"\(\s*(?:P=?)?\s*$|(?<![a-z])P=?\s*$|(?<![a-z])[-−]\s*$", prefix, re.I
    ):
        # "Appropriations- Current" wraps its qualifier below; a hyphen joined to a word is not a minus sign.
        raise ValueError("Malformed monetary prefix")
    amounts = [parseAmount(token) for token in tokens]
    if len(amounts) < 2 or TOKEN.sub("", row.group("amounts")).strip():
        raise ValueError("Incomplete monetary cells")
    return amounts


def _loneAmount(
    line: str, start: int, match: LineMatch, catalog: dict[str, CatalogLine], aliases: list[Alias]
) -> tuple[str, Decimal] | None:
    """The one amount of a row whose other year's cell is blank, with its printed token, or None.

    Gonzaga 2018 prints its Continuing Appropriations for 2017 only. The label must name the line on its own and end
    cleanly, so a qualifier wrapped onto another line (Alcala 2022 "Appropriations-") is never taken for a blank cell.
    """
    label, cells = line[:start], line[start:]
    tokens = TOKEN.findall(cells)
    if len(tokens) != 1 or TOKEN.sub("", cells).strip() or hasMisprintedAmount(line):
        return None
    if re.search(r"[-–—(]\s*$", label) or re.search(r"[0-9₱$€£=]", LIST_NUMBERING.sub("", label)):
        return None
    alone = matchLabel(label, catalog, aliases)
    if alone is None or alone.lineCode != match.lineCode:
        return None
    try:
        value = parseAmount(tokens[0])
    except ValueError:
        return None
    return None if value is None else (tokens[0], value)


def _nearestLabel(name: str, printed: list[tuple[int, str]]) -> tuple[int, str] | None:
    """The unmatched printed row label closest to a catalog line's name, as (page, label), when one is close enough."""
    candidates = {normalize(label): (page, label.strip()[:80]) for page, label in printed if normalize(label)}
    close = difflib.get_close_matches(normalize(name), list(candidates), n=1, cutoff=0.6)
    return candidates[close[0]] if close else None


def _labelLinesBelow(region: list[tuple[int, str]], index: int) -> list[str]:
    """Lines below a row that may finish its label, up to the next row or the end of the section."""
    following = []
    for _, after in region[index + 1 : index + 1 + LABEL_LINES]:
        if ROW.match(after) or END.search(after):
            break
        following.append(after)
    return following


def _withhold(
    findings: list[Finding],
    rows: list[TableRow],
    match: LineMatch,
    line: str,
    page: int,
    reason: Finding | None = None,
) -> None:
    """Hold a row back for a reviewer: a finding naming why, and the printed row kept as evidence."""
    findings.append(
        reason
        or finding(
            withheldKind(line),
            heldBack(match.lineCode, line),
            lineCode=match.lineCode,
            page=page,
        )
    )
    rows.append(TableRow(page, match.lineCode, match.label, line, "withheld"))


def unsupportedUnits(text: str) -> bool:
    return (
        re.search(
            r"\bin\s*\(?\s*(?:(?:PHP|P|₱)\s*)?(?:thousands?|millions?|billions?|USD|US dollars|EUR)\b"
            r"|\b(?:in|amounts?)\s*[:(]?\s*(?:PHP|P|₱)?\s*['’]?000(?:['’]?s)?\b"
            r"|(?:₱|PHP|P)\s*(?:['’]000|\(000\))(?![0-9])",
            text,
            re.I,
        )
        is not None
    )


def heldBack(code: str, line: str) -> str:
    if hasMisprintedAmount(line):
        return (
            f'{lineLabel(code)}: the row is printed as "{line[:160]}". An amount in it has a misplaced comma or period, '
            "so it is not a valid peso amount. The row is held back; a reviewer must read the amount from the page."
        )
    return (
        f"{lineLabel(code)}: the PDF text splits this row across lines, so its amounts cannot be matched to their "
        "columns automatically. The row is held back for a reviewer; the printed page may be correct."
    )


def withheldKind(line: str) -> str:
    """A misprinted amount is the report's; a row whose cells wrap or split is the parser's limitation."""
    return "malformed_amount" if hasMisprintedAmount(line) else "incomplete_row"


def matchWrappedLabel(
    sameLine: str,
    buffer: list[str],
    following: list[str],
    catalog: dict[str, CatalogLine],
    aliases: list[Alias],
) -> LineMatch | None:
    """Try the row's label with wrapped lines above it, longest first, then with the line below.

    Some tables center the numbers in a two-line cell, so the label reads "Government", numbers, "Equity".
    """
    candidates = [" ".join(buffer[index:] + [sameLine]).strip() for index in range(len(buffer))]
    candidates.append(sameLine.strip())
    if following:
        candidates += [f"{candidate} {following[0]}" for candidate in candidates[-2:]]
    for candidate in candidates:
        if not candidate or (match := matchLabel(candidate, catalog, aliases)) is None:
            continue
        # A qualifier left open, "(Includes Subsidy from", continues below the numbers.
        for count in range(1, len(following) + 1):
            if candidate.count("(") <= candidate.count(")"):
                break
            longer = " ".join([candidate, *following[:count]])
            if longer.count("(") <= longer.count(")") and (completed := matchLabel(longer, catalog, aliases)):
                return completed
        # "Appropriations" with "– Current" below the numbers (Tuguegarao 2021, 2022) is not an unspecified period.
        if match.variant == "unspecified_period" and following:
            completed = matchLabel(f"{candidate} {following[0]}", catalog, aliases)
            if completed and completed.lineCode == match.lineCode and completed.variant is None:
                return completed
        return match
    return None
