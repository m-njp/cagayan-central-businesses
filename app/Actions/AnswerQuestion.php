<?php

namespace App\Actions;

use App\Data\AskAnswer;
use App\Data\AskBusinessCounts;
use App\Data\AskBusinessQuestion;
use App\Data\AskFigureQuestion;
use App\Data\AskFigureRow;
use App\Data\AskFinanceContext;
use App\Data\AskOffer;
use App\Data\AskReading;
use App\Data\AskTable;
use App\Data\AskWishes;
use App\Enums\AskAct;
use App\Enums\AskAnswerStatus;
use App\Enums\AskQuestionKind;
use App\Enums\AskTopic;
use App\Queries\AskBusinessCountsQuery;
use App\Queries\AskFinanceContextQuery;
use App\Queries\AskWishesQuery;
use App\Services\AskAnswerCache;
use App\Services\AskContextBuilder;
use App\Services\AskDailyCap;
use App\Services\AskFigureIntent;
use App\Services\AskNumberCheck;
use App\Services\AskOffers;
use App\Services\AskRetriever;
use App\Services\AskSourceResolver;
use App\Services\AskTables;
use App\Services\AskThread;
use App\Services\AskTools;
use App\Services\FinanceYears;
use App\Services\GroqChat;
use App\Services\SpokenAnswers;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Answers one Ask Kita question. Zero-token guards handle the off switch, privacy/injection refusals, first-turn
 * greetings, a "no" to Kita's offer, unpublished years, format-only follow-ups and cache hits. Real questions use the
 * deterministic one-call planner (or optional native tool calling), verify every number against structured SQL facts,
 * build tables from SQL when the answer is a grid or a list, and end with the one next step Kita offers (Slices 12 and
 * 13): the answer covers what was asked, the server writes the closing question, and "yes" takes that offer.
 *
 * @phpstan-type Turn array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion, offers: list<AskOffer>}
 * @phpstan-type Format array{table: bool, exact: bool, expound: bool, list: bool}
 * @phpstan-type Reply array{answer: AskAnswer, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}
 */
final class AnswerQuestion
{
    /** Spoken after a table goes into the chat; rotated so Kita does not repeat itself (owner, 26-12-07). */
    private const array SPOKEN_TABLE_LINES = [
        'I\'ve put the table in the chat.',
        'The full table is in the chat now.',
        'I added a table in the chat for you.',
    ];

    public function __construct(
        private readonly AskFigureIntent $intent,
        private readonly AskFinanceContextQuery $finance,
        private readonly AskBusinessCountsQuery $businesses,
        private readonly AskWishesQuery $wishes,
        private readonly AskRetriever $retriever,
        private readonly AskContextBuilder $context,
        private readonly AskSourceResolver $sources,
        private readonly AskTools $tools,
        private readonly GroqChat $chat,
        private readonly AskDailyCap $dailyCap,
        private readonly SpokenAnswers $spoken,
        private readonly AskThread $thread,
        private readonly AskAnswerCache $cache,
        private readonly AskTables $tables,
        private readonly AskNumberCheck $numbers,
        private readonly AskOffers $offers,
        private readonly FinanceYears $financeYears,
    ) {}

    /** Called when figures are republished or the knowledge is reindexed, so no cached answer outlives its facts. */
    public static function forgetCachedAnswers(): void
    {
        app(AskAnswerCache::class)->forget();
    }

    public function handle(string $question, ?string $threadToken = null, bool $spoken = false): AskAnswer
    {
        $turns = $this->thread->open($threadToken);
        $offered = $turns === [] ? [] : $turns[array_key_last($turns)]['offers'];
        // A "yes" to Kita's offer question asks that offer, so the reading, the cache and the thread see what was meant.
        $question = $this->offers->taken($question, $offered)->question ?? $question;
        ['answer' => $answer, 'figures' => $figures, 'business' => $business] = $this->answer($question, $turns, $spoken);

        if (in_array($answer->status, [AskAnswerStatus::Busy, AskAnswerStatus::Off], true)) {
            return $answer;
        }

        // A turn that answered nothing (not found, MISSING, clarify) keeps the chat's subject, as talk and "no" already
        // do, so a later "show what you have" stays on the town being discussed (owner report, 26-12-09). A knowledge
        // answer sets its own subject, so "What is NTA?" then "why does it matter?" is not read as the town's figures.
        $previous = $turns === [] ? null : $turns[array_key_last($turns)];

        if ($figures === null && $business === null && $previous !== null && $answer->status !== AskAnswerStatus::Answered) {
            $figures = $previous['figures'];
            $business = $previous['business'];
        }

        // The digest leaves out Kita's closing question, so the model never learns to write one itself.
        $ask = $answer->offers[0]->ask ?? null;
        $said = $ask === null ? $answer->text : rtrim(Str::beforeLast($answer->text, $ask));

        $thread = $answer->status === AskAnswerStatus::Refused
            ? null
            : $this->thread->seal($turns, $question, $said, $figures, $business, $answer->offers);

        // The offers stay in the sealed thread for a "yes"; the box shows only the closing question in the text.
        return new AskAnswer(
            status: $answer->status,
            text: $answer->text,
            sources: $answer->sources,
            voice: $this->spoken->register($answer->text),
            tables: $answer->tables,
            thread: $thread,
            links: $answer->links,
        );
    }

