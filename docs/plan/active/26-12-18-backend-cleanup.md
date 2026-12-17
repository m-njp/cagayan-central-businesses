---
title: "Surgical Backend Cleanup"
created: "26-12-18"
updated: "26-12-18"
status: in-progress
branch: "chore/backend-cleanup"
base: staging
predecessor: "archive/26-12-12-repository-cleanup.md"
---

# Surgical Backend Cleanup

## Objective

Make the Laravel backend smaller and plainer without changing behavior. The owner asked on "26-12-18" for:

- comments that state what a file does, kept only where needed;
- descriptive names;
- simpler code where it is over-engineered;
- every proven piece of dead code removed;
- quick, plain tests without comments;
- stale documents and scratch data cleared;
- a red-team check of the work and a record of it here.

## Scope and Acceptance

- [x] A type-aware scan lists every unused method, property and constant in `app/`. Each one is deleted, made private, or kept with a reason.
- [x] Class docblocks state purpose. Dated notes, plan slice numbers, history and comments that repeat the code are gone. PHPDoc that PHPStan needs stays.
- [x] Unclear local names (`$r`, `$q`, `$s`, `$f`, `$m`) are renamed.
- [x] The Ask Kita tool-calling path is removed, but only once it is proven unused (see Decisions).
- [x] The starter `ExampleTest` files are deleted. Test comments are removed, except the hand calculations and source notes that explain an asserted value.
- [x] The superseded handoff docs are folded into their archived plans and deleted, with every inbound link repointed.
- [x] Non-media scratch in `storage/app` is cleared after its lists are reviewed. Images, videos and audio stay.
- [x] Route names, URLs, CLI signatures, Data object properties, stored or shown enum values and database columns are unchanged. The one exception is `AskQuestionKind::Greeting`, which nothing produced, stored or showed.

## Deferred or Excluded

- `tools/coa` (Python parser) is excluded; it has its own active plan. The only allowed edit there is a link fix.
- Merged migrations are not edited.
- Media files in `storage/app` (png, svg, jpg, gif, webm, mp4, mov, wav, mp3) are kept; the owner deletes those.
- `storage/app/source-review`, `kita-pitch`, `kita-promo`, `private` and `public` are kept.

## Decisions and Sources

- "26-12-18": Work on a new branch cut from `staging`. PR #61 is merged, and `a5215a9` stays on `feat/coa-parser-handoff-hardening`.
- "26-12-18": The owner delegated the choice of dead-code tool. `shipmonk/phpstan-dead-code-detector` is installed only for the scan, then removed; `composer.json` and `composer.lock` end unchanged.
- "26-12-18": The Ask Kita tool path is removed only after proof that nothing uses it. It must be off in config, and the owner must confirm that the Laravel Cloud environment does not set `ASK_USE_TOOLS`.
- "26-12-18": The owner approved deleting the starter tests, the three handoff docs, `Claude outputs/` and `storage/app` scratch except media.
- "26-12-18": Edits are made one file at a time. No scripted global rewrites.

## Dead Code Verdicts

The type-aware scan (`shipmonk/dead-code-detector`, installed temporarily; `composer.json` and `composer.lock` were restored byte for byte) reported 57 methods, 368 never-read properties and 2 enum cases. Each was traced by string, including tests, which the scan does not read.

