<?php

use App\Actions\RecordParsedFigures;
use App\Enums\FinanceFigureStatus;
use App\Enums\FinanceUploadStatus;
use App\Enums\UserRole;
use App\Jobs\ExtractFinanceUpload;
use App\Models\FinanceDocument;
use App\Models\FinanceFigure;
use App\Models\FinanceLine;
use App\Models\FinanceUpload;
use App\Models\Municipality;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('local');
    $this->town = Municipality::factory()->create(['psgc_code' => '0201529000', 'name' => 'Tuguegarao City']);
    FinanceLine::factory()->create(['code' => 'performance.revenue', 'group' => 'totals', 'source' => 'executive_summary']);
});

function uploadReport(User $user, Municipality $town, string $contents = '%PDF-1.4 report'): TestResponse
{
    return test()->actingAs($user)->post(route('capitol.finances.uploads.store', ['town' => $town->psgc_code, 'year' => 2025]), [
        'kind' => 'executive_summary',
        'file' => UploadedFile::fake()->createWithContent('Tuguegarao-Executive-Summary-2025.pdf', $contents),
    ]);
}

/** What `cli.py upload` prints for one Executive Summary. */
function intakeOutput(string $value = '99846291.10'): string
{
    return json_encode(['type' => 'result', 'result' => ['parser_version' => '1.1.0', 'issues' => [], 'figures' => [[
        'line_code' => 'performance.revenue', 'fiscal_year' => 2025, 'basis' => 'actual', 'value' => $value,
        'source_label' => 'Income', 'location' => 'page 2', 'definition_variant' => null,
        'inputs' => [['location' => 'page 2', 'value' => '69065950.52'], ['location' => 'page 2', 'value' => '30780340.58']],
        'document_kind' => 'executive_summary',
    ]]]], JSON_THROW_ON_ERROR)."\n";
}

function storeUploadFixture(FinanceUpload $upload): void
{
    Storage::disk('local')->put($upload->path, 'report');
    $upload->update(['sha256' => hash('sha256', 'report'), 'size' => strlen('report')]);
}

it('refuses an upload from staff not assigned to the town and keeps no file', function () {
    Queue::fake();
    $staff = User::factory()->create(['role' => UserRole::Staff]);
    $staff->assignedTowns()->attach(Municipality::factory()->create()->id);

    uploadReport($staff, $this->town)->assertForbidden();

    expect(FinanceUpload::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles(FinanceUpload::FOLDER))->toBe([]);
    Queue::assertNothingPushed();
});

it('reads the same file for the same report only once', function () {
    Queue::fake();
    $staff = User::factory()->create(['role' => UserRole::Staff]);
    $staff->assignedTowns()->attach($this->town->id);

    uploadReport($staff, $this->town)->assertRedirect();
    uploadReport($staff, $this->town)->assertRedirect();

    expect(FinanceUpload::query()->count())->toBe(1)
        ->and(FinanceUpload::query()->sole()->path)->toStartWith(FinanceUpload::FOLDER.'/');
    Queue::assertPushed(ExtractFinanceUpload::class, 1);
});

it('polls only the same recent uploads shown in the finance report', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $uploads = FinanceUpload::factory()->for($this->town)->count(6)->sequence(
        fn ($sequence) => ['created_at' => now()->subMinutes($sequence->index)],
    )->create(['status' => FinanceUploadStatus::Done]);
    FinanceUpload::factory()->for($this->town)->create(['fiscal_year' => 2024]);
    FinanceUpload::factory()->create();

    $this->actingAs($admin)
        ->get(route('capitol.finances.show', ['town' => $this->town->psgc_code, 'year' => 2025]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('uploadStatuses')
            ->where('report.uploads', fn ($rows) => $rows->pluck('id')->all() === $uploads->take(5)->pluck('public_id')->all())
            ->reloadOnly('uploadStatuses', fn (Assert $reload) => $reload
                ->missing('report')
                ->where('uploadStatuses', $page->toArray()['props']['report']['uploads'])));
});