    /**
     * @param  list<Turn>  $turns
     * @return Reply
     */
    private function answer(string $question, array $turns, bool $spoken): array
    {
        if (! config('cagayan.ask.enabled')) {
            return $this->fixed(AskAnswerStatus::Off, __('Ask Kita is off right now. Try again later.'));
        }

        foreach (config('cagayan.ask.refuse_patterns') as $reason => $pattern) {
            if (preg_match($pattern, $question) === 1) {
                return $this->fixed(AskAnswerStatus::Refused, match ($reason) {
                    'private' => __('Kita never shares a single business\'s sales, owner or contact details. You can ask about a town\'s government finances, business trends or how to use Kita.'),
                    'personal' => __('Please leave out personal details such as email addresses, phone numbers or TINs. Kita does not need them to answer.'),
                    default => __('I can only answer questions about Kita, Cagayan\'s government finances, business trends, resident wishes and starting a business.'),
                });
            }
        }

        $previous = $turns === [] ? null : $turns[array_key_last($turns)];
        $reading = $this->intent->reading($question, $previous['figures'] ?? null, $previous['business'] ?? null);

        if ($reading->act === AskAct::Greeting && $turns === []) {
            return $this->fixed(
                AskAnswerStatus::Answered,
                __('Hello, I am Kita. Ask me about a town\'s government finances, how towns compare, business industry trends, what businesses residents wish for, or how to use Kita.'),
            );
        }

        // "No" to Kita's offer question: a short reply with no model call, keeping the conversation's figures.
        if ($previous !== null && $previous['offers'] !== [] && $this->offers->declines($question)) {
            return [
                'answer' => new AskAnswer(AskAnswerStatus::Answered, $this->vary([
                    __('Okay. What else would you like to know?'),
                    __('No problem. Ask me anything about the towns\' finances or businesses.'),
                    __('Sure. What would you like to look at next?'),
                ], $turns)),
                'figures' => $previous['figures'],
                'business' => $previous['business'],
            ];
        }

        $format = ['table' => $reading->table, 'exact' => $reading->exact, 'expound' => $reading->expound, 'list' => $reading->list];
        $formatOnly = $previous !== null && ($previous['figures'] !== null || $previous['business'] !== null) && $reading->act === AskAct::FormatChange;

        $cacheKey = $this->cache->key(Str::lower($this->plain($question)), $this->thread->signature($turns), $spoken ? 'spoken' : 'typed');
        $cached = $this->cache->get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        // Format-only follow-ups ("show as a table", "exact amounts") rebuild SQL tables with zero model calls.
        if ($formatOnly) {
            return $this->formatOnlyReply($previous, $turns, $format, $spoken, $cacheKey);
        }

        $unpublished = $this->intent->unpublishedYears($reading->years);

        if ($unpublished !== [] && $reading->topic === AskTopic::Finances && count($reading->years) === count($unpublished)) {
            $first = $this->financeYears->publishedFirstYear();
            $last = $this->financeYears->publishedLastYear();

            return $this->fixed(
                AskAnswerStatus::NotFound,
                __('Kita has verified government figures from FY:first to FY:last. FY:years is not published yet.', [
                    'first' => $first, 'last' => $last, 'years' => implode(' and FY', $unpublished),
                ]),
            );
        }

        if ($reading->act === AskAct::Greeting) {
            return $this->talk($reading, $question, $turns, $spoken, $cacheKey);
        }

        if ((bool) config('cagayan.ask.use_tools', true)) {
            $toolResult = $this->answerWithTools($question, $turns, $reading, $format, $spoken, $cacheKey);

            if ($toolResult !== null) {
                return $toolResult;
            }
        }

        return $this->deterministicAnswer($question, $turns, $reading, $previous, $format, $spoken, $cacheKey);
    }

    /**
     * Native tool-calling loop on gpt-oss-120b (max 1 tool round trip). Returns null to fall back cleanly to the
     * deterministic 1-call planner if the provider rejects tool JSON or if the model tries to quote numbers without
     * invoking a tool.
     *
     * @param  list<Turn>  $turns
     * @param  Format  $format
     * @return Reply|null
     */
    private function answerWithTools(string $question, array $turns, AskReading $reading, array $format, bool $spoken, string $cacheKey): ?array
    {
        if (! $this->dailyCap->take()) {
            return $this->busy();
        }

        $maxTokens = $format['expound'] && ! $spoken ? (int) config('cagayan.ask.max_completion_tokens_expound') : null;
        $messages = $this->toolMessages($question, $turns, $spoken, $format['expound']);

        $toolModel = (string) config('cagayan.ask.tool_model', 'openai/gpt-oss-20b');

        try {
            $firstReply = $this->chat->completeWithTools($messages, $this->tools->schemas(), 400, $toolModel);
        } catch (RequestException $exception) {
            if ($exception->response->status() === 429) {
                return $this->busy();
            }

            // Groq occasionally returns 400 tool_use_failed on OSS models; fall back seamlessly to 1-call planner.
            if ($exception->response->status() === 400) {
                Log::info('Ask Kita tool call fell back to deterministic planner', ['status' => 400]);

                return null;
            }

            Log::warning('Ask Kita tool call failed', ['status' => $exception->response->status()]);

            return null;
        } catch (Throwable $exception) {
            Log::warning('Ask Kita tool call failed', ['error' => class_basename($exception)]);

            return null;
        }

        // Case A: model answered directly without calling a tool (e.g. conversational follow-up or clarification).
        if ($firstReply->toolCalls === []) {
            $raw = $firstReply->content ?? '';
            [$stripped] = $this->cited($raw);
            $missing = preg_match('/\bMISSING:/', $stripped) === 1;
            $text = $this->clean((string) preg_replace('/\**\bMISSING:\**\s*/', '', $stripped));
            $previous = $turns === [] ? null : $turns[array_key_last($turns)];
            $given = implode(' ', [$question, ...array_column($turns, 'question'), ...array_column($turns, 'digest')]);

            // If the model wrote numbers without fetching data, or said MISSING on a domain question, fall back to SQL/Upstash.
            if ($text === '' || $missing || ! $this->numbers->passes($text, $given)) {
                return null;
            }

            // On a brand-new turn that looks like a data or site question, verify via deterministic retrieval rather than memory.
            if ($turns === [] && $reading->topic !== AskTopic::Other) {
                return null;
            }

            if ($spoken) {
                $text = $this->clipSpoken($text);
            }

            return $this->remember($cacheKey, new AskAnswer(
                status: AskAnswerStatus::Answered,
                text: $text,
            ), $previous['figures'] ?? null, $previous['business'] ?? null);
        }

        // Case B: execute requested read-only PHP tools, build SQL tables, and run pass 2 for the grounded prose answer.
        $executed = $this->tools->execute($firstReply->toolCalls, $format['exact']);
        $entries = $executed['entries'];
        $finance = $executed['finance'];
        $figures = $executed['figures'];
        $counts = $executed['counts'];
        $business = $executed['business'];
        $wishes = $executed['wishes'];
        $kind = $this->kind($reading, $figures, $business, $wishes);
        $tables = $this->tablesFor($finance, $counts, $wishes, $format, false);
        $offers = $this->offers->for($kind, $figures, $business, $tables, $turns, $wishes);

        if (! $this->dailyCap->take()) {
            return $this->facts($entries, $finance, $counts, $wishes, $figures, $business, $kind, $turns, $spoken);
        }

        $pass2Messages = [
            ...$messages,
            $firstReply->rawMessage ?? ['role' => 'assistant', 'content' => null, 'tool_calls' => []],
            ...$executed['messages'],
        ];

        $guidance = $this->finalGuidance($kind, $tables, $wishes, $counts, $spoken, $format['expound']);

        if ($guidance !== '') {
            $pass2Messages[] = ['role' => 'system', 'content' => $guidance];
        }

        $primaryModel = (string) config('cagayan.ask.chat_model');

        try {
            $raw = $this->completeWithFallback($pass2Messages, $maxTokens, $primaryModel);
        } catch (RequestException $exception) {
            if ($exception->response->status() === 413) {
                return $this->tokenIntensive($finance, $counts, $wishes, $tables, $figures, $business);
            }

            if ($exception->response->status() === 429) {
                return $this->busy();
            }

            Log::warning('Ask Kita answer pass failed', ['status' => $exception->response->status()]);

            return $this->facts($entries, $finance, $counts, $wishes, $figures, $business, $kind, $turns, $spoken);
        } catch (Throwable $exception) {
            Log::warning('Ask Kita answer pass failed', ['error' => class_basename($exception)]);

            return $this->facts($entries, $finance, $counts, $wishes, $figures, $business, $kind, $turns, $spoken);
        }

        $toolContext = implode("\n\n", array_column($executed['messages'], 'content'));

        return $this->finalizeAnswer(
            raw: $raw,
            toolContext: $toolContext,
            question: $question,
            turns: $turns,
            reading: $reading,
            entries: $entries,
            finance: $finance,
            figures: $figures,
            counts: $counts,
            business: $business,
            wishes: $wishes,
            tables: $tables,
            offers: $offers,
            kind: $kind,
            spoken: $spoken,
            cacheKey: $cacheKey,
        );
    }

