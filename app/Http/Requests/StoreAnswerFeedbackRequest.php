<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\IdentifiesWishSubmitter;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreAnswerFeedbackRequest extends FormRequest
{
    use IdentifiesWishSubmitter;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:'.config('cagayan.ask.question_max')],
            'answer' => ['required', 'string', 'max:'.config('cagayan.ask.answer_max')],
            'status' => ['required', 'in:answered,not_found'],
            'helpful' => ['required', 'boolean'],
            'note' => [
                'nullable',
                'string',
                'max:'.config('cagayan.ask.feedback_note_max'),
                'not_regex:/(https?:\/\/|www\.)/i',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'note.max' => __('Keep the note under :max characters.'),
            'note.not_regex' => __('Remove links from the note.'),
        ];
    }

    /** Plain text only: tags and control characters are removed and spaces collapsed before the length rules run. */
    protected function prepareForValidation(): void
    {
        $clean = [];

        foreach (['question', 'answer', 'note'] as $field) {
            if (is_string($this->input($field))) {
                $value = (string) preg_replace('/(?!\n)\p{C}/u', '', strip_tags($this->input($field)));
                $clean[$field] = trim((string) preg_replace('/[^\S\n]+/u', ' ', $value));
            }
        }

        $this->merge($clean);
    }

    public function note(): ?string
    {
        $note = $this->string('note')->toString();

        return $note === '' ? null : $note;
    }
}