it('reads one uploaded report into pending figures the uploader cannot sign off', function () {
    Process::fake(['*' => Process::result(intakeOutput())]);
    $uploader = User::factory()->create(['role' => UserRole::Admin]);
    $upload = FinanceUpload::factory()->for($this->town)->create(['uploaded_by' => $uploader->id]);

    storeUploadFixture($upload);
    (new ExtractFinanceUpload($upload->id))->handle(app(RecordParsedFigures::class));

    $figure = FinanceFigure::query()->sole();
    expect($upload->fresh()->status)->toBe(FinanceUploadStatus::Done)
        ->and($upload->fresh()->figures)->toBe(1)
        ->and($figure->status)->toBe(FinanceFigureStatus::Pending)
        ->and($figure->entered_by)->toBe($uploader->id)
        ->and($figure->value)->toBe('99846291.10')
        ->and($figure->inputs)->toHaveCount(2)
        ->and($figure->document->file)->toBe($upload->path)
        ->and($figure->document->sha256)->toBe($upload->sha256);
    Process::assertRan(fn ($process) => array_slice($process->command, 2, 2) === ['cli.py', 'upload'] && in_array('2025', $process->command, true));

    $this->actingAs($uploader)->post(route('capitol.finances.reviews.store', ['town' => $this->town->psgc_code, 'year' => 2025]), [
        'decision' => 'verified', 'figures' => [$figure->public_id],
    ]);
    expect($figure->fresh()->status)->toBe(FinanceFigureStatus::Pending);
});

it('never overwrites a different report already on record', function () {
    Process::fake(['*' => Process::result(intakeOutput('1.00'))]);
    $document = FinanceDocument::factory()->for($this->town)->create(['fiscal_year' => 2025, 'sha256' => str_repeat('a', 64)]);
    $kept = FinanceFigure::factory()->verified()->for($this->town)->line('performance.revenue', 2025, '99846291.10')
        ->create(['finance_document_id' => $document->id]);
    $upload = FinanceUpload::factory()->for($this->town)->create();

    storeUploadFixture($upload);
    (new ExtractFinanceUpload($upload->id))->handle(app(RecordParsedFigures::class));

    expect($kept->fresh()->value)->toBe('99846291.10')
        ->and($kept->fresh()->status)->toBe(FinanceFigureStatus::Verified)
        ->and($upload->fresh()->issues[0]['severity'])->toBe('error');
});

it('marks a report that cannot be read so its figures are entered by hand', function () {
    $upload = FinanceUpload::factory()->for($this->town)->create();

    (new ExtractFinanceUpload($upload->id))->failed(new RuntimeException('python missing'));

    expect($upload->fresh()->status)->toBe(FinanceUploadStatus::Failed)
        ->and($upload->fresh()->message)->not->toContain('python');
});

it('keeps an uploaded report private even after its figure is signed off', function () {
    $upload = FinanceUpload::factory()->for($this->town)->create();
    Storage::disk('local')->put($upload->path, 'report');
    $document = FinanceDocument::factory()->for($this->town)->create(['fiscal_year' => 2025, 'file' => $upload->path]);
    $figure = FinanceFigure::factory()->verified()->for($this->town)->line('performance.revenue', 2025, '99846291.10')
        ->create(['finance_document_id' => $document->id]);

    $this->get(route('public.finance-sources.show', $figure->public_id))->assertNotFound();
    $this->artisan('metrics:refresh')->assertSuccessful();
    $this->get(route('public.economic-performance'))->assertInertia(fn ($page) => $page
        ->where("performance.catalog.sources.{$figure->public_id}.url", null)
        ->where("performance.catalog.sources.{$figure->public_id}.kind", 'executive_summary'));
});

