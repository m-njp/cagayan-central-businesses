<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AskQuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The conversation lives in the visitor's browser only; it sends back its last turns so a follow-up can be read.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:'.config('cagayan.ask.question_max')],
            'spoken' => ['sometimes', 'boolean'],
            'history' => ['nullable', 'array', 'max:'.config('cagayan.ask.history_turns')],
            'history.*.question' => ['required', 'string', 'max:'.config('cagayan.ask.question_max')],
            'history.*.answer' => ['required', 'string', 'max:'.config('cagayan.ask.answer_max')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'question.required' => __('Type a question.'),
            'question.max' => __('Keep the question under :max characters.'),
        ];
    }

    /** Plain text only: tags and control characters are removed and spaces collapsed before the length rules run. */
    protected function prepareForValidation(): void
    {
        $history = $this->input('history');

        $this->merge(array_filter([
            'question' => is_string($this->input('question')) ? $this->plain($this->input('question')) : null,
            'history' => is_array($history) ? array_map(fn (mixed $turn): mixed => is_array($turn) ? array_map(
                fn (mixed $value): mixed => is_string($value) ? $this->plain($value) : $value,
                $turn,
            ) : $turn, $history) : null,
        ], fn (mixed $value): bool => $value !== null));
    }

    public function question(): string
    {
        return $this->string('question')->toString();
    }

    /** Talk With Kita asks for a short answer meant to be heard. */
    public function spoken(): bool
    {
        return $this->boolean('spoken');
    }

    /** @return list<array{question: string, answer: string}> */
    public function history(): array
    {
        return array_values(array_map(fn (array $turn): array => [
            'question' => (string) $turn['question'],
            'answer' => (string) $turn['answer'],
        ], (array) $this->validated('history', [])));
    }

    private function plain(string $value): string
    {
        $value = (string) preg_replace('/\p{C}/u', ' ', strip_tags($value));

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
