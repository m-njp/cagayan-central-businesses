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
     * The conversation lives in the visitor's browser as a token the server sealed (AskThread); it is sent back so a
     * follow-up can be read, and the server ignores one it cannot open.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:'.config('cagayan.ask.question_max')],
            'spoken' => ['sometimes', 'boolean'],
            'thread' => ['nullable', 'string', 'max:'.config('cagayan.ask.thread_max')],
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
        if (is_string($this->input('question'))) {
            $this->merge(['question' => $this->plain($this->input('question'))]);
        }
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

    public function thread(): ?string
    {
        $thread = $this->validated('thread');

        return is_string($thread) ? $thread : null;
    }

    private function plain(string $value): string
    {
        $value = (string) preg_replace('/\p{C}/u', ' ', strip_tags($value));

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
