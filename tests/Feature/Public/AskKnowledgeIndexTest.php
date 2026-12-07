<?php

use App\Data\AskKnowledgeEntry;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessType;
use App\Models\FinanceLine;
use App\Models\Wish;
use App\Services\AskKnowledge;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

const ASK_UPSERT = 'https://vector.test/upsert-data/testing';
const ASK_RANGE = 'https://vector.test/range/testing';
const ASK_DELETE = 'https://vector.test/delete/testing';
const ASK_RESET = 'https://vector.test/reset/testing';

beforeEach(function () {
    config([
        'services.upstash_vector.url' => 'https://vector.test',
        'services.upstash_vector.token' => 'test-token',
        'cagayan.ask.namespace' => 'testing',
    ]);
});

afterEach(function () {
    foreach (File::glob(base_path('storage/framework/testing/ask-*')) as $directory) {
        File::deleteDirectory($directory);
    }
});

/**
 * Points the index at a fresh directory holding one entries file (Windows fixture rule, testing.md).
 *
 * @param  list<array<string, mixed>>  $entries
 */
function askKnowledgeFixture(array $entries): void
{
    $relative = 'storage/framework/testing/ask-'.uniqid();
    File::ensureDirectoryExists(base_path($relative));
    File::put(base_path("{$relative}/site.json"), json_encode(['entries' => $entries], JSON_THROW_ON_ERROR));
    config(['cagayan.ask.knowledge_path' => '../'.$relative]);
}

/** @return list<array<string, mixed>> */
function askUpsertedItems(): array
{
    return Http::recorded(fn (Request $request): bool => $request->url() === ASK_UPSERT)
        ->flatMap(fn (array $pair): array => $pair[0]->data())
        ->values()
        ->all();
}

function askStoredEntry(string $id): AskKnowledgeEntry
{
    return collect(app(AskKnowledge::class)->load()['entries'])->firstOrFail(fn (AskKnowledgeEntry $entry): bool => $entry->id === $id);
}

it('sends each entry as text for Upstash to embed, with the metadata an answer cites', function () {
    Http::preventStrayRequests();
    Http::fake([
        ASK_RANGE => Http::response(['result' => ['nextCursor' => '', 'vectors' => []]]),
        ASK_UPSERT => Http::response(['result' => 'Success']),
    ]);
    askKnowledgeFixture([[
        'id' => 'page-wishes',
        'title' => 'Suggesting a Business',
        'text' => 'One new suggestion every {wish_cooldown_days} days.',
        'asks' => ['How do I suggest a business?'],
        'page' => 'public.wishes.index',
    ]]);

    $this->artisan('ask:index')->assertSuccessful();

    $item = collect(askUpsertedItems())->firstWhere('id', 'page-wishes');
    $cooldown = config('cagayan.wishes.cooldown_days');
    expect($item['data'])->toBe("Suggesting a Business\nOne new suggestion every {$cooldown} days.\nQuestions: How do I suggest a business?")
        ->and($item['metadata'])->toBe([
            'title' => 'Suggesting a Business',
            'text' => "One new suggestion every {$cooldown} days.",
            'page' => 'public.wishes.index',
            'source_url' => null,
            'topic' => 'using-kita',
            'hash' => askStoredEntry('page-wishes')->hash(),
        ]);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-token'));
});

it('sends only changed entries and removes entries that no longer exist', function () {
    askKnowledgeFixture([
        ['id' => 'kept', 'title' => 'Kept', 'text' => 'Unchanged text.', 'page' => 'home'],
        ['id' => 'edited', 'title' => 'Edited', 'text' => 'New text.', 'page' => 'home'],
    ]);
    Http::preventStrayRequests();
    Http::fake([
        ASK_RANGE => Http::response(['result' => ['nextCursor' => '', 'vectors' => [
            ['id' => 'kept', 'metadata' => ['hash' => askStoredEntry('kept')->hash()]],
            ['id' => 'edited', 'metadata' => ['hash' => 'old-hash']],
            ['id' => 'removed', 'metadata' => ['hash' => 'any']],
        ]]]),
        ASK_UPSERT => Http::response(['result' => 'Success']),
        ASK_DELETE => Http::response(['result' => ['deleted' => 1]]),
    ]);

    $this->artisan('ask:index')->expectsOutputToContain('1 removed')->assertSuccessful();

    expect(collect(askUpsertedItems())->pluck('id'))->toContain('edited')->not->toContain('kept');
    Http::assertSent(fn (Request $request): bool => $request->url() === ASK_DELETE && $request->data() === ['ids' => ['removed']]);
});

it('makes no change when nothing was edited since the last run', function () {
    askKnowledgeFixture([['id' => 'kept', 'title' => 'Kept', 'text' => 'Unchanged text.', 'page' => 'home']]);
    $stored = collect(app(AskKnowledge::class)->load()['entries'])
        ->map(fn (AskKnowledgeEntry $entry): array => ['id' => $entry->id, 'metadata' => ['hash' => $entry->hash()]])
        ->all();
    Http::preventStrayRequests();
    Http::fake([ASK_RANGE => Http::response(['result' => ['nextCursor' => '', 'vectors' => $stored]])]);

    $this->artisan('ask:index')->expectsOutputToContain('0 indexed')->assertSuccessful();

    Http::assertSentCount(1);
});

