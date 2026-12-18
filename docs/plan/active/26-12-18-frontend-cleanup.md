---
title: "Frontend Cleanup"
created: "26-12-18"
updated: "26-12-18"
status: in-verification
branch: "chore/frontend-cleanup"
base: staging
predecessor: "archive/26-12-18-backend-cleanup.md"
---

# Frontend Cleanup

## Objective

Make the frontend smaller and plainer without changing behavior, the way the [backend cleanup](../archive/26-12-18-backend-cleanup.md) did for `app/`. The owner asked on "26-12-18" for: unused functions, elements and files removed; over-abstraction and over-engineered solutions to simple problems undone across pages, components, hooks, lib and utils; redundant structure and hardcoding removed; `app.css` cleared of dead code; comments cut to purpose lines; design-rule violations fixed; more deletions than additions.

The owner rejected the first plan as too conservative: no file, component, prop, field or line is assumed to be in use. Each one stays only when a consumer is shown.

## Scope and Acceptance

- [x] Every exported symbol, type field, prop, `cva` variant, icon and `app.css` token is checked against its consumers. Each is deleted, made file-local, or kept with a reason.
- [x] Server props nobody reads are removed end to end: Data property, Query code, Pest assertion and TypeScript field.
- [x] Pass-through wrappers and single-use modules are folded into their one caller; components switched on a `kind` are split.
- [x] Duplicated logic shares one helper only where the shared form is shorter.
- [x] Comments state purpose; dated notes, plan references, "for later" notes and restatements are gone.
- [x] Hand-rolled cards become `Surface`; corners, type roles and the Home heading follow `design.md`.
- [x] Manual `useMemo`, `useCallback` and `memo` are removed where the React Compiler covers the file.
- [x] Docs and rules that named removed code are corrected.
- [ ] One commit, then a browser test prompt for another agent, whose report is checked here.

## Deferred or Excluded

- Wayfinder output (`resources/js/actions`, `routes`, `wayfinder`).
- Owner-approved designs: Achievements medals, Ask Kita springs and the voice orb, the `@xyflow/react` workflow guide (D44), the toast stack behavior ("26-11-21"), the Kita brand files.
- `lib/finding-guide.ts` wording, which mirrors the parser catalogue.
- Database columns: fields leave the Data objects, not the schema.
- `docs/engineering/metrics.md`: a definition changes only with an owner-approved doc change. M18's first bullet about the town map shade is stale and is flagged to the owner.

## Decisions and Sources

- "26-12-18": The Simulated data label stays red. The unused `--simulated` tokens are deleted and `design.md` stops calling it amber.
- "26-12-18": The server-prop trim is in scope, including the shared `auth` prop. `.claude/rules/privacy.md` and `testing.md` now say the workspace `displayName` is the only account field that reaches the browser.
- "26-12-18": `sonner` is removed.
- "26-12-18": One commit for the whole cleanup; browser checks go to another agent through a prompt file, and its report comes back here.
- "26-12-18": A shared form replaces copies only when it is shorter. The `WorkspaceTable` split is the one exception: it adds lines but removes the `kind` switch and the untyped rows.

## Evidence

- TypeScript language service (throwaway scratchpad scripts, no package): unused exports, and type fields that are never read or never written. Spreads, Recharts callbacks, Inertia form data and library-read fields hide references, so every hit was checked by hand; `tsc` is the safety net for removed props.
- `cva` variant greps, an `app.css` token scan that includes dynamic names (`var(--chart-${n})`, `'--map-' + n`), and a six-line clone scan.
- React Compiler logger run the way Vite runs it (TypeScript stripped by oxc, then `babel-plugin-react-compiler`), to see which files the compiler skips.

## Verdicts