    /**
     * Upgraded deterministic 1-call path: uses AskFigureIntent, AskFinanceContextQuery, AskBusinessCountsQuery,
     * AskWishesQuery and AskRetriever directly, then makes one Groq call.
     *
     * @param  list<Turn>  $turns
     * @param  Turn|null  $previous
     * @param  Format  $format
     * @return Reply
     */
    private function deterministicAnswer(
        string $question,
        array $turns,
        AskReading $reading,
        ?array $previous,
        array $format,
        bool $spoken,
        string $cacheKey,
    ): array {
        $business = $this->businessQuestion($reading, $previous, false);
        $figures = $business !== null ? null : $this->figureQuestion($reading, $previous, false);
        $wishes = ($reading->wishes || $reading->topic === AskTopic::Wishes) ? $this->wishes->get() : null;

        // For "best businesses to start" questions, also pull growing Business Categories if simulated/real counts exist.
        if ($wishes !== null && $business === null) {
            $business = new AskBusinessQuestion(
                townIds: $reading->townIds,
                categoryIds: [],
                year: null,
                ranking: false,
                groupBy: 'category',
                trends: true,
                sortBy: 'growth',
            );
        }

        $kind = $this->kind($reading, $figures, $business, $wishes);

        if ($figures === null && $business === null && $reading->ranking && $reading->townIds === [] && $kind === AskQuestionKind::General) {
            return $this->fixed(AskAnswerStatus::Clarify, __('Rank the towns by which line? Income, Expenses and Net Income are the most asked.'), $this->offers->rankingLines());
        }

        $finance = $figures === null ? null : $this->finance->get($figures);
        $counts = $business === null ? null : $this->businesses->get($business);
        $hasSqlData = $finance !== null || $counts !== null || $wishes !== null;

        // Save ~700-1,000 input tokens on SQL-answered questions by skipping Upstash blurbs unless the visitor asked
        // to expound on a named glossary term. Non-SQL questions still get full hybrid Upstash + lexical retrieval.
        $entries = $hasSqlData
            ? ($reading->terms !== [] && $format['expound']
                ? array_slice(array_map(fn (array $term): array => [
                    'title' => $term['entry']->title,
                    'text' => $term['entry']->text,
                    'page' => $term['entry']->page,
                    'source_url' => $term['entry']->sourceUrl,
                    'topic' => $term['entry']->topic,
                ], $this->retriever->glossaryByTitles($reading->terms)), 0, 1)
                : [])
            : $this->retriever->retrieve(
                $question,
                $reading->followsPrevious ? $previous['question'] ?? null : null,
                $this->retriever->glossaryByTitles($reading->terms),
                true,
            );

        // Only return the fixed "still gathering business records" reply when there are ALSO no wishes or knowledge hits.
        // Not cached: the reply should change as soon as records arrive.
        if ($business !== null && ($counts === null || ($counts->rows === [] && $counts->series === [])) && $wishes === null && $entries === []) {
            return [
                'answer' => new AskAnswer(AskAnswerStatus::NotFound, __('Kita does not have business counts for that yet. It is still gathering business records.')),
                'figures' => null,
                'business' => $business,
            ];
        }

        if ($entries === [] && ! $hasSqlData) {
            return $turns === []
                ? $this->notFound($reading, $turns)
                : $this->talk($reading, $question, $turns, $spoken, $cacheKey);
        }

        $tables = $this->tablesFor($finance, $counts, $wishes, $format, false);
        $offers = $this->offers->for($kind, $figures, $business, $tables, $turns, $wishes);
        // Rankings and business lists send only their leaders unless the visitor asked for the whole list.
        $leaders = $format['list'] || $format['table'] ? null : (int) config('cagayan.ask.context_leaders');
        $context = $this->context->build($entries, $finance, $counts, $wishes, $tables, $format['exact'], $leaders);
        $messages = $this->messages($context, $question, $turns, $kind, $spoken, $format['expound'], $tables);

        // Pre-flight token guard: stop before spending a 413 Groq call and return an honest message (+ SQL tables).
        if ($this->chat->estimateTokens($messages) > (int) config('cagayan.ask.max_input_tokens', 4500)) {
            Log::info('Ask Kita skipped oversized prompt', ['estimated_tokens' => $this->chat->estimateTokens($messages), 'kind' => $kind->value]);

            return $this->tokenIntensive($finance, $counts, $wishes, $tables, $figures, $business);
        }

        if (! $this->dailyCap->take()) {
            return $this->busy();
        }

        $primaryModel = (string) config('cagayan.ask.chat_model');
        $maxTokens = $format['expound'] && ! $spoken ? (int) config('cagayan.ask.max_completion_tokens_expound') : null;

        try {
            $raw = $this->completeWithFallback($messages, $maxTokens, $primaryModel);
        } catch (RequestException $exception) {
            $status = $exception->response->status();

            if ($status === 413) {
                Log::info('Ask Kita hit Groq 413 token limit', ['kind' => $kind->value]);

                return $this->tokenIntensive($finance, $counts, $wishes, $tables, $figures, $business);
            }

            if ($status === 429) {
                return $this->busy();
            }

            Log::warning('Ask Kita model call failed', ['status' => $status]);

            return $this->facts($entries, $finance, $counts, $wishes, $figures, $business, $kind, $turns, $spoken);
        } catch (Throwable $exception) {
            Log::warning('Ask Kita model call failed', ['error' => class_basename($exception)]);

            return $this->facts($entries, $finance, $counts, $wishes, $figures, $business, $kind, $turns, $spoken);
        }

        return $this->finalizeAnswer(
            raw: $raw,
            toolContext: $context,
            question: $question,
            turns: $turns,
            reading: $reading,
            entries: $entries,
            finance: $finance,
            figures: $figures,
            counts: $counts,
            business: $business,
            wishes: $wishes,
            tables: $tables,
            offers: $offers,
            kind: $kind,
            spoken: $spoken,
            cacheKey: $cacheKey,
        );
    }

