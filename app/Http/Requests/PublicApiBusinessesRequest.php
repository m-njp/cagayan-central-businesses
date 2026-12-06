<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PublicApiBusinessesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'town' => ['nullable', 'string', 'regex:/^\d{10}$/'],
            'barangay' => ['nullable', 'string', 'regex:/^\d{10}$/'],
            'category' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'cursor' => ['nullable', 'string', 'max:512'],
        ];
    }

    /** @return array{town: ?string, barangay: ?string, category: ?string} */
    public function filters(): array
    {
        return [
            'town' => $this->validated('town'),
            'barangay' => $this->validated('barangay'),
            'category' => $this->validated('category'),
        ];
    }
}
