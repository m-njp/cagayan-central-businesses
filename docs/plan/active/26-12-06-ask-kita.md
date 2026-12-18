---
title: "Ask Kita Question Box"
created: "26-12-06"
updated: "26-12-09"
status: in-progress
branch: "feat/ask-kita-offers"
base: staging
predecessor: "archive/26-12-05-ask-the-reports-rag.md"
---

# Ask Kita Question Box

## Objective

The owner asked on "26-12-06" for a public question box on Kita. It answers three kinds of questions:

- How to use the site.
- How to start a business and get permits, once verified content exists.
- Public government finance questions, such as "How would you rate Tuguegarao?" or "What is the increase of Tuguegarao income from 2021 to 2024?".

It runs on one source of truth and keeps a plain feedback log. This plan replaces the draft [Ask the Reports](../archive/26-12-05-ask-the-reports-rag.md), which was scoped to COA PDF text for Capitol staff.

## How It Works

```
question
  -> off switch, refusal patterns, cache          (no tokens)
  -> Upstash Vector: closest knowledge entries     (hosted embeddings)
  -> PHP reads town, line and years -> verified figures from stats_finance_year
  -> one Groq gpt-oss-120b call with that context and the last two turns
  -> number check: every number must be in the context, else the plain figures
  -> answer with links to Kita pages and COA report pages
```

- **Knowledge:** lives in `resources/content/ask/*.json`. The Government Finances Guide (`resources/content/analytics-guide.json`) is read in place, not copied.
  - `php artisan ask:index` (`composer ask:index`) copies the knowledge into this environment's Upstash namespace.
  - Upstash holds a derived copy; Postgres is unchanged.
- **Model rules:** written in `resources/content/ask/instructions.txt`.
- **Figures:** come only from `stats_finance_year`, which holds signed-off figures. A span such as 2021 to 2024 is computed in SQL (metrics.md M26, "Change over a named span").

## Scope and Acceptance

Slice 1: Knowledge index
- [x] `UpstashVector` service (REST, no package) and `ask:index`. Changed entries are upserted, stale ids deleted, and entries with no page route or no verified outside source are skipped.
- [x] 11 site entries plus the Government Finances Guide. Limits and years are filled from config and the published finance years.
- [x] `tests/Feature/Public/AskKnowledgeIndexTest.php`: 7 tests pass.

Slice 2: Figures
- [x] `AskFigureIntent` reads towns (spelling variants included), lines and years. `AskFinanceContextQuery` returns verified rows, Income rank (ties share a place), the Sum of Reporting Towns with its coverage, spans in SQL, Not available lists and COA page links.
- [x] M26 amended with the named-span rule.
- [x] `tests/Feature/Metrics/AskFinanceContextTest.php`: 6 tests pass.

Slice 3: Answers
- [x] `POST /answers` (`public.answers.store`) through `AskQuestionRequest` and `AnswerQuestion`. Every reply comes from the server:
  - Fixed replies: off, refused, not found, busy.
  - The model calls stay under a daily cap.
  - The answer cache clears when metrics are rebuilt or the knowledge is reindexed.
  - Upstash failures fall back to word matching.
  - A failed number check falls back to the plain figures.
  - A town's decrease carries the Sum of Reporting Towns change for that year.
- [x] `tests/Feature/Public/AskAnswerTest.php`: 17 tests pass.

Slice 4: Screen (this step)
- [x] The Kita lens mascot (the original loop face, static PNG poses) opens Ask Kita from a floating button on every public page.
- [x] Spring motion without a package (`lib/spring.ts`, `hooks/use-spring.ts`): pop in, travel from the button to the thread, reverse out, and messages rising. Reduced motion is instant.
- [x] Full-screen blur dialog with a wide thread on desktop and one column on phones. Suggested questions, sources as links, and escalating wait lines with matching poses.
- [ ] Every outcome handled with a plain message (built; not checked in a browser by owner choice): answered, not found, refused, busy, off, 422, 429, offline, network error and timeout.

Slice 5: Feedback log
- [x] Helpful and Not Helpful under each answer, with an optional short note. Stored in `answer_feedback` with the anonymous visitor hash and no network address.
- [x] A read-only Capitol page for Admin and Super Admin. `AnswerFeedbackTest`: 6 tests.

Slice 6: Review corrections and voice ("26-12-06", owner review of the running screen)
- [x] A follow-up borrows the previous question's figures only when it names a town, a line, the province, a ranking or a year, or points back ("it", "why", `cagayan.ask.follow_up_words`).
- [x] A bare "Kita" is the app; only Filipino income phrasing ("kita ng", "ang kita", "kinita") reads Income. Root cause of "What can you say about Project Kita": "kita" was an Income word, so the question loaded the ranking.
- [x] "What Kita Is" carries the meaning of the name, in the owner's approved wording.
- [x] A ranking with one named year ranks that year ("highest income in 2024" ranked the last published year).
- [x] Sources list only what the answer used: the COA report for each figure the answer quotes (its amount, or its town and year), and the knowledge entries the model names on a `USED: [Title]` line, which the server strips. Without that line the matched entries stay.
- [x] Sources shown as one pill with the first title and "+N"; hover or focus opens the list on desktop, a tap opens it on phones.
- [x] Exclamation marks and dashes between years are cleaned from model text, and the instructions forbid them.
- [x] Answers reveal sentence by sentence after the server's number check (about 0.2 s each); reduced motion shows the whole answer.
- [x] The shared focus overlay blur is stronger: light 70% tint with a medium blur, dark 85% tint with an extra-large blur.
- [x] Mic: recording in the browser, transcribed by Groq `whisper-large-v3` through the server; the audio is never stored. Stops after 3 seconds of silence, on a tap, or at 30 seconds. Same per-minute limit as questions and counted in the daily cap.
- [x] Dictation fills the box for review. Read Aloud on each answer uses the browser's `speechSynthesis`. Voice Mode is hands free: speak, send, read aloud, listen again.
- [x] Lens faces: Looking Up while listening; the answer's face stays while reading aloud, with a sway.
- [x] Kita's voice: each answer carries spoken parts (amounts and fiscal years in words, at most 200 characters each) and a voice id. `GET /spoken-answers/{id}/{part}` voices only registered parts through Orpheus, counts each new part in the daily cap, caches the WAV with the answer, and is limited by `speech_per_minute`. Busy and off replies, answers over `speech_parts_max` parts and failed parts are read by the browser voice. `SpokenAnswerTest`: 10 tests.
- [x] Orpheus answers for real: after the owner accepted the terms, a two-part answer came back as WAV (392 KB and 200 KB, about 1 to 2 seconds a part).
- [ ] Kita's voice heard in the browser (not checked by owner choice).