    /**
     * Cleans model prose, checks MISSING, runs series-aware AskNumberCheck, resolves real sources vs honest page links,
     * and caches the final AskAnswer. A MISSING reply or a failed number check is returned but never cached, so one
     * bad model turn cannot pin a degraded answer for everyone.
     *
     * @param  list<Turn>  $turns
     * @param  list<array{title: string, text: string, page: ?string, source_url: ?string, topic: string}>  $entries
     * @param  list<AskTable>  $tables
     * @param  list<AskOffer>  $offers
     * @return Reply
     */
    private function finalizeAnswer(
        string $raw,
        string $toolContext,
        string $question,
        array $turns,
        AskReading $reading,
        array $entries,
        ?AskFinanceContext $finance,
        ?AskFigureQuestion $figures,
        ?AskBusinessCounts $counts,
        ?AskBusinessQuestion $business,
        ?AskWishes $wishes,
        array $tables,
        array $offers,
        AskQuestionKind $kind,
        bool $spoken,
        string $cacheKey,
    ): array {
        [$stripped, $used] = $this->cited($raw);
        $missing = preg_match('/\bMISSING:/', $stripped) === 1;
        $text = $this->clean((string) preg_replace('/\**\bMISSING:\**\s*/', '', $stripped));

        if ($spoken) {
            $text = $this->clipSpoken($text);
        }

        $given = $toolContext.' '.$question.' '.implode(' ', array_column($turns, 'digest'));
        $facts = $this->context->facts($finance, $counts, $wishes);
        $unverified = $text === '' ? '(empty answer)' : $this->numbers->unverified($text, $given, $facts);

        // No offer after "Kita does not have that": a closing question there read as the contradiction the owner reported.
        if ($missing) {
            $reply = $unverified === null
                ? new AskAnswer(AskAnswerStatus::NotFound, $text)
                : $this->notFound($reading, $turns)['answer'];

            return ['answer' => $reply, 'figures' => $figures, 'business' => $business];
        }

        if ($unverified !== null) {
            Log::info('Ask Kita answer failed the number check', ['number' => $unverified, 'kind' => $kind->value]);

            return $this->facts($entries, $finance, $counts, $wishes, $figures, $business, $kind, $turns, $spoken);
        }

        // The table already lists every row; prose that lists them again buries the answer and ran past the completion
        // limit on a full history (owner report, 26-12-09). Never cached, so the next ask gets a fresh answer.
        if ($tables !== [] && $this->repeatsTable($text)) {
            Log::info('Ask Kita answer repeated its table', ['kind' => $kind->value]);

            return $this->facts($entries, $finance, $counts, $wishes, $figures, $business, $kind, $turns, $spoken);
        }

        $usedEntries = $used === null
            ? $entries
            : array_values(array_filter($entries, fn (array $entry): bool => in_array($entry['title'], $used, true)));

        $finalText = $this->withNotes($text, $counts, $wishes, $tables, $spoken, $turns);
        $resolved = $this->sources->resolve($usedEntries, $finance, $counts, $wishes, $finalText, $tables);

        return $this->remember($cacheKey, new AskAnswer(
            status: AskAnswerStatus::Answered,
            text: $this->withOffer($finalText, $offers, $spoken),
            sources: $resolved['sources'],
            tables: $tables,
            offers: $offers,
            links: $resolved['links'],
        ), $figures, $business);
    }

