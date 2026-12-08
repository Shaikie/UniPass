<?php

use App\Domain\Seating\HoldSeat;

it('exposes assigned seating as a dedicated domain service', function () {
    expect(new HoldSeat())->toBeInstanceOf(HoldSeat::class);
});
