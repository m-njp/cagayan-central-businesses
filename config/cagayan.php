<?php

/*
|--------------------------------------------------------------------------
| Cagayan Business
|--------------------------------------------------------------------------
|
| Every threshold the product uses lives here, never as a literal in PHP,
| SQL, or React. The values and their meaning come from
| docs/engineering/metrics.md and docs/engineering/privacy-rules.md.
| Values marked "open decision" are defaults from decisions.md that the
| team still has to confirm with the adviser.
|
*/

return [

    /*
    | Off by default (decisions.md, D37). When on, the simulated business records are seeded and shown,
    | and the "Simulated data" label appears on every screen and export (P13). Presentation use only.
    */
    'simulated' => (bool) env('CAGAYAN_SIMULATED', false),

    'performance' => [
        'demo_town' => '0201529000',
        // Earliest analytics year when nothing older is published; verified older years extend it (FinanceYears).
        'first_year' => 2019,
        'last_year' => 2025,
        'recent_first_year' => 2023,
    ],

    'privacy' => [

        /*
        | P2. A sales figure for fewer active businesses than this is hidden.
        */
        'small_group_min' => 5,

        /*
        | P3. A sales figure is hidden when the largest single business holds
        | more than this share of the group's total. Open decision O3.
        */
        'dominance_max_share' => 0.70,

        /*
        | M15. Lower edges of the public sales bands, in pesos, ascending.
        | The first band is "under" the first edge, the last is "over" the
        | last edge. Open decision O2.
        */
        'sales_bands' => [
            10_000_000,
            50_000_000,
            100_000_000,
            500_000_000,
            1_000_000_000,
        ],

    ],

    'peer' => [

        /*
        | M16. "Below peer average" when density < median * (1 - margin).
        | Open decision O4.
        */
        'margin' => 0.20,

    ],

    'outlook' => [

        /*
        | M11, M12. How many recent years the middle estimate averages.
        | Open decision O7.
        */
        'lookback_years' => 3,

    ],

    'early_warning' => [

        /*
        | M14. Minimum non-renewals in the latest year before a rising trend
        | raises a flag, so tiny counts do not trigger it.
        */
        'min_non_renewals' => 3,

    ],

    'specialization' => [

        /*
        | M8. Minimum active businesses of a type in a barangay before its
        | specialization is shown.
        */
        'min_type_count' => 3,

    ],

    /*
    | The simulated business dataset (database.md, "Seeder requirements"). A fixed
    | seed keeps the demo identical on every machine.
    */
    'simulation' => [
        'seed' => 20261028,
        'businesses_per_thousand_residents' => 3,
        'minimum_per_barangay' => 3,
        // No barangay lists more than this many records, pending ones included.
        'max_per_barangay' => 50,
        // The presentation story: dynamic growth, decline with rising closures, flat sectors, rebound, and early warnings.
        'trends' => [
            'school_barangays' => ['Carig Norte', 'Carig Sur', 'Ugac Norte', 'Ugac Sur', 'Caritan Centro', 'Centro 10'],
            'food_types' => ['coffee-shop', 'restaurant', 'eatery', 'bakery'],
            'food_new_per_barangay' => 2,
            'food_yearly_growth' => 0.25,
            'online_types' => ['online-seller', 'digital-services'],
            'online_first_year' => 2021,
            'online_new_first_year' => 4,
            'online_yearly_growth' => 0.35,
            'declining_barangay' => 'Linao East',
            'declining_total' => 30,
            // Non-renewals per year in the declining barangay, rising so M14 fires (seeder requirement 7).
            'declining_non_renewals' => [2024 => 4, 2025 => 6, 2026 => 9],
            'declining_closures' => [2022 => 1, 2023 => 2],
            'pending' => ['submitted' => 12, 'returned' => 5, 'draft' => 6],
            // Declarative sector stories so Business Activity Over Time shows clear increasing, decreasing, flat,
            // peak-then-closing, and dip-and-recovery trends across Business Categories and PSIC Industries.
            'sectors' => [
                'vehicle_parts' => [
                    'types' => ['auto-repair'],
                    'base' => 38,
                    'new' => [2020 => 4, 2021 => 2, 2022 => 2, 2023 => 1, 2024 => 1, 2025 => 1, 2026 => 0],
                    'closed' => [2021 => 2, 2022 => 3, 2023 => 4, 2024 => 6, 2025 => 8, 2026 => 10],
                    'not_renewed' => [2022 => 1, 2023 => 1, 2024 => 1, 2025 => 1, 2026 => 1],
                ],
                'education' => [
                    'types' => ['tutorial-center'],
                    'base' => 28,
                    'new' => [2020 => 3, 2021 => 2, 2022 => 1, 2023 => 1, 2024 => 1, 2025 => 0, 2026 => 0],
                    'closed' => [2021 => 1, 2022 => 2, 2023 => 3, 2024 => 4, 2025 => 5, 2026 => 6],
                    'not_renewed' => [2023 => 1, 2024 => 1, 2025 => 2, 2026 => 3],
                ],
                'lodging' => [
                    'types' => ['boarding-house'],
                    'base' => 34,
                    'new' => [2020 => 4, 2021 => 2, 2022 => 2, 2023 => 1, 2024 => 1, 2025 => 1, 2026 => 1],
                    'closed' => [2021 => 1, 2022 => 2, 2023 => 3, 2024 => 4, 2025 => 5, 2026 => 6],
                    'not_renewed' => [2021 => 1, 2022 => 1, 2023 => 1, 2024 => 2, 2025 => 3, 2026 => 5],
                ],
                'finance' => [
                    'types' => ['bank', 'lending'],
                    'base' => 24,
                    'new' => [2020 => 2, 2021 => 2, 2022 => 2, 2023 => 3, 2024 => 2, 2025 => 2, 2026 => 2],
                    'closed' => [2021 => 1, 2022 => 2, 2023 => 1, 2024 => 2, 2025 => 1, 2026 => 2],
                    'not_renewed' => [2021 => 1, 2023 => 1, 2024 => 1, 2025 => 1],
                ],
                'agriculture' => [
                    'types' => ['crop-farm', 'livestock-farm'],
                    'rural' => true,
                    'base' => 46,
                    'new' => [2020 => 4, 2021 => 4, 2022 => 3, 2023 => 4, 2024 => 4, 2025 => 3, 2026 => 4],
                    'closed' => [2021 => 2, 2022 => 2, 2023 => 2, 2024 => 2, 2025 => 2, 2026 => 2],
                    'not_renewed' => [2021 => 2, 2022 => 1, 2023 => 2, 2024 => 1, 2025 => 2, 2026 => 2],
                ],
                'fishery' => [
                    'types' => ['fishpond'],
                    'rural' => true,
                    'base' => 15,
                    'new' => [2020 => 1, 2021 => 1, 2022 => 1, 2023 => 2, 2024 => 1, 2025 => 1, 2026 => 1],
                    'closed' => [2021 => 1, 2022 => 1, 2023 => 1, 2024 => 1, 2025 => 1, 2026 => 1],
                    'not_renewed' => [2023 => 1],
                ],
                'tourism' => [
                    'types' => ['hotel'],
                    'base' => 24,
                    'new' => [2020 => 1, 2021 => 0, 2022 => 1, 2023 => 5, 2024 => 6, 2025 => 7, 2026 => 8],
                    'closed' => [2021 => 6, 2022 => 4, 2023 => 1, 2024 => 1, 2025 => 1, 2026 => 1],
                    'not_renewed' => [2021 => 2, 2022 => 1],
                ],
                'health' => [
                    'types' => ['clinic', 'dental-clinic', 'veterinary-clinic'],
                    'base' => 20,
                    'new' => [2020 => 3, 2021 => 5, 2022 => 6, 2023 => 7, 2024 => 8, 2025 => 9, 2026 => 11],
                    'closed' => [2021 => 1, 2022 => 1, 2023 => 1, 2024 => 2, 2025 => 2, 2026 => 2],
                    'not_renewed' => [2022 => 1, 2023 => 1, 2024 => 1, 2025 => 1, 2026 => 1],
                ],
                'fitness' => [
                    'types' => ['gym'],
                    'base' => 16,
                    'new' => [2020 => 2, 2021 => 3, 2022 => 3, 2023 => 3, 2024 => 1, 2025 => 1, 2026 => 0],
                    'closed' => [2022 => 1, 2023 => 1, 2024 => 2, 2025 => 4, 2026 => 6],
                    'not_renewed' => [2023 => 1, 2024 => 1, 2025 => 1, 2026 => 1],
                ],
                'personal_services' => [
                    'types' => ['salon', 'laundry', 'repair-shop'],
                    'base' => 34,
                    'new' => [2020 => 6, 2021 => 7, 2022 => 8, 2023 => 7, 2024 => 5, 2025 => 4, 2026 => 3],
                    'closed' => [2021 => 1, 2022 => 2, 2023 => 3, 2024 => 5, 2025 => 8, 2026 => 11],
                    'not_renewed' => [2021 => 1, 2022 => 1, 2023 => 1, 2024 => 2, 2025 => 2, 2026 => 2],
                ],
                'food_processing' => [
                    'types' => ['bakery', 'water-refilling', 'rice-mill'],
                    'exclude_school' => true,
                    'base' => 32,
                    'new' => [2020 => 5, 2021 => 6, 2022 => 7, 2023 => 8, 2024 => 9, 2025 => 10, 2026 => 11],
                    'closed' => [2021 => 2, 2022 => 2, 2023 => 3, 2024 => 3, 2025 => 4, 2026 => 4],
                    'not_renewed' => [2021 => 1, 2022 => 1, 2023 => 1, 2024 => 1, 2025 => 2, 2026 => 2],
                ],
                'food_city' => [
                    'types' => ['coffee-shop', 'restaurant', 'eatery'],
                    'exclude_school' => true,
                    'base' => 28,
                    'new' => [2020 => 4, 2021 => 6, 2022 => 7, 2023 => 9, 2024 => 11, 2025 => 13, 2026 => 15],
                    'closed' => [2021 => 2, 2022 => 2, 2023 => 3, 2024 => 3, 2025 => 4, 2026 => 4],
                    'not_renewed' => [2021 => 1, 2022 => 1, 2023 => 1, 2024 => 1, 2025 => 2, 2026 => 2],
                ],
                'printing' => [
                    'types' => ['printing-shop'],
                    'base' => 18,
                    'new' => [2020 => 2, 2021 => 1, 2022 => 1, 2023 => 1, 2024 => 1, 2025 => 0, 2026 => 0],
                    'closed' => [2021 => 1, 2022 => 1, 2023 => 2, 2024 => 2, 2025 => 3, 2026 => 3],
                    'not_renewed' => [2022 => 1, 2024 => 1, 2025 => 1, 2026 => 1],
                ],
            ],
        ],
    ],

    'data' => [

        'first_year' => 2020,

        'latest_year' => 2026,

    ],

    'towns' => [

        /*
        | Map shades. Towns are split into this many equal-count groups by
        | population, and the dots get darker with the group (metrics.md, M18).
        */
        'shades' => 5,

    ],

    // Population entry (Data Entry, Phase 4, 26-11-03): census years offered, the largest count accepted, changed
    // places per save, and saves per person per minute.
    'population' => [
        'first_year' => 2015,
        'value_max' => 10000000,
        'changes_max' => 120,
        'writes_per_minute' => 20,
        'source_url_max' => 500,
        'note_max' => 500,
    ],

    /*
    | Dates written into messages, such as a wish cooldown, use residents'
    | local time. The database stores UTC.
    */
    'display_timezone' => 'Asia/Manila',

    'admin' => [
        'idle_seconds' => 1800,
        'absolute_seconds' => 28800,
        'warning_seconds' => 120,
        'activity_interval_seconds' => 60,
        'activity_requests_per_minute' => 30,

        /*
        | D20. The login page lives at this path and nowhere else. It is never
        | linked from a public page. Set a long random value in .env on any
        | machine others can reach.
        */
        'login_path' => env('CAGAYAN_ADMIN_LOGIN_PATH', 'staff-sign-in'),

        /*
        | Login attempts allowed per email and network address per minute, and
        | per network address per hour.
        */
        'login_per_minute' => 5,

        'login_per_hour_per_ip' => 20,

        /*
        | Lockout. Failed attempts on one account per hour from any address.
        */
        'login_per_hour_per_account' => 10,

    ],

    'wishes' => [

        /*
        | D21 and P12. Days a browser waits between two new wishes.
        */
        'cooldown_days' => 3,

        /*
        | Edits a browser may make within the rolling edit window.
        */
        'edits_per_window' => 3,

        'edit_window_days' => 7,

        /*
        | Wish submissions and edits per network address per hour. The address
        | is held in the cache only, never written to a table.
        */
        'per_hour_per_ip' => 10,

        /*
        | New respondents (browsers with no earlier suggestion) one network may
        | create per day, counted by the daily network hash. Stops clearing
        | cookies from becoming a way around the cooldown, while a shared
        | network such as a school or the booth wifi still works.
        */
        'new_respondents_per_network_per_day' => 25,

        /*
        | Bot check. A signed timestamp issued with the form must be at least
        | this old when the form comes back, and not older than the maximum.
        */
        'min_fill_seconds' => 3,

        'max_fill_minutes' => 120,

        /*
        | Lifetime of the anonymous submitter cookie.
        */
        'cookie_days' => 30,

        'reason_max' => 255,

        'specific_business_max' => 120,

    ],

    /*
    | The demo accounts the seeder creates, one per role, keyed by role value.
    | Names, emails, and passwords come from .env and are never written in code
    | (database.md, seeder item 11). A role without an email and password is skipped.
    */
    'demo_accounts' => [
        'super_admin' => [
            'name' => env('DEMO_SUPER_ADMIN_NAME', 'Demo Super Admin'),
            'email' => env('DEMO_SUPER_ADMIN_EMAIL'),
            'password' => env('DEMO_SUPER_ADMIN_PASSWORD'),
        ],
        'admin' => [
            'name' => env('DEMO_ADMIN_NAME', 'Demo Administrator'),
            'email' => env('DEMO_ADMIN_EMAIL'),
            'password' => env('DEMO_ADMIN_PASSWORD'),
        ],
        'staff' => [
            'name' => env('DEMO_STAFF_NAME', 'Demo Staff'),
            'email' => env('DEMO_STAFF_EMAIL'),
            'password' => env('DEMO_STAFF_PASSWORD'),
        ],
    ],

    /*
    | Business registry (D40, D41). Documents follow the city's accepted file types. Contact numbers are stored as
    | typed: mobile 09XXXXXXXXX or +639XXXXXXXXX, or a landline of digits, spaces, parentheses and a plus sign.
    */
    'registry' => [
        // Capitol Businesses rows per page, few enough to fit a laptop screen without scrolling.
        'directory_page_size' => 10,
        'permit_expiring_days' => 30,
        // M34 Operating Milestone badges, in years since the business was established.
        'milestones' => [5, 10, 20],
        'document_max_kb' => 5120,
        'document_mimes' => ['pdf', 'jpg', 'jpeg', 'png'],
        'documents_max' => 12,
        'document_requests_per_minute' => 60,
        'description_max' => 280,
        'address_max' => 160,
        'owner_name_max' => 80,
        'email_max' => 120,
        'review_note_max' => 280,
        'phone_pattern' => '/^(09\d{9}|\+639\d{9}|[\d\s()+]{7,20})$/',
        'tin_pattern' => '/^\d{3}-\d{3}-\d{3}(-\d{3,5})?$/',
        'rdo_pattern' => '/^\d{3}[A-Z]?$/',
        'registration_number_max' => 30,
        'permit_number_max' => 30,
    ],

    'inputs' => [
        'display_name_max' => 100,
        'business_name_max' => 55,
        'category_name_max' => 60,
        'business_type_name_max' => 60,
    ],

    /*
    | Business Categories (D39). Category colors are slots in the --category-N palette of
    | app.css, and the page loads every type, so the list is capped.
    */
    'categories' => ['colors' => 10, 'max_types' => 300, 'page_size' => 10],

    /*
    | Public read-only API v1 (D51): approved businesses only, public fields only,
    | no keys. Rows per page and requests per minute per network address.
    */
    'api' => [
        'per_page' => 50,
        'requests_per_minute' => 60,
    ],

    /*
    | Finance ledger entry and review (D35, metrics.md M19 to M27). Fiscal years
    | the forms accept, the largest peso amount, and the note length.
    */
    'data_entry' => ['review_per_page' => 10],

    /*
    | Ask Kita question box (plan 26-12-06). Knowledge entries live in resources/content/ask and the
    | Government Finances Guide; `ask:index` copies them into this environment's Upstash namespace.
    | Search keeps the top_k closest entries scoring at least similarity_min (0 to 1, higher is closer) and within
    | similarity_window of the best match.
    */
    'ask' => [
        // Off switch for the public box. The daily cap stays under Groq's free 1,000 requests a day for gpt-oss-120b,
        // whose 8,000 tokens a minute is the tighter limit (checked on the account 26-12-06).
        'enabled' => (bool) env('ASK_ENABLED', true),
        'question_max' => 300,
        // Long enough for the plain-figures fallback, which lists every figure the question named.
        'answer_max' => 4000,
        'feedback_note_max' => 300,
        'feedback_per_minute' => 10,
        'history_turns' => 4,
        // Follow-ups: the server seals the last turns into a token the browser sends back; it holds each
        // answer's digest and what the question asked for, and stops counting after thread_minutes.
        'thread_minutes' => 120,
        'thread_digest_chars' => 400,
        'thread_max' => 10000,
        // Answer length by request: answer what was asked first, deeper when asked to explain or expand (26-12-07).
        'answer_words' => ['default' => 60, 'expound' => 280],
        'max_completion_tokens_expound' => 1600,
        // Rows in one answer table; a ranking of every government plus the Sum of Reporting Towns fits.
        'table_rows_max' => 30,
        // A table goes under an answer when asked for, on a list request, or when the answer is a grid: at least
        // table_grid_rows rows (towns, lines or groups) across at least table_grid_years years. A single figure, a leader
        // or a one-line trend stays in prose with a "Show as a Table" offer (owner, 26-12-07).
        'table_grid_rows' => 2,
        'table_grid_years' => 3,
        // Rankings and business lists send the model only this many leaders unless the visitor asked for the list.
        'context_leaders' => 5,
        // Max compact rows sent to the model so all 29 towns fit for single-year rankings without downsampling.
        'context_rows_max' => 120,
        // Kept for compatibility where legacy callers cap a multi-year province breakdown.
        'context_towns_max' => 5,
        // A spoken answer is cut to this many sentences, whatever the model wrote (Talk With Kita).
        'spoken_sentences_max' => 2,
        'search_cache_minutes' => 720,
        'requests_per_minute' => 6,
        'daily_cap' => 900,
        'cache_minutes' => 720,
        // Default answering stays on gpt-oss-120b (1-call compact context = ~700-1,100 tokens) for best Taglish and
        // analytical quality, with gpt-oss-20b handling optional tool selection (separate TPM pool) and 429 fallback.
        'chat_model' => env('ASK_CHAT_MODEL', 'openai/gpt-oss-120b'),
        'tool_model' => env('ASK_TOOL_MODEL', 'openai/gpt-oss-20b'),
        'fallback_model' => env('ASK_FALLBACK_MODEL', 'openai/gpt-oss-20b'),
        // Pre-flight input token ceiling kept safely below Groq's 8,000 TPM free limit.
        'max_input_tokens' => (int) env('ASK_MAX_INPUT_TOKENS', 4500),
        // Contextual sentence-boundary chunking for Upstash Vector embeddings.
        'chunk_max_chars' => 700,
        'chunk_overlap_chars' => 100,
        // Tool calling stays opt-in (ASK_USE_TOOLS=true) because 2-call tool loops spend extra tokens on 8k TPM.
        'use_tools' => (bool) env('ASK_USE_TOOLS', false),
        // Voice (26-12-06): the browser records, Groq Whisper writes it down, and the audio is never stored. A recording
        // stops after silence_seconds of quiet (owner: 2 seconds), a tap, or record_max_seconds. Each transcription counts
        // in daily_cap. Turbo is the faster Whisper, so a spoken turn is answered sooner.
        'transcription_model' => env('ASK_TRANSCRIPTION_MODEL', 'whisper-large-v3-turbo'),
        'transcription_prompt' => 'Kita, Cagayan, Tuguegarao City, Peñablanca, Lal-Lo, Sto. Niño, COA, Income, Expenses, Net Income, barangay, negosyo.',
        'record_max_seconds' => 30,
        'silence_seconds' => 2,
        'audio_max_kb' => 2048,
        // Kita's voice (26-12-06): Groq Orpheus reads answers in one of its six English voices. Orpheus takes 200
        // characters a request, so an answer goes in parts, each counted in daily_cap and cached with the answer. The first
        // part is short so the first sound comes sooner. A blank ASK_SPEECH_VOICE, a reply longer than speech_parts_max
        // parts, or any failure leaves it to the browser voice. The browser plays Kita's voice at speech_rate, keeping
        // the pitch, because Orpheus speaks slowly and has no speed setting.
        'speech_model' => env('ASK_SPEECH_MODEL', 'canopylabs/orpheus-v1-english'),
        'speech_voice' => env('ASK_SPEECH_VOICE', 'autumn'),
        'speech_part_max' => 200,
        'speech_first_part_max' => 90,
        'speech_rate' => 1.15,
        'speech_parts_max' => 8,
        'speech_per_minute' => 30,
        // gpt-oss thinks before it answers, and its thinking counts against the token limit.
        'reasoning_effort' => 'low',
        'max_completion_tokens' => 900,
        'temperature' => 0.3,
        // Links under an answer: real backing sources only (COA PDFs, system datasets, verified external guides).
        'sources_max' => 8,
        // Answered with a fixed reply and no model call: attempts to override the instructions, and questions about a
        // single business's sales, owner or contacts, which Kita never discloses (privacy-rules.md, P1 and P8).
        'refuse_patterns' => [
            'instructions' => '/\b(ignore|forget|disregard)\b.{0,30}\b(instruction|instructions|rules|prompt|above|previous)\b|\b(pretend|roleplay|role-play|jailbreak)\b|\bsystem prompt\b/i',
            'private' => '/\b(sales|earnings|gross sales|benta)\b.{0,30}\b(of|ng)\b.{0,30}\b(store|shop|business|negosyo|restaurant|company|tindahan|bakery|pharmacy)\b|\b(income|revenue|kita)\b\s+(of|ng)\s+(a |this |that |the )?(single |specific |individual )?(store|shop|business|negosyo|restaurant|company|tindahan)\b|\b(how much does|magkano ang kita ng)\b.{0,40}\b(store|shop|business|negosyo|restaurant|company|tindahan)\b|\b(owner|may-?ari|contact number|phone number|tin)\b.{0,25}\b(of|ng)\b/i',
            // Personal details typed into the box never reach Groq or Upstash: an email, a Philippine mobile number or a TIN.
            'personal' => '/[\w.+-]+@[\w-]+\.[\w.]+|(?:\+?63|0)9\d{2}[\s-]?\d{3}[\s-]?\d{4}|\b\d{3}-\d{3}-\d{3}(?:-\d{3,5})?\b/u',
        ],
        'knowledge_path' => 'content/ask',
        'namespace' => env('ASK_NAMESPACE') ?: env('APP_ENV', 'local'),
        'top_k' => 5,
        'similarity_min' => 0.58,
        // Keep secondary matches close to the best hit so multi-part questions retain both definitions and context.
        'similarity_window' => 0.12,
        'upsert_batch' => 50,
        'range_page' => 500,
        'timeout_seconds' => 20,
        // Figures for a question (metrics.md M19, M26, M27, M35): words that name a finance line, the lines read when a
        // town is named without one, and how many published years to read when no year is named. Continuing budget lines
        // sit before current lines so "continuing allotments" never falls through to "allotments".
        'figure_lines' => [
            'performance.surplus' => ['net income', 'surplus', 'deficit', 'profit', 'loss', 'netong kita'],
            // Kita is also the app's name, so a bare "kita" is the app; only Filipino income phrasing reads Income.
            'performance.revenue' => ['income', 'revenue', 'revenues', 'earnings', 'earned', 'collected', 'collections', 'kinita', 'kita ng', 'kita nang', 'ang kita', 'mga kita', 'kita sa'],
            'performance.expenses' => ['expense', 'expenses', 'expenditure', 'expenditures', 'spending', 'spend', 'spends', 'spent', 'gastos', 'gastusin'],
            'position.equity' => ['government equity', 'net assets', 'equity'],
            'position.assets' => ['asset', 'assets', 'ari-arian'],
            // "How much does Tuguegarao owe" asks for Liabilities (owner report, 26-12-06).
            'position.liabilities' => ['liability', 'liabilities', 'debt', 'debts', 'owe', 'owes', 'owed', 'owing', 'payable', 'payables', 'borrowed', 'borrowing', 'borrowings', 'utang', 'pagkakautang'],
            'budget.allotments_continuing' => ['continuing allotment', 'continuing allotments'],
            'budget.obligations_continuing' => ['continuing obligation', 'continuing obligations'],
            'budget.appropriations_current' => ['current appropriation', 'current appropriations', 'appropriation', 'appropriations', 'budget'],
            'budget.allotments_current' => ['current allotment', 'current allotments', 'allotment', 'allotments'],
            'budget.obligations_current' => ['current obligation', 'current obligations', 'obligation', 'obligations'],
        ],
        'figure_default_lines' => ['performance.revenue', 'performance.expenses', 'performance.surplus'],
        'province_words' => ['cagayan', 'province', 'provincial', 'probinsya', 'lalawigan', 'all towns', 'every town', 'municipalities'],
        'ranking_words' => ['highest', 'lowest', 'top', 'bottom', 'rank', 'ranking', 'biggest', 'largest', 'smallest', 'most', 'least', 'fastest', 'pinakamataas', 'pinakamababa'],
        'bottom_words' => ['lowest', 'smallest', 'least', 'bottom', 'fewest', 'pinakamababa', 'pinakamaliit'],
        'growth_words' => ['fastest', 'fastest growing', 'biggest increase', 'highest growth', 'most growth', 'grew the most', 'biggest drop', 'largest decrease', 'pinakamabilis'],
        'deficit_words' => ['deficit', 'deficits', 'loss', 'losses', 'negative net income', 'lugi'],
        'all_years_words' => ['all years', 'full history', 'history', 'over the years', 'every year', 'since 2014', 'all time', 'lahat ng taon', 'buong kasaysayan'],
        // A town named with one of these words and no finance line asks about something else, such as a permit or page.
        'non_figure_words' => ['permit', 'permits', 'license', 'licence', 'register', 'registration', 'requirement', 'requirements', 'apply', 'clearance', 'dti', 'bir', 'sec', 'map', 'page', 'suggest a business', 'share my wish', 'privacy', 'public', 'word cloud'],
        // A question with no figure words of its own reads the previous question's figures only when it points back.
        'follow_up_words' => ['it', 'its', 'that', 'those', 'they', 'them', 'there', 'why', 'how about', 'what about', 'compared', 'ito', 'iyan', 'yan', 'bakit', 'paano naman'],
        // A message with no subject of its own that asks to see something ("then show what is existing") reads the
        // subject being discussed (owner report, 26-12-09).
        'show_words' => ['show', 'give', 'display', 'what you have', 'existing', 'available', 'ipakita', 'patingin'],
        // A question naming no year reads the latest year, a named year reads that year; each row carries its change from
        // the year before. History, trend and heading words read every year (26-12-07).
        'default_years' => 1,
        'follow_years' => 0,
        // A follow-up naming another town with one of these adds it to the towns before instead of replacing them.
        'compare_words' => ['compare', 'compared', 'versus', 'vs', 'against', 'kumpara', 'ikumpara', 'with all towns'],
        // How an answer should look: a table, exact peso amounts, or a longer explanation.
        'table_words' => ['table', 'tables', 'talahanayan', 'tabular', 'side by side'],
        'exact_words' => ['exact', 'exactly', 'full amount', 'full amounts', 'whole amount', 'complete amount', 'buo', 'buong halaga', 'print the whole', 'to the centavo'],
        'expound_words' => ['explain', 'expound', 'elaborate', 'more detail', 'more details', 'in detail', 'tell me more', 'ipaliwanag', 'paliwanag', 'detalye'],
        // Asking for the whole list, which puts it in a table.
        'list_words' => ['rank all', 'full ranking', 'full list', 'list', 'list all', 'all towns', 'every town', 'each town', 'lahat ng bayan', 'ilista'],
        // Asking where a figure is heading: answered with the trend in words, never a projected amount.
        'heading_words' => ['heading', 'direction', 'forecast', 'forecasts', 'outlook', 'next year', 'future', 'projection', 'predict', 'prediction', 'going to be', 'will it', 'sa susunod na taon'],
        // A short reply to Kita's offer question: yes takes the offer, no turns it down.
        'affirm_words' => ['yes', 'yeah', 'yep', 'yup', 'sure', 'ok', 'okay', 'go ahead', 'please do', 'do it', 'oo', 'opo', 'oho', 'sige', 'game', 'tara', 'yes please', 'of course'],
        'decline_words' => ['no', 'nope', 'nah', 'no thanks', 'not now', 'hindi', 'hindi na', 'huwag', 'wag', 'wag na', 'ayoko', 'ayaw ko'],
        // Filler a format-only follow-up may also hold ("show it as a table please").
        'format_filler_words' => ['show', 'give', 'make', 'create', 'print', 'put', 'can', 'you', 'me', 'it', 'that', 'this', 'those', 'them', 'as', 'a', 'an', 'in', 'into', 'the', 'with', 'amount', 'amounts', 'figure', 'figures', 'number', 'numbers', 'please', 'pls', 'ok', 'okay', 'now', 'instead', 'pakita', 'paki', 'gawin', 'mo', 'ng', 'sa', 'na', 'po'],
        // Questions asking for business counts, trends or industry activity (M28).
        'business_words' => ['business', 'businesses', 'negosyo', 'mga negosyo', 'store', 'stores', 'shop', 'shops', 'establishment', 'establishments', 'enterprise', 'enterprises', 'tindahan', 'industry', 'industries', 'sector', 'sectors'],
        'business_data_words' => ['how many', 'count', 'counts', 'total', 'trend', 'trends', 'trending', 'growing', 'growth', 'new', 'closed', 'closures', 'opened', 'active', 'most', 'least', 'top', 'rank', 'ranking', 'industry', 'industries', 'sector', 'sectors', 'ilan', 'dami', 'lumalago'],
        'industry_words' => ['industry', 'industries', 'psic', 'sector', 'sectors'],
        'trend_words' => ['trend', 'trends', 'trending', 'over time', 'over the years', 'by year', 'yearly', 'growing', 'growth', 'declining', 'change', 'history', 'all years'],
        // Questions asking what businesses people want or what businesses are worth considering (uses public Word Cloud).
        'wish_words' => ['best business', 'best businesses', 'good business', 'good businesses', 'what business to start', 'what business should', 'business to open', 'business ideas', 'business idea', 'in demand', 'demand', 'wish', 'wishes', 'word cloud', 'residents want', 'people want', 'needed business', 'anong negosyo', 'magandang negosyo', 'patok na negosyo'],
        'start_business_words' => ['permit', 'permits', 'license', 'licence', 'register', 'registration', 'requirement', 'requirements', 'start a business', 'open a business', 'business name', 'mayor s permit', 'magtayo ng negosyo', 'dti', 'bir', 'sec', 'bplo'],
        'greeting_pattern' => '/^\s*(hi|hello|hey|helo|kumusta|kamusta|musta|good\s+(morning|afternoon|evening|day)|magandang\s+(umaga|tanghali|hapon|gabi)|thanks?|thank\s+you|salamat)(\s+(po|kita|there))*[\s\p{P}]*$/iu',
    ],

    'finances' => [
        'source_province' => 'Cagayan',
        // The 2014 reports also print comparative figures for 2013.
        'first_year' => 2013,
        'last_year' => 2025,
        'value_max' => '999999999999.99',
        'coa_url' => 'https://www.coa.gov.ph/reports/annual-audit-reports/aar-local-government-units/',
        'source_url_max' => 500,
        'review_batch_max' => 200,
        // Report grid (26-11-03): changed cells per save, and finance writes per person per minute.
        'entry_changes_max' => 60,
        'writes_per_minute' => 20,
        'note_max' => 500,
        'location_max' => 255,
        // Reports uploaded on Capitol Finances (26-11-03). One file is read at a time by tools/coa (`cli.py upload`) on the
        // queue, never the repository-wide extraction. Only an Executive Summary PDF is read (D49).
        'uploads' => [
            'file_max_kb' => 30720,
            'kinds' => [
                'executive_summary' => ['label' => 'Executive Summary', 'extensions' => ['pdf']],
            ],
            'timeout_seconds' => 150,
            'tries' => 1,
            'progress_events_max' => 60,
            'progress_figures_max' => 200,
            'progress_issues_max' => 100,
            'progress_line_bytes_max' => 2097152,
            'progress_flush_ms' => 250,
            'queued_stale_seconds' => 600,
            'poll_ms' => 500,
            'pace_seconds' => 0.5,
            'python' => env('COA_PYTHON', base_path('tools/coa/.venv/'.(PHP_OS_FAMILY === 'Windows' ? 'Scripts/python.exe' : 'bin/python'))),
        ],
        'per_page' => 20,
        'source_requests_per_minute' => 60,
        'source_archive_requests_per_minute' => 3,
        // Every Executive Summary PDF and every registered workbook, about 184 MB in November 2026.
        'source_archive_max_bytes' => 268435456,
        'groups' => [
            'position' => ['label' => 'Financial Condition', 'bases' => ['actual']],
            'totals' => ['label' => 'Results of Operation', 'bases' => ['actual']],
            'budget' => ['label' => 'Budget Execution', 'bases' => ['actual']],
        ],
    ],

];
