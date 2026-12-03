<?php

namespace App\Http\Requests;

use App\Models\Municipality;
use App\Services\FinanceYears;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ReportDifferencesPrintoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('capitol') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:'.config('cagayan.finances.first_year').','.app(FinanceYears::class)->reportLastYear()],
            'town' => ['nullable', 'string', 'regex:/^\d{10}$/', Rule::exists('municipalities', 'psgc_code')],
            // Extraction Limits are the parser's own and stay on screen only (owner, 26-12-03).
            'families' => ['required', 'array', 'min:1'],
            'families.*' => ['string', 'distinct', Rule::in(['report', 'between_reports'])],
        ];
    }

    public function town(): ?Municipality
    {
        return $this->filled('town') ? Municipality::query()->where('psgc_code', $this->string('town'))->firstOrFail() : null;
    }

    /** @return list<string> */
    public function families(): array
    {
        return array_values(array_intersect(['report', 'between_reports'], (array) $this->validated('families')));
    }
}