    /**
     * A table or exact amounts for the previous answer, with no model call, then the offer to explain it.
     *
     * @param  Turn  $previous
     * @param  list<Turn>  $turns
     * @param  Format  $format
     * @return Reply
     */
    private function formatOnlyReply(array $previous, array $turns, array $format, bool $spoken, string $cacheKey): array
    {
        $figures = $previous['figures'];
        $business = $previous['business'];
        $finance = $figures === null ? null : $this->finance->get($figures);
        $counts = $business === null ? null : $this->businesses->get($business);
        $tables = $this->tablesFor($finance, $counts, null, $format, true);

        if ($tables === []) {
            return $this->fixed(AskAnswerStatus::NotFound, __('There are no figures in the previous answer to place in a table.'));
        }

        $offers = $this->offers->afterTable($figures, $business, $turns);
        $text = match (true) {
            $spoken => $this->vary([__('Done.'), __('Sure.'), __('Okay.')], $turns),
            $format['table'] => $this->vary([__('Here is the table.'), __('Here it is as a table.'), __('The table is below.')], $turns),
            default => $this->vary([__('Here are the exact amounts.'), __('These are the exact amounts.'), __('The exact amounts are below.')], $turns),
        };

        $finalText = $this->withNotes($text, $counts, null, $tables, $spoken, $turns);
        $resolved = $this->sources->resolve([], $finance, $counts, null, $finalText, $tables);

        return $this->remember($cacheKey, new AskAnswer(
            status: AskAnswerStatus::Answered,
            text: $this->withOffer($finalText, $offers, $spoken),
            sources: $resolved['sources'],
            tables: $tables,
            offers: $offers,
            links: $resolved['links'],
        ), $figures, $business);
    }

    /** @param  Turn|null  $previous */
    private function figureQuestion(AskReading $reading, ?array $previous, bool $formatOnly): ?AskFigureQuestion
    {
        if ($formatOnly) {
            return $previous['figures'] ?? null;
        }

        return $this->intent->figures($reading, $reading->followsPrevious ? $previous['figures'] ?? null : null);
    }

    /** @param  Turn|null  $previous */
    private function businessQuestion(AskReading $reading, ?array $previous, bool $formatOnly): ?AskBusinessQuestion
    {
        if ($formatOnly) {
            return $previous['business'] ?? null;
        }

        $asks = $reading->topic === AskTopic::Businesses;
        $before = $reading->followsPrevious ? $previous['business'] ?? null : null;

        if ((! $asks && $before === null) || $reading->lineCodes !== []) {
            return null;
        }

        $groupBy = match (true) {
            $reading->byIndustry => 'industry',
            $reading->ranking && $reading->categoryIds === [] => 'town',
            $before !== null && $reading->categoryIds === [] => $before->groupBy,
            default => 'category',
        };

        return new AskBusinessQuestion(
            townIds: $reading->townIds !== [] ? $reading->townIds : ($reading->province ? [] : ($before->townIds ?? [])),
            categoryIds: $reading->categoryIds !== [] ? $reading->categoryIds : ($before->categoryIds ?? []),
            year: $reading->years[0] ?? $before?->year,
            ranking: $reading->ranking || ($reading->townIds === [] && ($before->ranking ?? false)),
            groupBy: $groupBy,
            trends: $reading->businessTrends || $reading->allYears || ($before->trends ?? false),
            sortBy: $reading->growth ? 'growth' : 'active',
        );
    }

    private function kind(AskReading $reading, ?AskFigureQuestion $figures, ?AskBusinessQuestion $business, ?AskWishes $wishes): AskQuestionKind
    {
        return match (true) {
            $wishes !== null => AskQuestionKind::Wishes,
            $business !== null => AskQuestionKind::Business,
            $figures !== null && ($figures->ranking || count($figures->townIds) > 1) => AskQuestionKind::Compare,
            $figures !== null && ($figures->allYears || $reading->heading) => AskQuestionKind::Trend,
            $figures !== null => AskQuestionKind::Figures,
            $reading->topic === AskTopic::StartBusiness => AskQuestionKind::StartBusiness,
            $reading->terms !== [] || $reading->topic === AskTopic::Glossary => AskQuestionKind::Glossary,
            default => AskQuestionKind::General,
        };
    }

    /**
     * Tables only where prose cannot carry the answer (owner, 26-12-07): when the visitor asked for a table or the
     * whole list, after a format-only follow-up, or when the answer is a grid (at least table_grid_rows rows across at
     * least table_grid_years years) or a filtered list longer than the leaders the prose names. A single figure, a
     * leader or a one-line trend stays in prose, with a "Show as a Table" offer.
     *
     * @param  Format  $format
     * @return list<AskTable>
     */
    private function tablesFor(?AskFinanceContext $finance, ?AskBusinessCounts $counts, ?AskWishes $wishes, array $format, bool $formatOnly): array
    {
        $asked = $format['table'] || $format['list'] || $formatOnly;
        $tables = [];

        if ($finance !== null && ($asked || $this->financeGrid($finance) || $this->longList($finance))) {
            $tables = $this->tables->finance($finance, $format['exact']);
        }

        if ($counts !== null && ($asked || $this->grid(count($counts->series), count($counts->years)))) {
            $tables[] = $this->tables->business($counts);
        }

        if ($wishes !== null && $wishes->items !== [] && $asked) {
            $tables[] = $this->tables->wishes($wishes);
        }

        return $tables;
    }

    private function financeGrid(AskFinanceContext $finance): bool
    {
        $towns = array_filter($finance->rows, fn (AskFigureRow $row): bool => $row->reportingTowns === null);
        $rows = $towns === [] ? $finance->rows : $towns;

        return $this->grid(
            count(array_unique(array_map(fn (AskFigureRow $row): string => "{$row->town}|{$row->line}", $rows))),
            count(array_unique(array_map(fn (AskFigureRow $row): int => $row->fiscalYear, $rows))),
        );
    }

    /** A deficit, surplus, increased or decreased list too long for the leaders the prose names. */
    private function longList(AskFinanceContext $finance): bool
    {
        return $finance->question->ranking
            && $finance->question->filter !== 'all'
            && count(array_filter($finance->rows, fn (AskFigureRow $row): bool => $row->reportingTowns === null)) > (int) config('cagayan.ask.context_leaders');
    }

    private function grid(int $rows, int $years): bool
    {
        return $rows >= (int) config('cagayan.ask.table_grid_rows') && $years >= (int) config('cagayan.ask.table_grid_years');
    }