| Symbol | Verdict | Reason |
| :- | :- | :- |
| `HomeOverview` town, business and year counts; `TownProfile` barangay count, income class, poverty, revenue, expenditure, shade | Deleted | Never read; `TownAtlasQuery` now reads population only |
| `Pagination.from`, `to`, `links`; `Workspace.role`, `isBirthday`; `WishPage.cooldownDays`; `PopulationPage` `valueMax`; `AnalyticsFilters.metric`; `EconomicMetric.basis`; `FinancialHistory.axisMaximum`; `BusinessTrends.townName`; finance source `inputs`; `FinanceIssue.location`; `FinanceLineOption.bases`; finance `lastYear`; `ReportDifferenceCell.verified`; `ReportDifferenceDetail.sourceUrl`; `BusinessProfile` type code, category color, permit `validFrom`, document kind; `BusinessDirectoryRow.recordStatus`; `documentMaxKb`; public category color and profile `publicId` | Deleted | Never read in the browser; traced by Data class across `app/`, `routes/`, views and tests |
| Shared `auth` prop, `SessionUser` | Deleted | No reader; the workspace's `displayName` is the only account field pages use |
| `CommunityWishSnapshot` town code, as-of and period | Kept | Ask Kita reads them from the same object |
| `ReportDifferenceItem.severity` | Kept | The query sorts findings by it |
| Business `location`, form barangay `label`, shared `sharedPageProps` | Kept | Read through a spread, a Select option list or Inertia's typing; the scan cannot see it |
| `components/capitol/workspace-table.tsx` | Split | Three unrelated tables behind a `kind` switch; each page now renders its own typed table (net +88 lines) |
| `figure-row.tsx`, public `page-header.tsx`, `profile-section.tsx` | Deleted | One user each, or a pass-through to `Surface padded` |
| `lib/workspace-format.ts`, `types/finance-map.ts` | Folded | Single users; into `lib/format.ts` and the finance types |
| About 35 exports (finance row types, Ask Kita types, toast constants, map helpers, `TIME_ZONE`) | Made file-local | No importer; `spans`, `sentences` and `periodHistory` stay exported for the Node tests |
| Button `lg`, Toggle `lg`, Badge `default` | Deleted | No caller; Button `secondary`, Badge `destructive` and `secondary` are used |
| Icons `phone`, `add`; `sonner` | Deleted | No caller |
| `analytics-pickers.tsx` measure, presentation and year pickers and the `fields` prop | Deleted | Both callers used only the town and business pickers |
| `useAppearance` `appearance` value and return type | Deleted | Only `resolvedAppearance` and `updateAppearance` were read |
| `source-line.tsx` `showIcons`, `ExactAmount.label`, `BirMark.className`, `Disclosure.open`, `ReportLink` | Deleted | Never passed or one caller |
| Basemap URL, offline style and failure handling in two maps | Shared | `useBasemap` in `components/map/maplibre.ts` |
| `replaceLocalQuery` and two copied `change(patch)` builders | Shared | `updateLocalQuery` in `lib/navigation.ts` |
| Kita mark `<img>` pairs, "Not available" literals | Shared | `KitaLogo variant="mark"`, `NOT_AVAILABLE` |
| Wishes tally version counter and duplicate state | Simplified | A cache map, one cancel ref and a three-state count |
| `.toast-*` CSS and keyframes, `--animate-nudge`, `--simulated` tokens, `--color-chart-3` to `5`, the Blade pagination `@source` | Deleted or moved | Toast motion now lives in `toast-stack.tsx` classes; the raw `--chart-*` variables stay because the history chart reads them by name |
| `HandleInertiaRequests` `$rootView` and `version()` | Deleted | Repeated Inertia's defaults |
| Lazy boundaries (`LazyBusinessMap`, `PerformanceVisual`, `LazyProvinceMap`), difference rows in detail and printout | Kept | A shared form measured longer |
| Tuguegarao PSGC literal in `barangay-atlas.tsx` | Kept | Mirrors `cagayan.demo_town`; the boundary file exists only for that town |
| Wish source badge (two copies) | Kept | Extract on the third copy |
| Upload `kind` field | Kept | The server validates it against `cagayan.finances.uploads.kinds` |
| Manual memos in `area-map`, `wish-cloud`, `use-town-catalog`, Data Entry (13) | Deleted | The compiler compiles these files; its `bounds` memo keys on the four numbers, as before |
| Manual memos in `ask-kita-dialog`, `business-map`, `province-map`, `dashboard-atlas` (9) | Kept | The compiler skips these files, and effects depend on the values |

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| "26-12-18" | Plan agreed after two owner corrections | Too conservative; one commit plus a browser prompt |
| "26-12-18" | `GuideDialog.description` kept | The language-service hit was wrong; the finance guide passes it |
| "26-12-18" | `EconomicPerformanceTest` metric expectations updated | `metric` left the filters with the owner-approved contract trim |

