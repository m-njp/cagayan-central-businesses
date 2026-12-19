<?php

use App\Actions\RemoveFinanceUpload;
use App\Enums\FinanceFigureStatus;
use App\Enums\FinanceUploadStatus;
use App\Enums\UserRole;
use App\Models\FinanceDocument;
use App\Models\FinanceFigure;
use App\Models\FinanceLine;
use App\Models\FinanceUpload;
use App\Models\Municipality;
use App\Models\User;
use App\Queries\FinanceUploadQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Storage::fake('local');
    $this->town = Municipality::factory()->create(['psgc_code' => '0201529000', 'name' => 'Tuguegarao City']);
    FinanceLine::factory()->create(['code' => 'performance.revenue', 'group' => 'totals', 'source' => 'executive_summary']);
    $this->staff = User::factory()->create(['role' => UserRole::Staff]);
    $this->staff->assignedTowns()->attach($this->town->id);
});

function readUpload(Municipality $town, FinanceFigureStatus $status = FinanceFigureStatus::Pending): FinanceUpload
{
    $upload = FinanceUpload::factory()->for($town)->create(['status' => FinanceUploadStatus::Done]);
    Storage::disk('local')->put($upload->path, 'report');
    $document = FinanceDocument::factory()->for($town)->create(['fiscal_year' => 2025, 'file' => $upload->path, 'sha256' => $upload->sha256]);
    FinanceFigure::factory()->for($town)->line('performance.revenue', 2025, '99846291.10')
        ->create(['finance_document_id' => $document->id, 'status' => $status, 'verification' => $status === FinanceFigureStatus::Verified ? 'person' : null,
            'reviewed_on' => $status === FinanceFigureStatus::Pending ? null : '2026-12-17']);

    return $upload;
}

function removeUpload(User $user, FinanceUpload $upload): TestResponse
{
    return test()->actingAs($user)->delete(route('capitol.finances.uploads.destroy', [
        'town' => $upload->municipality->psgc_code, 'year' => $upload->fiscal_year, 'upload' => $upload->public_id,
    ]));
}

it('removes an unreviewed upload with its document, pending figures and file, and logs it', function () {
    $upload = readUpload($this->town);

    removeUpload($this->staff, $upload)->assertRedirect(route('capitol.finances.show', ['town' => '0201529000', 'year' => 2025]));

    $this->assertModelMissing($upload);
    $this->assertDatabaseCount('finance_documents', 0);
    $this->assertDatabaseCount('finance_figures', 0);
    expect(Storage::disk('local')->exists($upload->path))->toBeFalse();
    $this->assertDatabaseHas('activity_logs', ['event' => 'finance_report_removed', 'actor_id' => $this->staff->id]);
});

it('keeps an upload once any of its figures is reviewed', function () {
    $upload = readUpload($this->town, FinanceFigureStatus::Verified);

    removeUpload($this->staff, $upload)->assertStatus(409);

    $this->assertModelExists($upload);
    $this->assertDatabaseCount('finance_figures', 1);
    expect(Storage::disk('local')->exists($upload->path))->toBeTrue();
});

it('never removes a repository document, only the upload attempt', function () {
    $upload = FinanceUpload::factory()->for($this->town)->create(['status' => FinanceUploadStatus::Done]);
    $repository = FinanceDocument::factory()->for($this->town)->create([
        'fiscal_year' => 2025, 'file' => 'executive-summaries/2025/Tuguegarao-City/report.pdf', 'sha256' => $upload->sha256,
    ]);
    FinanceFigure::factory()->for($this->town)->line('performance.revenue', 2025, '1.00')->create(['finance_document_id' => $repository->id]);

    removeUpload($this->staff, $upload)->assertRedirect();

    $this->assertModelMissing($upload);
    $this->assertModelExists($repository);
    $this->assertDatabaseCount('finance_figures', 1);
});

it('removes the document even when another municipality refused the same file', function () {
    $upload = readUpload($this->town);
    FinanceUpload::factory()->for(Municipality::factory()->create())->create([
        'sha256' => $upload->sha256, 'status' => FinanceUploadStatus::Failed,
        'progress' => ['errorCode' => 'duplicate_document_elsewhere', 'stage' => 'failed'],
    ]);

    removeUpload($this->staff, $upload)->assertRedirect();

    $this->assertModelMissing($upload);
    $this->assertDatabaseCount('finance_documents', 0);
    $this->assertDatabaseCount('finance_figures', 0);
});

it('refuses while the file is still being read', function () {
    $upload = FinanceUpload::factory()->for($this->town)->create(['status' => FinanceUploadStatus::Running]);

    removeUpload($this->staff, $upload)->assertStatus(409);

    $this->assertModelExists($upload);
});

it('refuses staff of another municipality', function () {
    $upload = readUpload($this->town);
    $other = User::factory()->create(['role' => UserRole::Staff]);
    $other->assignedTowns()->attach(Municipality::factory()->create()->id);

    removeUpload($other, $upload)->assertForbidden();

    $this->assertModelExists($upload);
});

it('deletes the file only after the removal is committed', function () {
    $upload = readUpload($this->town);

    expect(fn () => DB::transaction(function () use ($upload) {
        app(RemoveFinanceUpload::class)->handle($upload, $this->staff->id);
        throw new RuntimeException('rolled back');
    }))->toThrow(RuntimeException::class);

    $this->assertModelExists($upload);
    expect(Storage::disk('local')->exists($upload->path))->toBeTrue();
});

it('marks only unreviewed rows as removable and a refused file as Not Accepted', function () {
    $open = readUpload($this->town);
    $refused = FinanceUpload::factory()->for($this->town)->create(['status' => FinanceUploadStatus::Failed,
        'progress' => ['errorCode' => 'not_coa_report', 'stage' => 'failed']]);

    $rows = collect(app(FinanceUploadQuery::class)->listing($this->town, 2025))->keyBy('id');

    expect($rows[$open->public_id]->removable)->toBeTrue()
        ->and($rows[$refused->public_id]->removable)->toBeTrue()
        ->and($rows[$refused->public_id]->statusLabel)->toBe('Not Accepted');
    FinanceFigure::query()->update(['status' => FinanceFigureStatus::Verified, 'verification' => 'person', 'reviewed_on' => '2026-12-17']);
    expect(collect(app(FinanceUploadQuery::class)->listing($this->town, 2025))->keyBy('id')[$open->public_id]->removable)->toBeFalse();
});
