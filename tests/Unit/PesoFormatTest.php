<?php

use App\Services\PesoFormat;

it('writes pesos in words, exact on request, and a loss in accounting parentheses', function () {
    $pesos = app(PesoFormat::class);

    expect($pesos->words('1328465373.12'))->toBe('₱1.33 billion')
        ->and($pesos->words('512400000.00'))->toBe('₱512.4 million')
        ->and($pesos->words('900000000.00'))->toBe('₱900 million')
        ->and($pesos->words('950000.50'))->toBe('₱950,000.50')
        ->and($pesos->exact('1328465373.12'))->toBe('₱1,328,465,373.12')
        ->and($pesos->accounting('-58650000.00'))->toBe('(₱58.65 million)')
        ->and($pesos->accounting('-58650000.00', exact: true))->toBe('(₱58,650,000.00)');
});

it('refuses an amount that is not a decimal string', function () {
    app(PesoFormat::class)->words('1.2e9');
})->throws(InvalidArgumentException::class);