Slice 8: Talk With Kita and the chat revamp ("26-12-06", after the owner heard the voice)
- [x] Talk With Kita: its own screen in the overlay with the halftone voice orb, state label, captions, sources chip, Pause or Resume and End. Loop in `hooks/use-talk.ts`; tap the orb to interrupt Kita, end a turn early or start again.
- [x] Faster turns: 2 s of quiet after the first words (quiet before them no longer counts, which had cut off slow starts), Whisper `whisper-large-v3-turbo`, two-sentence spoken answers (`spoken`, cached apart from typed answers), a first audio part of at most 90 characters, every part fetched at once, playback at 1.15x with the pitch kept.
- [x] Chat revamp: Ask Kita button with the Kita mark, header with New Chat, one centered column, question bubbles, Kita name line, icon Helpful and Not Helpful, a composer with mic and Send inside and Talk With Kita beside it, pulsing dots while waiting.
- [x] Removed: the lens mascot (components, poses and the copies in `public/brand/kita-lens/`; the originals stay in `storage/app/kita-pitch/`), Read Aloud and Voice Mode.
- [ ] Talk With Kita heard and seen working in a browser (not checked by owner choice).

Slice 7: Docs
- [x] D52, privacy rule P16, the `mvp-scope.md` scope change, the `design.md` Ask Kita section and Springs entry, the architecture flow, and the roadmap.

Slice 9: Wider knowledge and better answers ("26-12-06", owner: "improve our RAG and cater to larger questions"; amendments below)
- [x] Knowledge: entries carry a topic and a section prefix in the embedded text. `AskGeneratedKnowledgeQuery` builds one entry per displayed finance line (its COA group and coverage), one for the 29 governments Kita covers, and one per Business Category with its types. `glossary.json` (18 terms: COA, Annual Audit Report, Executive Summary, LGU, Fiscal Year, NTA and IRA, the finance lines, budget steps, Sum of Reporting Towns, Percent Change, Business Category) worded from the Government Finances Guide and metrics.md. `start-business.json` holds DTI, BIR and SEC pointers, skipped until a team member verifies them (only bnrs.dti.gov.ph could be read; bir.gov.ph returned its title only, sec.gov.ph refused, and tuguegaraocity.gov.ph is a launch placeholder, so the city permit office has no entry).
- [x] `ask:index --fresh` wipes the namespace through Upstash `reset` and sends every entry; `--optional` skips quietly without Upstash. `composer db:reset`, `data:towns` and `data:finances` end with it.
- [x] A question naming a glossary term or alias searches with the term's names and, when it is not a figure question, always gets the definition.
- [x] Tables: `AskTables` builds `AskTable` data from the SQL rows (one town reads lines by year; several towns or a ranking read one table per line, Sum of Reporting Towns last; business counts read Active, New, Closed with the "Simulated data" note). The box draws them with `components/ui/table.tsx`, `ExactAmount`, `TrendMark`, N/A for a missing year.
- [x] Writing: base instructions plus one shape file per kind of question (`resources/content/ask/shapes/`), about 110 words, about 250 and 1,200 tokens on "explain", "why", "bakit" and similar. Pesos in words through `PesoFormat` (also used by `CorroborateFinanceFigures`), exact on request. Model text keeps bold, bullets and steps; a line in bold from end to end, non-breaking hyphens and other markdown are cleaned.
- [x] Model math with `AskNumberCheck` (difference, sum, percent change, share, ratio, average, runs of three or more); years and counts up to 10 never operands. metrics.md M26 and D52 record it.
- [x] Signed thread (`AskThread`) replaces the posted history; a follow-up merges towns, lines and years with the previous turn. A changed or expired token starts over.
- [x] Fixed replies with no model call: greeting, unpublished years, ranking with no line (`clarify`), not found naming the town, personal details. Format-only follow-ups rebuild the table with no model call.
- [x] Business counts from `stats_area_year` only while simulated records are on, ending with the simulated sentence; never sales.
- [x] Up to three server suggestions per answer, shown above the composer.
- [x] Upstash results cached per normalized search; answers cached as plain arrays on the database store.
- [x] Docs: D52 answers amendment, metrics.md M26 arithmetic, P16, design.md answer format, architecture flow, deployment env and deploy command.

