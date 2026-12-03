---
title: "COA Parser Restructure, Findings, Print, Public API and Laravel Cloud"
created: "26-12-03"
updated: "26-12-03"
status: in-progress
branch: feat/coa-restructure
base: staging
predecessor: active/26-11-08-live-finance-parsing.md
---

# COA Parser Restructure, Findings, Print, Public API and Laravel Cloud

## Objective

The owner approved this plan on "26-12-03". It covers six things:

1. Make the COA Python tool in `tools/coa/` simpler and clearly named.
2. Make the parser more robust, with clear handling of blank cells and other fallbacks, and better discrepancy detection.
3. Show discrepancy amounts with proper peso formatting, and add a Print dialog for Report Differences.
4. Open registered businesses through a public read-only API.
5. Host on Laravel Cloud.
6. Run the parser on Cloud so that uploads update the live site.

The owner rejected the `__main__` structure and the current Python file and identifier names. So the Python work is a real restructure, not a light cleanup.

## Scope and Acceptance

**Step 0: Laravel Cloud guide**
- [x] `docs/engineering/deployment.md` is rewritten as the Laravel Cloud guide. It covers one application at the repository root (declining the detected `tools` Python app), Serverless Postgres 17 with PostGIS through the existing migration, presets, pooler, bucket, queue worker, build and deploy commands, environment variables, first data load, updates, rollback and costs.
- [x] D50 is recorded in `decisions.md`; it closes O5 and settles CD in D12.