## Findings for the Owner

- The React Compiler skips 41 files. In 29 a destructured default in the parameter list (`{ x = [] }`) stops it, including shadcn's `Button`; a two-line probe reproduces it with `@babel/core` 8.0.9 and `babel-plugin-react-compiler` 1.0.0. The rest stop on `finally`, `??=`, a ref read during render, or an `eslint-disable` of the hooks rule (4 pages). Fixing it is a dependency or code-style decision outside this cleanup.
- The profile still collects birthday month and day, which no screen uses since `isBirthday` left the workspace props.
- `metrics.md` M18's first bullet still describes a town map shade the map no longer reads; `cagayan.towns.shades` is still used elsewhere.

## Verification and Handoff

Baseline before any edit: `npm run check`, `types:check`, `build` (app CSS 105.65 kB) and `composer test:frontend` passed.

While working:

- [x] `npx tsc --noEmit` after every group of edits.
- [x] Node suites for touched modules: analytics 14, Ask Kita 9.
- [x] Pint and PHPStan (0 errors).
- [x] Pest on the contract-trim files (Home, Capitol workspace and directory, finances, Economy, public businesses and API, wishes, feedback, privacy, simulated label, session): 434 tests; three metric expectations were updated and `EconomicPerformanceTest` passed 26 of 26.

Diff against `staging` before the final checks: 148 files, 1,243 lines added, 2,172 removed; at commit 153 files, 1,251 added, 2,178 removed (`resources/js` +1,095 −1,510, `app.css` +4 −96, Blade +6 −14, `app/` +63 −256, `tests/` +56 −157, `tsconfig.json` +9 −107).

Final checks:

- [x] `npm run check`, `npm run types:check`, `npm run build` (app CSS 102.48 kB, down from 105.65 kB) and the SSR build.
- [x] `composer ci:check`: 62 frontend file tests, Pint, PHPStan 0 errors, Pest 646 tests and 4,532 assertions. The five fewer than after the backend cleanup are the removed malformed-metric validation cases.
- [x] Scans rerun: no unexplained unused export or unread field.
- [x] `/design-check`: no blocking findings. The Report Differences source link now uses the shared `SourceLink` (2px underline offset, "opens in a new tab" in its name).
- [ ] Privacy reviewer and `mattpocock-skills:code-review`: stopped by a usage limit before reporting; not rerun.

Browser report ("26-12-18", `storage/app/browser-checks/26-12-18-frontend-cleanup-report.md`): P1, P3, P4, P6, P7, C2, C5, C6, C8, C11, C12 and C13 passed; request counts matched the Local Selection Contract. Each failure was traced to code this branch did not change:

| Check | Finding | Verdict |
| :- | :- | :- |
| P2 | Choosing 3Y or 5Y after a single year keeps `year` in the URL | Pre-existing: `PeriodToggle` and `pushFilters` never cleared it |
| P5 | "Not available" clips in the two-column figures card | Pre-existing: the inlined card has the same classes as `FigureRow` |
| C1 | Browser Back on the Dashboard sends one Inertia request and blanks the map briefly | Pre-existing: the selection still pushes with the same options |
| C3, C7 | Table headers overlap on Finances (phone) and Businesses (desktop) | Pre-existing: neither page nor `table.tsx` changed |
| C7 | Mixed light and dark cards after the toggle | Not a bug: rechecked in the browser pane, both directions settle within a second; the screenshot caught the color transition |

Not run: the printout (`window.print()` froze the agent's browser), Answer Feedback pagination (four rows), reduced motion and basemap blocking (unsupported by the agent's browser), and the business edit form (no demo account may edit).