Slice 10: Router ("26-12-06", built, then removed the same day by the owner)
- [x] Removed: `AskRouter`, `router.txt`, `GroqChat::structured`, the router config and daily counter, its tests and docs. The word lists read questions again; `AskReading` and `AskFigureIntent::reading` stay as their shape.
- [x] Talk: a message mid-conversation with no knowledge, figures or counts, and a greeting after the first turn, gets one answer-model call from the conversation alone (`shapes/talk.txt`), keeping the thread's figures. Test written, not run.

Slice 11: RAG upgrade ("26-12-07", built by another agent on this branch, committed as checkpoint `8c2f896`)
- [x] Optional native tool calling on gpt-oss-20b (`AskTools`, off unless `ASK_USE_TOOLS=true`), falling back to the one-call planner. Removed "26-12-18": never switched on, see the change history.
- [x] `AskRetriever` (Upstash plus word matching), `AskContextBuilder` (compact finance matrix, business trend series, Word Cloud tallies, number-check facts), `AskSourceResolver` (sources versus page links).
- [x] Finance summaries (average, median, counts) for rankings; ranking sort, direction and filters (deficit, increased); business trend series by year; public Word Cloud tallies (`AskWishesQuery`).
- [x] Series-aware `AskNumberCheck` with `AskVerificationFacts`.
- [ ] Tests: not run, at the owner's request. Several `AskAnswerTest` assertions quote the earlier pipe-table prompt and likely need updating to the new context format before push.

Slice 12: Answer first, then offer the next step ("26-12-07", owner: "answer the question directly, and then ... do you want me to show the entire history? Do you want me to create a table?")
- [x] Cache: a recipe fingerprint (prompt files, `cagayan.ask` config, simulated switch, code recipe) in the answer and search cache keys; degraded replies are never cached; `metrics:refresh` clears answers.
- [x] Scope: a question with no year reads the latest year only (its row carries the change from the year before); a named year reads that year only; about 60 words by default; rankings and business lists send the leaders only (`context_leaders`).
- [x] Tables by rule, not by habit: when asked for, on a list request ("rank all towns"), after a format-only follow-up, when the answer is a grid (`table_grid_rows` rows across `table_grid_years` years), or a filtered ranking longer than the leaders. Supersedes "tables only when asked for".
- [x] Offers replace suggestions (`AskOffers`, `AskOffer`): up to two under the latest answer, sent on tap; the model ends with one offer question. "Yes" takes the first offer, "the second one" the second; "no" gets a fixed reply. Starter cards only before the first question.
- [x] Voice: two sentences plus the offer question; the table line rotates among three.
- [x] Trends, not forecasts: history, trend and heading questions read every year with the `trend` shape and describe the direction in words, never a projected amount.
- [x] Best business: Word Cloud wishes for a Business Type carry that type's active count (M17), while simulated records are on.
- [x] Docs: D52 amendment, P16 amendment, design.md Ask Kita, roadmap.

Slice 13: One closing question, no offer buttons, a remembered subject ("26-12-09", owner report of a real chat: "It says, it does not know then can answer? Can you remove the next prompt clickable, and manage cache memory properly?")
- [x] Causes traced. For "I want Piat" only FY2025 was loaded (Slice 12 scope), and the model wrote MISSING ("only FY2025") because the chat had asked about trends. `instructions.txt` gave "Want the full history?" as its example, so the model wrote it under almost every answer while "yes" took the server's first offer. After a general or MISSING answer that offer was the starter "How is Tuguegarao City doing?". "then show what is existing" named no subject and used no follow-up word, and the turn sealed no figures, so the chat forgot Piat.
- [x] Years: `AskContextBuilder` adds `YEARS: CONTEXT holds FY2025. Kita has verified figures from FY2014 to FY2025.` when a question loads fewer years than are published. MISSING is only for a kind of figure Kita lacks altogether.
- [x] One closing question written by the server: `AskOffer::$ask`, `AskOffers::MAX` 1, and `AnswerQuestion::withOffer()` drops any question the model wrote and appends the offer's. The model is no longer sent OFFERS (`instructions.txt`, `spoken.txt`, `shapes/talk.txt`). Answers with no subject, not found, MISSING, talk, decline, refused and greeting replies offer nothing; `starters()`, `forTown()` and `prompt()` are removed. Clarify keeps its three lines with no question, so "income" or "the second one" still picks one. The offer stays in the sealed thread; the reply carries none, and the digest leaves out the closing question.
- [x] Offer buttons removed from `ask-kita-turn.tsx`, with the `AskOffer` type and parsing in `lib/ask-kita.ts`. Starter cards stay before the first question.
- [x] Subject: a turn that answers nothing (not found, MISSING, clarify) keeps the previous figures and business in the thread. A message with no subject of its own that asks to see something (`cagayan.ask.show_words`) reads them. A knowledge answer still sets its own subject, so "What is NTA?" then "why does it matter?" does not load a town's figures.
- [x] Cache: `AskAnswerCache::RECIPE` is `26-12-09-closing-question`, so old answers ending in the copied question are retired. The answer cache keeps 12 hours and the browser keeps the whole chat (owner choices).
- [x] Docs: design.md Ask Kita "Offers", D52 closing question amendment.
- [x] Replayed in the browser against Groq on the running dev server (see Verification).
- [x] Found in the replay, fixed "26-12-09" (owner: "Yes, fix it here"): a full history answer listed every year in prose under its table, and at 36 rows hit `max_completion_tokens` (900) and was cut off at "₱7.". The same listing shows in the owner's pasted chat, so it predates Slice 13. Now:
  - `GroqChat` treats a reply stopped at the limit (`finish_reason` `length`) as no reply, so the plain verified figures show instead, uncached; the log line carries the token usage.
  - `AnswerQuestion::repeatsTable()`: when a table is shown, prose with more figure list lines than `context_leaders` falls back to the plain line, uncached.
  - The TABLE rule (`tableNote()`) now follows the question on the context path too, as on the tools path, and the `trend` shape says never to list the years one by one.
  - The Full History and leader History offers ask "How have Piat Income, Expenses and Net Income moved over all years?" instead of "Show ... over all years", which the model read as a request to list every year even with the rule after it.
  - `AskAnswerCache::RECIPE` is `26-12-09-history-moved`.

