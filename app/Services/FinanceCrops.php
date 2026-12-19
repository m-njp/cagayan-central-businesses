<?php

namespace App\Services;

use App\Models\FinanceDocument;
use App\Models\FinanceFigure;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/** The printed row behind a parsed figure, drawn once by tools/coa (`cli.py crop`) and kept on the local disk. */
final class FinanceCrops
{
    /** Bumped when the drawing changes, so kept images are drawn again. */
    private const int VERSION = 1;

    private const string FOLDER = 'finance-crops';

    /** The PNG's path, or null when the figure has no page or source, or its amount is not tied to one printed row. */
    public function path(FinanceFigure $figure): ?string
    {
        $document = $figure->document;
        $page = preg_match('/^page (\d+)$/', (string) $figure->location, $match) === 1 ? (int) $match[1] : null;
        $source = $document === null ? null : $this->source($document);
        if ($document === null || $document->sha256 === null || $page === null || $source === null) {
            return null;
        }
        $pair = FinanceFigure::query()->where('finance_document_id', $document->id)->where('line_code', $figure->line_code)
            ->where('basis', $figure->basis)->where('fiscal_year', '!=', $figure->fiscal_year)->value('value');
        $disk = Storage::disk('local');
        $name = self::FOLDER.'/'.hash('sha256', implode('|', [
            self::VERSION, $document->sha256, $page, $figure->line_code, $figure->fiscal_year, $figure->value, $pair,
        ])).'.png';
        if ($disk->exists($name)) {
            return $disk->path($name);
        }
        $disk->makeDirectory(self::FOLDER);
        $drawn = Process::path(base_path('tools/coa'))->env(['PYTHONIOENCODING' => 'utf-8'])
            ->timeout((int) config('cagayan.finances.crops.timeout_seconds'))
            ->run([
                (string) config('cagayan.finances.uploads.python'), 'cli.py', 'crop', $source, '--page', (string) $page,
                '--report-year', (string) $document->fiscal_year, '--fiscal-year', (string) $figure->fiscal_year,
                '--line', $figure->line_code, '--amount', (string) $figure->value,
                ...($pair === null ? [] : ['--pair', (string) $pair]),
                '--sha256', $document->sha256, '--out', $disk->path($name),
            ]);

        return $drawn->successful() && is_file($disk->path($name)) ? $disk->path($name) : null;
    }

    private function source(FinanceDocument $document): ?string
    {
        $public = $document->publicSourceFile();
        if ($public === null) {
            return $document->file === null ? null : Storage::disk('local')->path($document->file);
        }
        $root = realpath(base_path('data/towns'));
        $path = $root === false ? false : realpath("$root/$public");

        return $path !== false && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path) ? $path : null;
    }
}
