<?php

use App\Domain\Organizations\TenantContext;

it('fails closed without a tenant', function () {
    expect(fn () => (new TenantContext)->id())->toThrow(LogicException::class);
});
it('clears tenant context', function () {
    $context = new TenantContext;
    $context->activate(2);
    expect($context->id())->toBe(2);
    $context->clear();
    expect(fn () => $context->id())->toThrow(LogicException::class);
});
