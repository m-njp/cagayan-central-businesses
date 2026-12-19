"""The answer key scores extracted figures against cells people read off the page, never against the parser itself."""

from commands.accuracy import scoreAnswers


def answer(line: str, year: str, printed: str, readBy: str = "A. Reviewer", readOn: str = "2026-12-18") -> dict:
    return {
        "psgc_code": "0201508000",
        "reported_in_year": "2020",
        "line_code": line,
        "fiscal_year": year,
        "printed_value": printed,
        "read_by": readBy,
        "read_on": readOn,
    }


def extracted(line: str, year: str, value: str) -> dict:
    return {
        "psgc_code": "0201508000",
        "reported_in_year": "2020",
        "document_kind": "executive_summary",
        "line_code": line,
        "fiscal_year": year,
        "value": value,
    }


def outcomes(score) -> dict[str, int]:
    totals: dict[str, int] = {}
    for (_, _, outcome), count in score.counts.items():
        totals[outcome] = totals.get(outcome, 0) + count
    return totals


def testExactHeldAndWrongAreCountedApart():
    figures = [
        extracted("position.assets", "2020", "264160239.91"),
        extracted("position.liabilities", "2020", "98707683.98"),
        extracted("budget.allotments_continuing", "2020", "3717797.95"),
    ]
    answers = [
        answer("position.assets", "2020", "264160239.91"),
        answer("position.liabilities", "2020", "98707683.97"),
        answer("position.equity", "2020", "165452555.94"),
        answer("budget.allotments_continuing", "2020", "not_printed"),
        answer("budget.obligations_continuing", "2020", "not_printed"),
    ]

    score = scoreAnswers(answers, figures)

    assert outcomes(score) == {"exact": 2, "wrong": 2, "held": 1}
    assert any("Liabilities 2020: extracted 98707683.98, page 98707683.97" in line for line in score.wrong)
    assert any("prints nothing" in line for line in score.wrong)


def testKeyRowsThatAreNotAPersonsReadingAreRefused():
    answers = [
        answer("position.assets", "2020", "1.00", readBy="parser"),
        answer("position.assets", "2019", "1.00", readBy=""),
        answer("position.assets", "2018", "1.00", readOn="18 December"),
        answer("performance.net_income", "2020", "1.00"),
        answer("position.equity", "2020", "1,00"),
        # Decimal reads these three as amounts; a person never writes them off a page.
        answer("position.liabilities", "2020", "NaN"),
        answer("position.liabilities", "2019", "Infinity"),
        answer("position.liabilities", "2018", "1E5"),
    ]

    score = scoreAnswers(answers, [])

    assert score.answered == 0
    assert len(score.refused) == 8


def testTheSameCellTwiceIsRefused():
    score = scoreAnswers([answer("position.assets", "2020", "1.00"), answer("position.assets", "2020", "1.00")], [])

    assert score.answered == 1
    assert score.refused == ["answer-key.csv line 3: the same cell appears twice"]