| Symbol | Verdict | Reason |
| :- | :- | :- |
| `AskTools`, `GroqReply`, `GroqChat::completeWithTools`, `AnswerQuestion::answerWithTools`, `toolMessages`, `finalGuidance`, `ask.use_tools`, `ask.tool_model` | Deleted | Opt-in tool path, off everywhere |
| `AskFigureIntent::follow`, `resolveTownIds`, `resolveCategoryIds`, `resolveLineCodes` | Deleted | No callers once the tool path went |
| `AskFigureIntent::read` | Deleted | Test-only; the test now calls `figures(reading())` |
| `PermitStatus::label`, `RecordStatus::label` | Deleted | No PHP caller; the frontend's `registry.ts` writes the wording |
| `PermitStatus` cases | Kept | Flagged only after `label()` went; they name the values the M32 SQL returns |
| `PopulationRequest::town` | Deleted | The controller uses the route-bound town |
| `AskQuestionKind::Greeting` | Deleted | No code path produces it; no shape file |
| `BusinessFactory::size`, `BusinessPermitFactory::expiringInDays` | Deleted | No test or seeder uses them |
| `tests/Pest.php` `toBeOne`, `something()` | Deleted | Starter boilerplate, unused |
| `ask.context_rows_max`, `ask.context_towns_max`, `finances.coa_url` | Deleted | Read nowhere |
| `AnswerQuestion` `$formatOnly` parameter on two helpers, `AskRetriever::retrieve` `$prependTerms`, `AskWishesQuery::get` `$kind` and `$limit` | Removed | Always passed the same value |
| `MunicipalityKind::City` | Kept | Stored domain value |
| `PrivacyGuard::breakdown`, `derived`, `band` | Kept | D37 keeps the guard |
| `#[Scope]` methods `uploaded`, `enterable`; container-built constructors; Laravel job properties; Data object properties read by the frontend | Kept | Laravel or the frontend uses them; the scan cannot see it |
| `peer`, `outlook`, `early_warning`, `specialization` config | Kept | Thresholds `metrics.md` documents for planned metrics |

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| "26-12-18" | Plan agreed | Owner approval in chat |
| "26-12-18" | Owner confirmed Laravel Cloud does not set `ASK_USE_TOOLS`; tool path removed | Proof gate in Decisions |
| "26-12-18" | Class-style test conversion dropped | Only the two deleted ExampleTests were class-style; the survey had merged a second search's output |
| "26-12-18" | `.claude/rules/coa-collection.md` and `data/towns/finances/README.md` corrected | Both still described workbook intake that D49 retired |
| "26-12-18" | Owner asked whether removing the permit status labels was safe; rechecked | No PHP caller; frontend labels in `registry.ts`; enum cases kept |
| "26-12-18" | `.codex/` (tracked Codex config) and `.agents/` (untracked skill copies) deleted; the `AGENTS.md` note about `.agents` removed | Owner: not needed. Boost targets only `claude_code`, so neither is regenerated |
| "26-12-18" | Code review fixes: remaining short names renamed, `formatOnly` and `townNames` made private, the wish cap moved to `cagayan.ask.wishes_max`, a duplicate README paragraph removed, "Budget and Actual Amounts is disabled" restored in the collection rule, the matched import results and overlay pacing rule added to the folded record, three test comments that explain asserted values restored | `mattpocock-skills:code-review` standards and spec findings |

## Verification and Handoff

Baseline on "26-12-18", with only comment edits made:

- [x] PHPStan: 0 errors.
- [x] Full Pest suite (`php artisan test --parallel`): 653 tests, 4,609 assertions, 582.5 s.

After the cleanup:

- [x] Branch diff against `staging`: 109 files, 351 lines added, 1,750 removed (`app/` 984 removed, `tests/` 218, docs 496).
- [x] `storage/app`: 1,364 non-media files deleted after their lists were reviewed, 3,777 MB to 3,666 MB; 215 media files kept for the owner. The broken file name `halftone-maps${f%.svg}.png` is left for the owner.
- [x] No reference to a removed symbol or config key remains outside plan history.
- [x] Pint and PHPStan (0 errors) after the review fixes.
- [x] Targeted Pest after the review fixes (Ask, Capitol workspace and directory, data entry, categories, public pages, towns): 289 tests, 2,077 assertions.
- [x] Privacy reviewer: no findings against P1 to P16.
- [x] Integration gate `composer ci:check`: frontend checks and 62 frontend file tests, Pint, PHPStan 0 errors, Pest 651 tests and 4,607 assertions in 570.8 s. Against the baseline, the only drop is the two deleted starter tests and their two assertions.
