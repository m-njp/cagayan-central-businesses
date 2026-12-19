"""An upload is refused before the parser reads it only when it is clearly the wrong file, and every committed COA
Executive Summary is admitted as its own government and year."""

import re

import pypdfium2
import pytest

from commands import upload
from commands.upload import readUpload
from parsing import reader
from parsing.models import ADMISSION_ERROR_KINDS
from parsing.report import admitUpload
from parsing.settings import ROOT, SUMMARIES, readCsv

TUGUEGARAO = SUMMARIES / "2025/Tuguegarao-City/Tuguegarao-City-Executive-Summary-2025.pdf"
TUGUEGARAO_2024 = SUMMARIES / "2024/Tuguegarao-City/Tuguegarao-City-Executive-Summary-2024.pdf"


def writePdf(path, pages):
    """A minimal PDF with one Helvetica text line per line of each page, written with the standard library."""
    objects = [b"<< /Type /Catalog /Pages 2 0 R >>", None, b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>"]
    kids = []
    for text in pages:
        lines = [line.replace("\\", "\\\\").replace("(", "\\(").replace(")", "\\)") for line in text.splitlines()]
        body = "BT /F1 11 Tf 14 TL 50 780 Td " + " ".join(f"({line}) Tj T*" for line in lines) + " ET" if lines else ""
        stream = body.encode("latin-1")
        objects.append(b"<< /Length %d >>\nstream\n" % len(stream) + stream + b"\nendstream")
        objects.append(
            b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 842] /Resources << /Font << /F1 3 0 R >> >> "
            b"/Contents %d 0 R >>" % len(objects)
        )
        kids.append(len(objects))
    objects[1] = b"<< /Type /Pages /Kids [%s] /Count %d >>" % (b" ".join(b"%d 0 R" % kid for kid in kids), len(kids))
    out = bytearray(b"%PDF-1.4\n")
    offsets = []
    for number, body in enumerate(objects, start=1):
        offsets.append(len(out))
        out += b"%d 0 obj\n" % number + body + b"\nendobj\n"
    xref = len(out)
    out += b"xref\n0 %d\n0000000000 65535 f \n" % (len(objects) + 1)
    out += b"".join(b"%010d 00000 n \n" % offset for offset in offsets)
    out += b"trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n" % (len(objects) + 1, xref)
    path.write_bytes(bytes(out))
    return path


@pytest.mark.parametrize(
    ("pages", "kind"),
    [
        (["Barangay Clearance\nThis certifies that the bearer is a resident."], "not_coa_report"),
        (["Executive Summary\nA business plan for a bakery."], "not_coa_report"),
        (["Commission on Audit\nStatement of Management Responsibility"], "wrong_document_kind"),
        (["", ""], "no_text_layer"),
        (["Commission on Audit\nExecutive Summary"] * 45, "wrong_document_kind"),
    ],
    ids=["unrelated", "summary-not-coa", "other-coa-document", "scanned", "annual-audit-report"],
)
def testAWrongFileIsRefusedWithItsReason(tmp_path, pages, kind):
    path = writePdf(tmp_path / "upload.pdf", pages)

    assert admitUpload(path, 2025, "Tuguegarao City", "Cagayan").kind == kind


def testTheLongAuditReportMessageNamesItsPageCount(tmp_path):
    path = writePdf(tmp_path / "upload.pdf", ["Commission on Audit"] * 45)

    assert "45 pages" in admitUpload(path, 2025).message


def testAPasswordProtectedPdfIsRefused(tmp_path, monkeypatch):
    path = writePdf(tmp_path / "upload.pdf", ["Commission on Audit\nExecutive Summary"])

    def locked(source):
        raise pypdfium2.PdfiumError("Incorrect password", err_code=pypdfium2.raw.FPDF_ERR_PASSWORD)

    monkeypatch.setattr(reader.pypdfium2, "PdfDocument", locked)

    assert admitUpload(path, 2025).kind == "encrypted_pdf"


def testAnotherGovernmentOrYearIsRefused():
    assert admitUpload(TUGUEGARAO, 2025, "Aparri", "Cagayan").kind == "municipality_mismatch"
    assert admitUpload(TUGUEGARAO_2024, 2025, "Tuguegarao City", "Cagayan").kind == "document_year_mismatch"


def testAnotherProvinceIsRefused(tmp_path):
    text = "Province of Nueva Ecija\nMunicipality of Rizal\nExecutive Summary\nCommission on Audit"
    path = writePdf(tmp_path / "upload.pdf", [text])

    assert admitUpload(path, 2025, "Rizal", "Cagayan").kind == "province_mismatch"


def testAFastReaderRefusalStandsOnlyWhenPdfplumberAgrees(monkeypatch):
    monkeypatch.setattr(reader, "readFirstPages", lambda path, count: reader.readPages(path, "pdfplumber")[:count])
    assert admitUpload(TUGUEGARAO, 2025, "Aparri", "Cagayan").kind == "municipality_mismatch"

    monkeypatch.setattr(reader, "readFirstPages", lambda path, count: [(1, "City of Aparri\nExecutive Summary")])
    assert admitUpload(TUGUEGARAO, 2025, "Aparri", "Cagayan") is None


def testARefusedUploadNeverReachesTheParser(tmp_path, monkeypatch):
    path = writePdf(tmp_path / "upload.pdf", ["Barangay Clearance"])
    events = []

    def mustNotParse(*arguments, **keywords):
        pytest.fail("A refused file must not be parsed")

    monkeypatch.setattr(upload, "readExecutiveSummary", mustNotParse)
    result = readUpload(path, 2025, events.append, "Tuguegarao City", "Cagayan")

    assert result["figures"] == [] and result["confidence"] == 0
    assert [issue["kind"] for issue in result["issues"]] == ["not_coa_report"]
    assert set(result) == {"parser_version", "source_sha256", "figures", "issues", "confidence"}
    assert events[0]["stage"] == "scanning"
    assert events[-1] == {"type": "replace", "document_kind": "executive_summary", "figures": []}


def testLaravelRefusesTheSameKinds():
    service = (ROOT / "app/Services/FinanceReportIssues.php").read_text(encoding="utf-8")
    constant = re.search(r"REJECTED_KINDS = \[(.*?)\];", service, re.S)

    assert constant is not None
    assert set(re.findall(r"'([a-z_]+)'", constant[1])) == ADMISSION_ERROR_KINDS


@pytest.mark.parametrize("source", readCsv(SUMMARIES / "sources.csv"), ids=lambda source: source["file"])
def testEveryCommittedSummaryIsAdmitted(source):
    assert admitUpload(SUMMARIES / source["file"], int(source["year"]), source["town"], "Cagayan") is None
