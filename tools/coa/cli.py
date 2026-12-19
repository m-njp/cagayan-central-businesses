"""The COA parser's one entry point: python tools/coa/cli.py <command>.

Run from any Python 3.13, it creates tools/coa/.venv on first use (and again when a requirements file changes), then
runs itself inside it. The queue job and Laravel Cloud call the .venv Python directly, which skips that step.
"""

import argparse
import hashlib
import os
import subprocess
import sys
import venv
from pathlib import Path
from tempfile import TemporaryDirectory

TOOL = Path(__file__).resolve().parent
ROOT = TOOL.parents[1]
ENVIRONMENT = TOOL / ".venv"
PYTHON = ENVIRONMENT / ("Scripts/python.exe" if os.name == "nt" else "bin/python")
REQUIREMENTS = (TOOL / "requirements.txt", TOOL / "requirements-dev.txt")
STAMP = ENVIRONMENT / "requirements.sha256"
# Commands that hand every argument after their name to another program's own parser.
PASSTHROUGH = {"collect", "collect-workbooks", "test", "lint"}


def main(argv: list[str] | None = None) -> int:
    argv = sys.argv[1:] if argv is None else argv
    if Path(sys.prefix).resolve() != ENVIRONMENT.resolve():
        prepareEnvironment()
        command = [str(PYTHON), str(Path(__file__).resolve()), *argv]
        return subprocess.run(command, env={**os.environ, "PYTHONIOENCODING": "utf-8"}).returncode
    parser = buildParser()
    arguments, extra = parser.parse_known_args(argv)
    if extra and arguments.command not in PASSTHROUGH:
        parser.error(f"unrecognized arguments: {' '.join(extra)}")
    arguments.extra = extra
    return arguments.run(arguments)


def prepareEnvironment() -> None:
    expected = hashlib.sha256(b"".join(path.read_bytes() for path in REQUIREMENTS)).hexdigest()
    if PYTHON.exists() and STAMP.is_file() and STAMP.read_text(encoding="utf-8").strip() == expected:
        return
    if not PYTHON.exists():
        print("Creating tools/coa/.venv ...", flush=True)
        venv.create(ENVIRONMENT, with_pip=True)
    print("Installing tools/coa/requirements-dev.txt ...", flush=True)
    subprocess.run([str(PYTHON), "-m", "pip", "install", "--quiet", "-r", str(REQUIREMENTS[1])], check=True)
    STAMP.write_text(expected + "\n", encoding="utf-8")


def buildParser() -> argparse.ArgumentParser:
    # Imported here so a fresh checkout can still create the environment that provides these modules' packages.
    from commands import accuracy, crop, extract, sample, upload

    parser = argparse.ArgumentParser(prog="cli.py", description=__doc__.splitlines()[0])
    commands = parser.add_subparsers(dest="command", required=True)

    extracting = commands.add_parser(
        "extract", help="Read every registered Executive Summary into data/towns/finances/"
    )
    extract.addArguments(extracting)
    extracting.set_defaults(run=extract.run)
    uploading = commands.add_parser("upload", help="Read one uploaded Executive Summary for the queue job")
    upload.addArguments(uploading)
    uploading.set_defaults(run=upload.run)
    sampling = commands.add_parser("sample", help="Draw an accuracy sample of extracted figures for hand checking")
    sample.addArguments(sampling)
    sampling.set_defaults(run=sample.run)
    scoring = commands.add_parser("accuracy", help="Score extracted figures against the answer key people read")
    accuracy.addArguments(scoring)
    scoring.set_defaults(run=accuracy.run)
    cropping = commands.add_parser("crop", help="Draw the printed row behind one figure, with its year headings")
    crop.addArguments(cropping)
    cropping.set_defaults(run=crop.run)

    adding = commands.add_parser(
        "add-workbooks", help="Copy statement workbooks out of downloaded Annual Audit Report ZIPs"
    )
    adding.add_argument("listing", type=Path, help="CSV with archive,source_url,retrieved_on")
    adding.set_defaults(run=addWorkbooks)
    verifying = commands.add_parser(
        "verify-bundle", help="Check a downloaded public report ZIP against approved checksums"
    )
    verifying.add_argument("archive", type=Path)
    verifying.add_argument("--events", action="store_true", help="Emit JSON progress lines")
    verifying.set_defaults(run=verifyBundle)

    for name, run, summary in (
        ("collect", collectPdfs, "Checkpoint and check browser-downloaded Executive Summary PDFs"),
        ("collect-workbooks", collectWorkbooks, "Keep the workbooks from browser-downloaded audit report ZIPs"),
        ("test", runTests, "Run the parser tests (pytest arguments pass through)"),
        ("lint", runLint, "Format and lint the parser with ruff; --check only reports"),
    ):
        commands.add_parser(name, help=summary, add_help=False).set_defaults(run=run)
    return parser


def addWorkbooks(arguments: argparse.Namespace) -> int:
    from collecting.workbooks import addWorkbooks
    from parsing.settings import SUMMARIES, WORKBOOKS

    for message in addWorkbooks(arguments.listing.resolve(), SUMMARIES, WORKBOOKS):
        print(message)
    return 0


def verifyBundle(arguments: argparse.Namespace) -> int:
    from collecting import bundle

    return bundle.main([str(arguments.archive), *(["--events"] if arguments.events else [])])


def collectPdfs(arguments: argparse.Namespace) -> int:
    from collecting import pdfs

    return pdfs.main(arguments.extra)


def collectWorkbooks(arguments: argparse.Namespace) -> int:
    from collecting import workbooks

    return workbooks.main(arguments.extra)


def runTests(arguments: argparse.Namespace) -> int:
    command = [sys.executable, "-m", "pytest", *arguments.extra]
    if any(argument == "--basetemp" or argument.startswith("--basetemp=") for argument in arguments.extra):
        return subprocess.run(command, cwd=TOOL).returncode
    # Fixtures live under storage/ and are removed afterwards, so a run leaves nothing behind (26-11-13).
    temporaryRoot = ROOT / "storage/app/source-review/coa"
    temporaryRoot.mkdir(parents=True, exist_ok=True)
    with TemporaryDirectory(prefix=".test-", dir=temporaryRoot) as temporary:
        return subprocess.run([*command, "--basetemp", temporary], cwd=TOOL).returncode


def runLint(arguments: argparse.Namespace) -> int:
    check = "--check" in arguments.extra
    formatting = subprocess.run(
        [sys.executable, "-m", "ruff", "format", *(["--check"] if check else []), "."], cwd=TOOL
    )
    linting = subprocess.run([sys.executable, "-m", "ruff", "check", *([] if check else ["--fix"]), "."], cwd=TOOL)
    return formatting.returncode or linting.returncode


if __name__ == "__main__":
    sys.exit(main())
