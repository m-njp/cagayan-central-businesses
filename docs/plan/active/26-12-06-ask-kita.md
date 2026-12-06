---
title: "Ask Kita Question Box"
created: "26-12-06"
updated: "26-12-06"
status: in-progress
branch: "feat/ask-kita"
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

## Deferred or Excluded

- Permit and start-a-business answers until the team supplies entries with `source_url`, `verified_on` and `verified_by` (`.claude/rules/content.md`). Until then Kita says the guide is coming.
- Token streaming: the number check needs the whole answer, so the browser reveals a checked answer instead (owner choice "26-12-06").
- Automatic model rotation, and processing of feedback. Admins report feedback to the dev team by hand.
- Business records, sales, owner data, wishes and Staff data are never indexed or sent to a provider.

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

## Verification and Handoff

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