## Deferred or Excluded

- Permit and start-a-business answers until the team supplies entries with `source_url`, `verified_on` and `verified_by` (`.claude/rules/content.md`). Until then Kita says the guide is coming.
- Token streaming: the number check needs the whole answer, so the browser reveals a checked answer instead (owner choice "26-12-06").
- Automatic model rotation, and processing of feedback. Admins report feedback to the dev team by hand.
- Business records, sales, owner data, single wishes and their reasons, and Staff data are never indexed or sent to a provider. Word Cloud tallies may be sent ("26-12-07").

## Decisions and Sources

- "26-12-06" **Who can ask:** the public, with no login, a per-visitor rate limit, a daily cap and an off switch.
- "26-12-06" **Figures:** verified only, each linked to its COA PDF page.
- "26-12-06" **Tone:** constructive and never hiding.
  - A decline is stated plainly, with the province comparison, the rank and the years that followed.
  - No rating: "rate X" questions are answered with government finances only, labeled as the city or municipal government, not the economy.
- "26-12-06" **Spans:** SQL computes the change; the model only describes the numbers it is given (metrics.md M26).
- "26-12-06" **Architecture:** knowledge lives in JSON files in the repository, Upstash Vector holds a derived copy (index `kita-ask`, us-east-1, Dense, COSINE, hosted `openai/text-embedding-3-small`), and Postgres is unchanged. The owner rejected a pgvector-first design: "think as an architect".
- "26-12-06" **Models:** text is Groq `openai/gpt-oss-120b` (gpt-oss-20b is a one-line `.env` switch), speech to text is Groq `whisper-large-v3` (deferred), and speech is the browser's `speechSynthesis`. There is no speech-to-speech model. The owner said the earlier list had too many models.
- "26-12-06" **Limits:** Groq's free limits for gpt-oss-120b, checked on the account, are 1,000 requests a day and 8,000 tokens a minute. Hence `daily_cap` 900, `reasoning_effort` low and one call per question.
- "26-12-06" **Feedback:** a plain Helpful / Not Helpful log readable by Admins, with no processing.
- "26-12-06" **Packages:** none. Laravel `Http` only.
- "26-12-06" **Screen:**
  - A floating lens button.
  - Lens poses that change with the answer state; the images never animate.
  - Springs with a slight overshoot, approved for this surface only.
  - The feedback log is part of this slice.

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| "26-12-18" | Removed the opt-in tool-calling path (`AskTools`, `GroqReply`, `ask.use_tools`, `ask.tool_model`); every question uses the one-call planner | Off by default, set in no environment (owner confirmed for Laravel Cloud); [Surgical Backend Cleanup](../archive/26-12-18-backend-cleanup.md) |
| "26-12-06" | Replaced the Capitol-only report RAG draft with a public FAQ and figures box | Owner: "more tailored towards FAQ, or QNA", with figures from the database |
| "26-12-06" | Dropped the pgvector-first design; Upstash holds a copy of repository JSON | Owner: "stop being bias, think as an architect" |
| "26-12-06" | Reduced the models to gpt-oss-120b, whisper-large-v3 and browser speech; Orpheus dropped | Owner: "Too many models" |
| "26-12-06" | Search keeps only entries within 0.06 of the best match | Real scores bunched between 0.6 and 0.86, so a fixed floor let unrelated entries through |
| "26-12-06" | A town question naming no finance line and a permit word reads no figures | A permit question pulled Tuguegarao COA reports into its sources |
| "26-12-06" | Town decreases carry the Sum of Reporting Towns change | The model left out the province context on "Why did income drop in 2023?" |
| "26-12-06" | Screen scope agreed: floating lens, pose swaps, slight spring overshoot, feedback in this slice | Owner answers to the screen plan |
| "26-12-06" | Sources become a pill with "+N" and list only what the answer used | Owner: the per-answer list was "inefficient and weird looking"; the server listed every retrieved entry and every report row |
| "26-12-06" | Answers reveal sentence by sentence after the number check, not token streaming | Owner chose the checked reveal so numbers are never shown before the check |
| "26-12-06" | "Kita" alone is the app; Income needs Filipino income phrasing. The name's meaning joins "What Kita Is" | Owner: "Kita is income, Kita is Seen"; approved wording: "The name Kita carries two Filipino meanings: kita is income, and kita is seen. Kita makes the income of Cagayan's local governments seen, so anyone can read it, compare it and act on it." |
| "26-12-06" | Knowledge sources come from the model's `USED:` line | Real check: a Baggao figure answer listed "Current Appropriations" and "Finding Businesses", matched but unused |
| "26-12-06" | Instructions say Kita, Project Kita, this site and this app mean Kita itself | Real check: with only "What Kita Is" in context the model still said it had no information on "Project Kita" |
| "26-12-06" | Shared focus blur strengthened for every overlay | Owner: "a bit too transparent" |
| "26-12-06" | Voice brought into scope: Whisper in, browser voice out, dictation plus Voice Mode, Looking Up while listening, 3 second silence stop, same limits as questions | Owner answers; voice was deferred before |
| "26-12-06" | Kita speaks in Groq Orpheus voice `autumn`; the browser voice becomes the fallback. Audio is cached with the answer. Supersedes "browser voice out" and the earlier Orpheus drop | Owner: "I was expecting another voice talking to me that is more natural. This browser is more of a fallback." Chose Groq Orpheus (no Azure) and "Cache with the answer"; the owner's sample call used voice `autumn` |
| "26-12-06" | Orpheus reads every answer, Filipino and Taglish included, though it is English only | Owner: "Keep Orpheus for all", over sending Filipino answers to the browser voice |
| "26-12-06" | Talk With Kita replaces Read Aloud and Voice Mode; the chat is revamped into one centered column; the lens mascot is removed for a halftone voice orb | Owner: "instead of this weird read aloud stuff, a new ui for STS", "let's overhaul this current UI", "we may remove the kita magnifying glass". Chose the halftone orb, the centered column and the name "Talk With Kita" |
| "26-12-06" | Faster turns and voice: 2 s of silence (was 3), playback at 1.15x, two-sentence spoken answers, Whisper turbo, short first part | Owner: "make it 2second of silence", "the model speaking faster, because it kinda speaks slow", "we have to be performant". A realtime voice model was preferred but is not available on Groq |
| "26-12-06" | Launcher and Talk With Kita buttons keep 2px corners, not the pill in the plan | design.md "Shape" forbids pill buttons |
| "26-12-06" | Slice 9: wider knowledge, glossary, start-business pointers, structured tables, signed thread, follow-ups, suggestions, peso words, guardrails, fresh reseed | Owner: "improve our RAG and cater to larger questions", "no conversation continuity", "format things better like currency", tables; plan `let-us-improve` approved after three revisions |
| "26-12-06" | Owing reads Liabilities; a model reply marked MISSING drops its tables and figures; fixed not found replies vary from the reply before | Owner report: "how much more did Tuguegarao owe than Lal-Lo?" said Kita did not have it and still showed Income tables, and three off-topic questions got the same sentence |
| "26-12-06" | No hybrid search, no Redis, no semantic cache; cache stays on the database store | Owner: "we can skip hybrid search totally", "are we overengineering" |
| "26-12-06" | Tables are SQL-built data, never model markdown; model text allows bold, bullets and steps only | Owner asked whether markdown was the most token-efficient way to show tables |
| "26-12-06" | No place data: no town profiles, barangays, population, poverty, boundaries or income class | Owner: "we are not gonna add boundaries or whatsoever. Just more on finances, businesses, economy" |
| "26-12-06" | The model may do basic math; the server checks it. Supersedes "Calculations in SQL" from the same day | Owner: "I think the models can compute at this point, since it is just basic math" |
| "26-12-06" | Business counts while simulated, with a simulated sentence in every such answer | Owner: "for demo, we can add simulated data but include in response that it is simulated for now" |
| "26-12-06" | Concise but complete answers that expound when asked | Owner: "short ones that answers the questions but not overly short, and can expound when asked to" |
| "26-12-06" | A model router (`AskRouter`, gpt-oss-20b, strict JSON schema) reads each message before retrieval: its act (question, format change, greeting, thanks, praise, correction, small talk, off topic), topic, towns, lines, categories, years, glossary terms, ranking, follow-up and format. The server checks every field against the database. The word lists become the fallback. Conversation acts get a short router-written reply that leads to a next question and keeps the thread's figures | Owner: "are we seriously hand writing specific words for that to trigger?", then "Build the router" |
| "26-12-06" | Router removed; supersedes the row above. Greetings are fixed text again; thanks, praise, corrections and small talk get the not found replies | Owner, after a real English question about a new mall's effect on Tuguegarao got "Pasensya na, hindi ito saklaw ng Kita.": "can we remove this router?" |
| "26-12-06" | Talk mid-conversation goes to the answer model (gpt-oss-120b) with the conversation alone and the `talk` shape; a first message with nothing to answer keeps the free fixed reply | Owner: "Yes, use 120b" |
| "26-12-07" | Slice 11 recorded: another agent's RAG upgrade (tools, retriever, context builder, wishes, trends) committed as a checkpoint before Slice 12 | Owner chose "Commit checkpoint first" |
| "26-12-07" | Answer first, then offer: narrow default scope, tables on request, offers with links under the latest answer replace the docked suggestions, "yes" takes the first offer. Supersedes "Up to three server suggestions per answer, shown above the composer" (Slice 9) | Owner: "it will just answer in a, the question directly, and then in the answer of the LLM, maybe we could add like, do you want me to show the entire history?"; chose "Offer + links" |
| "26-12-07" | Spoken answers end with an offer question, and the table line varies | Owner: "I've added this. Do you want me to explain further? ... A continuity thing" |
| "26-12-07" | Forecasting questions get trends in words, never a projected amount | Owner chose "Trends, no projection"; mvp-scope rules out black-box forecasts |
| "26-12-07" | Word Cloud tallies (public labels and counts) may be sent to the model, labeled Sample Data. Amends P16 and the Deferred line "wishes ... never sent to a provider" | Owner: "I am fine with this, because we can make use of it as data (though simulated). should be indicated" |
| "26-12-07" | The answer cache no longer keeps degraded replies and retires itself when prompts or config change | Owner: "our caching is quite inefficient in the way that it kind of poisons the next response, or the cache is just way too strong" |
| "26-12-07" | Tests for Slice 12 are written, not run | Owner: "no need to run tests" |
| "26-12-07" | Tables are chosen by rule: asked for, the whole list, a grid of rows across years, or a filtered list longer than the leaders. Supersedes "tables only when asked for" | Owner: "tables on request? how about we smartly identify when and when not to use table" |
| "26-12-07" | Starter questions reworded so each reads to its path: How Is Tuguegarao City Doing?, Which Town Has the Highest Income?, What Business Should I Start in Tuguegarao?, How Are Businesses Trending? | Follows the offers change |
| "26-12-09" | Offer buttons removed; the server writes one closing question and "yes" takes it; nothing is offered after not found, MISSING or talk. Supersedes the Slice 12 offers drawn as buttons and the model's OFFERS question | Owner: "remove the next prompt clickable"; chose "Server writes the question" (English only) |
| "26-12-09" | The context names the published years when fewer are loaded; a turn that answers nothing keeps the chat's subject; "show" words read it | Owner report: "It says, it does not know then can answer?"; chose "Keep the subject", no sessionStorage cap, answer cache unchanged |
| "26-12-09" | Slice 13 built on `feat/finance-5y-paged-businesses` beside that task's uncommitted work, Ask files only, nothing committed | Owner chose "Work here, commit nothing", to split into its own pull request later |
| "26-12-09" | Full history answers: a reply cut at the completion limit is never shown; prose that lists a shown table's rows gives way to the plain line; the TABLE rule follows the question; the history offers ask how the figures moved | Found in the Slice 13 replay; owner: "Yes, fix it here" |
| "26-12-07" | Each pull request is one commit: #56 (`feat/ask-kita-knowledge`) carries Slice 9 and the owing fixes; Slices 11 and 12 are one commit on `feat/ask-kita-offers`, pushed after #56 merges. `feat/ask-kita` stays as merged in #55 | Owner: "please only one commit each" |