    /**
     * @param  list<Turn>  $turns
     * @return list<array<string, mixed>>
     */
    private function toolMessages(string $question, array $turns, bool $spoken, bool $expound): array
    {
        $path = resource_path(config('cagayan.ask.knowledge_path'));
        $parts = [
            trim(File::get("{$path}/instructions.txt")),
            'TOOLS: Call the provided tools to fetch verified government finances, rankings/filters, multi-year business trends, public Business Wish Word Cloud tallies, or Kita knowledge before answering any factual question. You may call multiple tools in one turn (for example, call both get_community_wishes and get_business_trends when asked what businesses to start). Only skip tools for pure conversational remarks (thanks, greetings, clarifying your previous reply). Never answer a factual question from memory.',
            $spoken ? trim(File::get("{$path}/spoken.txt")) : $this->length($expound),
        ];

        $messages = [['role' => 'system', 'content' => implode("\n\n", $parts)]];

        foreach ($turns as $turn) {
            $messages[] = ['role' => 'user', 'content' => $turn['question']];
            $messages[] = ['role' => 'assistant', 'content' => $turn['digest']];
        }

        $messages[] = ['role' => 'user', 'content' => $question];

        return $messages;
    }

    /** @param  list<AskTable>  $tables */
    private function finalGuidance(AskQuestionKind $kind, array $tables, ?AskWishes $wishes, ?AskBusinessCounts $counts, bool $spoken, bool $expound): string
    {
        $path = resource_path(config('cagayan.ask.knowledge_path'));
        $parts = [];
        $shape = "{$path}/shapes/{$kind->value}.txt";

        if (File::exists($shape)) {
            $parts[] = trim(File::get($shape));
        }

        if ($tables !== []) {
            $parts[] = $this->tableNote($tables);
        }

        if ($wishes !== null) {
            $parts[] = 'Remind the visitor to see the Business Wish Word Cloud on Home for the full picture, and note that wishes are voluntary sample data rather than guaranteed demand or investment advice.';
        }

        if ($counts !== null && $counts->simulated) {
            $parts[] = 'Note clearly that business counts and trends are simulated data for presentation purposes.';
        }

        if ($spoken) {
            $parts[] = trim(File::get("{$path}/spoken.txt"));
        } elseif ($expound) {
            $parts[] = 'The visitor asked for a thorough explanation: give clear, well-structured detail grounded strictly in the tool results.';
        }

        return implode("\n\n", array_filter($parts));
    }

    /**
     * @param  list<Turn>  $turns
     * @param  list<AskTable>  $tables
     * @return list<array{role: string, content: string}>
     */
    private function messages(string $context, string $question, array $turns, AskQuestionKind $kind, bool $spoken, bool $expound, array $tables = []): array
    {
        $path = resource_path(config('cagayan.ask.knowledge_path'));
        $parts = [trim(File::get("{$path}/instructions.txt"))];
        $shape = "{$path}/shapes/{$kind->value}.txt";

        if (File::exists($shape)) {
            $parts[] = trim(File::get($shape));
        }

        $parts[] = $spoken ? trim(File::get("{$path}/spoken.txt")) : $this->length($expound);

        $messages = [['role' => 'system', 'content' => implode("\n\n", array_filter($parts))."\n\nCONTEXT\n{$context}"]];

        foreach ($turns as $turn) {
            $messages[] = ['role' => 'user', 'content' => $turn['question']];
            $messages[] = ['role' => 'assistant', 'content' => $turn['digest']];
        }

        $messages[] = ['role' => 'user', 'content' => $question];

        // After the question, as on the tools path: "Show Piat over all years" with the rule only in the system prompt
        // still listed all 36 figures and ran past the completion limit (owner report, 26-12-09).
        if ($tables !== []) {
            $messages[] = ['role' => 'system', 'content' => $this->tableNote($tables)];
        }

        return $messages;
    }

    /** @param  non-empty-list<AskTable>  $tables */
    private function tableNote(array $tables): string
    {
        return 'TABLE: shown under your answer: '.implode('; ', array_map(fn (AskTable $table): string => $table->title, $tables))
            .'. It already shows every row and year, so never list them: in one or two sentences name one or two highlights.';
    }

    private function length(bool $expound): string
    {
        return 'LENGTH: about '.config('cagayan.ask.answer_words.'.($expound ? 'expound' : 'default')).' words'
            .($expound ? ', explaining each point clearly.' : '; answer only what was asked, no padding.');
    }

    /** @return array{string, ?list<string>} */
    private function cited(string $reply): array
    {
        $pattern = '/\s*\bUSED:\s*((?:\[[^\]\n]*\](?:[\s,;.]|\band\b)*)+|none\b\.?)/i';

        if (preg_match_all($pattern, $reply, $matches) === 0) {
            return [$reply, null];
        }

        preg_match_all('/\[([^\]\n]+)\]/', implode(' ', $matches[1]), $titles);

        return [trim((string) preg_replace($pattern, '', $reply)), array_map('trim', $titles[1])];
    }