it('keeps only each input location and amount and never rewrites a signed-off citation', function () {
    Process::fake(['*' => Process::result(intakeOutput())]);
    $document = FinanceDocument::factory()->for($this->town)->create(['fiscal_year' => 2025, 'sha256' => null]);
    $signed = FinanceFigure::factory()->verified()->for($this->town)->line('performance.revenue', 2025, '99846291.10')
        ->create(['finance_document_id' => $document->id, 'location' => 'Reviewed cells', 'inputs' => null]);
    $upload = FinanceUpload::factory()->for($this->town)->create();

    storeUploadFixture($upload);
    (new ExtractFinanceUpload($upload->id))->handle(app(RecordParsedFigures::class));

    expect($signed->fresh()->location)->toBe('Reviewed cells')
        ->and($signed->fresh()->inputs)->toBeNull()
        ->and(FinanceFigure::cleanInputs([['location' => 'A1', 'value' => '1.00', 'path' => 'C:\secret'], ['location' => 'A2']]))
        ->toBe([['location' => 'A1', 'value' => '1.00']]);
});

it('keeps readable figures pending when another section has an error', function () {
    $event = json_decode(intakeOutput(), true, flags: JSON_THROW_ON_ERROR);
    $event['result']['issues'][] = ['severity' => 'error', 'kind' => 'incomplete_row', 'code' => '', 'message' => 'One row could not be read in full.'];
    Process::fake(['*' => Process::result(json_encode($event, JSON_THROW_ON_ERROR)."\n")]);
    $upload = FinanceUpload::factory()->for($this->town)->create();

    storeUploadFixture($upload);
    (new ExtractFinanceUpload($upload->id))->handle(app(RecordParsedFigures::class));

    expect($upload->fresh()->status)->toBe(FinanceUploadStatus::Done);
    expect($upload->fresh()->issues[0]['severity'])->toBe('error');
    $this->assertDatabaseHas('finance_figures', ['line_code' => 'performance.revenue', 'value' => '99846291.10', 'status' => 'pending']);
    Process::assertRan(fn ($process) => in_array('--events', $process->command, true));
});

it('refuses duplicate parser observations before any figure or document is written', function () {
    $event = json_decode(intakeOutput(), true, flags: JSON_THROW_ON_ERROR);
    $event['result']['figures'][] = $event['result']['figures'][0];
    Process::fake(['*' => Process::result(json_encode($event, JSON_THROW_ON_ERROR)."\n")]);
    $upload = FinanceUpload::factory()->for($this->town)->create();

    storeUploadFixture($upload);
    expect(fn () => (new ExtractFinanceUpload($upload->id))->handle(app(RecordParsedFigures::class)))
        ->toThrow(RuntimeException::class, 'duplicate financial observations');

    $this->assertDatabaseCount('finance_figures', 0);
    $this->assertDatabaseCount('finance_documents', 0);
    expect($upload->fresh()->status)->toBe(FinanceUploadStatus::Failed);
    Process::assertRan(fn ($process) => in_array('--events', $process->command, true));
});

/** What `cli.py upload` prints when admission refuses the file. */
function refusedOutput(string $kind, string $message): string
{
    return json_encode(['type' => 'result', 'result' => ['parser_version' => '1.9.0', 'source_sha256' => hash('sha256', 'report'),
        'figures' => [], 'confidence' => 0, 'issues' => [[
            'severity' => 'error', 'kind' => $kind, 'code' => '', 'message' => $message, 'page' => 1, 'fiscalYear' => null,
            'document_kind' => 'executive_summary', 'document_sha256' => hash('sha256', 'report'),
        ]]]], JSON_THROW_ON_ERROR)."\n";
}