## Lessons

These are rules for the next session, learned in this one.

1. **Check a regex after editing it with a script.** A Python string edit dropped the `\b` word boundaries from the refusal patterns. The file looked fine in a grep without them, and only a test of the patterns showed the gap.
2. **`php artisan tinker <file>` waits at the REPL and hangs.** Use `php artisan tinker --execute "require '<path>';" < /dev/null`.
3. **Hosted embedding scores bunch together.** Kita's questions scored between 0.6 and 0.86 against every entry. Keep entries close to the best match instead of trusting a fixed floor.
4. **Windows PHP had no CA bundle.** cURL error 60 was fixed with `curl.cainfo` in `php.ini`. Give a config line as text to paste into a file, not as a runnable shell block.
5. **Break each protection once.** Removing the refusal patterns and the number check made their tests fail; the tests now cover both.
6. **The model ignores context it is not handed directly.** Put a comparison on the same line as the figure it explains, rather than trusting the instructions alone.
7. **Answer the owner's form questions plainly.** One recommended value for each field, not a survey of options.
8. **Use finished assets as they are.** The lens faces already exist as transparent 800 px PNGs on one shared canvas (`storage/app/kita-pitch/loop/lens-faces/`). I started cropping them and erasing the thought-bubble dots; the owner stopped it. They are copied unchanged to `public/brand/kita-lens/` and sized with CSS.
9. **A brand name can be a keyword.** "Kita" is the app and the Filipino word for income, so every question naming the app read as an Income question. When a retrieval answer looks wrong, trace which rule fired (here with `AskFigureIntent::read` in tinker) before changing the follow-up logic that looked guilty.