    private function clean(string $text): string
    {
        $text = (string) preg_replace('/<[^>]+>/', '', $text);
        $text = (string) preg_replace('/^\s*\|.*\|\s*$\n?/m', '', $text);
        $text = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $text);
        $text = (string) preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text);
        $text = (string) preg_replace('#https?://\S+#', '', $text);
        $text = (string) preg_replace('/^\s{0,3}#{1,6}\s*/m', '', $text);
        $text = (string) preg_replace('/^\s*[*+]\s+/m', '- ', $text);
        $text = str_replace(['`', '__', '—', '–', '‐', '‑', '‒', '−', "\u{202F}", "\u{00A0}", ' → ', '→'], ['', '', ', ', '-', '-', '-', '-', '-', ' ', ' ', ' to ', ' to '], $text);
        $text = (string) preg_replace('/(?<!\*)\*(?!\*)/', '', $text);
        $text = (string) preg_replace('/(FY)?((?:19|20)\d\d)\s*-\s*(FY)?((?:19|20)\d\d)/', '$1$2 to $1$4', $text);
        $text = (string) preg_replace('/!+/', '.', $text);
        $text = (string) preg_replace('/^(\s*(?:- |\d+\. )?)\*\*([^*\n]+)\*\*\s*$/m', '$1$2', $text);
        $text = (string) preg_replace('/[ \t]+$/m', '', $text);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /** More list lines quoting a figure than the leaders a prose answer may name. */
    private function repeatsTable(string $text): bool
    {
        return preg_match_all('/^\s*(?:-|\d+\.)\s+\D*\d/m', $text) > (int) config('cagayan.ask.context_leaders');
    }

    /** A spoken answer keeps its first sentences and Kita's closing offer question. */
    private function clipSpoken(string $text): string
    {
        [$body, $ask] = $this->closingQuestion($text);
        $sentences = array_slice(preg_split('/(?<=[.?])\s+/u', $body) ?: [], 0, (int) config('cagayan.ask.spoken_sentences_max'));

        return trim(implode(' ', $sentences).' '.$ask);
    }

    /**
     * Ends an answer with the closing question of the one offer a "yes" will take, written by the server so the two
     * always match. A question the model wrote anyway is dropped first; an answer that is only a question stays.
     *
     * @param  list<AskOffer>  $offers
     */
    private function withOffer(string $text, array $offers, bool $spoken): string
    {
        [$body, $modelAsk] = $this->closingQuestion($text);
        $text = $modelAsk !== '' && $body !== '' ? $body : $text;
        $ask = $offers[0]->ask ?? null;

        return $ask === null ? $text : $text.($spoken ? ' ' : "\n\n").$ask;
    }

    /**
     * Splits off the closing question Kita ends an answer with, so notes and the spoken table line go before it.
     *
     * @return array{string, string}
     */
    private function closingQuestion(string $text): array
    {
        $text = rtrim($text);

        if (! str_ends_with($text, '?')) {
            return [$text, ''];
        }

        $lineStart = strrpos($text, "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $line = substr($text, $lineStart);
        $inner = substr($line, 0, -1);
        $cuts = array_filter([strrpos($inner, '. '), strrpos($inner, '? ')], fn (int|false $cut): bool => $cut !== false);

        if ($cuts === []) {
            return [rtrim(substr($text, 0, $lineStart)), trim($line)];
        }

        $cut = $lineStart + max($cuts) + 2;

        return [rtrim(substr($text, 0, $cut)), trim(substr($text, $cut))];
    }

    /**
     * Adds the simulated-data and Word Cloud notes, and in a spoken answer the line saying a table went into the chat,
     * all before Kita's closing offer question so the conversation ends on the question.
     *
     * @param  list<AskTable>  $tables
     * @param  list<Turn>  $turns
     */
    private function withNotes(string $text, ?AskBusinessCounts $counts, ?AskWishes $wishes, array $tables, bool $spoken, array $turns): string
    {
        [$body, $ask] = $this->closingQuestion($text);
        $notes = [];

        if ($counts !== null && $counts->simulated && ! Str::contains(Str::lower($text), 'simulated')) {
            $notes[] = __('These business counts are simulated for now while Kita gathers business records.');
        }

        if ($wishes !== null && ! Str::contains(Str::lower($text), 'word cloud')) {
            $notes[] = __('See the Business Wish Word Cloud on Home for the full picture (Sample Data).');
        }

        if ($spoken && $tables !== []) {
            $notes[] = __($this->vary(self::SPOKEN_TABLE_LINES, $turns));
        }

        $join = $spoken ? ' ' : "\n\n";

        return trim(implode($join, array_filter([$body, ...$notes, $ask], fn (string $part): bool => $part !== '')));
    }

    /**
     * Every figure as a table with a plain sentence, when the model failed or its numbers did not check out. Never
     * cached, so the next ask gets a fresh model answer.
     *
     * @param  list<array{title: string, text: string, page: ?string, source_url: ?string, topic: string}>  $entries
     * @param  list<Turn>  $turns
     * @return Reply
     */
    private function facts(
        array $entries,
        ?AskFinanceContext $finance,
        ?AskBusinessCounts $counts,
        ?AskWishes $wishes,
        ?AskFigureQuestion $figures,
        ?AskBusinessQuestion $business,
        AskQuestionKind $kind,
        array $turns,
        bool $spoken,
    ): array {
        $tables = [
            ...($finance === null ? [] : $this->tables->finance($finance, false)),
            ...($counts === null ? [] : [$this->tables->business($counts)]),
            ...($wishes === null || $wishes->items === [] ? [] : [$this->tables->wishes($wishes)]),
        ];

        $text = match (true) {
            $wishes !== null && $finance === null && $counts === null => __('Here are the most wished businesses from the public Word Cloud on Home (Sample Data). See the Word Cloud on Home for more.'),
            $counts !== null && $finance === null => __('These are the business counts and trends Kita has for your question.'),
            $tables !== [] => __('These are the verified figures Kita has for your question.'),
            $finance !== null => __('Kita has no verified figures for those years.'),
            default => $entries[0]['text'] ?? __('I do not have that in Kita yet.'),
        };

        $finalText = $this->withNotes($text, $counts, $wishes, $tables, $spoken, $turns);
        $resolved = $this->sources->resolve($tables === [] ? array_slice($entries, 0, 1) : [], $finance, $counts, $wishes, $finalText, $tables);
        $offers = $this->offers->for($kind, $figures, $business, $tables, $turns, $wishes);

        return [
            'answer' => new AskAnswer(
                status: AskAnswerStatus::Answered,
                text: $this->withOffer($finalText, $offers, $spoken),
                sources: $resolved['sources'],
                tables: $tables,
                offers: $offers,
                links: $resolved['links'],
            ),
            'figures' => $figures,
            'business' => $business,
        ];
    }

    /**
     * @param  non-empty-list<Turn>  $turns
     * @return Reply
     */
    private function talk(AskReading $reading, string $question, array $turns, bool $spoken, string $cacheKey): array
    {
        $previous = $turns[array_key_last($turns)];
        $figures = $previous['figures'];
        $business = $previous['business'];

        if (! $this->dailyCap->take()) {
            return $this->busy();
        }

        $primaryModel = (string) config('cagayan.ask.chat_model');

        try {
            [$text] = $this->cited($this->completeWithFallback($this->messages('', $question, $turns, AskQuestionKind::Talk, $spoken, false), null, $primaryModel));
            $text = $this->clean((string) preg_replace('/\**\bMISSING:\**\s*/', '', $text));
        } catch (RequestException $exception) {
            if ($exception->response->status() === 413) {
                return $this->tokenIntensive(null, null, null, [], $figures, $business);
            }

            if ($exception->response->status() === 429) {
                return $this->busy();
            }

            Log::warning('Ask Kita model call failed', ['status' => $exception->response->status()]);
            $text = '';
        } catch (Throwable $exception) {
            Log::warning('Ask Kita model call failed', ['error' => class_basename($exception)]);
            $text = '';
        }

        $given = implode(' ', [$question, ...array_column($turns, 'question'), ...array_column($turns, 'digest')]);

        if ($text === '' || ! $this->numbers->passes($text, $given)) {
            return [...$this->notFound($reading, $turns), 'figures' => $figures, 'business' => $business];
        }

        if ($spoken) {
            $text = $this->clipSpoken($text);
        }

        return $this->remember($cacheKey, new AskAnswer(
            status: AskAnswerStatus::Answered,
            text: $text,
        ), $figures, $business);
    }

    /**
     * @param  list<Turn>  $turns
     * @return Reply
     */
    private function notFound(AskReading $reading, array $turns): array
    {
        if ($reading->townIds !== []) {
            $town = $this->offers->townName($reading->townIds[0]);

            return $this->fixed(AskAnswerStatus::NotFound, $this->vary([
                __('I do not have that for :town yet. I can give :town\'s government Income, Expenses, Net Income, Assets, Liabilities and budget lines by year, and compare it with other towns.', ['town' => $town]),
                __('Kita does not have that for :town yet. Ask for its Income, Expenses or Liabilities by year, or how it compares with other towns.', ['town' => $town]),
                __('That is not something I have for :town yet. I can show its government finances from the COA reports, or compare it with another town.', ['town' => $town]),
            ], $turns));
        }

        return $this->fixed(AskAnswerStatus::NotFound, $this->vary([
            __('I do not have that in Kita yet. You can ask about a town\'s government finances, how towns compare, business industry trends, what businesses residents wish for, or how to use a page.'),
            __('That is outside what Kita knows for now. I can help with a town\'s finances from the COA reports, business trends by industry, and what residents wish for in the Word Cloud.'),
            __('I cannot answer that one yet. Try a town\'s Income or Liabilities, a ranking of towns, business industry trends, or what businesses to start.'),
            __('Kita does not cover that yet. I am best with the finances of Cagayan\'s towns, comparing towns, business trends, and resident wishes.'),
        ], $turns));
    }

    /**
     * Picks a wording by the turn's position, skipping one the previous answer already used, so Kita varies its fixed
     * lines without randomness (testable, and safe to cache).
     *
     * @param  non-empty-list<string>  $wordings
     * @param  list<Turn>  $turns
     */
    private function vary(array $wordings, array $turns): string
    {
        $previous = $turns === [] ? '' : $turns[array_key_last($turns)]['digest'];
        $count = count($wordings);

        for ($step = 0; $step < $count; $step++) {
            $wording = $wordings[(count($turns) + $step) % $count];

            if (! str_contains($previous, Str::limit($wording, 40, ''))) {
                return $wording;
            }
        }

        return $wordings[0];
    }

    /**
     * @param  list<AskOffer>  $offers
     * @return array{answer: AskAnswer, figures: null, business: null}
     */
    private function fixed(AskAnswerStatus $status, string $text, array $offers = []): array
    {
        return ['answer' => new AskAnswer($status, $text, offers: $offers), 'figures' => null, 'business' => null];
    }

    /** @return array{answer: AskAnswer, figures: null, business: null} */
    private function busy(): array
    {
        return $this->fixed(AskAnswerStatus::Busy, __('Kita is busy right now. Try again in a minute.'));
    }

    /**
     * Calls the chosen model and automatically falls back once to the paired model (20b <-> 120b) on HTTP 429 so
     * both Groq free-tier rate-limit buckets are used seamlessly before returning busy.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    private function completeWithFallback(array $messages, ?int $maxTokens, string $primaryModel): string
    {
        try {
            return $this->chat->complete($messages, $maxTokens, $primaryModel);
        } catch (RequestException $exception) {
            $fallback = $primaryModel === (string) config('cagayan.ask.fallback_model')
                ? (string) config('cagayan.ask.chat_model')
                : (string) config('cagayan.ask.fallback_model');

            if ($exception->response->status() !== 429 || $fallback === '' || $fallback === $primaryModel || ! $this->dailyCap->take()) {
                throw $exception;
            }

            Log::info('Ask Kita fell back to alternate model on 429', ['from' => $primaryModel, 'to' => $fallback]);

            return $this->chat->complete($messages, $maxTokens, $fallback);
        }
    }

    /**
     * Honest callback when a request exceeds the safe token ceiling or Groq responds 413: tells the visitor the task
     * is token-intensive while still presenting any verified SQL tables and sources already built.
     *
     * @param  list<AskTable>  $tables
     * @return Reply
     */
    private function tokenIntensive(
        ?AskFinanceContext $finance,
        ?AskBusinessCounts $counts,
        ?AskWishes $wishes,
        array $tables,
        ?AskFigureQuestion $figures,
        ?AskBusinessQuestion $business,
    ): array {
        $text = $tables !== []
            ? __('This task is token-intensive right now, so Kita could not write a summary. The verified table is shown below, or try narrowing the years or town and try again later.')
            : __('This task is too token-intensive right now. Try narrowing the years or town, or try again later.');

        $resolved = $this->sources->resolve([], $finance, $counts, $wishes, $text, $tables);

        return [
            'answer' => new AskAnswer(
                status: AskAnswerStatus::Busy,
                text: $text,
                sources: $resolved['sources'],
                tables: $tables,
                links: $resolved['links'],
            ),
            'figures' => $figures,
            'business' => $business,
        ];
    }

    /** @return Reply */
    private function remember(string $key, AskAnswer $answer, ?AskFigureQuestion $figures, ?AskBusinessQuestion $business): array
    {
        $this->cache->put($key, $answer, $figures, $business);

        return ['answer' => $answer, 'figures' => $figures, 'business' => $business];
    }

    private function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }
}
