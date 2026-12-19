<?php

namespace Database\Factories;

use App\Models\AnswerFeedback;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AnswerFeedback>
 */
class AnswerFeedbackFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'question' => 'How is Tuguegarao doing?',
            'answer' => 'Kita does not rate towns. Tuguegarao City government Income was ₱1.68B in FY2025.',
            'status' => 'answered',
            'helpful' => true,
            'note' => null,
            'visitor_hash' => hash('sha256', fake()->unique()->uuid()),
        ];
    }

    public function notHelpful(?string $note = null): static
    {
        return $this->state(fn () => ['helpful' => false, 'note' => $note]);
    }
}
