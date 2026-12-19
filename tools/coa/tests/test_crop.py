"""The crop shows a reviewer the printed row behind a figure, under its own year heading, and never guesses."""

from argparse import Namespace
from collections import defaultdict
from decimal import Decimal

import pytest
from PIL import Image

from commands import crop
from parsing.settings import FINANCES, SUMMARIES, TOWNS, readCsv, sha256


def pdf(year: int, folder: str):
    return next((SUMMARIES / str(year) / folder).glob("*.pdf"))


def testALoneAmountIsOutlinedUnderItsOwnYearHeading():
    # Buguey 2020 prints Continuing Allotments once, under 2019, and leaves the 2020 cell blank.
    found = crop.findCrop(
        pdf(2020, "Buguey"), 1, 2020, 2019, "budget.allotments_continuing", Decimal("3717797.95"), None
    )

    assert found is not None and found.headingPage == 1
    assert found.cell is not None and found.cell.text == "3,717,797.95"
    assert found.cell in found.row


def testHeadingsPrintedOnSeparateLinesStillProveTheColumn():
    # Iguig 2017 prints its 2017 and 2016 headings three points apart.
    found = crop.findCrop(
        pdf(2017, "Iguig"), 1, 2017, 2017, "performance.revenue", Decimal("96247974.69"), Decimal("83277914.90")
    )

    assert found is not None and found.cell is not None and found.cell.text == "96,247,974.69"


def testACellIsNeverOutlinedUnderAHeadingThatDisagrees():
    # Gattaran 2024 heads its columns 2024 and 2023 but prints them the other way round (header_years_swapped), so
    # the amount the parser assigned to 2024 stands under the printed 2023 heading.
    found = crop.findCrop(
        pdf(2024, "Gattaran"), 2, 2024, 2024, "performance.revenue", Decimal("401727932.51"), Decimal("382786319.24")
    )

    assert found is not None and found.headings is not None
    assert found.cell is None


def testAnAmountNoLabelTiesToOneRowIsRefused():
    # Claveria 2014 prints its current appropriations amounts again on the allotments row, under no label of its own.
    found = crop.findCrop(
        pdf(2014, "Claveria"),
        1,
        2014,
        2014,
        "budget.appropriations_current",
        Decimal("112302298.83"),
        Decimal("105467980.03"),
    )

    assert found is None


def testTheCommandDrawsTheHeadingAboveTheRowAndRefusesAChangedFile(tmp_path):
    source = pdf(2020, "Buguey")
    out = tmp_path / "crop.png"
    arguments = Namespace(
        pdf=source,
        page=1,
        report_year=2020,
        fiscal_year=2019,
        line="budget.allotments_continuing",
        amount=Decimal("3717797.95"),
        pair=None,
        sha256=sha256(source),
        out=out,
    )

    assert crop.run(arguments) == 0
    image = Image.open(out)
    assert image.width > image.height > 0

    arguments.sha256 = "0" * 64
    arguments.out = tmp_path / "other.png"
    assert crop.run(arguments) == 1
    assert not arguments.out.exists()


@pytest.mark.corpus
def testEveryHeadingAgreesWithTheYearItsFigureWasGiven():
    # Measured "26-12-19" over every extracted figure: 5,119 rows found, and the only cells whose heading disagrees with
    # their year are Gattaran 2024's, the report whose headings are printed in the wrong order.
    located, disagreeing = 0, set()
    for year in range(2014, 2026):
        files = {
            row["psgc_code"]: TOWNS / row["file"]
            for row in readCsv(FINANCES / "documents.csv")
            if row["kind"] == "executive_summary" and row["file"] and row["fiscal_year"] == str(year)
        }
        grouped = defaultdict(dict)
        for row in readCsv(FINANCES / "extracted" / f"{year}.csv"):
            key = (row["psgc_code"], row["line_code"], int(row["location"].split()[-1]))
            grouped[key][int(row["fiscal_year"])] = Decimal(row["value"])
        for (code, line, page), amounts in grouped.items():
            for fiscalYear, amount in amounts.items():
                other = [value for key, value in amounts.items() if key != fiscalYear]
                found = crop.findCrop(files[code], page, year, fiscalYear, line, amount, other[0] if other else None)
                if found is None:
                    continue
                located += 1
                if found.headings is not None and found.cell is None:
                    disagreeing.add((files[code].parent.name, year))

    assert located >= 5119
    assert disagreeing == {("Gattaran", 2024)}