**Slice 1: Restructure `tools/coa` with no behaviour change**
- [x] The layout becomes (done 26-12-03; tests are one file per module, and the extract, identity and confirmation cases stay in the protected `test_evidence.py`):
  - `cli.py`, the only entry point, with no `__main__.py`;
  - `parsing/` with settings, models, reader, table, report and checks (merged from 12 modules on the owner's request, see Change History);
  - `commands/` with extract, upload and sample;
  - `collecting/` with pdfs, workbooks and bundle;
  - `pyproject.toml`, plus split `requirements.txt` (runtime) and `requirements-dev.txt`.
- [x] Dataclasses replace positional tuples. One finding catalogue supplies severity and family, and one serializer each handles findings and figures. Paths live in one settings module, and there are no imports inside functions. Two exceptions, both commented: `cli.py` imports the commands inside `buildParser()` so a fresh checkout can create the venv first, and `collecting/pdfs.py` imports `msvcrt` or `fcntl` for its platform's file lock. An unknown finding kind raises (`test_models.py`).
- [x] Removed (the `data:finances:audit` Composer script too):
  - `audit.py` and its tests;
  - the staged `--output` mode;
  - the upload JSON's unused `evidence` key;
  - `readLines`;
  - 21 dead workbook finding kinds.
- [x] Ruff formats and lints the tool, without the pep8-naming rules, since camelCase is the owner's rule. `composer data:finances:lint -- --check`: 37 files formatted, all checks passed; CI runs it after the parser tests.
- [x] `composer data:finances:extract` reproduces the baseline `extracted/` and `issues/` CSVs byte for byte at version 1.7.1. 26-12-03: "0 added, 0 removed, 0 values changed"; `diff -r` against `storage/app/source-review/coa/baseline-26-12-03/` is empty for both folders; `git status data/towns/finances` shows only the edited README.
- [ ] The test bodies in `test_evidence.py` and `test_tuguegarao.py` are unchanged. Not met as written: the bodies follow the renamed API (`Issue.code` to `Finding.lineCode`, `peso` to `formatPeso`, `summary.parseSummary` to `readExecutiveSummary` and similar). A script proved each file equals HEAD with only the listed renames applied (76 of 325 compared lines in `test_evidence.py`, 13 of 131 in `test_tuguegarao.py`); no assertion, expected value or test was removed. Awaits the owner's acceptance.
- [x] `ExtractFinanceUpload` runs `cli.py upload`. The composer scripts, `FinanceUploadTest` and the active docs name the new files. Archived plans and the retired workbook handoff stay as history.
- [x] Upload events stay as they are: phases, half-second pacing within the 20-second budget, ASCII JSON and the flushed JSON lines from the predecessor plan. `test_upload.py` passes, including a test of the exact result keys; the job's own command (venv Python, `-u cli.py upload ... --events --pace 0 --town --province`) on Tuguegarao 2025 exited 0 with 42 events and a result of `parser_version, source_sha256, figures, issues, confidence`.

**Slice 2: Robustness (version 1.8.0)**
- [ ] `blank_cell` names the real reason for a lone amount. It is placed only when a neighbouring report proves the column.
- [ ] New checks: `cell_unexplained` (expected 0 across the 348 PDFs), `unexpected_negative` and `budget_order_mismatch`.
- [ ] Label findings suggest the closest catalogue line.
- [ ] Findings carry structured `printed`, `expected` and `difference` amounts.

**Slices 3 and 4: Display and print**
- [ ] Report Differences shows a Difference column with exact pesos.
- [ ] The entry grid shows grouped amounts with two decimals when not focused.
- [ ] Report Differences has a Print dialog, locked to the selected year, for all municipalities or one, covering Within the Report and/or Between Reports.

**Slices 5 and 6: API and Cloud**
- [ ] Public read-only API v1 for approved businesses, recorded as D51. It uses cursor paging, a throttle, cache headers and the simulated label.
- [ ] Uploads and registry documents use a private disk, with Object Storage on Cloud. `deploy.yml` is deleted, and the upload control shows Not Available when the parser is missing.

## Deferred or Excluded

- No OCR, no new runtime Python packages, and no second Cloud application.
- No managed queues for now: they need `aws/aws-sdk-php` and limit Flex jobs to 90 seconds.
- No workbook reading (D49).
- Archived plans stay as written.
- Commit, push and pull requests happen only when the owner asks.

## Decisions and Sources

- "26-12-03": the API is read-only with no keys (D51, amending D1 and D15).
- "26-12-03": dead code removal approved, including `audit.py`.
- "26-12-03": the parser runs on Cloud. A plan that kept it on laptops was rejected: "How would the cloud update?"
- "26-12-03": the restructure was requested after the second plan was rejected.
- "26-12-03": Laravel Cloud hosting is D50. The sources:
  - [Serverless Postgres](https://cloud.laravel.com/docs/resources/databases/postgres) (Neon; Postgres 17, 18 and 19; pooler);
  - [Neon extensions](https://neon.com/docs/extensions/pg-extensions) (postgis 3.5.7 on Postgres 17);
  - [Monorepos](https://cloud.laravel.com/docs/knowledge-base/monorepo-support) and [Runtimes](https://cloud.laravel.com/docs/runtimes) (Python detected from `requirements.txt`);
  - [Base images](https://cloud.laravel.com/docs/base-images) (PHP image has `python3-minimal` only);
  - [Workers](https://cloud.laravel.com/docs/workers), [Managed queues](https://cloud.laravel.com/docs/queues), [Object Storage](https://cloud.laravel.com/docs/resources/object-storage) and the [Laravel deploy guide](https://cloud.laravel.com/docs/deploy-guides/laravel).
- New tools approved with the plan:
  - `ruff` (dev only);
  - `uv` (Cloud build only, never committed);
  - `league/flysystem-aws-s3-v3` (Slice 6).

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| "26-12-03" | Plan approved and recorded. The decision numbers were swapped: hosting is D50 and the API is D51. | The Cloud guide comes first, at the owner's request ("best advice in an .md as we focus first on the work"). |
| "26-12-03" | `feat/kita-qol` was renamed to `feat/coa-restructure` and reset softly onto `origin/staging`. Its tree matched staging after the squash merge of PR #46. The uncommitted Kita docs stay in the working tree. | Owner: "just rename branch". |
| "26-12-03" | Merged `parsing/` from 12 modules into six: settings (+files), models (+findings, events), reader (+amounts), table (+catalog), report (identity, confirm, document) and checks (arithmetic, comparisons); `archives.py` went into `collecting/workbooks.py`; tests went from 13 files to 10. Functions moved unchanged. `text.py` from the proposal is `reader.py`, because `text` is a loop variable throughout the parser and the protected tests already import `reader`. | Owner: "I feel like it might be too fragmented", then "Yes, merge them". |
| "26-12-03" | Slice 1 details. The two protected corpus tests got mechanical renames in their bodies, not only their imports, and are excluded from Ruff so their reviewed text stays as it is. Ruff ignores E501 (long reviewer messages) and B905 (columns zipped with years on purpose). `checkRestatements` returns findings per report year. `requirements-dev.txt` installs locally; `requirements.txt` alone is what Cloud installs. CI gains a Ruff check. AGENTS.md gains the Python layout rule. | The renamed API made the old names fail; the forward-rename proof replaces "bodies unchanged" until the owner accepts it. |

## Verification and Handoff

**Step 0:** every setting and command in the guide was checked against the Cloud pages listed above and the repository. The checks covered the seeder classes, the Artisan signatures, `ci.yml` versions, the absence of any schedule, and the `COA_PYTHON` default. Not yet checked: `postgis_full_version()` on a real staging deploy, which waits for the owner's Cloud setup.

**Slice 1 (26-12-03):** extraction byte-identical to the baseline (see the checks above). `composer data:finances:test`: 688 passed in 22 seconds. `composer data:finances:lint -- --check`: passed. `tests/Unit/FinanceParserStreamTest.php`: 6 passed. Pint and `git diff --check`: clean. `FinanceUploadTest`: 10 passed (72 assertions); `FinanceParserContractTest`: 25 passed (83 assertions), after starting Docker Desktop (the first attempt hit a stopped engine). Not done: the manual upload on `composer dev`; the job's exact command was run on a real PDF instead.
