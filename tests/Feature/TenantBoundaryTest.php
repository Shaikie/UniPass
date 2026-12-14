<?php

use App\Domain\Organizations\TenantContext;

it('does not allow an unactivated tenant context', function () {
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
});

it('clears a tenant context between requests', function () {
    $context = app(TenantContext::class);
    $context->activate(10);
    expect($context->id())->toBe(10);
    $context->clear();
    expect(fn () => $context->id())->toThrow(LogicException::class);
});