it('does not accept the wrong file, so the right file can still become the source', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $message = 'This is the 2024 Executive Summary, not the 2025 report. Upload the report for 2025.';
    Process::fake(['*' => Process::result(refusedOutput('document_year_mismatch', $message))]);
    $wrong = FinanceUpload::factory()->for($this->town)->create(['uploaded_by' => $admin->id]);

    storeUploadFixture($wrong);
    (new ExtractFinanceUpload($wrong->id))->handle(app(RecordParsedFigures::class));

    expect($wrong->fresh()->status)->toBe(FinanceUploadStatus::Failed)
        ->and($wrong->fresh()->message)->toBe($message)
        ->and($wrong->fresh()->progress['errorCode'])->toBe('document_year_mismatch');
    $this->assertDatabaseCount('finance_documents', 0);
    $this->actingAs($admin)->getJson(route('capitol.finances.uploads.show', ['town' => $this->town->psgc_code, 'year' => 2025, 'upload' => $wrong->public_id]))
        ->assertOk()->assertJsonPath('notAccepted', true)->assertJsonPath('progress.confidence', 0);

    Process::fake(['*' => Process::result(intakeOutput())]);
    $right = FinanceUpload::factory()->for($this->town)->create(['uploaded_by' => $admin->id]);
    Storage::disk('local')->put($right->path, 'right report');
    $right->update(['sha256' => hash('sha256', 'right report')]);
    (new ExtractFinanceUpload($right->id))->handle(app(RecordParsedFigures::class));

    expect($right->fresh()->status)->toBe(FinanceUploadStatus::Done)
        ->and(collect($right->fresh()->issues)->pluck('code'))->not->toContain('source_conflict')
        ->and(FinanceDocument::query()->sole()->sha256)->toBe(hash('sha256', 'right report'));
});

it('refuses a file already on record for another municipality without starting the parser', function () {
    Process::fake();
    $aparri = Municipality::factory()->create(['name' => 'Aparri']);
    FinanceDocument::factory()->for($aparri)->create(['fiscal_year' => 2024, 'sha256' => hash('sha256', 'report')]);
    $upload = FinanceUpload::factory()->for($this->town)->create();

    storeUploadFixture($upload);
    (new ExtractFinanceUpload($upload->id))->handle(app(RecordParsedFigures::class));

    expect($upload->fresh()->status)->toBe(FinanceUploadStatus::Failed)
        ->and($upload->fresh()->progress['errorCode'])->toBe('duplicate_document_elsewhere')
        ->and($upload->fresh()->message)->toContain('Aparri 2024');
    Process::assertNothingRan();
    $this->assertDatabaseCount('finance_documents', 1);
});

it('sends the neighbouring reports and other municipalities to the parser, never a rejected figure', function () {
    Process::fake(['*' => Process::result(intakeOutput())]);
    $previous = FinanceDocument::factory()->for($this->town)->create(['fiscal_year' => 2024]);
    FinanceFigure::factory()->verified()->for($this->town)->line('performance.revenue', 2024, '90000000.00')
        ->create(['finance_document_id' => $previous->id]);
    FinanceFigure::factory()->for($this->town)->line('performance.revenue', 2023, '1.00')
        ->create(['finance_document_id' => $previous->id, 'status' => FinanceFigureStatus::Rejected, 'reviewed_on' => '2026-12-17']);
    $aparri = Municipality::factory()->create(['name' => 'Aparri']);
    $other = FinanceDocument::factory()->for($aparri)->create(['fiscal_year' => 2025]);
    FinanceFigure::factory()->for($aparri)->line('performance.revenue', 2025, '55000000.00')->create(['finance_document_id' => $other->id]);
    $upload = FinanceUpload::factory()->for($this->town)->create();

    storeUploadFixture($upload);
    (new ExtractFinanceUpload($upload->id))->handle(app(RecordParsedFigures::class));

    Process::assertRan(function ($process) {
        $sent = json_decode((string) $process->input, true, flags: JSON_THROW_ON_ERROR);

        return array_slice($process->command, -2) === ['--neighbors', '-']
            && $sent['previous']['reportYear'] === 2024
            && collect($sent['previous']['figures'])->pluck('value')->all() === ['90000000.00']
            && $sent['following'] === null
            && $sent['otherGovernments'] === [['town' => 'Aparri', 'line_code' => 'performance.revenue', 'fiscal_year' => 2025, 'value' => '55000000.00']];
    });
});