10. **Hearing it changes the requirement.** Read Aloud and Voice Mode passed every test, but the owner found them slow and awkward once they heard Kita speak. Put the real experience in front of the owner before polishing a control.
11. **A silence timer needs a start.** The recorder counted quiet from the moment it opened, so a visitor who paused before speaking was cut off. Count silence only after the first words.
12. **The Bash tool can collapse doubled backslashes in a heredoc.** Python edit scripts lost `\n` and `\d` escapes twice in Slice 9. Edit regex and escape-heavy lines with the Edit tool, and test them.
13. **A guard should test the shape it promises.** `is_numeric` let `1.2e9` through to bcmath; the unit test for "decimal strings only" found it.
14. **Memoize the recipe, not the stored version.** A `once()` around the whole cache version would keep the old random version after `forget()` in the same process. Only the file and config fingerprint is memoized; the stored version is read each time.
15. **The model copies an instruction's example word for word.** The example "Want the full history?" ended almost every answer, whatever was offered. Keep examples out of rules the model must follow exactly, and let the server write text that has to match server state.
16. **A follow-up word list misses plain requests.** "then show what is existing" points back without "it" or "that". Read a message with no subject of its own as continuing the chat, but only one that asks to see something, so a knowledge follow-up is not handed a town's figures.
17. **The question beats the rules.** "Show Piat ... over all years" listed all 36 figures even with "never list its rows" placed after it. Word a server-written question as the answer wanted ("How have ... moved"), and check `finish_reason`, because a reply cut at the token limit still reads as text.

## Verification and Handoff

- "26-12-09" Slice 13 full history fix, targeted checks:
  - Pest: `AskAnswerTest`, `SpokenAnswerTest` and `AskFinanceContextTest`: 73 passed (286 assertions, 23 s). Two new tests: a reply stopped at the completion limit is neither shown nor cached; prose listing a ranking table's rows gives the plain line, with the TABLE rule as the last message. The broad town test now expects the reworded Full History question.
  - Each protection broken once: without the `finish_reason` check, without `repeatsTable()` and without the trailing TABLE rule, the matching test failed; restored, it passed. The first cut-off fixture held a wrong figure, so the number check caught it and the test passed without the guard; it now has no figure.
  - Pint and PHPStan (changed files, no errors) passed.
  - Browser against Groq: "I want Piat" then "yes". Before the rewording, the model either hit the limit (16 reasoning tokens, 884 of text) or listed the years, and both guards showed the table under the plain line. After: "Piat Income grew from ₱67.75 million in FY2014 to ₱184.29 million in FY2025 ..." in two sentences naming FY2022's jump, the 12-year table under it, no guard in the log.
  - Not run: the full Pest suite and `composer ci:check` (pre-push). No frontend file changed. Not committed.

