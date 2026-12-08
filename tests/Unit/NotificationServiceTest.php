<?php

use App\Domain\Notifications\NotifyUser;

it('rejects unsupported notification channels before persistence', function () {
    expect(fn () => (new NotifyUser())->setPreference(1, 'carrier-pigeon', true))->toThrow(InvalidArgumentException::class);
});
