<?php
use App\Domain\Fees\FeeEngine;

it('calculates basis point fees using half-up rounding', function () {
    $engine = new FeeEngine();
    expect($engine->commission(10001, 500))->toBe(500)
        ->and($engine->commission(1, 0))->toBe(0)
        ->and($engine->commission(100, 100, 25))->toBe(25);
});
