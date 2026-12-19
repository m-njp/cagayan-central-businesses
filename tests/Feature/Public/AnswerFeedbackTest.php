<?php

use App\Enums\UserRole;
use App\Http\Requests\StoreAnswerFeedbackRequest;
use App\Models\AnswerFeedback;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function feedbackVote(array $overrides = []): array
{
    return [
        'question' => 'How is Tuguegarao doing?',
        'answer' => 'Kita does not rate towns.',
        'status' => 'answered',
        'helpful' => false,
        'note' => 'It did not say why income dropped.',
        ...$overrides,
    ];
}

it('stores a vote with the anonymous browser hash and no network address', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->withCredentials()
        ->withCookie(StoreAnswerFeedbackRequest::SUBMITTER_COOKIE, 'browser-token')
        ->postJson(route('public.answer-feedback.store'), feedbackVote())
        ->assertNoContent();

    $stored = AnswerFeedback::query()->sole();
    expect($stored->only(['question', 'helpful', 'note', 'visitor_hash']))->toBe([
        'question' => 'How is Tuguegarao doing?',
        'helpful' => false,
        'note' => 'It did not say why income dropped.',
        'visitor_hash' => hash('sha256', 'browser-token'),
    ])->and(json_encode($stored->getAttributes()))->not->toContain('203.0.113.9');
});

it('rejects a vote on a reply that is not an answer, and a note with a link', function () {
    $this->postJson(route('public.answer-feedback.store'), feedbackVote(['status' => 'refused']))->assertJsonValidationErrors('status');
    $this->postJson(route('public.answer-feedback.store'), feedbackVote(['note' => 'see https://spam.example']))->assertJsonValidationErrors('note');
    $this->postJson(route('public.answer-feedback.store'), feedbackVote(['note' => str_repeat('a', (int) config('cagayan.ask.feedback_note_max') + 1)]))->assertJsonValidationErrors('note');

    expect(AnswerFeedback::query()->count())->toBe(0);
});

it('limits how often one visitor can vote', function () {
    $allowed = (int) config('cagayan.ask.feedback_per_minute');

    foreach (range(1, $allowed) as $vote) {
        $this->postJson(route('public.answer-feedback.store'), feedbackVote())->assertNoContent();
    }

    $this->postJson(route('public.answer-feedback.store'), feedbackVote())->assertTooManyRequests();
});

it('shows the log to Admins newest first, filtered by rating, without the visitor hash', function () {
    AnswerFeedback::factory()->create(['question' => 'Older helpful', 'created_at' => now()->subDay()]);
    AnswerFeedback::factory()->notHelpful('Wrong year')->create(['question' => 'Newer not helpful', 'visitor_hash' => 'HASH-SENTINEL']);

    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))
        ->get(route('capitol.answer-feedback.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('capitol/answer-feedback/index')
            ->where('table.rows.0.question', 'Newer not helpful')
            ->where('table.rows.0.rating', 'Not Helpful')
            ->where('table.rows.0.note', 'Wrong year')
            ->where('table.rows.1.question', 'Older helpful')
            ->missing('table.rows.0.visitor_hash'))
        ->assertDontSee('HASH-SENTINEL');

    $this->get(route('capitol.answer-feedback.index', ['rating' => 'helpful']))
        ->assertInertia(fn (Assert $page) => $page->has('table.rows', 1)->where('table.rows.0.question', 'Older helpful'));
});

it('keeps the log from Staff and from visitors who are not signed in, who see no page there', function () {
    $this->get(route('capitol.answer-feedback.index'))->assertNotFound();

    $this->actingAs(User::factory()->create(['role' => UserRole::Staff]))
        ->get(route('capitol.answer-feedback.index'))
        ->assertForbidden();
});

it('gives public pages the Ask Kita limits, or nothing when it is off', function () {
    config(['cagayan.ask.enabled' => true]);

    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
        ->where('askKita.questionMax', config('cagayan.ask.question_max'))
        ->where('askKita.noteMax', config('cagayan.ask.feedback_note_max'))
        ->where('askKita.recordMaxSeconds', config('cagayan.ask.record_max_seconds'))
        ->where('askKita.silenceSeconds', config('cagayan.ask.silence_seconds')));

    config(['cagayan.ask.enabled' => false]);

    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page->where('askKita', null));
});