- "26-12-09" Slice 13, targeted checks:
  - Pest: `AskAnswerTest`, `SpokenAnswerTest` and `AskFinanceContextTest`: 71 passed (277 assertions, 20 s). Two new tests: a "yes" after an answer with no subject never asks the Tuguegarao starter; the town survives a fixed not found reply and "Then show what is existing." sends its figures. Updated to the owner's new rule: the leader, spoken ranking, broad town (now also asserting the `YEARS:` line), Clarify "the second one", MISSING and fixed reply tests, plus two exact-text tests that now end with "Want it as a table?".
  - Each protection broken once: without the subject carry, without the show words, and with a starter offer restored, the matching test failed; restored, it passed.
  - Pint and PHPStan (changed files, no errors) passed. `npm run check`, `npm run types:check` and `npm run build` passed. Node `ask-kita.test.mjs`: 9 passed.
  - Browser, the pasted chat replayed against Groq (dark mode, desktop and 375 px): "I want Piat" gave Piat's FY2025 Income, Expenses and Net Income and ended "Want to see Piat's full history from FY2014 to FY2025?"; "then show what is existing." stayed on Piat; "yes" gave Piat's FY2014 to FY2025 table, not Tuguegarao, ending "Want me to explain the trend?". No offer buttons, no page-level sideways overflow at 375 px, no console errors.
  - Checked by hand, not with the skills: P16 holds (the only new prompt text is the published year range); the closing questions use sentence case with no dashes. `/privacy-check` and `/design-check` were not run.
  - Not run: the full Pest suite and `composer ci:check` (pre-push). Not committed.

- "26-12-07" Slice 12, static checks only (owner: "no need to run tests"):
  - Pint and PHPStan (whole app, no errors) passed. `npm run check:fix`, `npm run types:check` and `npm run build` passed.
  - Written, not run: `AskAnswerTest` cases for the leader question (leaders only, no table, Full Ranking and Lowest Instead), the whole ranking (table, rotating spoken table line before the offer question), the grid table rule, the broad town question and its "yes", "the second one" and "no thanks", heading as trend, the uncached failed number check, cache retirement on a config change and `metrics:refresh`, the starter questions' shapes, and wish active counts only while simulated. The old exact-phrase ranking test was replaced: "rank all" now sends every town by design. Node `ask-kita.test.mjs` reads offers and drops malformed ones.
  - `/privacy-check`: P1, P8, P10, P12 to P16 (as amended) hold; P2 to P7, P9 and P11 do not apply. `/design-check`: no blocking findings; the offer buttons' tap target is smaller than 44 px on phones, like the other underlined text links.
  - Not run: Pest, Node tests and `composer ci:check` (pre-push runs them); real questions against Groq; a browser look at the offers (desktop, phone, dark mode), since the dev server was not running.
  - 26-12-07, before push: the first pre-push run failed 18 Ask tests that still expected the pre-Slice-11 prompt format, page sources and a five-year default. They now assert the compact context lines, page links for knowledge entries, and pin `performance.last_year` to the fixture's 2024; the busy test limits both models; the privacy test also asks a knowledge question so Upstash is covered. A bare year no longer counts as a knowledge word in `AskRetriever::wordMatches`, and `follow_up_words` keeps staging's list ("it", "why", "bakit"). With simulated records off, the business test now asserts no counts reach the model, since lexical blending can still match the town's coverage entry. `AskAnswerTest`, `AskKnowledgeIndexTest` and `AskFinanceContextTest`: 66 passed.

- "26-12-06" Pint and PHPStan passed. Targeted Pest: 30 Ask tests passed.
  - Removing the refusal patterns and the number check failed the matching tests; restoring them passed.
- "26-12-06" Real questions against Groq and Upstash:
  - The 2021 to 2024 Tuguegarao Income span was up ₱307.44M (26.5%), matching `stats_finance_year`.
  - The 2025 ranking was Tuguegarao, Baggao, Peñablanca.
  - An off-topic question made no model call.
- Not yet run: the wider finance tests after `RefreshFinanceMetrics` began clearing the answer cache; `composer ci:check`.
- "26-12-06" Review corrections and voice, targeted checks:
  - Pest: `AskAnswerTest` 22, `AskFinanceContextTest`, `TranscriptionTest` 6, `AnswerFeedbackTest` 6, `AskKnowledgeIndexTest`: 47 passed. The follow-up, sources and transcription daily-cap tests failed before their fixes (the cap test with the guard removed on purpose).
  - PHPStan (whole app) and Pint passed. `npm run check`, `npm run types:check`, `npm run build` passed; Node tests for `lib/ask-kita.ts` and `lib/spring.ts`: 10 passed.
  - Real questions against Groq and Upstash after `ask:index`: "Why is it called Kita?" gave the name's meaning; "highest income in 2024" named Tuguegarao with its one COA report; "Magkano ang kita ng Baggao noong 2024?" read Baggao's Income in Filipino.
  - One browser look found the model writing `USED:` after the last sentence instead of on its own line; the parser now strips it anywhere (tested both forms) and the answer cache was cleared.
