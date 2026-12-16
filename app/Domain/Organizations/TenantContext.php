<?php

namespace App\Domain\Organizations;

final class TenantContext
{
    private ?int $organizationId = null;

    public function activate(int $id): void
    {
        if ($id < 1) {
            throw new \InvalidArgumentException('Invalid tenant');
        } $this->organizationId = $id;
    }

    public function id(): int
    {
        return $this->organizationId ?? throw new \LogicException('Tenant context required');
    }

    public function clear(): void
    {
        $this->organizationId = null;
    }
}
