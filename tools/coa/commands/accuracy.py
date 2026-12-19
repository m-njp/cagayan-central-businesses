"""Scores the extracted figures against an answer key that people read off the printed pages.

    composer data:finances:accuracy

The key, data/towns/finances/answer-key.csv, holds one row per printed cell a person read: the amount as printed, or
not_printed for a cell the page leaves blank. A figure equal to the key to the centavo is exact; a cell the parser left
for a reviewer is held, a miss but never a wrong number; a figure that differs from the key, or a figure where the page
prints nothing, is wrong. Any wrong figure fails the command. The parser's own output and two-report corroboration are
never answers, so a key row needs the person who read it and the date.
"""

import argparse
import re
from collections import Counter
from dataclasses import dataclass, field
from decimal import Decimal
from pathlib import Path

from parsing.settings import FINANCES, readCsv
from parsing.table import defaultCatalog, lineLabel

ANSWER_KEY = FINANCES / "answer-key.csv"
NOT_PRINTED = "not_printed"
AMOUNT = re.compile(r"-?\d+(\.\d{1,2})?")
# Readers that are not a person reading the page.
NOT_A_PERSON = {"parser", "extractor", "corroborated", "corroboration", "automatic"}


@dataclass
class Score:
    """Counts per (line, era) and outcome, the wrong figures spelled out, and key rows that cannot be used."""

    counts: Counter = field(default_factory=Counter)
    wrong: list[str] = field(default_factory=list)
    refused: list[str] = field(default_factory=list)

    @property
    def answered(self) -> int:
        return sum(self.counts.values())


def era(reportYear: int) -> str:
    return "2014 to 2017" if reportYear <= 2017 else "2018 to 2021" if reportYear <= 2021 else "2022 to 2025"


def scoreAnswers(answers: list[dict], extracted: list[dict]) -> Score:
    catalog, _ = defaultCatalog()
    figures = {
        (row["psgc_code"], row["reported_in_year"], row["line_code"], row["fiscal_year"]): Decimal(row["value"])
        for row in extracted
        if row["document_kind"] == "executive_summary"
    }
    score = Score()
    seen = set()
    for number, answer in enumerate(answers, start=2):
        key = (answer["psgc_code"], answer["reported_in_year"], answer["line_code"], answer["fiscal_year"])
        problem = _problem(answer, catalog, key in seen)
        if problem:
            score.refused.append(f"answer-key.csv line {number}: {problem}")
            continue
        seen.add(key)
        printed = None if answer["printed_value"] == NOT_PRINTED else Decimal(answer["printed_value"])
        read = figures.get(key)
        if read is None:
            outcome = "exact" if printed is None else "held"
        elif printed is not None and read == printed:
            outcome = "exact"
        else:
            outcome = "wrong"
            score.wrong.append(
                f"{answer['psgc_code']} {answer['reported_in_year']} {lineLabel(answer['line_code'])} "
                f"{answer['fiscal_year']}: extracted {read}, page {'prints nothing' if printed is None else printed}"
            )
        score.counts[(answer["line_code"], era(int(answer["reported_in_year"])), outcome)] += 1
    return score


def _problem(answer: dict, catalog: dict, duplicate: bool) -> str | None:
    if duplicate:
        return "the same cell appears twice"
    if answer.get("line_code") not in catalog or not catalog[answer["line_code"]].displayed:
        return f"{answer.get('line_code')!r} is not a displayed line"
    if not re.fullmatch(r"20\d\d", answer.get("reported_in_year", "")) or not re.fullmatch(
        r"20\d\d", answer.get("fiscal_year", "")
    ):
        return "reported_in_year and fiscal_year must be years"
    if not (answer.get("read_by") or "").strip() or answer["read_by"].strip().lower() in NOT_A_PERSON:
        return "read_by must name the person who read the page"
    if not re.fullmatch(r"\d{4}-\d{2}-\d{2}", answer.get("read_on", "")):
        return "read_on must be YYYY-MM-DD"
    # Plain digits only: Decimal would also take NaN, Infinity and 1E5.
    if answer.get("printed_value") != NOT_PRINTED and not AMOUNT.fullmatch(answer.get("printed_value", "")):
        return f"printed_value must be an amount such as 1234567.89 or {NOT_PRINTED}"
    return None


def addArguments(parser: argparse.ArgumentParser) -> None:
    parser.add_argument("--key", type=Path, default=ANSWER_KEY)


def run(arguments: argparse.Namespace) -> int:
    extracted = [row for path in sorted((FINANCES / "extracted").glob("*.csv")) for row in readCsv(path)]
    score = scoreAnswers(readCsv(arguments.key), extracted)
    for problem in score.refused:
        print(problem)
    if not score.answered:
        print("The answer key has no usable rows, so no accuracy can be stated yet.")
        return 1 if score.refused else 0
    groups = sorted({(code, period) for code, period, _ in score.counts})
    print(f"{'Line':<28}{'Era':<16}{'Exact':>7}{'Held':>7}{'Wrong':>7}")
    for code, period in groups:
        exact, held, wrong = (score.counts[(code, period, outcome)] for outcome in ("exact", "held", "wrong"))
        print(f"{lineLabel(code):<28}{period:<16}{exact:>7}{held:>7}{wrong:>7}")
    total = Counter()
    for (_, _, outcome), count in score.counts.items():
        total[outcome] += count
    print(
        f"{score.answered} cells read by people: {total['exact']} exact, {total['held']} held, {total['wrong']} wrong."
    )
    for line in score.wrong:
        print(f"Wrong: {line}")
    return 1 if score.wrong or score.refused else 0