it('leaves out an outside requirement until a team member has checked its official source', function () {
    Http::preventStrayRequests();
    Http::fake([
        ASK_RANGE => Http::response(['result' => ['nextCursor' => '', 'vectors' => []]]),
        ASK_UPSERT => Http::response(['result' => 'Success']),
    ]);
    askKnowledgeFixture([
        ['id' => 'permit-unchecked', 'title' => 'Mayor Permit', 'text' => 'Bring a barangay clearance.', 'source_url' => 'https://tuguegaraocity.gov.ph'],
        ['id' => 'permit-checked', 'title' => 'Mayor Permit', 'text' => 'Bring a barangay clearance.', 'source_url' => 'https://tuguegaraocity.gov.ph', 'verified_on' => '2026-12-06', 'verified_by' => 'Team Member'],
        ['id' => 'wrong-page', 'title' => 'Old Page', 'text' => 'Removed page.', 'page' => 'public.removed'],
    ]);

    $this->artisan('ask:index')
        ->expectsOutputToContain('Skipped permit-unchecked: no page and no verified_on')
        ->expectsOutputToContain('Skipped wrong-page: unknown page route public.removed')
        ->assertSuccessful();

    expect(collect(askUpsertedItems())->pluck('id'))->toContain('permit-checked')
        ->not->toContain('permit-unchecked')
        ->not->toContain('wrong-page');
});

it('fails without Upstash keys and sends nothing', function () {
    Http::preventStrayRequests();
    config(['services.upstash_vector.token' => null]);

    $this->artisan('ask:index')
        ->expectsOutputToContain('Set UPSTASH_VECTOR_REST_URL and UPSTASH_VECTOR_REST_TOKEN')
        ->assertFailed();

    Http::assertNothingSent();
});

it('never sends business records or wish reasons to Upstash', function () {
    Business::factory()->create(['business_name' => 'Sentinel Bakery', 'owner_name' => 'Sentinel Owner']);
    Wish::factory()->create(['reason' => 'Sentinel reason']);
    Http::preventStrayRequests();
    Http::fake([
        ASK_RANGE => Http::response(['result' => ['nextCursor' => '', 'vectors' => []]]),
        ASK_UPSERT => Http::response(['result' => 'Success']),
    ]);

    $this->artisan('ask:index')->assertSuccessful();

    Http::recorded()->each(fn (array $pair) => expect($pair[0]->body())->not->toContain('Sentinel'));
});

it('wipes the namespace and sends every entry again, with finance lines and Business Categories built from the database', function () {
    askKnowledgeFixture([['id' => 'kept', 'title' => 'Kept', 'text' => 'Unchanged text.', 'page' => 'home']]);
    FinanceLine::factory()->create(['code' => 'position.liabilities', 'label' => 'Liabilities', 'group' => 'position', 'displayed' => true]);
    $retail = BusinessCategory::factory()->create(['code' => 'retail', 'name' => 'Retail']);
    $shop = BusinessType::factory()->for($retail, 'category')->create(['name' => 'Shop']);
    Business::factory()->ofType($shop)->create(['business_name' => 'Sentinel Bakery', 'owner_name' => 'Sentinel Owner']);
    Http::preventStrayRequests();
    Http::fake([
        ASK_RESET => Http::response(['result' => 'Success']),
        ASK_UPSERT => Http::response(['result' => 'Success']),
    ]);

    $this->artisan('ask:index --fresh')->assertSuccessful();

    $items = collect(askUpsertedItems())->keyBy('id');
    expect(Http::recorded()->first()[0]->url())->toBe(ASK_RESET)
        ->and($items->keys()->all())->toContain('kept', 'line-position-liabilities', 'coverage-governments', 'category-retail')
        ->and($items['line-position-liabilities']['data'])->toStartWith("Government Finances > Financial Condition > Liabilities\n")
        ->and($items['category-retail']['metadata']['topic'])->toBe('business-categories')
        ->and($items['category-retail']['data'])->toContain('Shop');
    Http::recorded()->each(fn (array $pair) => expect($pair[0]->body())->not->toContain('Sentinel'));
});

it('loads every shipped entry with a known page and every braced word filled', function () {
    ['entries' => $entries, 'skipped' => $skipped] = app(AskKnowledge::class)->load();

    // Start a business pointers wait for a team member to verify their source (.claude/rules/content.md); nothing else
    // may be skipped.
    $unexpected = collect($skipped)->reject(fn (string $reason, string $id): bool => str_starts_with($id, 'start-business-')
        && in_array($reason, ['no page and no verified_on', 'no page and no verified_by'], true));

    expect($unexpected->all())->toBe([])
        ->and($entries)->not->toBeEmpty()
        ->and(collect($entries)->filter(fn (AskKnowledgeEntry $entry): bool => str_contains($entry->text, '{'))->pluck('id')->all())->toBe([]);
});
