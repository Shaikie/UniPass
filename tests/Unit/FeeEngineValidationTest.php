<?php

use App\Domain\Fees\FeeEngine;

it('rejects negative money and basis points', function () {
    $engine = new FeeEngine();
    expect(fn () => $engine->commission(-1, 500))->toThrow(InvalidArgumentException::class);
    expect(fn () => $engine->commission(100, -1))->toThrow(InvalidArgumentException::class);
});
