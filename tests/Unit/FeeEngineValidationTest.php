<?php

use App\Domain\Fees\FeeEngine;

it('rejects negative money and basis points', function () {
    $engine = new FeeEngine;
    expect(fn () => $engine->commission(-1, 500))->toThrow(InvalidArgumentException::class);
    expect(fn () => $engine->commission(100, -1))->toThrow(InvalidArgumentException::class);
});

it('rejects an invalid minimum and monetary overflow before multiplying', function () {
    $engine = new FeeEngine;
    expect(fn () => $engine->commission(100, 500, -1))->toThrow(InvalidArgumentException::class);
    expect(fn () => $engine->commission(PHP_INT_MAX, 2))->toThrow(OverflowException::class);
    expect($engine->commission(750, 500))->toBe(38);
});
