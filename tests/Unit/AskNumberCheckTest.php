<?php

use App\Data\AskVerificationFacts;
use App\Services\AskNumberCheck;

/** The model was given Income of ₱1,328,465,373.12 in FY2023 and ₱1,465,000,000.00 in FY2024. */
const ASK_GIVEN = 'Tuguegarao City|Income|FY2023|₱1.33 billion; FY2024|₱1.47 billion; exact 1328465373.12 and 1465000000.00';

it('passes a number the model was given, in words, short or exact form', function (string $answer) {
    expect(app(AskNumberCheck::class)->passes($answer, ASK_GIVEN))->toBeTrue();
})->with([
    'words' => 'Income was ₱1.47 billion in FY2024.',
    'short' => 'Income was ₱1.47B.',
    'exact' => 'Income was ₱1,465,000,000.00.',
]);

it('passes the change, percent change, sum and average the model worked out from a figure it states', function (string $answer) {
    // 1,465,000,000.00 - 1,328,465,373.12 = 136,534,626.88; / 1,328,465,373.12 x 100 = 10.28%;
    // sum 2,793,465,373.12; average 1,396,732,686.56.
    expect(app(AskNumberCheck::class)->passes($answer, ASK_GIVEN))->toBeTrue();
})->with([
    'change' => 'It rose ₱136.5 million to ₱1.47 billion.',
    'percent change' => 'It rose 10.3% to ₱1.47 billion.',
    'sum' => 'With ₱1.33 billion the year before, that is ₱2.79 billion.',
    'average' => 'From ₱1.33 billion to ₱1.47 billion, the average was ₱1.4 billion a year.',
]);

it('fails a number that is neither given nor worked out from a figure the answer states', function (string $answer, string $unverified) {
    expect(app(AskNumberCheck::class)->unverified($answer, ASK_GIVEN))->toBe($unverified);
})->with([
    'invented percent' => ['Income grew 12.4% from FY2023 to FY2024.', '12.4%'],
    'invented amount' => ['Income was ₱1.9 billion.', '1.9 billion'],
    // 2024 / 2023 = 100.05%: years are never operands.
    'percent from years' => ['Income grew 100.0%.', '100.0%'],
    // 1.47 billion - 1.33 billion is 0.14 billion, but the answer names neither, so a coincidence cannot vouch for it.
    'unanchored difference' => ['Income rose ₱136.5 million.', '136.5 million'],
]);

it('allows for the rounding of the figures a number was worked out from', function () {
    // Given ₱1.32 billion (1.315 to 1.325 billion) and ₱560.04 million, the gap is 754.96 to 764.96 million.
    $given = 'Tuguegarao City|Liabilities|₱1.32 billion; Lal-Lo|Liabilities|₱560.04 million';

    expect(app(AskNumberCheck::class)->passes('Tuguegarao owed ₱761.96 million more than Lal-Lo\'s ₱560.04 million.', $given))->toBeTrue()
        ->and(app(AskNumberCheck::class)->passes('Tuguegarao owed ₱1.00 billion more than Lal-Lo\'s ₱560.04 million.', $given))->toBeFalse()
        ->and(app(AskNumberCheck::class)->passes('Ang kita ay ₱1.32 bilyon.', $given))->toBeTrue();
});

it('verifies multi-year totals, averages and town counts using structured series even with interleaved deltas and ranks', function () {
    $given = implode("\n", [
        'Tuguegarao City|Income|FY2022|₱1.00 billion|up ₱50 million (5.3%)|rank 1 of 29',
        'Tuguegarao City|Income|FY2023|₱1.20 billion|up ₱200 million (20.0%)|rank 1 of 29',
        'Tuguegarao City|Income|FY2024|₱1.40 billion|up ₱200 million (16.7%)|rank 1 of 29',
    ]);
    $facts = new AskVerificationFacts(
        series: [[1_000_000_000.0, 1_200_000_000.0, 1_400_000_000.0]],
        amounts: [1_000_000_000.0, 1_200_000_000.0, 1_400_000_000.0],
        validCounts: [29, 14],
    );

    expect(app(AskNumberCheck::class)->passes('Across 29 reporting towns, 14 towns grew, and Tuguegarao City totaled ₱3.60 billion (averaging ₱1.20 billion a year).', $given, $facts))->toBeTrue()
        ->and(app(AskNumberCheck::class)->passes('Tuguegarao City totaled ₱5.50 billion across those years.', $given, $facts))->toBeFalse();
});