- "26-12-06" Kita's voice, targeted checks:
  - Pest: `SpokenAnswerTest` 10, with `AskAnswerTest`, `TranscriptionTest`, `AnswerFeedbackTest` and `AskFinanceContextTest`: 50 passed. `ErrorRecoveryTest` and `AdminSessionTest` (error pages): 28 passed. Removing the daily cap and the registered-part check each failed its test; restoring them passed.
  - PHPStan and Pint passed. `npm run check`, `npm run types:check` and `npm run build` passed. Node tests for `lib/ask-kita.ts` and `lib/spring.ts`: 10 passed.
  - A real Orpheus call returned 400 `model_terms_required`: the terms must be accepted in the Groq console before Kita's voice is heard. Until then each part answers 503 and the browser voice reads.
  - After the owner accepted the terms, the same call returned WAV audio for both parts of a two-part answer.
- "26-12-06" Talk With Kita and the chat revamp, targeted checks:
  - Pest: `SpokenAnswerTest` 11, `AskAnswerTest` 23, `TranscriptionTest`, `AnswerFeedbackTest`, `AskFinanceContextTest`, `AskKnowledgeIndexTest`: 59 passed. Dropping `spoken` from the cache key failed its test; restored.
  - Pint, PHPStan, `npm run check`, `npm run types:check`, `npm run build` passed. Node tests (`ask-kita`, `voice-orb`, `spring`): 15 passed.
  - A real spoken turn, timed after the 2 s of silence: Whisper turbo 1.4 s, spoken answer 2.4 s ("Tuguegarao City had the highest income in FY2024 with ₱1.47 B, rank 1 of 29 reporting towns."), first audio part (84 characters) 2.1 s: about 6 s until Kita speaks. Under the 3 to 5 s estimate only when the first part is shorter (a 31 character part took 1.3 s).
  - Whisper turbo was checked on English only. The Filipino sample was Orpheus reading Filipino, which turbo could not follow; real Filipino speech is untested.
- Not run: further browser checks (owner: "no need browser test"), so voice recording, Read Aloud, Voice Mode, the sources chip hover and tap, phone layout and the "Project Kita" answer after the instruction change were not seen working in a browser; `composer ci:check` (pre-push).
- "26-12-06" Slice 9, wider knowledge and better answers:
  - `composer ci:check` passed: frontend check and lint, TypeScript, 60 Node frontend tests, Pint, PHPStan with no errors, and Pest 617 tests (4,397 assertions, about 6.5 minutes), Privacy and Arch included.
  - Targeted Pest while building: 87 Ask tests (`AskAnswerTest` 36, `AskKnowledgeIndexTest` 8, `AskNumberCheckTest`, `PesoFormatTest`, `SpokenAnswerTest`, `AnswerFeedbackTest`, `TranscriptionTest`, `AskFinanceContextTest`). `npm run check`, `npm run types:check` and `npm run build` passed.
  - `ask:index --fresh` on the local namespace sent 84 entries (finances 42, glossary 18, business categories 13, using Kita 11) and skipped 3 start-business pointers that are not yet verified.
  - Real questions against Groq and Upstash: the Aparri span answer with its table; "Show Exact Amounts" rebuilt the table in 0.6 s with no model call; "what about Lal-Lo?" followed the thread; the NTA definition; the Liabilities ranking named the highest and the lowest; a Filipino Aparri question; business counts with a Total row, the "Simulated data" note and the simulated sentence; an off-topic question got not found; "explain" gave the longer answer; a spoken ranking was two sentences plus "I put the table in the chat."
  - Live failures that were fixed: the number check passed an invented "₱1.00 billion more" (anchor rule) and failed a correct "₱761.96 million" (rounding ranges); "bilyon" was not read; a `USED:` remnant leaked after a comma; "the province's total" wording; ranked answers listed every town or misordered them (leaders only).
  - Browser: the answer blocks, the table, arrows, sources and suggestions shown at desktop width. At 375 px the table scrolls sideways inside its frame (560 of 338 px) and the page does not overflow.
  - `/design-check`: one fix, "Show as a Table". `/privacy-check`: P1, P8, P10, P12 to P16 hold. P2 to P7, P9 and P11 do not apply, because Ask Kita sends counts and never sales.
- Not checked: light mode, the Talk With Kita table line heard in a browser, and the start-business pointers, which wait for a team member to verify them.
- "26-12-06" Owing and not found replies:
  - Cause: "owe" named no finance line, so the default Income, Expenses and Net Income were read; the model said Kita did not have the answer while the tables showed. The answer cache was not involved (its key holds the thread).
  - `php artisan tinker` read the reported question as `position.liabilities`. Pint and PHPStan passed. The answer cache was cleared.
  - New tests (intent reads owing as Liabilities; MISSING keeps tables and sources out; consecutive not found replies differ) were written but not run, at the owner's request (26-12-06). Run them before push.
- "26-12-06" Router (Slice 10), built and removed:
  - One real message went through it: an English question about a new mall's effect on Tuguegarao got a Filipino off-topic reply from gpt-oss-20b. The owner removed it.
  - After the removal Pint and PHPStan (whole app) passed. Not run, at the owner's request: the Ask tests, including the three from the owing fix. Run them before push.
- "26-12-06" Talk mid-conversation: Pint and PHPStan passed. The talk test (thanks, praise, small talk; no tables or sources; exact amounts still rebuilt after it) and the updated varied-reply test are written, not run, at the owner's request. No real message sent.
