<?php

namespace App\Actions;

use App\Enums\FinanceEntryMethod;
use App\Enums\FinanceFigureStatus;
use App\Enums\FinanceUploadStatus;
use App\Models\ActivityLog;
use App\Models\FinanceDocument;
use App\Models\FinanceFigure;
use App\Models\FinanceUpload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes an upload before anyone has reviewed it, so the right file can take its place. The year's document goes too
 * when this upload created it; a repository document is never touched.
 */
final class RemoveFinanceUpload
{
    public function handle(FinanceUpload $upload, int $actorId): void
    {
        DB::transaction(function () use ($upload, $actorId): void {
            $current = FinanceUpload::query()->lockForUpdate()->findOrFail($upload->id);
            $document = $this->document($current, lock: true);
            abort_if(($reason = $this->blocker($current, $document)) !== null, 409, $reason);
            if ($document !== null) {
                FinanceFigure::query()->where('finance_document_id', $document->id)->delete();
                $document->delete();
            }
            $current->delete();
            ActivityLog::record('finance_report_removed', $actorId);
            DB::afterCommit(fn () => Storage::disk('local')->delete($current->path));
        });
    }

    /** Why the upload cannot be removed now, or null when it can. */
    public function refusal(FinanceUpload $upload): ?string
    {
        return $this->blocker($upload, $this->document($upload));
    }

    private function blocker(FinanceUpload $upload, ?FinanceDocument $document): ?string
    {
        if (in_array($upload->status, [FinanceUploadStatus::Queued, FinanceUploadStatus::Running], true) && ! $upload->isStale()) {
            return 'This file is still being read. Remove it once reading ends.';
        }
        if ($document !== null && FinanceFigure::query()->where('finance_document_id', $document->id)
            ->where(fn ($query) => $query->where('status', '!=', FinanceFigureStatus::Pending)
                ->orWhere('entry_method', '!=', FinanceEntryMethod::Parsed))->exists()) {
            return 'Figures from this file have been reviewed, so it cannot be removed.';
        }

        return null;
    }

    /** The year's document this upload created, when no other upload shares its file. */
    private function document(FinanceUpload $upload, bool $lock = false): ?FinanceDocument
    {
        $shared = FinanceUpload::query()->where('sha256', $upload->sha256)->whereKeyNot($upload->id)->exists();

        return $shared ? null : FinanceDocument::query()->uploaded()
            ->where('municipality_id', $upload->municipality_id)->where('fiscal_year', $upload->fiscal_year)
            ->where('kind', $upload->kind)->where('sha256', $upload->sha256)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }
}
