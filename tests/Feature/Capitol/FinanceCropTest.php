<?php

use App\Enums\UserRole;
use App\Models\FinanceDocument;
use App\Models\FinanceFigure;
use App\Models\Municipality;
use App\Models\User;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Storage::disk('local')->put('finance-uploads/abulug-2025.pdf', 'report');
    $this->town = Municipality::factory()->create(['psgc_code' => '0201501000', 'name' => 'Abulug']);
    $this->other = Municipality::factory()->create(['psgc_code' => '0201502000', 'name' => 'Alcala']);
    $document = FinanceDocument::factory()->for($this->town)->create([
        'fiscal_year' => 2025, 'file' => 'finance-uploads/abulug-2025.pdf', 'sha256' => str_repeat('a', 64),
    ]);
    $this->figure = FinanceFigure::factory()->for($this->town)->line('performance.revenue', 2025, '100.00')
        ->create(['finance_document_id' => $document->id, 'location' => 'page 2']);
    FinanceFigure::factory()->for($this->town)->line('performance.revenue', 2024, '90.00')
        ->create(['finance_document_id' => $document->id, 'location' => 'page 2']);
});

/** A crop command that draws the image, or draws nothing as the parser does for a row it cannot tie to one band. */
function fakeCrop(bool $draws = true): void
{
    Process::fake(function (PendingProcess $process) use ($draws) {
        $command = $process->command;
        if ($draws) {
            file_put_contents($command[array_search('--out', $command, true) + 1], 'png');
        }

        return Process::result(exitCode: $draws ? 0 : 1);
    });
}

function cropUrl(FinanceFigure $figure, ?Municipality $town = null, int $year = 2025): string
{
    return route('capitol.finances.figures.crop', ['town' => ($town ?? test()->town)->psgc_code, 'year' => $year, 'figure' => $figure->public_id]);
}

it('draws the printed row once from the report page and keeps it', function () {
    fakeCrop();
    $admin = User::factory()->create();

    $this->actingAs($admin)->get(cropUrl($this->figure))->assertOk();
    $this->get(cropUrl($this->figure))->assertOk();

    Process::assertRanTimes(function (PendingProcess $process) {
        $command = implode(' ', $process->command);

        return str_contains($command, 'cli.py crop')
            && str_contains($command, '--page 2 --report-year 2025 --fiscal-year 2025 --line performance.revenue --amount 100.00 --pair 90.00')
            && str_contains($command, '--sha256 '.str_repeat('a', 64));
    }, 1);
});

it('answers not found when the amount is not tied to one printed row', function () {
    fakeCrop(draws: false);

    $this->actingAs(User::factory()->create())->get(cropUrl($this->figure))->assertNotFound();
});

it('opens a crop only for someone who may open the report, and only for its own figures', function () {
    fakeCrop();
    $assigned = User::factory()->create(['role' => UserRole::Staff]);
    $assigned->assignedTowns()->attach($this->town->id);
    $elsewhere = User::factory()->create(['role' => UserRole::Staff]);
    $elsewhere->assignedTowns()->attach($this->other->id);

    $this->actingAs($assigned)->get(cropUrl($this->figure))->assertOk();
    $this->actingAs($elsewhere)->get(cropUrl($this->figure))->assertForbidden();
    $this->actingAs($elsewhere)->get(cropUrl($this->figure, $this->other))->assertForbidden();
    $this->actingAs($assigned)->get(cropUrl($this->figure, year: 2024))->assertForbidden();
});
